"""Local authenticated API regression; no production requests."""
from pathlib import Path
# Reuse HTTP client definitions without running the earlier fixture's assertions.
exec((Path(__file__).with_name('max_message_history_http_test.py')).read_text().split("payload={'call_id'")[0])
manager='Василий Коляев'
filters={'manager':manager,'from':'2026-12-03','to':'2026-12-03'}
one,two,admin,boss=(Client(n) for n in ['one','two','admin','boss'])
def timeline(user, **overrides):
    code,data=user.request('client_max_timeline.php',{**filters,**overrides})
    check(code==200,'timeline response')
    return data['data']
rows=timeline(one)
example=next(r for r in rows if r.get('phone')=='9093938495')
check(example=={'client_id':'','name':'9093938495','phone':'9093938495','user_phone':'web-user-1','match_status':'unmatched','days':[{'date':'2026-12-03','incoming_count':2,'outgoing_count':2,'last_event_at':'2026-12-03T09:00:00Z'}]},'synthetic 03 December example: one 2/2 card')
check(len([r for r in rows if r.get('phone')=='9093938495'])==1,'formatted phone deduplicated')
check(next(r for r in rows if r.get('phone')=='9093938496')['days'][0]['outgoing_count']==1,'different numbers stay separate')
check(next(r for r in rows if r.get('phone')=='9093938497')['match_status']=='ambiguous','ambiguous directory stays separate')
check(not any(r.get('phone')=='9093938498' for r in rows),'personal contact hidden')
known=next(r for r in rows if r['client_id']=='client-1')
check(len(known['days'])==1 and known['days'][0]['incoming_count']==1 and known['days'][0]['outgoing_count']==1,'known client phones combined once')
check(timeline(admin)==rows and timeline(boss)==rows,'privileged manager selection')
check(two.request('client_max_timeline.php',filters)[0]==403,'foreign manager denied')
foreign=timeline(two,manager='Two')
check(next(r for r in foreign if r.get('phone')=='9093938495')['days'][0]['incoming_count']==1,'own messages only')
check(any(r.get('phone')=='9093938498' for r in foreign),'personal-contact isolation by owner')
check(timeline(one,user_phone='web-user-2')==rows,'forged owner ignored')
check(Client().request('client_max_timeline.php',filters)[0]==401,'authentication required')
check(one.request('client_max_timeline.php',filters,False)[0]==403,'CSRF required')
check(one.request('client_max_timeline.php',{**filters,'from':'2026-12-32'})[0]==400,'invalid date rejected')
check(timeline(one,from_ignored='x',**{'from':'2026-12-05','to':'2026-12-05'})==[],'empty date range')
next_day=timeline(one,**{'from':'2026-12-04','to':'2026-12-04'})
check(next_day[0]['days'][0]['incoming_count']==1 and next_day[0]['days'][0]['date']=='2026-12-04','business-midnight end is exclusive')
check(timeline(one)==rows,'repeated GET-equivalent request does not accumulate messages')
print(f'max_unlisted_history_http: {checks} checks OK')
