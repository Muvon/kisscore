"""Run against the actual skeleton, compiled maps and native Swoole/MCP host.

MCP_PHP and INIT_PHP are PHP command lines; MCP_AUTOLOAD is the matching
muvon/mcp Composer autoloader. Uses only Python's standard library.
"""
import contextlib
import http.client
import json
import os
from pathlib import Path
import re
import secrets
import shlex
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
from urllib.parse import parse_qs, urlencode, urlsplit

from issuer import CALLBACK, CLIENT, Issuer, s256

REPO = Path(__file__).resolve().parents[2]
FIX = REPO / "tests/fixtures/mcp"
VERSION = "2026-07-28"
PHP = shlex.split(os.getenv("MCP_PHP", "php"))
INIT = shlex.split(os.getenv("INIT_PHP", "php"))
ISSUER = "https://auth.example.test"


def port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


class Mount(unittest.TestCase):
    @contextlib.contextmanager
    def mount(self, dedicated=False, enabled=True, configured=True, package=True, issuer=ISSUER, php=None, extra_action=None, extra_config="", extra_body="return ok(1);", public_url=None):
        api = port()
        listener = port() if dedicated else api
        # public_url: the client-facing resource, e.g. behind a TLS proxy whose host is no zone host.
        resource = public_url or f"http://127.0.0.1:{listener}/tools/mcp"
        host = urlsplit(resource).netloc
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            shutil.copytree(REPO / "skel/app", root / "app")
            (root / "vendor").symlink_to(REPO / "vendor")
            etc = root / "env/etc"
            for name in ["etc", "run", "log", "tmp", "var"]:
                (root / "env" / name).mkdir(parents=True)
            shutil.copy(FIX / "Access.php", root / "app/src")
            # A more specific, unmarked HTTP route must win normally but never be executed by MCP.
            (root / "app/actions/shadow.php").write_text(
                "<?php\n/**\n * @route record/99\n" + (" * @zone api\n" if dedicated else "") +
                " */\nfile_put_contents(getenv('RUN_DIR') . '/calls', 'shadow', FILE_APPEND); return ok(99);")
            action = root / "app/actions/read.php"
            action.write_text((FIX / "read.php").read_text().replace(
                " * @method", (" * @zone api\n" if dedicated else "") + " * @method"))
            tpl = root / "app/config/app.yml.tpl"
            config = tpl.read_text().replace("port: 80", f"port: {api}").replace(
                "'{{PROJECT}}.zz'", "'127.0.0.1'").replace("    - 'www'", "    - 'www'\n    - 'api'").replace(
                "save_depth: 2", "save_depth: 0")
            if configured:
                config += f"""
mcp:
  enabled: {str(enabled).lower()}
  path: /tools/mcp
  oauth:
    resource: {resource}
    issuer: {issuer}
    provider: App\\Access
    scopes: ['read']
"""
                if dedicated:
                    config += f"  port: {listener}\n  zone: api\n"
            tpl.write_text(config + extra_config)
            if extra_action:
                (root / "app/actions/extra.php").write_text("<?php\n/**\n" + extra_action + "\n */\n" + extra_body)
            if package:
                (root / "app/start.php").write_text("<?php require getenv('MCP_AUTOLOAD');")
            subprocess.run(INIT + ["-r", "require 'vendor/autoload.php'; Env::init(getcwd());"], cwd=root, check=True, capture_output=True)
            def token(name, **overrides):
                return dict(dict(sub=name, iss=issuer, aud=resource, exp=int(time.time())+120, scopes=["read"]), **overrides)
            (etc / "tokens.json").write_text(json.dumps(dict(alice=token("alice"), bob=token("bob"),
                expired=token("alice", exp=0), other=token("alice", aud="other"), limited=token("alice", scopes=[]))))
            with subprocess.Popen((php or PHP) + ["app/main.php"], cwd=root, start_new_session=True) as server:
                try:
                    for _ in range(150):
                        if server.poll() is not None:
                            logs = "".join(f.read_text() for f in (root/"env/log").glob("*.log"))
                            raise RuntimeError(f"server exited {server.returncode}: {logs}")
                        try:
                            with socket.create_connection(("127.0.0.1", api), timeout=.1):
                                break
                        except OSError:
                            time.sleep(.02)
                    else:
                        self.fail("skeleton did not listen")
                    self.api, self.listener, self.host, self.resource = api, listener, host, resource
                    yield root
                finally:
                    if server.poll() is None:
                        server.terminate()
                        server.wait(timeout=10)

    def http(self, path, body=None, headers=None, port=None):
        conn = getattr(self, "connection", None) or http.client.HTTPConnection("127.0.0.1", port or self.listener, timeout=3)
        try:
            conn.request("POST" if body is not None else "GET", path, body, {"Host": self.host, **(headers or {})})
            response = conn.getresponse()
            data = response.read()
            return response.status, response.headers, json.loads(data) if data else None
        finally:
            if not getattr(self, "connection", None):
                conn.close()

    def rpc(self, method, token, **args):
        meta = {"io.modelcontextprotocol/protocolVersion": VERSION, "io.modelcontextprotocol/clientCapabilities": {}}
        headers = {"Authorization": "Bearer " + token, "Mcp-Method": method, "Mcp-Protocol-Version": VERSION,
                   "Content-Type": "application/json", "Accept": "application/json, text/event-stream"}
        if "name" in args:
            headers["Mcp-Name"] = args["name"]
        return self.http("/tools/mcp", json.dumps(dict(jsonrpc="2.0", id=1, method=method, params=dict(_meta=meta, **args))), headers)

    def test_shared_and_dedicated(self):
        for dedicated in [False, True]:
            with self.subTest(dedicated=dedicated), self.mount(dedicated) as root:
                self.assertTrue((root / "env/etc/mcp_tool_map.php").is_file())
                status, headers, _ = self.http("/tools/mcp", "")
                self.assertEqual(401, status)
                metadata = self.resource.replace("/tools/mcp", "/.well-known/oauth-protected-resource/tools/mcp")
                self.assertIn(f'resource_metadata="{metadata}"', headers["WWW-Authenticate"])
                self.assertEqual(dict(resource=self.resource, authorization_servers=[ISSUER], scopes_supported=["read"]),
                                 self.http(urlsplit(metadata).path)[2])
                self.assertEqual(403, self.http("/tools/mcp", "", {"Origin": "https://other.test"})[0])
                self.assertEqual(404, self.http("/tools/mcp", "", {"Host": "other.test"})[0])
                if dedicated:
                    self.assertEqual(404, self.http("/tools/mcp", "", port=self.api)[0])
                    self.assertEqual(404, self.http("/", port=self.listener)[0])
                for token in ["expired", "other", "invalid"]:
                    self.assertEqual(401, self.rpc("tools/list", token)[0])
                status, headers, _ = self.rpc("tools/list", "limited")
                self.assertEqual(403, status)
                self.assertIn('error="insufficient_scope"', headers["WWW-Authenticate"])
                self.assertEqual([VERSION], self.rpc("server/discover", "alice")[2]["result"]["supportedVersions"])
                self.assertEqual(404, self.rpc("initialize", "alice")[0])
                def catalog(token):
                    return {t["name"]: t for t in self.rpc("tools/list", token)[2]["result"]["tools"]}
                self.assertEqual(set() if dedicated else {"home"}, set(catalog("bob")))
                tools = catalog("alice")
                self.assertEqual({"read"} if dedicated else {"read", "home"}, set(tools))
                schema = tools["read"]["inputSchema"]
                self.assertEqual(dict(type="object", properties=dict(id=dict(type="integer"), action=dict(type="string")),
                                      required=["id"], additionalProperties=False), schema)
                def call(token="alice", **arguments):
                    return self.rpc("tools/call", token, name="read", arguments=arguments)[2]
                self.assertIn("error", call("bob", id=1))
                for args in [{}, {"id": "5"}, {"id": -1}, {"id": 99}, {"id": 5, "unknown": True}]:
                    self.assertTrue(call(**args)["result"]["isError"])
                calls = root / "env/run/calls"
                self.assertFalse(calls.exists())
                result = call(id=7)["result"]
                self.assertFalse(result["isError"])
                self.assertEqual([7, "default", "POST", "/record/7", "alice"], json.loads(result["content"][0]["text"]))
                result = call(id=404)["result"]
                self.assertTrue(result["isError"])
                self.assertEqual(["e_missing", {"id": 404}], json.loads(result["content"][0]["text"]))
                self.assertEqual(["read", "read"], calls.read_text().splitlines())
                status, _, data = self.http("/record/7", '{"id":33}', {"Content-Type": "application/json",
                    "Host": "api.127.0.0.1" if dedicated else "127.0.0.1"}, self.api)
                self.assertEqual((200, [None, [7, "default", "POST", "/record/7", None]]), (status, data))
                status, _, data = self.http("/record/404", '{}', {"Content-Type": "application/json",
                    "Host": "api.127.0.0.1" if dedicated else "127.0.0.1"}, self.api)
                self.assertEqual((404, ["e_missing", {"id": 404}]), (status, data))
                if not dedicated:
                    reply = self.rpc("tools/call", "bob", name="home", arguments={})[2]["result"]
                    self.assertEqual({"status": "running"}, json.loads(reply["content"][0]["text"]))

    def test_same_connection_isolation(self):
        with self.mount():
            self.connection = http.client.HTTPConnection("127.0.0.1", self.listener, timeout=3)
            try:
                self.rpc("server/discover", "alice")
                sock = self.connection.sock
                self.assertIsNotNone(sock)
                for token in ["alice", "bob", "alice"]:
                    result = self.rpc("tools/call", token, name="read", arguments={"id": 2})[2]
                    if token == "bob":
                        self.assertIn("error", result)
                    else:
                        self.assertEqual(token, json.loads(result["result"]["content"][0]["text"])[-1])
                    self.assertIs(sock, self.connection.sock)
            finally:
                self.connection.close()
                del self.connection

    def test_action_refusal_is_a_tool_result(self):
        action = " * @route refuse\n * @mcp"
        with self.mount(extra_action=action, extra_body="err('e_forbidden', ['need' => 'use_mcp'])->unwrap();"):
            result = self.rpc("tools/call", "alice", name="refuse", arguments={})[2]["result"]
            self.assertTrue(result["isError"])
            self.assertEqual('e_forbidden: {"need":"use_mcp"}', result["content"][0]["text"])

    def test_public_host_behind_proxy(self):
        url = "https://ex211.example.test/tools/mcp"
        with self.mount(public_url=url):
            metadata = self.http("/.well-known/oauth-protected-resource/tools/mcp")[2]
            self.assertEqual(url, metadata["resource"])
            self.assertEqual(401, self.http("/tools/mcp", "")[0])
            for host in ["127.0.0.1", "www.127.0.0.1", "other.test"]:
                self.assertEqual(404, self.http("/tools/mcp", "", {"Host": host})[0])
            result = self.rpc("tools/call", "alice", name="read", arguments={"id": 2})[2]["result"]
            self.assertEqual("alice", json.loads(result["content"][0]["text"])[-1])

    def test_parameter_defaults_and_descriptions(self):
        action = """ * @route extra
 * @mcp
 * @var $limit=10 Maximum records per page
 * @param string $label="hello world" Label (including spaces).
 * @var $alias='hello world' Second label
 * @var $items=[] Items to include
 * @var $rate=0.5234234 Sampling rate
 * @var int $count Count without a default
 * @var $zero=0
 * @var $empty=''
 * @var $enabled=false Switch"""
        names = ["limit", "label", "alias", "items", "rate", "count", "zero", "empty", "enabled"]
        defaults = [10, "hello world", "hello world", [], 0.5234234, 0, 0, "", False]
        with self.mount(extra_action=action, extra_body="return ok([" + ",".join("$"+n for n in names) + "]);"):
            tools = self.rpc("tools/list", "alice")[2]["result"]["tools"]
            schema = next(t for t in tools if t["name"] == "extra")["inputSchema"]
            types = ["integer", "string", "string", ["array", "object"], "number", "integer", "integer", "string", "boolean"]
            descriptions = ["Maximum records per page", "Label (including spaces).", "Second label",
                            "Items to include", "Sampling rate", "Count without a default", "", "", "Switch"]
            expected = {n: {"type": t, **({"description": d} if d else {})}
                        for n, t, d in zip(names, types, descriptions)}
            self.assertEqual(expected, schema["properties"])
            self.assertEqual([None, defaults], self.http("/extra")[2])
            result = self.rpc("tools/call", "alice", name="extra", arguments={})[2]["result"]
            self.assertFalse(result["isError"])
            self.assertEqual(defaults, json.loads(result["content"][0]["text"]))
            overrides = [0, "", "replacement", ["x"], 1.5, 6, 2, "filled", True]
            result = self.rpc("tools/call", "alice", name="extra", arguments=dict(zip(names, overrides)))[2]["result"]
            self.assertEqual(overrides, json.loads(result["content"][0]["text"]))

    def test_tool_annotations(self):
        for tag, hints in [
            ("@mcp", None),
            ("@mcp readonly", {"readOnlyHint": True}),
            ("@mcp destructive, idempotent,openworld",
             {"destructiveHint": True, "idempotentHint": True, "openWorldHint": True}),
            ("@mcp additive,closedworld", {"destructiveHint": False, "openWorldHint": False}),
        ]:
            with self.subTest(tag=tag), self.mount(extra_action=f" * Example tool.\n * @route extra\n * {tag}"):
                tools = self.rpc("tools/list", "alice")[2]["result"]["tools"]
                by_name = {tool["name"]: tool for tool in tools}
                self.assertIn("extra", by_name)
                tool = by_name["extra"]
                self.assertEqual("Example tool.", tool["description"])
                if hints is None:
                    self.assertNotIn("annotations", tool)
                else:
                    self.assertEqual(hints, tool["annotations"])

    def test_init_rejects_ambiguous_publication(self):
        for action, reason in [
            (" * @route another\n * @route alias\n * @mcp", "requires exactly one @route"),
            (" * @mcp", "requires exactly one @route"),
            (" * @route home", "duplicate MCP route"),
            (" * @route tools/mcp", "Reserved MCP path collision"),
            (" * @route extra\n * @mcp readony", "Unknown @mcp hint"),
            (" * @route extra\n * @mcp readonly,idempotent", "readonly cannot be combined"),
            (" * @route extra\n * @mcp destructive,readonly", "readonly cannot be combined"),
        ]:
            with self.subTest(action=action), self.assertRaises(subprocess.CalledProcessError) as failure:
                with self.mount(extra_action=action):
                    self.fail("invalid catalog compiled")
            self.assertIn(reason, (failure.exception.stdout + failure.exception.stderr).decode())

    def test_authorization_code_and_refresh(self):
        with tempfile.TemporaryDirectory() as tmp, Issuer(Path(tmp)) as issuer, self.mount(issuer=issuer.url) as root:
            issuer.resource = self.resource
            issuer.store = root / "env/etc/tokens.json"
            status, headers, _ = self.http(urlsplit(self.resource).path, "")
            self.assertEqual(401, status)
            metadata_url = re.search(r'resource_metadata="([^"]+)"', headers["WWW-Authenticate"])[1]
            resource = self.http(urlsplit(metadata_url).path)[2]
            def request(url, form=None):
                parts = urlsplit(url)
                conn = http.client.HTTPSConnection(parts.hostname, parts.port, context=issuer.client_tls, timeout=3)
                try:
                    conn.request("POST" if form else "GET", parts.path, urlencode(form) if form else None,
                                 {"Content-Type": "application/x-www-form-urlencoded"})
                    res = conn.getresponse()
                    return res.status, res.headers, res.read()
                finally:
                    conn.close()
            auth = resource["authorization_servers"][0]
            status, _, body = request(auth + "/.well-known/oauth-authorization-server")
            self.assertEqual(200, status)
            endpoints = json.loads(body)
            self.assertEqual(auth, endpoints["issuer"])
            verifier, state = secrets.token_urlsafe(48), secrets.token_urlsafe(32)
            client = dict(client_id=CLIENT, resource=resource["resource"])
            status, headers, _ = request(endpoints["authorization_endpoint"],
                dict(client, redirect_uri=CALLBACK, response_type="code", code_challenge=s256(verifier),
                     code_challenge_method="S256", state=state, scope="read", user="alice", consent="allow"))
            self.assertEqual(303, status)
            target, query = headers["Location"].split("?", 1)
            self.assertEqual(CALLBACK, target)
            reply = parse_qs(query)
            self.assertEqual([state], reply["state"])
            grant = dict(grant_type="authorization_code", code=reply["code"][0], code_verifier=verifier, redirect_uri=CALLBACK)
            for _ in range(2):
                status, _, body = request(endpoints["token_endpoint"], dict(client, **grant))
                self.assertEqual(200, status)
                tokens = json.loads(body)
                result = self.rpc("tools/call", tokens["access_token"], name="read", arguments={"id": 3})[2]["result"]
                self.assertEqual("alice", json.loads(result["content"][0]["text"])[-1])
                grant = dict(grant_type="refresh_token", refresh_token=tokens["refresh_token"])

    def test_invalid_listener(self):
        for extra_config in ["  bind: 127.0.0.1", "  port: 65536"]:
            with self.subTest(extra_config=extra_config), self.assertRaisesRegex(RuntimeError, "Invalid MCP listener"):
                with self.mount(extra_config=extra_config):
                    self.fail("invalid listener accepted")

    def test_enabled_requires_package(self):
        with self.assertRaisesRegex(RuntimeError, "Enabled MCP requires ext-mcp and muvon/mcp"):
            with self.mount(package=False):
                self.fail("enabled without package")

    def test_disabled(self):
        for dedicated in [False, True]:
            with self.mount(dedicated, enabled=False, package=False):
                self.assertEqual(404, self.http("/tools/mcp", "", port=self.api)[0])
                if dedicated:
                    with self.assertRaises(ConnectionRefusedError):
                        self.http("/tools/mcp")

    def test_http_only(self):
        with self.mount(configured=False, package=False, php=shlex.split(os.getenv("HTTP_ONLY_PHP", os.getenv("MCP_PHP", "php")))):
            self.assertEqual([None, {"status": "running"}], self.http("/")[2])


if __name__ == "__main__":
    unittest.main()
