#!/usr/bin/env python3
"""CI sandbox for the Resend HTTP API (stdlib only). Records every POST /emails body as one JSON line
and answers like Resend (200 {"id": ...}). Requires an 'Authorization: Bearer ...' header, as the real API does.
Usage: python3 scripts/ci/fake-resend.py <port> <capture-file>"""
import http.server
import json
import sys

PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 8025
OUT = sys.argv[2] if len(sys.argv) > 2 else "/tmp/resend-capture.jsonl"


class H(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        n = int(self.headers.get("Content-Length", "0"))
        body = self.rfile.read(n).decode("utf-8", "replace")
        auth = self.headers.get("Authorization", "")
        if self.path != "/emails" or not auth.startswith("Bearer ") or len(auth) < 12:
            self.send_response(401)
            self.send_header("Content-Type", "application/json")
            self.end_headers()
            self.wfile.write(b'{"name":"missing_api_key","message":"Missing API key."}')
            return
        try:
            data = json.loads(body)
            with open(OUT, "a", encoding="utf-8") as f:
                f.write(json.dumps(data, ensure_ascii=False) + "\n")
        except ValueError:
            self.send_response(422)
            self.end_headers()
            return
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(b'{"id":"fake-0001"}')

    def log_message(self, *a):  # quiet
        pass


http.server.HTTPServer(("127.0.0.1", PORT), H).serve_forever()
