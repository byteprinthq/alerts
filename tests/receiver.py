"""A pretended zrzur.com, a pretended Zrzur of somebody's own and somebody's own address, for the tests. Nothing here talks to the real ones.

    python receiver.py <cert.pem> <key.pem>

TLS on 443, told apart by the name that was asked for. Plain HTTP on 8081 for the tests: GET /log, POST /mode {"host", "status", "headers", "wait", "body", "times", "endless": "drip" or "flood"}, POST /clear.
"""
import json, ssl, sys, threading, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

log, modes, count = [], {}, [0]


class Face(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def answer(self, status, body=b'', headers=None):
        self.send_response(status)
        for name, value in (headers or {}).items():
            self.send_header(name, value)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def go(self):
        body = self.rfile.read(int(self.headers.get('Content-Length') or 0))
        host = self.headers.get('Host', '').split(':')[0]
        log.append({'method': self.command, 'host': host, 'path': self.path, 'headers': {k.lower(): v for k, v in self.headers.items()}, 'body': body.decode(), 'at': time.time()})
        mode = modes.get(host, {})
        time.sleep(mode.get('wait', 0))
        if mode.get('endless'):
            # Never ends: as fast as it goes, or one character every second.
            self.send_response(200); self.end_headers()
            try:
                while True:
                    self.wfile.write(b'x' if mode['endless'] == 'drip' else b'x' * 65536); self.wfile.flush()
                    if mode['endless'] == 'drip': time.sleep(1)
            except OSError:
                return
        if mode.get('status'):
            return self.answer(mode['status'], (mode.get('body') or '{}').encode(), mode.get('headers'))
        if mode.get('body'):
            return self.answer(200, mode['body'].encode() * mode.get('times', 1))
        count[0] += 1
        if host in ('api.zrzur.com', 'chat.example.net'):
            found = {'_id': '01HZZZZZZZZZZZZZZZZZZZ%04d' % count[0]}
        else:
            found = {'ok': True}
        self.answer(200, json.dumps(found).encode(), {'Content-Type': 'application/json'})

    do_GET = do_POST = do_PATCH = do_PUT = go


class Control(Face):
    def go(self):
        body = json.loads(self.rfile.read(int(self.headers.get('Content-Length') or 0)) or b'{}')
        if self.path == '/clear':
            log.clear(); modes.clear()
        elif self.path == '/mode':
            modes[body.pop('host')] = body
        self.answer(200, json.dumps(log).encode())

    do_GET = do_POST = go


class Server(ThreadingHTTPServer):
    daemon_threads = True

    def handle_error(self, *a):
        pass


tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
tls.load_cert_chain(sys.argv[1], sys.argv[2])
outer = Server(('0.0.0.0', 443), Face)
outer.socket = tls.wrap_socket(outer.socket, server_side=True, do_handshake_on_connect=False)
threading.Thread(target=outer.serve_forever, daemon=True).start()
Server(('0.0.0.0', 8081), Control).serve_forever()
