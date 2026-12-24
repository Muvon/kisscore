# Routing

kisscore uses annotation-based routing. Routes are defined in action files and compiled to a fast lookup map.

## Route Annotations

Put star-prefixed route and method annotations in an ordinary `/* ... */` comment and typed imports in a separate PHPDoc block; PHPStan interprets a PHPDoc `@method` as a magic method.

Save this [task CRUD](model.md#task-crud) read adapter as `app/actions/task.php`. Its named HTTP capture is an alternative to the explicit suffix shown in the README, not a second action. It assumes the app's authentication code stores a verified integer `actor_id` in the session. The service checks ownership and projects the response.

```php
<?php declare(strict_types=1);

/*
 * @route task/(?<task_id>[1-9][0-9]{0,18})
 * @method GET
 */

/**
 * @var string $task_id
 */

use App\Task\TaskService;

$actor_id = Session::get('actor_id');
if (!is_int($actor_id) || $actor_id < 1) {
    return err('e_auth_required:401');
}

$id = filter_var($task_id, FILTER_VALIDATE_INT);
if (!is_int($id)) {
    return err('e_invalid_task_id:400');
}

$result = TaskService::get($actor_id, $id);
if ($result->err === 'e_task_not_found') {
    Response::current()->status(404);
}

return $result;
```

### Annotation Reference

| Annotation | Purpose | Example |
|-----------|---------|---------|
| `@route pattern[: params]` | URL pattern with regex groups mapped to named params | `@route api/users/(\d+): id` |
| `@method VERB` | Allowed HTTP methods; omitted allows any | `@method GET` |
| `@zone name` | Subdomain zone (defaults to first zone in config) | `@zone api` |
| `@var type $name` | Parameter type hint (auto-typified) | `@var int $user_id` |
| `@var ?type $name` | Same, but null when the request leaves it out | `@var ?string $goal` |
| `@var 'a'\|'b' $name` | Text that is one of these; add `\|null` for one that may be left out. [MCP](mcp.md) checks the value, HTTP does not | `@var 'asc'\|'desc' $sort='asc'` |
| `@param [type] $name=literal description` | Same as `@var`; with a default the type can be inferred. A `?type` or a list of values counts only after `@var` | `@param $format="json" Response format` |

In action and trigger docblocks, write defaults with `=`. With no assignment, text after the name is the parameter description, **not a default**. For example, migrate `@var string $format json` to `@var string $format="json"` to preserve its old default. Re-run `bin/init` before reloading workers.

```php
/**
 * @var $limit=10 Maximum results per page
 * @var $title="hello world" Display title
 * @param $alias='hello world' Alternate title
 * @var $items=[] Items to include
 * @var $rate=0.5234234 Sampling rate
 * @var bool $enabled=false Enable processing
 * @var int $id Record identifier
 */
```

Defaults are literals, not PHP expressions: integer, float, quoted string, `true`/`false`, or empty array (`[]`). Quote strings even if they contain no spaces. Inside a quoted string only the matching quote and backslash can be escaped; variables are not interpolated. If neither a type nor a default is provided, init fails, and so does a default on a type that takes null or one outside its list of values. A description is optional and runs to the end of the line.

## Pattern Examples

```php
// Static route
@route home                    // matches: /

// Single parameter
@route user/(\d+): id         // matches: /user/123 -> $id = 123

// Multiple parameters
@route blog/([^/]+)/(\d+): slug, post_id
// matches: /blog/hello-world/42 -> $slug = "hello-world", $post_id = 42

// Complex regex
@route task/([a-z0-9\-]+): slug
// matches: /task/my-first-task -> $slug = "my-first-task"
```

For HTTP routes, you may omit the `: params` suffix when every capturing group has a
PCRE name:

```php
/**
 * @route blog/(?<slug>[^/]+)/(?<post_id>\d+)
 * @var int $post_id
 * @var string $slug
 */
```

Bindings follow capture position, not import order. An explicit suffix still
takes precedence, including when it renames a PCRE group. If the pattern mixes
named and unnamed captures, give the complete list explicitly; there is no
partial inference. Keep typed `@var` declarations for automatic locals; naming the
group does not declare its type or default.

Multiple HTTP `@route` lines in one action are aliases only when they share the
same imports, method, policy and response. An identical declaration in the same
file is allowed; conflicting ordered bindings or the same pattern in different
files are errors. A published [MCP action](mcp.md) must have exactly one route and
use the supported whole-segment captures with explicit ordered names; HTTP
inference does not extend the MCP syntax.

Named PCRE captures are HTTP-only, even with an explicit binding suffix.
`bin/init --check` and `bin/routes` warn when an action marked `@mcp` uses
them. The warning does not depend on the configured zone and does not verify
whether the action is published as an MCP tool.

## Inspect Declared Routes

Run `bin/routes` in a checkout (or `vendor/bin/routes` in a Composer project).
It lists HTTP route declarations in source-file order, including aliases,
repeated declarations, and conflicts, with source lines, methods, zones,
patterns, capture counts, binding names, and typed imports and defaults.
`ANY` means no method was specified; `<default>` means the first configured
zone, which this command does not read. The inventory is not a view of the
generated route map or MCP catalog.

The command uses the same source checks as `bin/init --check` and exits nonzero
on errors, while still listing conflicting routes. It does not load project
autoload, app configuration, or action PHP, and does not write generated files.
It runs under the host CLI `php` found on `PATH`, using that interpreter's
`php.ini` and scanned `.ini` files (`php --ini` shows which ones), not the
app's PHP settings. To select a different interpreter or configuration,
invoke it explicitly, for example `php -c /path/to/php.ini vendor/bin/routes`:

```console
$ vendor/bin/routes
app/actions/blog.php:3  ANY  zone=<default>  blog/(?<slug>[^/]+)/(?<post_id>\d+)
  captures: 2; bindings: slug, post_id
  import: int $post_id
  import: string $slug
```

Use `bin/php-exec` (or `vendor/bin/php-exec`) when code needs an initialized
kisscore app. It waits for generated config, starts the app, then runs your PHP
code or file. For example, in an initialized project with zones `www` and `api`:

```console
$ vendor/bin/php-exec 'echo implode(", ", config("common.zones")), PHP_EOL'
www, api
```

## Zones

Zones map to subdomains. Configured in `app/config/app.yml.tpl`:

```yaml
common:
  domain: example.com
  zones: [www, api, admin]
```

This creates:
- `example.com` / `www.example.com` -> `www` zone
- `api.example.com` -> `api` zone
- `admin.example.com` -> `admin` zone

Use `@zone` in actions to restrict to a zone:

```php
/**
 * @route users
 * @zone api
 */
// Only matches requests to api.example.com/users
```

Without `@zone`, the action uses the first configured zone (typically `www`).

## Route Compilation

Routes are compiled to a PHP array on `bin/init`:

```bash
bin/init    # Scans app/actions/, generates env/etc/uri_request_map.php
```

The Router loads this map once at Swoole startup and keeps it in memory.

## URL Matching Flow

1. Swoole receives HTTP request
2. `Router::match($url, $host)` is called
3. Zone is determined from host header
4. URL is matched against compiled regex patterns (filtered by zone)
5. Captured groups are mapped to named parameters
6. Parameters are set in `Input` for the action to use

## Router API

```php
// Match URL — returns match info or null
$result = Router::match('/user/123', 'api.example.com');
// [
//   'action' => 'user/profile',
//   'params' => ['id' => '123'],
//   'route'  => 'user/(\d+)',
//   'zone'   => 'api'
// ]

// Clear cached routes (useful in tests)
Router::clearCache();
```

## Parameter Typification

Parameters from routes are strings. Use `@var` / `@param` annotations to auto-cast:

```php
/**
 * @route order/(\d+): order_id
 * @var int $order_id
 * @var string $format="json" Response format
 */
// $order_id is int, $format defaults to "json"
```

Supported types: `int`, `uint`, `float`, `ufloat`, `bool`, `string`, `array`.

## Action Return Values

The return value of an action file determines the response:

| Return | Response |
|--------|----------|
| `array` or `object` | JSON (or MessagePack based on Accept header) |
| `Result` instance | `[err, data]` tuple (JSON or MessagePack) |
| `string` | Plain text |

## File Organization

```
app/actions/
  home.php              # @route home
  user/
    profile.php         # @route user/profile/(\d+): id
    settings.php        # @route user/settings
  api/
    users.php           # @route api/users, @zone api
    orders.php          # @route api/orders/(\d+): id, @zone api
```

The action name is derived from the file path relative to `app/actions/` (minus `.php`).

The route annotation parser treats the first colon as the binding separator,
not as part of the regex. Patterns containing a colon, including `(?:...)`,
cannot be written directly in `@route`; omitting the binding suffix does not
change that.

## Route Priority

Routes with fewer opening parentheses are tried first. Among routes with the
same count, longer patterns take priority. Only routes whose bindings were
inferred from named captures exclude the opener names and syntax from their
length; routes with explicit bindings still use the full pattern length.

For example, `item/static/(\d+): id` wins for `/item/static/42` against
`item/(?<fallback_value>.+)` with inferred bindings. The same fallback declared
as `item/(?<fallback_value>.+): fallback_value` retains its legacy priority
and wins instead.

## Error Handling

- **No route match**: Responds with HTTP 404 and the `e_route_not_found` Result error. The root path (`/`) still dispatches to `home` when that route matches in the request’s zone.
- **Unexpected exception**: The scaffold logs it and sends HTTP 500; return expected failures as Results instead.
- **Zone mismatch**: Route is skipped, matching continues
