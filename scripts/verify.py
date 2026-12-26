"""Проверка предварительных снимков Moodle и текущих настроек. Вызываются через lab.py."""
import json
from math import isclose
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
EVIDENCE = ROOT / 'evidence' / 'baseline'


def load(name):
    return json.loads((EVIDENCE/(name+'.json')).read_text(encoding='utf-8'))
def require(condition,message):
    if not condition:
        raise ValueError(message)
def verify_snapshot(file,user,flags,score=None,state=None):
    raw=load(file)
    require(raw['course']=='COURSE1' and raw['completion'],file+' — курс')
    row=raw['users'][user]
    actual=tuple(row[x] for x in ('page','quiz','assign'))
    require(actual==flags,file+' — отметки '+user)
    require(isclose(row['percent'],100*sum(flags)/3,abs_tol=0.005),file+' — прогресс')
    require(row['score']==score and row['submission']==state,file+' — результат '+user)
    return row['percent']
def video(action,user):
    player=load(action+'-player')
    end=player['end']
    require(player['who']==user and player['action']==action,action+' — неверный профиль')
    require(player['start']['time']==0 and player['start']['paused'] and not player['start']['played'],action+' — начало')
    duration=end['duration']
    require(duration>0 and not end['error'] and end['rate']==1,action+' — плеер')
    events=[e[0] for e in end['events']]
    length=0
    last=0
    for start,stop in end['played']:
        require(last<=start<stop<=duration+0.01,action+' — отрезки')
        length+=stop-start
        last=stop
    if action=='open':
        require(length==0 and end['paused'] and end['time']==0 and 'play' not in events,action)
    elif action=='full':
        require(isclose(length,duration,abs_tol=.05) and 'seeking' not in events and end['ended'],action)
    elif action=='seek':
        require('seeked' in events and end['ended'] and len(end['played'])==2 and length<duration,action)
    pct=verify_snapshot(action,user,(1,0,0))
    print(f'{action}: {length:.3f} с из {duration:.3f} с, {100*length/duration:.2f}% ролика, {pct:.2f}% курса')

def experiments():
    for name in ('anna','boris'):
        verify_snapshot('baseline',name,(0,0,0))
    for name in ('seektest','worktest','quiztest'):
        verify_snapshot('full',name,(0,0,0),state='new' if name=='worktest' else None)
    for action,name in [('open','anna'),('full','boris'),('seek','seektest')]:
        video(action,name)
    verify_snapshot('draft','worktest',(0,0,0),state='draft')
    verify_snapshot('submitted','worktest',(0,0,1),state='submitted')
    verify_snapshot('saved','quiztest',(0,0,0))
    verify_snapshot('zero','quiztest',(0,1,0),score=0)
    verify_snapshot('correct','anna',(1,1,0),score=5)
    verify_snapshot('anna-draft','anna',(1,1,0),score=5,state='draft')
    verify_snapshot('anna-sent','anna',(1,1,1),score=5,state='submitted')
    print('Отметки, баллы, статусы отправки и доли курса согласованы.')


def validate(data):
    errors=[]
    if not data['mailpit'] or data['course']!='COURSE1' or not data['completion'] or data['language']!='ru':
        errors.append('Проверьте курс, отслеживание, язык и SMTP.')
    users=data['users']
    for name,role in [('anna','student'),('boris','student'),('teacher','editingteacher')]:
        u=users.get(name,{})
        if u.get('roles')!=[role] or u.get('lang')!='ru':
            errors.append('Проверьте язык и роль '+name)
    items={item['type']:item for item in data['activities']}
    if len(data['activities'])!=3 or set(items)!={'page','quiz','assign'}:
        errors.append('Нужны страница, тест и задание с отслеживанием.')
    else:
        if not items['page']['view'] or int(items['page']['mp4bytes'])<=0:
            errors.append('Проверьте прикреплённое видео и условие просмотра.')
        if not items['quiz']['grade'] or items['quiz']['questions']!=5:
            errors.append('Проверьте число вопросов и зачёт теста.')
        if not items['assign']['submit']:
            errors.append('Отправка задания должна влиять на выполнение.')
    if errors:
        raise SystemExit('\n'.join(errors))
    print('COURSE1: язык, роли, выполнение, видео, 5 вопросов и задание проверены.')

def verify():
    print('Предварительные данные из evidence/baseline/. Текущий стенд не проверяется.')
    validate(load('baseline'))
    experiments()
