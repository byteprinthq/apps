# A small git host for tests: git http-backend behind a port of this computer. /private-* needs a token.
import base64, os, subprocess, sys
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
ROOT = os.path.abspath(sys.argv[1]); BACKEND = os.path.join(subprocess.check_output(['git', '--exec-path'], text=True).strip(), 'git-http-backend')
class H(BaseHTTPRequestHandler):
    protocol_version = 'HTTP/1.0'
    def do_GET(self): self.run()
    def do_POST(self): self.run()
    def run(self):
        path, _, query = self.path.partition('?')
        if path.startswith('/private-') and self.headers.get('Authorization') != 'Basic ' + base64.b64encode(b'git:test-token-123').decode():
            self.send_response(401); self.send_header('WWW-Authenticate', 'Basic realm="git"'); self.end_headers(); return
        body = self.rfile.read(int(self.headers.get('Content-Length') or 0))
        env = dict(os.environ, GIT_PROJECT_ROOT=ROOT, GIT_HTTP_EXPORT_ALL='1', PATH_INFO=path, QUERY_STRING=query, REQUEST_METHOD=self.command,
                   CONTENT_TYPE=self.headers.get('Content-Type', ''), CONTENT_LENGTH=str(len(body)), GIT_PROTOCOL=self.headers.get('Git-Protocol', ''), HTTP_GIT_PROTOCOL=self.headers.get('Git-Protocol', ''))
        out = subprocess.run([BACKEND], input=body, env=env, capture_output=True).stdout
        head, _, data = out.partition(b'\r\n\r\n')
        lines = head.decode().split('\r\n'); status = 200
        for l in lines:
            if l.startswith('Status:'): status = int(l.split()[1])
        self.send_response(status)
        for l in lines:
            if l and not l.startswith('Status:'): k, _, v = l.partition(':'); self.send_header(k, v.strip())
        self.end_headers(); self.wfile.write(data)
ThreadingHTTPServer((sys.argv[3] if len(sys.argv) > 3 else '127.0.0.1', int(sys.argv[2])), H).serve_forever()
