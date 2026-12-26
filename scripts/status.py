"""Проверки сервисов и контрольного письма. Вызываются через lab.py."""
import datetime
import html
import json
from pathlib import Path
import re
import urllib.request
from urllib.request import build_opener, ProxyHandler, HTTPRedirectHandler

ROOT = Path(__file__).resolve().parents[1]


def status(settings, compose):
    project = settings['COMPOSE_PROJECT_NAME']
    raw = compose(settings, 'ps', '--all', '--format', 'json', capture=True).decode().strip()
    services = json.loads(raw) if raw.startswith('[') else [json.loads(row) for row in raw.splitlines()]
    rows = []
    allok = sorted(s['Service'] for s in services)==['mailpit','moodle','postgres']
    for item in sorted(services,key=lambda s:s['Service']):
        ports = [f"{p['URL']}:{p['PublishedPort']} → {p['TargetPort']}" for p in (item.get('Publishers') or []) if p.get('PublishedPort')]
        if item['State']!='running' or item.get('Health')!='healthy':
            allok = False
        rows.append([item['Name'],item['Image'],item['State'],item.get('Health',''),', '.join(ports) or 'Внутри сети'])
    class LocalOnly(urllib.request.HTTPRedirectHandler):
        def redirect_request(self,req,fp,code,msg,headers,newurl):
            if not newurl.startswith(self.origin+'/'):
                raise ValueError('Перенаправление за пределы ожидаемого адреса')
            return super().redirect_request(req,fp,code,msg,headers,newurl)
    checks = []
    for title,key,route in [('Moodle','PORT','/login/index.php'),('Mailpit','MAIL_PORT','/')]:
        origin = 'http://localhost:'+settings[key]
        redirects = LocalOnly()
        redirects.origin = origin
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}),redirects)
        try:
            with opener.open(origin+route,timeout=12) as res:
                status = f'HTTP {res.status}'
                if res.status!=200 or (key=='PORT' and b'id="loginbtn"' not in res.read()):
                    allok = False
                    status += ' · проверьте страницу'
        except (OSError,ValueError) as error:
            status = type(error).__name__
            allok = False
        checks.append([title,origin+route,status])
    now = datetime.datetime.now(datetime.timezone.utc).strftime('%d.%m.%Y %H:%M:%S UTC')
    print(project, now)
    for row in rows+checks:
        print('  '.join(row))
    def tr(values,tag='td'):
        return '<tr>'+''.join(f'<{tag}>{html.escape(v)}</{tag}>' for v in values)+'</tr>'
    title = 'Сервисы готовы' if allok else 'Проверьте сервисы'
    doc = f"""<!doctype html><html lang="ru"><meta charset="utf-8"><title>{title}</title>
    <style>
    body{{font:17px/1.5 system-ui,sans-serif;color:#142e43;background:#f3f6f9;margin:5%}}
    h1{{font-size:38px;margin:6px 0 0}}h2{{margin:32px 0 12px;font-size:21px}}
    small{{color:#40637c;font-size:15px}}table{{border-collapse:collapse;width:100%;background:white}}
    td,th{{text-align:left;padding:15px 14px;border-bottom:1px solid #d5e0e9}}
    th{{background:#163855;color:white;font-size:15px}}td:first-child{{font-weight:600}}
    code{{font-size:15px}}p{{margin:6px 0}} </style>
    <small>MOODLE &nbsp; / &nbsp; {html.escape(project)} &nbsp; / &nbsp; {now}</small>
    <h1>{title}</h1>
    <h2>Контейнеры</h2><table>
    {tr(['Контейнер','Образ','Состояние','Проверка','Порты'],'th')}
    {''.join(tr(row) for row in rows)}</table>
    <h2>Проверка с компьютера</h2><table>
    {tr(['Сервис','Адрес','Ответ'],'th')}{''.join(tr(row) for row in checks)}
    </table><p><small>Источник — <code>docker compose ps --all --format json</code> и локальные HTTP-запросы.</small></p></html>"""
    private = ROOT/'.local'
    private.mkdir(mode=0o700,exist_ok=True)
    (private/'status.html').write_text(doc,encoding='utf-8')
    if not allok:
        raise SystemExit('Проверьте состояние служб и форму входа.')


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def check_mail(port):
    origin = 'http://127.0.0.1:' + port + '/api/v1/'
    http = build_opener(ProxyHandler({}), NoRedirect())
    def get(path):
        with http.open(origin+path,timeout=5) as reply:
            return json.load(reply)


    page = get('messages?limit=100')
    for m in page['messages']:
        if 'COURSE1 — проверка почты Moodle' not in m['Subject']:
            continue
        if not any(t['Address']=='anna@example.com' for t in m['To']):
            continue
        if not re.fullmatch('[a-zA-Z0-9_-]+',m['ID']):
            continue
        body = get('message/'+m['ID'])
        if 'тестовое письмо из учебного курса' in ' '.join(body.get('Text','').split()):
            print('Mailpit подтвердил тему, текст и получателя anna@example.com. Время:',m['Created'])
            return
    raise SystemExit('В последних 100 письмах контрольное сообщение не найдено. Проверьте ящик и время отправки.')
