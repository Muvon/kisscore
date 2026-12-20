# Authoring KissCore applications

Write strict PHP 8.5+ actions as files under `app/actions/`. KissCore includes the matched file and uses its return value; don't echo the response or declare a controller. The scaffold's `app/actions/home.php` is the minimal example for `/`.

## Copyable action

Save as `app/actions/user_preview.php`:

```php
<?php declare(strict_types=1);

/**
 * @route user/([0-9]{1,9}): user_id
 * @route profile/([0-9]{1,9}): user_id
 * @route member/([0-9]{1,9}): user_id
 * @method GET
 * @var int $user_id
 * @var int $limit = 10
 */

if ($user_id < 1) {
	return err('e_invalid_user_id:400');
}

if ($limit < 1 || $limit > 100) {
	return err('e_invalid_limit:400');
}

return ok(['user_id' => $user_id, 'limit' => $limit]);
```

On the default zone, `GET /user/42`, `GET /profile/42`, and `GET /member/42` all yield HTTP 200 and `[null,{"user_id":42,"limit":10}]` as JSON. `?limit=101` yields HTTP 400 and `["e_invalid_limit",null]`.

## Routing and input

- **Capture:** `@route` matches the path without outer slashes or query. Names after `:` bind regex captures **by position**. Ordinary HTTP actions can use multiple distinct route patterns in one file and reuse capture names across them; [MCP exports](mcp.md) require exactly one route. `bin/init --check` rejects duplicate names within one pattern. Captures are strings and overwrite same-named input, so `?user_id=99` cannot override `/user/42`.
- **Import:** `@var` and `@param` create locals from `Input` before the file runs. Use a framework type such as `int` or `string` and optionally `= literal` (number, quoted string, `true`, `false`, or `[]`; not PHP expressions). Missing or null input uses the default; without one, the importer starts with `''`. Numeric imports cast values rather than strictly validating them, even in strict PHP; the example checks the resulting range, not the original input format.
- **Raw value:** `Input::get('key')` returns the parsed value before import coercion, or `null` for absent/null; `Input::get()` returns the whole parameter map if you need to distinguish absence from an explicit null. The scaffold takes query values before same-named body values, then routing applies captures. Validate raw shape where coercion would hide bad input, and validate business constraints explicitly.
- **Method:** Omitting `@method` allows any method. A mismatch skips the action and sends 405 with `Allow` and `{"error":"e_method_not_allowed"}`, not a Result tuple.

## Results

Return `ok($data)` or `err('e_name', $context)` for the `[error, data]` protocol (JSON by default, MessagePack when selected). Use nonempty `e_` keys: propagate a downstream error unchanged with `if ($result->err) { return $result; }`; read `$result->res` only on success. `unwrap()` throws on a truthy error. An optional single `:status` suffix on the error key sets a supported 4xx/5xx status immediately and is stripped from the payload; without an existing error status, a truthy error returned by the action gets 400.

## Worker state, config, and workflow

- **Request state:** Swoole workers stay alive and can serve overlapping requests. Keep per-request values in action locals or the framework's coroutine-local request APIs. The scaffold resets `Response::current()` and installs the current request's input, cookie, and request metadata; don't retain request data in globals, statics, or long-lived service properties.
- **Config:** Edit `app/config/app.yml.tpl`, not compiled PHP. Read dot keys with `config('server.port')` or supply a fallback as the second argument for a possibly absent/null key. Treat config as process-level, not request state.
- **Check vs compile:** From the app root, `bin/init --check` scans action annotations without executing actions or writing compiled files. It reports route/parameter errors and warns on captures without a local import (an explicit `Input::get()` read is valid); it is not a PHP linter. Run `bin/init` after action additions, annotation edits, or config changes to rebuild compiled config and maps, then restart any running server to pick them up.

See [routing](routing.md) for the full routing reference.
