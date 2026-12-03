"""Real HTTP/session/CSRF checks against the disposable MariaDB fixture only."""
import http.cookiejar
import json
import subprocess
import urllib.error
import urllib.request

BASE = 'http://127.0.0.1:8877'
API = BASE + '/vr/calltrack/api/manager_tasks.php'

def fixture(action):
    result = subprocess.check_output(['docker', 'exec', 'calltrack-manual-http', 'php',
        '/app/tests/manual_tasks_mariadb_fixture.php', action], text=True, encoding='utf-8')
    return json.loads(result) if action == 'snapshot' else result

def session(uid):
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    token = json.load(opener.open(BASE + '/fixture-login?id=' + str(uid)))['csrf']
    return opener, token

def call(actor, method='GET', body=None, query='', expected=200, csrf=True):
    opener, token = actor
    headers = {'Content-Type': 'application/json'}
    if csrf: headers['X-CSRF-Token'] = token
    req = urllib.request.Request(API + query, method=method, headers=headers,
        data=json.dumps(body).encode() if body is not None else None)
    try: response = opener.open(req, timeout=30)
    except urllib.error.HTTPError as error: response = error
    raw = response.read().decode()
    assert response.code == expected, (method, response.code, expected, raw)
    return json.loads(raw)

admin, supervisor, manager, other = map(session, [1, 2, 3, 4])
payload = {'assignee_ids': [3], 'description': 'Manual task without a client', 'due_date': '2026-12-10'}
initial = fixture('snapshot')
call(admin, 'POST', payload, expected=403, csrf=False)
call(manager, 'POST', payload, expected=403)
for actor in [admin, supervisor]:
    task_id = call(actor, 'POST', payload, expected=201)['ids'][0]
    for reader in [admin, supervisor, manager]:
        assert task_id in [r['id'] for r in call(reader)['items']]
    assert task_id not in [r['id'] for r in call(other)['items']]
    call(other, query='?id=' + task_id, expected=404)
    detail = call(manager, query='?id=' + task_id)
    assert detail['client'] is None and detail['task']['client_id'] is None
    assert detail['task']['creator_name']
    for patch in [{'status': 'DONE'}, {'result': 'Forbidden supervisor result'}]:
        call(supervisor, 'PATCH', {'id': task_id, 'version': 1, **patch}, expected=403)
    for patch in [{'description': 'forbidden'}, {'due_date': '2027-01-01'}, {'due_at': None}]:
        call(manager, 'PATCH', {'id': task_id, 'version': 1, **patch}, expected=403)
    call(other, 'PATCH', {'id': task_id, 'version': 1, 'status': 'DONE'}, expected=403)
    call(manager, 'DELETE', {'id': task_id, 'version': 1}, expected=403)
    call(manager, 'PATCH', {'id': task_id, 'version': 1, 'status': 'IN_PROGRESS', 'result': ''})
    call(actor, 'PATCH', {'id': task_id, 'version': 2, 'description': 'Edited text', 'due_date': '2026-12-11'})
    detail = call(manager, query='?id=' + task_id)
    assert detail['task']['description'] == 'Edited text' and detail['task']['due_date'] == '2026-12-11'
    call(actor, 'DELETE', {'id': task_id, 'version': 3})
    assert task_id not in [r['id'] for r in call(admin)['items']]
    call(manager, query='?id=' + task_id, expected=404)
    snap = fixture('snapshot')
    assert next(t for t in snap['tasks'] if t['id'] == task_id)['deleted_at'] is not None
    assert any(e['task_id'] == task_id and e['event_type'] == 'DELETED' for e in snap['events'])
print('PASS: real HTTP admin/supervisor/manager ACL, CSRF, nullable-client lifecycle, preserved history')

before = fixture('snapshot')
batch = call(admin, 'POST', {**payload, 'assignee_ids': [3, 4, 6]}, expected=201)
after = fixture('snapshot')
assert len(after['tasks']) - len(before['tasks']) == 3 and len(set(batch['ids'])) == 3
tasks = [t for t in after['tasks'] if t['id'] in batch['ids']]
assert sorted(int(t['assignee_id']) for t in tasks) == [3, 4, 6]
assert all(int(t['created_by']) == 1 and t['client_id'] is None for t in tasks)
events = [e for e in after['events'] if e['task_id'] in batch['ids'] and e['event_type'] == 'BATCH_CREATED']
assert len(events) == 3 and {json.loads(e['data_json'])['batch_id'] for e in events} == {batch['batch_id']}
mine = next(t for t in tasks if int(t['assignee_id']) == 3)
call(manager, 'PATCH', {'id': mine['id'], 'version': 1, 'status': 'DONE', 'result': ''})
snap = fixture('snapshot')
assert all(t['status'] == ('DONE' if t['id'] == mine['id'] else 'OPEN') for t in snap['tasks'] if t['id'] in batch['ids'])
before = fixture('snapshot')
fixture('fail-on')
try: call(admin, 'POST', {**payload, 'assignee_ids': [3, 4, 6]}, expected=503)
finally: fixture('fail-off')
assert fixture('snapshot') == before, 'Partial task/event/slot after injected failure'
assert before['slots'] == initial['slots'] and before['analytic_count'] == initial['analytic_count']
print('PASS: three independent tasks, shared batch/author, full rollback after real SQL trigger failure, unchanged analytic slots/metrics')
