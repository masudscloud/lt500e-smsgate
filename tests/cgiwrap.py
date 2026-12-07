# serves the router push CGI over HTTP for tests (stands in for uhttpd)
import http.server, subprocess, os, sys
CGI, UC = sys.argv[1], os.environ['UCODE'].split()
class H(http.server.BaseHTTPRequestHandler):
    def do_POST(self): self.run()
    def do_GET(self): self.run()
    def run(self):
        n = int(self.headers.get('Content-Length') or 0); body = self.rfile.read(n)
        env = dict(os.environ, REQUEST_METHOD=self.command, CONTENT_LENGTH=str(n))
        for k, v in self.headers.items(): env['HTTP_' + k.upper().replace('-', '_')] = v
        out = subprocess.run(UC + [CGI], input=body, env=env, capture_output=True).stdout
        head, _, rest = out.replace(b'\r\n', b'\n').partition(b'\n\n')
        hd = dict(l.split(': ', 1) for l in head.decode().split('\n') if ': ' in l)
        self.send_response(int(hd.pop('Status', '200').split()[0]))
        for k, v in hd.items(): self.send_header(k, v)
        self.end_headers(); self.wfile.write(rest)
    def log_message(self, *a): pass
http.server.HTTPServer(('127.0.0.1', 8765), H).serve_forever()
