#!/usr/bin/env python3
"""Управление только локальным учебным проектом Moodle."""
import argparse
import csv
import io
import os
import json
import secrets
from pathlib import Path
import re
import shutil
import subprocess
import sys
import tarfile

ROOT = Path(__file__).resolve().parent
ENV = ROOT / 'settings.env'

def check_settings():
    if not ENV.is_file():
        sys.exit('Нет settings.env. Сначала выполните python3 lab.py init')
    values = {}
    for line in ENV.read_text(encoding='utf-8').splitlines():
        if not line.strip() or line.lstrip().startswith('#'):
            continue
        key, sep, value = line.partition('=')
        if not sep or key not in ('PORT', 'MAIL_PORT', 'ADMIN_PASSWORD', 'DB_PASSWORD', 'COMPOSE_PROJECT_NAME') or key in values:
            sys.exit('Проверьте ключи в settings.env по settings.env.example')
        values[key] = value.strip()
    if not re.fullmatch(r'moodle-case(?:-[a-z0-9]+)*', values.get('COMPOSE_PROJECT_NAME','')):
        sys.exit('Используйте имя moodle-case или moodle-case-…')
    ports = [values.get(k,'') for k in ('PORT','MAIL_PORT')]
    if len(set(ports)) != 2 or not all(re.fullmatch('[0-9]{4,5}', p) and 1024 <= int(p) <= 65535 for p in ports):
        sys.exit('Проверьте PORT и MAIL_PORT. Нужны два разных порта от 1024 до 65535.')
    for key in ('DB_PASSWORD','ADMIN_PASSWORD'):
        if not re.fullmatch(r'[A-Za-z0-9_!+.@%-]{12,128}',values.get(key,'')):
            sys.exit('Проверьте ' + key + '. Используйте пароль, созданный командой init.')
    return values

def compose(settings, *args, data=None, capture=False):
    env = {k:v for k,v in os.environ.items() if k not in settings and not k.startswith('COMPOSE_')}
    cmd = ['docker','compose','-f','docker-compose.yml','-p',settings['COMPOSE_PROJECT_NAME'],
           '--env-file',str(ENV),*args]
    return subprocess.run(cmd, check=True, input=data, cwd=ROOT, env=env, stdout=subprocess.PIPE if capture else None).stdout

def setup(settings, task, source, capture=False):
    path = ROOT / 'setup' / (task + '.php')
    if not path.is_file():
        sys.exit('Для этого шага нужен файл setup/' + task + '.php')
    files = {'run.php':path.read_bytes()}
    if task in ('course','content'):
        if not source:
            sys.exit('Добавьте --source "/путь/к/2_Студенту"')
        if task == 'content':
            files['lecture.mp4'] = (source / 'lecture.mp4').read_bytes()
            if b'ftyp' not in files['lecture.mp4'][:40]:
                sys.exit('Проверьте формат lecture.mp4')
            files['questions.json'] = (ROOT / 'setup/questions.json').read_bytes()
        else:
            csvfile = source / 'moodle_local/users.csv'
            allrows = csvfile.read_text(encoding='utf-8-sig')
            rows = list(csv.DictReader(io.StringIO(allrows)))
            if (len(rows)!=3 or {r.get('username') for r in rows}!={'anna','boris','teacher'}
                    or any(r.get('course1')!='COURSE1' or r.get('email')!=r['username']+'@example.com'
                           or not r.get('password') for r in rows)):
                sys.exit('Нужен исходный учебный CSV с тремя записями для COURSE1.')
            files['users.csv'] = allrows.encode()
    if task == 'probes':
        private = ROOT / '.local'
        private.mkdir(mode=0o700,exist_ok=True)
        profiles = private / (settings['COMPOSE_PROJECT_NAME']+'-probes.json')
        if not profiles.exists():
            values = {u:'Z8!k'+secrets.token_hex(18) for u in ('seektest','worktest','quiztest')}
            fd = os.open(profiles,os.O_CREAT|os.O_EXCL|os.O_WRONLY,0o600)
            with os.fdopen(fd,'w') as stream:
                json.dump(values,stream)
        files['probes.json'] = profiles.read_bytes()
    buf = io.BytesIO()
    with tarfile.open(fileobj=buf,mode='w') as archive:
        for name, body in files.items():
            entry = tarfile.TarInfo(name)
            entry.size,entry.mode = len(body),0o600
            archive.addfile(entry,io.BytesIO(body))
    # Файлы передаются в памяти и остаются в закрытом временном каталоге только на время шага.
    script = """set -eu
umask 077
dir=$(mktemp -d)
trap 'rm -f "$dir/run.php" "$dir/users.csv" "$dir/lecture.mp4" "$dir/questions.json" "$dir/probes.json"; rmdir "$dir"' EXIT
tar -xf - -C "$dir"
php -d max_input_vars=10000 "$dir/run.php"
"""
    return compose(settings, 'exec', '-T', 'moodle', 'sh', '-c', script, data=buf.getvalue(), capture=capture)


def initialize(project, port, mail_port):
    if not re.fullmatch(r'moodle-case(?:-[a-z0-9]+)*', project):
        sys.exit('Имя проекта должно начинаться с moodle-case. Пример — moodle-case-test.')
    if port == mail_port or not all(1024 <= p <= 65535 for p in (port, mail_port)):
        sys.exit('Нужны два разных порта от 1024 до 65535.')
    try:
        fd = os.open(ENV, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
    except FileExistsError:
        sys.exit('settings.env уже существует. Текущие параметры сохранены.')
    with os.fdopen(fd, 'w', encoding='utf-8') as out:
        print('COMPOSE_PROJECT_NAME=' + project, file=out)
        print('PORT=' + str(port), file=out)
        print('MAIL_PORT=' + str(mail_port), file=out)
        print('DB_PASSWORD=' + secrets.token_hex(24), file=out)
        print('ADMIN_PASSWORD=Ab7!' + secrets.token_hex(20), file=out)
    print('Создан локальный settings.env. Не отправляйте его в Git.')


def docker_check():
    if not shutil.which('docker'):
        sys.exit('Не найден Docker.')
    if subprocess.run(['docker', 'compose', 'version'], capture_output=True).returncode:
        sys.exit('Нужен Docker Compose v2 или новее.')
    if subprocess.run(['docker', 'info'], capture_output=True).returncode:
        sys.exit('Нет связи с Docker. Проверьте Docker Desktop и выбранный контекст.')
    if not (ROOT / '04-public-port.sh').is_file():
        sys.exit('Верните 04-public-port.sh в каталог Compose.')


def check_new_project(project):
    # Не подставлять новые пароли в чужую или уже установленную копию.
    label = 'label=com.docker.compose.project=' + project
    for cmd in (['ps', '-aq'], ['volume', 'ls', '-q'], ['network', 'ls', '-q']):
        if subprocess.check_output(['docker', *cmd, '--filter', label]).strip():
            sys.exit('Имя проекта занято. Укажите новое имя через --project или вернитесь к исходному settings.env.')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    steps = sorted(p.stem for p in (ROOT / 'setup').glob('*.php'))
    tools = ROOT / 'scripts'
    commands = parser.add_subparsers(dest='action', required=True, title='Команды')
    help_text = {
        'start': 'Запустить стенд и создать учебный курс',
        'init': 'Только создать локальные настройки',
        'check': 'Проверить настройки и Docker',
        'up': 'Запустить контейнеры с существующими настройками',
        'ps': 'Показать службы', 'stop': 'Остановить без удаления томов',
        'language': 'Установить русский язык', 'mail': 'Настроить Mailpit',
        'course': 'Создать COURSE1 и зачислить участников',
        'content': 'Добавить лекцию, тест и задание',
        'letter': 'Отправить контрольное письмо в Mailpit',
        'audit': 'Показать состояние курса в JSON',
        'copy': 'Проверить восстановление копии курса',
        'probes': 'Добавить профили для независимых опытов',
    }
    for action in ['start', 'init', 'check', 'up', 'ps', 'stop'] + steps:
        cmd = commands.add_parser(action, help=help_text.get(action, action))
        if action in ('init', 'start'):
            cmd.add_argument('--project', help='Имя нового проекта, например moodle-case-demo')
            cmd.add_argument('--port', type=int, help='Порт Moodle, по умолчанию 8080')
            cmd.add_argument('--mail-port', type=int, help='Порт Mailpit, по умолчанию 8025')
        if action in ('start', 'course', 'content'):
            sources = cmd.add_mutually_exclusive_group()
            sources.add_argument('--demo', action='store_true', help='Встроенный MP4 и локальные тестовые записи')
            sources.add_argument('--source', type=Path, default=Path.home() / 'Desktop' / '2_Студенту',
                             help='Каталог с материалами преподавателя')
    if (tools / 'status.py').is_file():
        commands.add_parser('status', help='Проверить сервисы и HTTP')
        commands.add_parser('inbox', help='Найти контрольное письмо в Mailpit')
    if (tools / 'compare_ports.py').is_file():
        cmd = commands.add_parser('compare', help='Сравнить снимки до и после смены порта')
        cmd.add_argument('snapshots', nargs=2, type=Path)
    if (tools / 'verify.py').is_file():
        commands.add_parser('verify', help='Сверить предварительные примеры без Docker')
        commands.add_parser('validate', help='Проверить работающий COURSE1')
    args = parser.parse_args()
    action = args.action
    if action == 'verify':
        from scripts.verify import verify
        return verify()
    if action == 'compare':
        from scripts.compare_ports import compare
        return compare(*args.snapshots)
    if action == 'inbox':
        from scripts.status import check_mail
        return check_mail(check_settings()['MAIL_PORT'])

    source = args.source.expanduser().resolve() if hasattr(args, 'source') else None
    if source is not None:
        project = check_settings()['COMPOSE_PROJECT_NAME'] if ENV.exists() else (getattr(args, 'project', None) or 'moodle-case')
        if not re.fullmatch(r'moodle-case(?:-[a-z0-9]+)*', project):
            sys.exit('Имя проекта должно начинаться с moodle-case.')
        mode = ROOT / '.local' / (project + '-mode')
        selected = 'demo' if args.demo else 'source'
        if mode.exists() and mode.read_text(encoding='utf-8') != selected:
            sys.exit('Для другого набора материалов используйте отдельную копию проекта и другое имя --project.')
        if args.demo:
            from scripts.demo import prepare
            source = prepare(ROOT, project)
    if action == 'start':
        required = ['language', 'mail', 'course']
        if not set(required).issubset(steps) or ('content' in steps) != ('audit' in steps):
            sys.exit('Проверьте наличие файлов setup/.')
        files = ['moodle_local/users.csv']
        if 'content' in steps:
            files.append('lecture.mp4')
            required.append('content')
        for path in files:
            if not (source / path).is_file():
                sys.exit('Не найден ' + path + '. Проверьте путь --source.')
    if action in ('init', 'start'):
        if action == 'init' or not ENV.exists():
            project = args.project if args.project is not None else 'moodle-case'
            if action == 'start':
                docker_check()
                check_new_project(project)
            initialize(project, 8080 if args.port is None else args.port,
                       8025 if args.mail_port is None else args.mail_port)
            if action == 'init':
                return
        elif any(v is not None for v in (args.project, args.port, args.mail_port)):
            sys.exit('settings.env уже существует. Для повторного запуска опустите параметры проекта и портов.')

    settings = check_settings()
    docker_check()
    compose(settings, 'config', '--quiet')
    if action == 'check':
        print('Конфигурация проверена. Проект', settings['COMPOSE_PROJECT_NAME'])
    elif action in ('up', 'start'):
        compose(settings, 'up', '-d', '--wait', '--wait-timeout', '600')
        print('Moodle http://localhost:' + settings['PORT'], flush=True)
        print('Mailpit http://localhost:' + settings['MAIL_PORT'], flush=True)
        if action == 'start':
            if (tools / 'status.py').is_file():
                from scripts.status import status
                status(settings, compose)
            mode.parent.mkdir(mode=0o700, exist_ok=True)
            mode.write_text(selected, encoding='utf-8')
            for step in required:
                setup(settings, step, source)
            if (tools / 'verify.py').is_file():
                from scripts.verify import validate
                validate(json.loads(setup(settings, 'audit', None, capture=True)))
            elif 'audit' in steps:
                setup(settings, 'audit', None)
            print('COURSE1 готов. Войдите в Moodle под учебной записью из CSV.')
    elif action == 'status':
        from scripts.status import status
        status(settings, compose)
    elif action == 'validate':
        from scripts.verify import validate
        validate(json.loads(setup(settings, 'audit', None, capture=True)))
    elif action in ('ps', 'stop'):
        compose(settings, action)
    else:
        setup(settings, action, source)


if __name__ == '__main__':
    try:
        main()
    except subprocess.CalledProcessError as error:
        sys.exit('Команда завершилась с кодом ' + str(error.returncode) + '. Проверьте состояние сервисов.')
    except (OSError, ValueError, csv.Error, KeyError, TypeError) as error:
        sys.exit('Ошибка обработки данных. Проверьте пути, формат и доступ к сервисам. ' + type(error).__name__)
