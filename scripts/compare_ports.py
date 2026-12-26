"""Сверка отчётов Moodle после смены порта."""
import json





def compare(before_path, after_path):
    before,after = (json.loads(s.read_text(encoding='utf-8')) for s in (before_path,after_path))
    if before.pop('url') != 'http://localhost:8080' or after.pop('url') != 'http://localhost:8090':
        raise SystemExit('Ожидался переход с 8080 на 8090')
    diff = sorted(key for key in set(before)|set(after) if before.get(key)!=after.get(key))
    if diff:
        raise SystemExit('Различия в полях: '+', '.join(diff))
    if not before.get('mailpit') or before.get('course')!='COURSE1' or len(before.get('activities',[]))!=3:
        raise SystemExit('Нужны настроенная почта и COURSE1 с тремя элементами.')
    if not {'anna','boris','teacher'}<=set(before['users']):
        raise SystemExit('Не все участники присутствуют.')
    print('8080 → 8090. Все поля снимка, кроме URL, совпадают. Участников:',len(before['users']))
