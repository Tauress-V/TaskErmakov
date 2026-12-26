"""Локальные учебные записи без паролей в репозитории."""
import csv
import os
import secrets
import shutil


def prepare(root, project):
    source = root / '.local' / project
    folder = source / 'moodle_local'
    folder.mkdir(mode=0o700, parents=True, exist_ok=True)
    path = folder / 'users.csv'
    if not path.exists():
        fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
        with os.fdopen(fd, 'w', encoding='utf-8', newline='') as stream:
            writer = csv.writer(stream)
            writer.writerow(['username','password','firstname','lastname','email','course1'])
            for login, name in [('teacher','Преподаватель'),('anna','Анна'),('boris','Борис')]:
                writer.writerow([login, 'Aa7!'+secrets.token_hex(12), name, 'Демо',
                                 login+'@example.com', 'COURSE1'])
    shutil.copyfile(root/'fixtures'/'demo.mp4', source/'lecture.mp4')
    print('Демо. Логины и пароли только на вашем компьютере:', path.relative_to(root))
    return source
