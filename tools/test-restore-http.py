#!/usr/bin/env python3
"""
Drives the Restore screen over real HTTP, exactly as the browser does.

  python3 tools/test-restore-http.py  http://127.0.0.1:8080  OWNER_USER OWNER_PASS  SCHOOL_USER SCHOOL_PASS  BACKUP.gz

Needs: a running WordPress with the plugin, a site owner, a school-level account, and a backup file.
Adds one school and removes nothing; clean it up with the PHP test or by hand.
"""
import sys, re, json, io, os, hashlib
import urllib.request, urllib.parse, http.cookiejar, uuid

BASE, OWNER, OPW, SCH, SPW, FILE = sys.argv[1:7]
passed = failed = 0
def ok(name, cond, extra=''):
    global passed, failed
    if cond: passed += 1; print('PASS ', name)
    else: failed += 1; print('FAIL ', name, extra)

class Site:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect())
    def req(self, path, data=None, headers=None, method=None):
        r = urllib.request.Request(BASE + path, data=data, headers=headers or {}, method=method)
        try:
            resp = self.op.open(r, timeout=120); return resp.status, resp.read().decode('utf-8', 'replace')
        except urllib.error.HTTPError as e:
            return e.code, e.read().decode('utf-8', 'replace')
    def login(self, user, pw):
        self.req('/wp-login.php')  # sets the test cookie
        body = urllib.parse.urlencode({'log': user, 'pwd': pw, 'wp-submit': 'Log In', 'redirect_to': BASE + '/wp-admin/', 'testcookie': '1'}).encode()
        code, _ = self.req('/wp-login.php', body, {'Content-Type': 'application/x-www-form-urlencoded', 'Cookie': 'wordpress_test_cookie=WP%20Cookie%20check'})
        return code in (302, 303)
    def post(self, fields, piece=None):
        boundary = uuid.uuid4().hex; parts = []
        for k, v in fields.items():
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
        if piece is not None:
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="piece"; filename="piece.bin"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + piece + b'\r\n')
        parts.append(f'--{boundary}--\r\n'.encode())
        code, text = self.req('/wp-admin/admin-ajax.php', b''.join(parts), {'Content-Type': f'multipart/form-data; boundary={boundary}'})
        try: return code, json.loads(text)
        except Exception: return code, {'raw': text[:200]}

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None

def nonce_of(site, page):
    code, html = site.req('/wp-admin/admin.php?page=' + page)
    m = re.search(r'id="educbt-restore"[^>]*data-nonce="([a-f0-9]+)"', html)
    return code, html, (m.group(1) if m else None)

# ── who can open the page
owner = Site(); ok('the owner signs in', owner.login(OWNER, OPW))
code, html, nonce = nonce_of(owner, 'educbt-restore')
ok('the owner sees the Restore page', code == 200 and nonce is not None and 'Restore a school' in html, f'{code}')
m = re.search(r'data-piece="(\d+)"', html); piece = int(m.group(1)) if m else 0
ok('the page asks the browser for pieces UNDER the host limit (2 MB)', 0 < piece <= 1048576, str(piece))
ok('the page carries no inline event handlers or remote scripts', 'onclick=' not in html and 'src="http' not in html.split('educbt-restore')[1])

teacher = Site(); ok('a school person signs in', teacher.login(SCH, SPW))
code, html2 = teacher.req('/wp-admin/admin.php?page=educbt-restore')
ok('a school person is turned away from the Restore page', code in (403, 302) or 'Restore a school' not in html2, f'{code}')
code, html3 = teacher.req('/wp-admin/admin.php?page=educbt-backup')
ok('and from the Backup page', 'EduCBT Backup' not in html3 or code in (403, 302))

anon = Site()
c, j = anon.post({'action': 'educbt_restore_start', '_wpnonce': nonce, 'size': '1000'})
ok('a signed-out visitor cannot start an upload', not (isinstance(j, dict) and j.get('success')), json.dumps(j)[:100])
c, j = teacher.post({'action': 'educbt_restore_start', '_wpnonce': nonce, 'size': '1000'})
ok('a school person cannot start an upload, even holding the owner\'s token', not (isinstance(j, dict) and j.get('success')) and c in (403, 400), f'{c} {json.dumps(j)[:100]}')
c, j = owner.post({'action': 'educbt_restore_start', '_wpnonce': 'deadbeef00', 'size': '1000'})
ok('the owner with a wrong token is refused', not j.get('success') and c == 403, f'{c} {json.dumps(j)[:100]}')
c, j = owner.post({'action': 'educbt_restore_start', 'size': '1000'})
ok('the owner with NO token is refused', not j.get('success'), json.dumps(j)[:100])

# ── the real thing, in pieces
data = open(FILE, 'rb').read()
c, j = owner.post({'action': 'educbt_restore_start', '_wpnonce': nonce, 'size': str(len(data))})
ok('the owner can start an upload', c == 200 and j.get('success') and re.fullmatch(r'[a-f0-9]{32}', j['data']['id']), json.dumps(j)[:100])
uid = j['data']['id']

c, j2 = teacher.post({'action': 'educbt_restore_piece', '_wpnonce': nonce, 'id': uid, 'index': '0'}, data[:100])
ok('a school person cannot add to the owner\'s upload', not j2.get('success'))
c, j2 = owner.post({'action': 'educbt_restore_check', '_wpnonce': nonce, 'id': uid})
ok('checking before the file has arrived is refused in plain words', not j2.get('success') and 'incomplete' in j2['data']['message'].lower() or 'not found' in json.dumps(j2).lower(), json.dumps(j2)[:140])
c, uid2 = owner.post({'action': 'educbt_restore_start', '_wpnonce': nonce, 'size': str(len(data))})  # a fresh one (the failed check discarded the first)
uid = uid2['data']['id']

sent = idx = 0; good = True
while sent < len(data):
    chunk = data[sent:sent + piece]
    c, r = owner.post({'action': 'educbt_restore_piece', '_wpnonce': nonce, 'id': uid, 'index': str(idx)}, chunk)
    if not (c == 200 and r.get('success')): good = False; print('   piece', idx, c, json.dumps(r)[:160]); break
    sent += len(chunk); idx += 1
ok(f'the whole file ({len(data)} bytes) arrives in {idx} piece(s) of at most {piece} bytes', good and sent == len(data))
c, r = owner.post({'action': 'educbt_restore_piece', '_wpnonce': nonce, 'id': uid, 'index': '0'}, data[:50])
ok('sending a piece twice is refused', not r.get('success'))

c, chk = owner.post({'action': 'educbt_restore_check', '_wpnonce': nonce, 'id': uid})
ok('the check reads the file and describes it', chk.get('success') and chk['data']['students'] > 0 and chk['data']['school_name'], json.dumps(chk)[:200])
if chk.get('success'): print('   ', {k: chk['data'][k] for k in ('school_name', 'students', 'staff', 'passwords', 'accounts', 'records')})
before = None

c, run = owner.post({'action': 'educbt_restore_run', '_wpnonce': nonce, 'id': uid, 'name': 'HTTP Restored School'})
ok('the owner restores the school', run.get('success') and run['data']['school_id'] > 0, json.dumps(run)[:300])
if run.get('success'):
    rep = run['data']['report']
    print('   new school', run['data']['school_id'], rep['school_code'], 'users', rep['users']['created'], 'tables', len(rep['tables']))
    open('/tmp/bk/http-new-school.txt', 'w').write(str(run['data']['school_id']))
    ok('the page can show what to know: notes and renamed accounts are in the answer', 'notes' in rep and 'renamed' in rep['users'])
    c, again = owner.post({'action': 'educbt_restore_run', '_wpnonce': nonce, 'id': uid, 'name': 'Twice'})
    ok('the upload is gone after use, so running it twice is refused', not again.get('success'))

print(f'\n{"FAILED" if failed else "OK"}: {passed} passed, {failed} failed')
sys.exit(1 if failed else 0)
