# MCP tools from kisscore actions

kisscore can serve selected actions over MCP on its existing Swoole server. It does not require MCP packages or open a mount unless configured.

## Contract for an application

Add `@mcp` to an existing routed action to opt it in. No tool class, second route declaration, or per-tool config is needed. The skeleton's read-only `app/actions/home.php` is already marked:

```php
/**
 * Return the service status.
 * @route home
 * @mcp readonly
 */
```

Bare `@mcp` publishes without an `annotations` field. To declare hints, list them after the tag, separated by commas (for example, `@mcp destructive,idempotent`). Only these hints appear in `tools/list`:

| Qualifier | MCP annotation |
|---|---|
| `readonly` | `readOnlyHint: true`, `destructiveHint: false` |
| `destructive` / `additive` | `destructiveHint: true` / `false` |
| `idempotent` | `idempotentHint: true` |
| `openworld` / `closedworld` | `openWorldHint: true` / `false` |

Add `@title Show a user` to the same docblock, after the prose, for the short name a person sees in the client.

Hints describe behavior; they do not enforce it or grant access. Init rejects unknown, repeated or conflicting hints, multiple `@mcp` tags, and write hints (`destructive`, `additive`, `idempotent`) combined with `readonly`.

Configure one mount in the application's `app/config/app.yml.tpl`:

```yaml
mcp:
  enabled: true
  path: /mcp
  oauth:
    resource: https://www.example.com/mcp
    issuer: https://auth.example.com
    provider: 'App\McpPolicy'
    scopes: ['tools.read']
```

With `port` omitted, mount the path on the existing API listener; inherit its address and port. With `zone` omitted, use the first entry in `common.zones`, just as `Env::generateURIMap()` does for an action without `@zone`. An explicit zone must be in that list. The resolved zone selects the tool catalog in both listener modes.

For a dedicated listener, set `mcp.port` (1–65535); `mcp.bind` then defaults to `127.0.0.1`. For example, `port: 8765` alone serves MCP at `http://127.0.0.1:8765/mcp`, not on the API listener. Reject `bind` without `port`: a mount on a shared socket cannot narrow that socket's bind address. Reject conflicting listeners instead of falling back to the shared one.

After the normal `bin/init` and worker reload, an authorized client connecting to that zone's HTTPS URL can discover `home` with no arguments. Calling it returns the payload `{"status":"running"}` as an MCP tool result. The same action still serves its existing HTTP response at `/`.

| Setting | Behavior |
|---|---|
| `name`, `version` | What the server calls itself to clients; `KissCore` and `1` when omitted. Quote the version: YAML reads `2.10` as `2.1`. |
| `instructions` | How to use the tools together, sent to the client's model in `initialize` and `server/discover`; none when omitted. Some clients cut it (Codex and ChatGPT advise the first 512 characters for what matters most) and some ignore it, so each tool's description must be complete without it. |
| No MCP config | No mount, no catalog required, no change to existing HTTP routes. |
| Mount configured, disabled | No dedicated listener opens. In shared mode the reserved host/path returns 404, including for POST; never fall through to `home`. |
| Enabled | Only routed actions with `@mcp` in the configured zone are candidates. Authenticate before exposing the list or executing a call. |

In shared mode reserve the configured mount and reject collisions with API routes at init. Match the resolved zone's host explicitly, not the router's unknown-host fallback. In dedicated mode accept requests only on the MCP listener for its intended host(s); dispatch target actions in the configured zone, not a zone inferred from a loopback Host header. When enabled, fail startup if the native `mcp` extension, matching PHP classes, or auth provider are missing. Do not fall back to another implementation or anonymous access. Installing the extension does not enable the endpoint.

## What gets generated

The action annotation scan in `app/core/Env.php` records the marker and optional docblock summary. Init joins the parsed route bindings and imports into one immutable `CONFIG_DIR/mcp_tool_map.php`. Read once per worker; neither list nor call scans PHP files. Generate descriptors and dispatch bindings, **not executable copies of actions**.

| Tool field | Source / v1 rule |
|---|---|
| Name | Action ID relative to `app/actions`, with slashes replaced by underscores; e.g. `user/show.php` → `user_show`. This is a public name: renaming the file changes it. |
| Description | The first plain-text summary in the publishing docblock describes the tool. Each argument gets its own `inputSchema.properties.<name>.description` from trailing prose in its [parameter declaration](routing.md), e.g. `@var $limit=10 Maximum results per page`. Without prose the property has no description field. |
| Route and method | Reuse the compiled route, zone, method constraint and ordered capture names. Use the single annotated verb; if absent, use GET as the tool's concrete verb (HTTP continues to accept any). Do not infer read-only behavior from GET. |
| Arguments | Named route captures are required; absent a declared type, describe them as strings. Other `@var`/`@param` inputs are required unless they have a default (`$limit=10`) or a type that takes null (`?string`, `'on'|'off'|null`). Use the null type where leaving an argument out means something else than sending it empty; a client's `null` counts as left out. A list of values (`'on'|'off'`) becomes the schema's `enum`, and a call with another value is refused, except that an empty text for an optional one counts as left out, because some models fill unused arguments with it; over HTTP it is imported as plain text and not checked. Advertise canonical scalar types and the base PHP array's list/object shapes, not generic item types the parser discarded. Reject undeclared tool arguments. Leave omitted values and coercion to the existing importer; do not inject schema defaults. |

V1 supports a single unambiguous route per exported action: literal segments and whole-segment named captures that bind to a single path segment. For example, `@route user/(\d+): user_id` plus `@var int $user_id` yields a required integer argument, but does not remove the digit check. At call time construct the concrete path from bound segments, run the ordinary router, and require the exact expected route, zone and action. Never dispatch a fallback or a different, higher-priority match.

When enabled, fail init with the action file and reason for a marked action with no route, a lost/duplicate route binding, a tool-name collision, or an in-zone binding that cannot be represented faithfully (e.g. ambiguous aliases, multiple verbs, unsupported regex or parameter type). Detect duplicate route declarations before the URI map's pattern key can overwrite one. Do not change the behavior of unmarked routes to accommodate MCP. Only mark actions whose business inputs are declared; arbitrary request bodies, uploads, redirects, browser cookie changes and streaming action results are out of scope.

## OAuth: link the mount to an authorization server

Interactive OAuth is a v1 requirement, not a later alternative to API keys. kisscore is the **resource server**. The application chooses an OAuth 2.1 **authorization server** that can issue access tokens for this MCP resource; this may be an existing identity service. No OAuth code is required in annotated actions.

Example config for a public API-zone mount:

```yaml
mcp:
  enabled: true
  path: /mcp
  zone: api
  oauth:
    provider: 'App\McpPolicy'
    resource: https://api.example.com/mcp
    issuer: https://auth.example.com
```

Implement `McpAccess` in the configured provider class (no required constructor arguments). Keep it stateless: never store a request's token or caller on the instance. Actions can read their verified principal from `McpTools::caller()`; ordinary HTTP calls return null there. `resource` is the canonical client-facing URL, including the mount path and non-default port; it is not the socket bind address. Its host is the only `Host` the endpoint answers on (any other gets 404) and need not be the zone's own host, so a proxy's public host works; tools still dispatch in the configured zone. Configure it from trusted deployment settings, not request headers. Register that resource and its allowed scopes with the issuer. Configure the application's verifier to trust that issuer for that resource. Merely setting an issuer URL does not make a generic login token valid for MCP.

An application without an identity service can run the authorization server itself with the `Plugin\Auth\OAuth` plugin: see [doc/oauth.md](oauth.md).

| Endpoint | Owner | Contract |
|---|---|---|
| `/mcp` (or configured path) | kisscore | Protected Streamable HTTP. Missing/invalid token: HTTP 401 with a Bearer challenge pointing to resource metadata. No redirect or login HTML. |
| `GET /.well-known/oauth-protected-resource/mcp` | kisscore | Unauthenticated RFC 9728 JSON with `resource`, `authorization_servers: [issuer]`, and supported scopes where applicable. Derive the well-known suffix from the actual mount path. Reserve it like the mount; expose it only when enabled, on the same intended listener/host. |
| Issuer discovery, authorization, token and optional registration endpoints | OAuth provider | Publish RFC 8414 or OIDC discovery. Handle client registration, browser login/consent, code exchange, and refresh when granted. These URLs are discovered, not hard-coded as kisscore routes. |
| Registered redirect URI | MCP client | Receives the authorization code. A desktop client can use its own loopback callback; the MCP server does not need an `/oauth/callback` action. |

**Wire flow:** (1) The client connects to the MCP URL and receives `WWW-Authenticate: Bearer resource_metadata="https://api.example.com/.well-known/oauth-protected-resource/mcp"`. (2) It fetches that metadata, discovers the issuer endpoints, and uses a registered client ID or a registration mechanism supported by both parties. (3) It opens the issuer's authorization endpoint with code flow, PKCE S256, the canonical `resource`, requested scopes and registered redirect URI. The provider sends the user back to the client; the client validates the response and exchanges the code plus verifier at the token endpoint, again naming the resource. (4) The client retries MCP with `Authorization: Bearer <access-token>`. When granted a refresh token, it renews at the issuer, never at the MCP endpoint.

**Validation:** on each protected request, verify signature using trusted issuer keys (or active status via trusted introspection for opaque tokens), issuer, intended resource, validity window and required scopes. Reject ID tokens and tokens issued for another API. Map the verified subject/client to the application's existing caller identity. A valid token missing a required OAuth scope gets HTTP 403 with a Bearer `insufficient_scope` challenge naming the required scope; scopes never replace action or record-level authorization.

**Local-only deployment:** the same discovery and authorization flow applies. For standards-based discovery use a client-reachable HTTPS resource and metadata URL on the loopback-only mount (or via a loopback-only TLS proxy); keep the issuer endpoints HTTPS. The issuer need not connect to the local MCP listener: the client fetches metadata, receives the callback, and calls MCP. Binding locally is not a substitute for validating tokens.

**Scopes a person may withhold:** a token without one of `scopes` gets nowhere, so list there only what every caller needs. Put the rest in `optional_scopes`: the challenge to a caller without a token and the metadata offer them, so clients ask for them, but a token without them is let in. `McpAccess::allows()` then decides which tools such a caller sees and may call:

```yaml
    scopes: ['tools.read']
    optional_scopes: ['tools.write']
```

## Protocol implementation: our PHP extension

Use the two layers from the sibling `../php-ext-mcp` project: **ext-mcp** supplies native protocol support backed by rmcp; its **muvon/mcp** Composer package supplies the PHP server classes. Loading `mcp.so` alone does not autoload those classes. MCP-enabled apps must have the matching package available to their autoloader; keep the base kisscore install independent of it. No third-party PHP MCP SDK, PSR-7 bridge or sidecar is required.

Cache only the compiled action descriptors per worker. After authenticating a request, construct a request-local `Mcp\Server` and register the caller's visible tools with `Server::tool(object $definition, callable $handler)`. Supply an object-valued `inputSchema`; take business arguments from `$params->arguments`, not the surrounding protocol metadata. Validate them against the compiled contract and recheck action permission before dispatch. The built-in list enumerates the registered tools: never attach caller-specific registrations to a shared mutable server.

Pass that server, the allowed origins and the configured mount path to `Mcp\HttpServer`; invoke it directly with the Swoole request and response. OAuth metadata and token validation remain outside this handler: the extension neither runs the sign-in flow nor enforces the application's permissions.

## Connection, identity and dispatch

1. **Connect.** The client is given one URL: the zone's API URL plus the configured path in shared mode, or the dedicated listener URL. Target the extension's stateless Streamable HTTP revision `2026-07-28`: support `server/discover`, `tools/list` and `tools/call`, and advertise tools only. Let `Mcp\HttpServer` handle protocol framing, per-request version metadata and routing-header checks. Its HTTP host also answers clients of `2025-11-25`, which start with `initialize`, without keeping a session (extension revision `2fd1a87` and later).
2. **Authenticate every request to the MCP transport.** The app provides a verifier for bearer tokens issued for this MCP resource and maps them to the app's caller identity. Require HTTPS for remote clients (HTTP is acceptable on loopback) and validate Origin when supplied. Missing/invalid token: 401 and a bearer challenge, not a tool result. For interactive clients use MCP protected-resource metadata and the app's OAuth provider; a private client can instead be provisioned with a suitable token. No token in the URL, arguments or logs; no forwarding MCP tokens to another service. Issuing credentials is not a kisscore responsibility.
3. **Authorize list and call.** The app supplies a coarse permission check on (caller, action). Filter the list with it and recheck it for every call, even one made without listing. Treat hidden tools like unknown tools. Only the catalog may select the target. Per-record checks remain in the existing API; publication and discovery are not grants. Do not publish an action until its existing identity and ingress checks can be preserved.
4. **Execute once.** Separate the execution portion of `App::process()` from its HTTP encoder. Both transports must use that executor for method enforcement, capture precedence, `Input::get()`/typification, action execution and outcome status. The action sees the target URI and method and the authenticated caller, not `POST /mcp` or the JSON-RPC envelope. Isolate its Request, Input, Response and caller context from the outer transport and other Swoole coroutines. Never cache caller-bound handlers, filtered lists or credentials across requests.
5. **Present the outcome.** HTTP remains unchanged, including MessagePack and explicit error statuses. MCP returns text content for text, and JSON text for structured values (including scalar/list payloads from `ok()`). An action error or failure status becomes a tool result with `isError: true`, preserving the public error code and safe details. Do not relay action cookies, response headers or stack traces. Malformed RPC and unknown tools are protocol errors; invalid arguments to a known tool are tool errors. No implicit retry of side-effecting actions.

## Running the integration tests

On a development host with kisscore's Composer dependencies, PHP 8.5.13 NTS, Swoole 6.3.0, ext-yaml, Python 3 and OpenSSL:

```sh
# With the matching mcp.so and swoole.so enabled in PHP:
MCP_AUTOLOAD="$(cd ../php-ext-mcp && pwd)/vendor/autoload.php" python3 tests/mcp/http_test.py -v
```

The test builds a temporary app from the skeleton, runs `Env::init()`, starts its actual `app/main.php`, and makes HTTP requests to both listener modes. An isolated HTTPS test issuer exercises discovery, registered-client consent, S256 code exchange and refresh; it is not an identity service for applications. `INIT_PHP` and `MCP_PHP` may specify separate PHP command lines for config compilation and serving; set `HTTP_ONLY_PHP` to a Swoole PHP without ext-mcp to exercise the unconfigured case without the module. PHPUnit covers compiler rejections without requiring the optional package.

Production HTTPS must terminate at a trusted ingress; restrict direct network access to the plaintext Swoole socket and preserve the canonical Host. No forwarded scheme or host is accepted as proof of TLS or identity. Browser origins, if needed, are exact strings in `mcp.origins` (default: none). Swoole's existing static-document root is public and server-wide; do not put protected data there or add files at reserved mount/discovery paths.

## Delivery and acceptance gates

1. **Prove the extension integration on the dev server.** `mcp.instructions` needs a `muvon/mcp` package whose `Server` takes `instructions`; an older one fails at the first request. The rest of the integration was tested against commit `2fd1a8766e7fe4c450716a9aa33f61237462a538` (ext-mcp 0.1.0). Pin a matching native build and PHP package from `../php-ext-mcp`. Start with its documented Swoole target (PHP 8.5.13 NTS, Swoole 6.3.0), run the extension's `ci/check.sh` with Swoole, then exercise a marked read-only action with an independent modern HTTP client. Check discovery, schema and argument fidelity, authenticated list/call isolation, and the `2025-11-25` handshake.
2. **Build the compiler and shared executor.** Fixture-test marked/unmarked actions, zones, name collisions, aliases and unsupported bindings. Run HTTP regression tests before mounting MCP. Compare HTTP and MCP for the same caller, valid/malformed route captures, missing inputs, typed/defaulted values, business errors and explicit statuses. On a route mismatch or denied call, assert the action did not run.
3. **Mount behind the switch.** Verify omitted port adds no listener, omitted zone selects only the first configured zone, explicit zone overrides it, and a loopback-only mount is not exposed on the API socket. Verify disabled shared mount = 404, disabled dedicated listener = no socket, missing credentials = 401, disallowed origin rejected, and unauthorized direct calls denied. With two callers on the same worker, verify discovery, action identity, input and output never cross. Verify an HTTP-only app still runs without the module or PHP package, while an enabled mount fails clearly without either. Enable one read-only action first; expand by adding markers after parity is demonstrated.

4. **Prove interactive OAuth end to end.** Start a client with only the mount URL and registered client information if needed; follow the 401 challenge, discover the issuer, sign in with PKCE and call one permitted tool. Test expired and wrong-audience tokens (401), insufficient scope (403), refreshed access when granted, non-default mount paths, and discovery on both shared and loopback-only listeners. A successful pre-provisioned token call alone does not satisfy this gate.

5. **Final round only — ship ext-mcp in every PHP runtime image in `../docker-hub`.** Inventory all PHP images in the release matrix (including CLI, FPM, Alpine and RHEL variants and published architectures). Pin the tested extension source and lockfile; build against each target's PHP headers, module ABI, thread-safety mode, libc and architecture. Install `mcp.so` in the extension directory and enable it by default for each shipped SAPI. An optional installer command alone does not meet this requirement. Image presence must not publish any MCP endpoint.

   Gate the release on load checks **inside each final image**, not the builder: `php --ri mcp` and a call to `Mcp\NativeProtocol::version()`; confirm FPM loads the module where shipped. Test the matching PHP package and a Swoole-hosted tool call in the supported kisscore image. The extension currently documents Linux x86-64 NTS PHP 8.5.13 and 8.6.0, with Swoole hosting on 8.5.13 only; the image repository also contains older PHP recipes. Any release target outside demonstrated support needs a port and a passing check, or an explicit release-scope decision, not a silent skip. Do not mark the image rollout complete until the entire agreed matrix passes.

**Before enabling a production app:** identify the pilot app's OAuth issuer, supported client registration method, caller verifier and action-permission check. The framework should not invent either the app's identity model or a second permission system.

References: `../php-ext-mcp/doc/compatibility.md`, `../php-ext-mcp/examples/swoole-server.php`, [MCP HTTP transport](https://modelcontextprotocol.io/specification/2026-07-28/basic/transports/streamable-http), [authorization](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization), [tools](https://modelcontextprotocol.io/specification/2026-07-28/server/tools).
