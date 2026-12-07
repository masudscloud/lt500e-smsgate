# Preview the LuCI pages without a router: serves the real luci-base JS and
# the app views, and a fake /ubus that sends "smsgate" calls to the real ucode
# backend with the mocked modem.
#
#   git clone --depth 1 --filter=blob:none --sparse https://github.com/openwrt/luci /tmp/luci-src
#   git -C /tmp/luci-src sparse-checkout set modules/luci-base/htdocs themes/luci-theme-bootstrap/htdocs
#   . tests/env.sh && reset_env && python3 tests/luci/harness.py 8090
#   open http://127.0.0.1:8090/cgi-bin/luci/admin/modem/smsgate/messages
import http.server, json, os, subprocess, sys, posixpath, urllib.parse

LUCI = os.environ.get('LUCI_SRC', '/tmp/luci-src')
APP = os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'luci-app-smsgate')
T = os.environ['T']
UC = os.environ['UCODE'].split()
SMSGATED = APP + '/root/usr/sbin/smsgated'

ROOTS = [APP + '/htdocs', LUCI + '/modules/luci-base/htdocs', LUCI + '/themes/luci-theme-bootstrap/htdocs']

PAGE = '''<!DOCTYPE html><html lang="en" data-darkmode="%(dark)s"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/luci-static/bootstrap/cascade.css">
<script src="/luci-static/resources/cbi.js"></script>
<script src="/luci-static/resources/luci.js"></script>
<script>L = new LuCI(%(env)s);</script></head>
<body class="lang_en" data-page="admin-modem-smsgate-%(view)s"><div id="maincontainer"><div id="maincontent" class="container">
<div id="tabmenu"></div>
<div id="view"><div class="spinning">Loading view…</div>
<script>L.require('ui').then(function(ui){ ui.instantiateView('smsgate/%(view)s'); });</script></div>
</div></div></body></html>'''

def uci_values():
    d = json.load(open(T + '/uci.json'))['smsgate']
    out, i = {}, 0
    for name, sec in d.items():
        s = {k: v for k, v in sec.items() if k != '.type'}
        s.update({'.name': name, '.type': sec['.type'], '.anonymous': name.startswith('cfg') or sec['.type'] in ('rule', 'preset'), '.index': i})
        out[name] = s; i += 1
    return out

def smsgate(method, args):
    if method in ('events', 'history_clear', 'events_clear'):
        code = {
            'events': "print(sprintf('%J', { events: sg.events(), daemon: sg.status_get() }));",
            'history_clear': "sg.hist_clear(sg.config()); print('{\"ok\":true}');",
            'events_clear': "sg.write_json(sg.RUN + '/events.json', []); print('{\"ok\":true}');",
        }[method]
        r = subprocess.run(UC + ['-e', "import * as sg from 'smsgate.common'; " + code], capture_output=True, text=True)
    else:
        r = subprocess.run(UC + [SMSGATED, 'rpc', method, json.dumps(args)], capture_output=True, text=True)
    if r.returncode != 0:
        sys.stderr.write(r.stderr)
    return json.loads(r.stdout)

def call(obj, method, args):
    if obj == 'smsgate':
        return 0, smsgate(method, args)
    if obj == 'uci' and method == 'get':
        return 0, {'values': uci_values()}
    if obj == 'uci' and method == 'changes':
        return 0, {'changes': {}}
    if obj == 'luci' and method == 'getFeatures':
        return 0, {}
    if obj == 'session' and method == 'access':
        return 0, {'access': True}
    return 0, {}

class H(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def send(self, code, body, ctype):
        b = body.encode() if isinstance(body, str) else body
        self.send_response(code); self.send_header('Content-Type', ctype); self.send_header('Content-Length', str(len(b))); self.end_headers(); self.wfile.write(b)
    def do_GET(self):
        p = urllib.parse.urlparse(self.path).path
        if p.startswith('/cgi-bin/luci/admin/modem/smsgate/'):
            view = p.rsplit('/', 1)[1]
            q = urllib.parse.parse_qs(urllib.parse.urlparse(self.path).query)
            env = dict(media='/luci-static/bootstrap', resource='/luci-static/resources', scriptname='/cgi-bin/luci',
                       pathinfo=p[len('/cgi-bin/luci'):], documentroot='/www', requestpath=['admin', 'modem', 'smsgate', view],
                       dispatchpath=['admin', 'modem', 'smsgate', view], pollinterval=5, ubuspath='/ubus/', sessionid='0' * 32,
                       token='x', nodespec={}, apply_rollback=90, apply_holdoff=4, apply_timeout=5, apply_display=1.5, rollback_token=None)
            return self.send(200, PAGE % {'env': json.dumps(env), 'view': view, 'dark': q.get('dark', ['false'])[0]}, 'text/html')
        for r in ROOTS:
            f = r + posixpath.normpath(p)
            if os.path.isfile(f):
                ct = 'text/css' if f.endswith('.css') else 'application/javascript' if f.endswith('.js') else 'application/octet-stream'
                return self.send(200, open(f, 'rb').read(), ct)
        self.send(404, 'not found', 'text/plain')
    def do_POST(self):
        n = int(self.headers.get('Content-Length') or 0)
        req = json.loads(self.rfile.read(n))
        batch = isinstance(req, list)
        res = []
        for r in (req if batch else [req]):
            if r.get('method') == 'list':
                res.append({'jsonrpc': '2.0', 'id': r['id'], 'result': {}}); continue
            _, obj, method, args = r['params']
            code, data = call(obj, method, args or {})
            res.append({'jsonrpc': '2.0', 'id': r['id'], 'result': [code, data]})
        self.send(200, json.dumps(res if batch else res[0]), 'application/json')

http.server.ThreadingHTTPServer(('127.0.0.1', int(sys.argv[1]) if len(sys.argv) > 1 else 8090), H).serve_forever()
