"""Single registered client and consenting test user; not a production OAuth server."""
import base64
import hashlib
import json
from http.server import BaseHTTPRequestHandler, HTTPServer
import secrets
import ssl
import subprocess
import threading
import time
from urllib.parse import parse_qs, urlencode

CLIENT = "fixture-desktop"
CALLBACK = "http://127.0.0.1/callback"


def s256(verifier):
    return base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b"=").decode()


class Issuer(HTTPServer):
    def __init__(self, directory):
        super().__init__(("127.0.0.1", 0), Handler)
        self.url = f"https://localhost:{self.server_port}"
        key, cert = directory / "key.pem", directory / "ca.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                        "-subj", "/CN=localhost", "-addext", "subjectAltName=DNS:localhost",
                        "-keyout", key, "-out", cert], check=True, capture_output=True)
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(cert, key)
        self.socket = tls.wrap_socket(self.socket, server_side=True)
        self.client_tls = ssl.create_default_context(cafile=str(cert))
        self.codes = {}
        self.refresh = {}

    def __enter__(self):
        self.worker = threading.Thread(target=self.serve_forever)
        self.worker.start()
        return self

    def __exit__(self, *exc):
        self.shutdown()
        self.worker.join()
        self.server_close()


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass  # Never print codes or tokens.

    def reply(self, data):
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(json.dumps(data).encode())

    def do_GET(self):
        issuer = self.server.url
        if self.path == "/.well-known/oauth-authorization-server":
            return self.reply(dict(issuer=issuer, authorization_endpoint=issuer + "/authorize",
                                   token_endpoint=issuer + "/token", code_challenge_methods_supported=["S256"]))
        self.send_error(404)

    def do_POST(self):
        params = {k: v[0] for k, v in parse_qs(self.rfile.read(int(self.headers["Content-Length"])).decode()).items()}
        if params.get("client_id") != CLIENT or params.get("resource") != self.server.resource:
            return self.send_error(400)
        if self.path == "/authorize":
            if (params.get("redirect_uri") != CALLBACK or params.get("response_type") != "code"
                    or params.get("scope") != "read" or params.get("code_challenge_method") != "S256"
                    or not params.get("code_challenge") or not params.get("state")
                    or params.get("user") != "alice" or params.get("consent") != "allow"):
                return self.send_error(403)
            code = secrets.token_urlsafe(32)
            self.server.codes[code] = params["code_challenge"]
            self.send_response(303)
            self.send_header("Location", CALLBACK + "?" + urlencode(dict(code=code, state=params["state"])))
            self.end_headers()
            return
        if self.path != "/token":
            return self.send_error(404)
        if params.get("grant_type") == "authorization_code":
            if (params.get("redirect_uri") != CALLBACK or
                    self.server.codes.pop(params.get("code"), None) != s256(params.get("code_verifier", ""))):
                return self.send_error(400)
        elif params.get("grant_type") != "refresh_token" or not self.server.refresh.pop(params.get("refresh_token"), None):
            return self.send_error(400)
        token, refresh = secrets.token_urlsafe(32), secrets.token_urlsafe(32)
        self.server.refresh[refresh] = True
        store = self.server.store
        tokens = json.loads(store.read_text())
        tokens[token] = dict(sub="alice", exp=int(time.time()) + 120, iss=self.server.url,
                             aud=self.server.resource, scopes=["read"])
        store.write_text(json.dumps(tokens))
        self.reply(dict(access_token=token, refresh_token=refresh, token_type="Bearer"))
