# OAuth 2.1 server (Plugin\Auth\OAuth)

Lets an application hand out tokens to outside clients, such as MCP clients, without an external identity service. It supports public clients only: PKCE with S256, exact redirect URIs, and tokens bound to one resource.

The plugin owns the protocol and ships three abstract models with the storage rules it relies on. The application owns the tables, declares the concrete models, signs the user in, shows the consent page and mounts the routes. This follows the Laravel Passport pattern: the package ships the models, the app plugs them in.

## Models the application declares

Put one class per table in your `src`, named `*Model.php`, so `bin/init` builds their field cache like any other model:

```php
// app/src/OAuth/OAuthClientModel.php
namespace App\OAuth;

use Plugin\Auth\OAuthClient;
use Plugin\Data\StringIdTrait;

final class OAuthClientModel extends OAuthClient {
	use StringIdTrait;
}
// OAuthCodeModel extends OAuthCode and OAuthTokenModel extends OAuthToken the same way.
```

The default tables are `oauth_clients`, `oauth_codes` and `oauth_tokens`; redeclare `protected static string $table` to use another name. Extra columns are fine, and Model fills `created_at` and `updated_at` when the table has them.

Columns the models need. Codes and tokens are stored as SHA-256 hex hashes only; ids and hashes are case-sensitive ASCII, so use a binary collation (for example `latin1_bin`).

| Table | Column | Type |
|---|---|---|
| clients | `client_id` (primary key) | varchar(64); varchar(255) with metadata documents |
| | `client_name` | varchar(100), utf8mb4 (400 bytes when the column holds raw UTF-8) |
| | `redirect_uris` | text, JSON list |
| codes | `code_hash` (primary key) | char(64) |
| | `grant_id`, `client_id` | varchar(64) |
| | `subject` | varchar(128), your user id |
| | `redirect_uri` | varchar(2000) |
| | `scope`, `resource` | varchar(255) |
| | `code_challenge` | char(43) |
| | `expires_at` | int unsigned, Unix seconds |
| | `used` | tinyint, default 0 |
| tokens | `token_hash` (primary key) | char(64) |
| | `kind` | varchar(7): `access` or `refresh` |
| | `grant_id` (indexed), `client_id` | varchar(64) |
| | `subject` | varchar(128) |
| | `scope`, `resource` | varchar(255) |
| | `expires_at` | int unsigned |
| | `revoked` | tinyint, default 0 |

Used codes and revoked tokens must stay in the table: a code or refresh token that comes back is how a leak is detected, and it revokes the whole grant. Expired rows can be deleted by the application.

What the models add on top of `Plugin\Data\Model`:

- `OAuthCode::redeem()` and `OAuthToken::revoke()` use one conditional UPDATE, so of two concurrent calls only one gets `true`. That decides a double redemption of a code and two parallel refresh rotations.
- `OAuthToken::revokeGrant($grant_id)` revokes every token of one grant.

An account page ("apps you connected", "disconnect") is the application's own query on these tables.

## Configuration

```yaml
# app/config/app.yml.tpl
oauth:
  issuer: 'https://app.example'          # public base URL, no trailing slash
  resource: 'https://app.example/mcp'    # the only resource tokens are issued for (RFC 8707)
  scopes: [mcp.read]
  models:
    client: 'App\OAuth\OAuthClientModel'
    code: 'App\OAuth\OAuthCodeModel'
    token: 'App\OAuth\OAuthTokenModel'
  # optional:
  endpoints: {authorization: ..., token: ..., register: ..., revoke: ...}  # default issuer + /oauth/<name>
  ttl: {code: 60, access: 3600, refresh: 2592000}                       # seconds
```

A model class that does not extend its plugin base throws `InvalidArgumentException` on first use.

## Routes the application mounts

| Route | Call |
|---|---|
| `GET /.well-known/oauth-authorization-server` | `OAuth::metadata()` (RFC 8414) |
| `POST /oauth/register` | `OAuth::register($json)` (RFC 7591) |
| `GET /oauth/authorize` | `OAuth::authorize($query)`, then show consent to the signed-in user |
| consent: Approve / Deny | redirect to `OAuth::approve($request, $user_id)` / `OAuth::deny($request)` |
| `POST /oauth/token` | `OAuth::token($form)`; send `Cache-Control: no-store` |
| `POST /oauth/revoke` | `OAuth::revoke($form['token'])` (RFC 7009) |

## Client ID Metadata Documents

A client can name itself with an `https` URL instead of registering: the URL is its `client_id`, and the JSON behind it lists its name and redirect URIs. To support it, add `'client_id_metadata_document_supported' => true` to the metadata, and make the `client_id` columns of all three tables `varchar(255)`. Before `OAuth::authorize()`, when `client_id` starts with `https://`, fetch the document and pass it to `OAuth::registerDocument($url, $document)`.

The application does the fetch, because the URL comes from a stranger: refuse private and loopback addresses, connect to the address you checked, follow no redirects, and limit time and size.

A failed `Result` carries the RFC error code in `err` and `['description', 'redirect_url']` in `res`. Answer with `OAuth::status($err)` and `{"error", "error_description"}`. When `redirect_url` is set, redirect the browser there instead.

## Security rules it enforces

- A reused authorization code revokes every token issued from it.
- A reused refresh token revokes the whole grant. Refresh tokens rotate on every use. A grant revoked while a rotation runs takes the new tokens with it.
- Redirect URIs must be https; plain http only for loopback hosts. Registration keeps those of a client that qualify, drops the others (such as `app://`) and fails when none is left. They match exactly, except the port of a loopback address (RFC 8252 section 7.3).
- Every authorization response carries `iss` (RFC 9207).

## Protecting an MCP mount

Point `mcp.oauth.issuer` and `mcp.oauth.resource` at the same values (see [mcp.md](mcp.md)) and verify tokens in the provider:

```php
use Plugin\Auth\OAuth;

final class McpPolicy implements McpAccess {
	public function authenticate(string $token, string $issuer, string $resource): ?array {
		$grant = OAuth::verify($token);
		$Caller = $grant === null ? null : User::find($grant['subject']);
		return $Caller === null ? null : ['caller' => $Caller, 'scopes' => $grant['scopes']];
	}

	public function allows(object $Caller, string $action): bool {
		return $Caller->can($action);
	}
}
```
