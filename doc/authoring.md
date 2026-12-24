# Authoring kisscore applications

Write strict PHP 8.5+ actions as files under `app/actions/`. kisscore includes the matched file and uses its return value; don't echo the response or declare a controller. The scaffold's `app/actions/home.php` is the minimal example for `/`.

## Copyable action

Save as `app/actions/user_preview.php`. Put `@route` and `@method` on star-prefixed lines in an ordinary `/* ... */` comment: kisscore scans those lines without requiring PHPDoc, while PHPStan interprets PHPDoc `@method` as a magic-method declaration. Put typed `@var` imports in a separate `/** ... */` block immediately before the action code.

```php
<?php declare(strict_types=1);

/*
 * @route user/([0-9]{1,9}): user_id
 * @route profile/([0-9]{1,9}): user_id
 * @route member/([0-9]{1,9}): user_id
 * @method GET
 */

/**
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

- **Capture:** `@route` matches the path without outer slashes or query. Names after `:` bind regex captures **by position**. HTTP routes can omit the suffix if every capturing group has a PCRE name; keep typed imports. HTTP aliases can reuse capture names across patterns. [MCP exports](mcp.md) require one route and explicit ordered bindings for supported whole-segment captures. `bin/init --check` accepts repeated declarations of the same pattern in one HTTP action only when the ordered capture names are identical. It rejects the same pattern across action files or with different capture bindings (including a different order), and it rejects duplicate names within a single binding. Captures are strings and overwrite same-named input, so `?user_id=99` cannot override `/user/42`.
- **Action scope:** `App::getImportVarsArgs()` reads the compiled parameter map; `App` gets those values from `Input` and extracts them into local variables before including the action. In the example, `@var int $user_id` imports the named capture as an int, and `@var int $limit = 10` imports the input or defaults to 10 if missing or null. An explicit default must be a literal (number, quoted string, `true`, `false`, or `[]`); without one, the importer starts with `''` before coercion, except for a type that takes null (`@var ?int $limit`, `@var 'a'|'b'|null $kind`): that stays null when the request leaves the value out, and it cannot have a default. Use `Request::current()` (or a request accessor such as `Request::method()`), `Response::current()` and `Input::get()` rather than relying on incidental include-scope locals such as `$Request` or `$Response`.
- **Annotation scope:** `ParamAnnotation` scans the entire file for lines starting with `* @var` or `* @param` (allowing indentation), not just the route block. Keep intended imports together and move helpers with their own PHPDoc out of action files to avoid accidental imports. `@param` is a runtime import alternative, not a PHPStan local-variable declaration; prefer typed `@var` for auto locals. A generic such as `array<int>` only imports an `array`; it does not check element types. Validate elements before relying on that PHPDoc claim.
- **Raw value:** `Input::get('key')` returns the parsed value before import coercion, or `null` for absent/null; `Input::get()` returns the whole parameter map if you need to distinguish absence from an explicit null. The scaffold takes query values before same-named body values, then routing applies captures. Imports coerce even in a file starting with `declare(strict_types=1);`. Narrow raw `mixed` with checks such as `is_string()` or `is_int()` and validate the representation before casting when it matters. The example checks the imported range, not the original format.
- **Method:** Omitting `@method` allows any method. A mismatch skips the action and sends 405 with `Allow` and `{"error":"e_method_not_allowed"}`, not a Result tuple.

## Results

Return `ok($data)`, `err('e_name', $context)` or a downstream Result directly for the `[error, data]` protocol (JSON by default, MessagePack when selected). Test `$result->err` by **truthiness** and return failures before reading the success payload; use nonempty `e_` keys. A falsey success value is valid, and a failure may carry context.

When the success types differ, copy the checked failure with `return err($result->err, $result->res);` for a plain error key. `err()` is `Result<never>`, but a checked `Result<Model>` does not become a `Result<View>` to PHPStan. See [task CRUD](model.md#task-crud).

Reserve `unwrap()` for invariants where failure is exceptional; use `unwrapOr()` only for an intentional fallback. Don't wrap routine business failures in exceptions or catch everything in actions and services. Unexpected throws reach the scaffold's HTTP boundary, which logs them and returns HTTP 500.

Use a stable lowercase snake_case identifier starting with `e_`. Put details in the second argument (`$res`), not in the key. Details are sent to the client: pass only values the caller is allowed to see, never raw exception messages, upstream response bodies, secrets, or internal diagnostics. Log internal details separately.

```php
// Good: stable key; the request-facing reference is safe to disclose.
return err('e_dashboard_reference_missing:404', ['reference' => $reference]);
```

```php
// Bad: the suffix is for an HTTP status, not application details.
return err('e_dashboard_reference_missing:' . $table . ':' . $id);
// Bad: exception messages are not error keys.
return err($error->getMessage());
```

Keep non-HTTP use cases on plain error keys. At the action boundary, `err()` and `Result::err()` accept one optional `:status` suffix for a supported 4xx/5xx status; it sets the status immediately and is stripped from the stored key. Without an existing error status, a truthy error returned by the action gets 400. With `new Result($err, $res)`, use a plain key or `null` for success; the constructor does not parse status suffixes.

## Decide where the code belongs

| Layer | Owns |
| --- | --- |
| Action | Route and method, raw input validation, actor resolution from trusted authentication state, HTTP status and response adaptation. Imported values do not validate the request, and a submitted owner ID does not identify the actor. |
| Domain use case | Who can do what to which record, transitions and cross-record invariants, coordination and the fields a public read may expose. Accept a verified actor explicitly (including an explicit guest case where permitted). |
| Model and database | Row representation, per-field rules, storage and constraints. Model validation doesn't authorize a write; a schema column being writable doesn't mean the caller may write it. Build the save payload explicitly from fields approved for that mutation and actor; never forward the request map. Derive owner, state and other server-owned values on the server. |

Keep a local read with trivial policy and projection in its action. Extract a named service operation once multiple adapters need the same policy or a use case coordinates reads, writes or effects. Don't wrap every model call in a service. Multiple `@route` patterns are aliases only when the same imports, method, policy and response apply. When an identifier needs different validation or resolution (ID vs slug), or a contract needs a different response, use separate adapters that call the same use case rather than branching by route inside a shared action.

### Worked case: task detail and publishing

The ZenTask task service illustrates the read split: internal `get(id)` calls `TaskModel::get()`, checks `exists()` and returns the model. Public `fetch(id)` loads account, AI and tool relations with `Item::fetcher(...)->dispatch()`, rejects missing or inaccessible tasks, filters the result and returns **projected data**, not the model. `fetchBySlug(slug)` resolves the ID and calls `fetch(id)`: a slug is not another path around the access check.

- **Read:** the ID and slug actions validate their own raw shapes and resolve the authenticated actor (or guest). In new code, pass that actor into the shared public read explicitly. Build both responses from the same explicit allowlist of fields the actor may see, including nested relation fields; do not serialize the internal model or rely on removing known private fields. When access only needs base fields, check it before expensive enrichment.
- **Write:** for `POST /tasks/{id}/publish`, the action validates the ID and resolves the actor. On shard 0, the publish use case locks the row with `TaskModel::getForUpdate($id)` in `DB::transaction()`, checks ownership and state on that row, and returns the Result of saving the server-selected state change. For this example, an authorized replay on an already published task succeeds without another write or publication event. A different forbidden transition conflicts. If the task is missing, the transaction rolls back and the `Error` propagates. The model validates the state field, not who can publish. The action maps known failures to its HTTP contract and returns the public projection on success.
- **After the outermost commit:** only the caller that owns the outer transaction should invalidate the task-detail cache or schedule indexing, after `DB::transaction()` returns successfully. Success from a nested call does not commit; a replay with no state change has nothing to publish. If indexing must survive a crash between commit and enqueue, persist publication intent in the same database transaction and have a worker deliver it idempotently. Don't put the HTTP call or enqueue inside the locked section.

## Models and reads under load

- Use one row shape per concrete model: e.g. `@extends Model<array{id: int, account_id: int, slug: string, published_at: string|null}>` if those are its actual exposed fields and types. That type feeds array access, `getData()`, `getList()` and `getByIds()`; don't redeclare it per method or use it as the public response shape. Use `Result<TaskModel>` for a model lookup and type the public result as its actual projection. Keep shapes aligned with schema, defaults and transforms.
  Trust a correct row shape: `Model::offsetGet()` documents `TRow[TKey]`, and `DB` enables `MYSQLI_OPT_INT_AND_FLOAT_NATIVE` for supported numeric results. PHPDoc describes values; it does not cast them. When both operands are `int`, write `if ($Locked['reaping_at'] === $claimed_at) {`, not `if ((int)$Locked['reaping_at'] === $claimed_at) {`. Preserve nullable fields as `null` rather than coercing them to zero. Validate raw `mixed` input at the boundary; fix a wrong row shape or transform at its source instead of adding defensive casts, checks or assertions at call sites.
- Choose `NumericIdTrait` or `StringIdTrait` to match storage and identifiers. Assign distinct `IdWorker` slots to concurrent ID-generating processes sharing an ID space, including across hosts; the scaffold assigns local Swoole worker IDs, not deployment-wide slots. `bin/init` builds the field cache under `env/etc/model` from the configured database for concrete `App\<Domain>\<Name>Model` classes discovered in `app/src/<Domain>/*Model.php`. Run it against the migrated schema and restart workers: field metadata is memoized.
- `Model::save()` filters by schema fields, runs rules, transforms values and writes. `rules()` validators return Results; on insert missing rule fields are passed as null, on update only supplied rule fields run. Keep cross-field transitions in the use case and race-sensitive uniqueness and integrity in database constraints. `Model::get()` returns a model even when absent; check `exists()`.
- **List:** validate filters and allowlist sort choices. Bound page and limit, order by an indexed stable key with a unique tie-breaker, and avoid counting unless the contract needs it. `Model::getList($conditions, $order, $offset, $limit)` is offset-based; use it for bounded shallow pages. For new large or hot collections, use an indexed keyset query with an opaque cursor tied to the filter/order, an explicit default and maximum, and a next cursor only when another page exists. Keep existing paging contracts compatible.
- **Relations and bulk work:** use `getByIds()` on bounded chunks of distinct IDs, or the list/item fetcher for supported batched relation mappings. Page first, then load only relations for that page; cap nested lists and handle absent related rows. Don't query inside a per-row loop or fetch everything and slice in PHP. Database results are buffered, so bound both query results and job batches.

## Transactions, cache and effects

- **Writes:** bind values through `DB::query()` parameters and allowlist identifiers separately. Prefer a single conditional update for a single state change when you can verify its outcome; for read–check–write, use `Model::getForUpdate()` inside the transaction (a miss throws `Error`, which causes rollback and propagates if it escapes the transaction callback). Acquire multiple locks in a consistent order. Don't assume a prior plain or cached read is current.
- **Transaction scope:** `DB::transaction()` takes a callback returning `Result<T>` on shard 0. Outer success commits; a returned error rolls back and returns the same Result, including its context; a throw rolls back and is rethrown. Nested calls in the same coroutine share the transaction without savepoints. The first nested error Result or throw marks the outer transaction for rollback even if the outer callback then returns success. If the outer callback returns, a recorded database abort is thrown first; otherwise the first nested failure takes precedence over the outer Result. A throw escaping the outer callback takes precedence over both; cleanup failures throw when no exception is already propagating. Run effects only after outer success.
- **Cache:** the database owns truth. `Model::get($id, true)` saves a mutable model in a process-local static map, and a later `get($id)` can read that map even with the default false argument. Avoid the opt-in map for mutable/request-specific records. Keep actor-specific projections out of shared keys unless keyed by their full authorization scope; prefer caching neutral data and checking policy on each request. Invalidate application caches after commit; model cache invalidation during a write is not commit-aware. Use bounded TTLs and plan for cache misses, failed invalidation and stale refills; do not rely on a cache for permission or write correctness.
- **Triggers and jobs:** `trigger_event()` includes mapped handlers synchronously; no queue, isolation or durable retry is implied. `Lib\Queue::add()` returns `bool`: handle false and surface or record delivery failure as appropriate. Enqueue success is not processing success. In `Queue::fetch()`, exactly false from the handler requests release; other returns request deletion, so don't return an error Result expecting a retry. Keep jobs bounded and idempotent, pass IDs rather than mutable request objects, and supervise workers and repeated failures.
- **Outbound I/O:** set `request_connect_timeout` and `request_timeout` in `Fetch::new()` in seconds (defaults 5 and 30); choose values inside the caller's latency budget. Enable TLS peer verification with `request_ssl_verify => 1` (default off), bound fan-out even with `multi()`, and check the returned Result and upstream payload shape. Map errors without leaking upstream bodies or internals; a timed-out write may already have happened, so only retry when safe.

**Migration:** Replace transaction callbacks that `unwrap()` expected failures with direct Result returns or early error checks. Check the returned Result for failures returned by the transaction callback; thrown failures, including a missing-row `Error` from `getForUpdate()`, still escape. Existing apps also need to adopt the updated scaffold HTTP exception boundary if their entry point still turns unexpected errors into 400s.

## PHP, worker state, config, and workflow

- **PHP 8.5:** use native parameter and return types and promoted readonly properties for typed values where useful; reserve PHPDoc for details PHP cannot express (row/projection shapes, `Result<T>`). [Strict typing](https://www.php.net/manual/en/language.types.declarations.php#language.types.declarations.strict) is caller-side for scalar arguments, not input validation. Mark new must-consume results with [`#[\NoDiscard]`](https://www.php.net/manual/en/class.nodiscard.php) where ignoring them is a bug (`ok()` and `err()` already have it). PHP 8.5 warns on a discarded value; use `(void)` only for deliberate discards, not to hide failures. Don't rely on PHP 8.6 syntax.
- **Request state:** Swoole workers stay alive and can serve overlapping requests. Keep per-request values in action locals or coroutine-local request APIs. The scaffold resets `Response::current()` and installs the current request's input, cookie and request metadata. `container()` stores process-level values and memoizes closure factories; use it for stateless services or concurrency-safe infrastructure, never for the current actor, a request or a mutable per-request client.
- **Config:** edit `app/config/app.yml.tpl`, not compiled PHP. Read dot keys with `config('server.port')` or supply a fallback for an absent/null key. Treat config as process-level, not request state.
- **Compile:** run `bin/init` after action, annotation, config or schema changes, then restart workers. Old generated maps can leave an import missing or give it an old type or default; `bin/init --check` does not refresh maps.
- **Tests:** on PHP 8.5, cover the behavior affected. At the HTTP boundary, assert raw-input rejection, methods/statuses, and equivalent access and projections for ID and slug, including unauthenticated and unauthorized callers. Test model rules separately from authorization. Use real database integration tests for constraints, rollback and concurrent writes on separate connections; exercise overlapping requests in a long-lived worker, cache invalidation and queue/HTTP failure paths where used. For hot paths, check query counts and plans at realistic page sizes, and measure latency and failure recovery under representative concurrency before rollout.

### Checks from the app root

During development, use cheap, targeted checks as needed: lint changed PHP files with `php -l`, use `bin/init --check` for route or import edits, and run focused tests for the behavior affected. Run the heavier PHPStan and PHPCS checks only at feature finalization, on the integrated change—not after each edit.

| Command | What it checks |
| --- | --- |
| `php -l app/actions/home.php` | PHP 8.5 syntax only; substitute each changed PHP file. |
| `bin/init --check` | Route and import annotations; warns on captures without a local import (explicit `Input::get()` is valid). Does not execute actions or write generated files. |
| `vendor/bin/routes` | HTTP declarations and conflicts; runs directly under PHP. Unlike `bin/php-exec`, it does not wait for generated config or start the app. |
| `bin/codestyle-analyze` | PHPStan static analysis. The scaffold's `phpstan.neon` covers `app/src` and `app/actions`, inheriting level 9. The wrapper invokes `vendor/bin/phpstan`; the app must install PHPStan as a dev dependency because the scaffold does not declare it. |
| `bin/codestyle-check` | PHPCS style rules; needs app-installed PHPCS and `ruleset.xml`. |

Keep level 9: narrow `mixed` at the boundary, give services native types, and use PHPDoc only for types the code actually guarantees. Fix undefined locals at the import or assignment and fix type findings at the source; don't add blanket casts, suppressions or baseline entries to pass analysis.

**Swoole 6.3.0 signatures:** Projects that include `vendor/muvon/kisscore/phpstan-base.neon` get the shared signatures only when the PHP process running PHPStan has exactly Swoole 6.3.0 loaded. No duplicate local stubs are needed in that environment. If the extension is absent or has another version, the base leaves PHPStan’s Swoole signatures unchanged. PHPStan 2.4 reads PHPDoc from `stubFiles` but does not use them to override native parameters. The base config uses `scanFiles` for the complete `Swoole\Http\Response` declaration so PHPStan sees `recv(float $timeout = 0)`, including calls such as `recv(-1.0)` that disable the read timeout. The declaration mirrors Swoole 6.3.0; check it against the new class surface before expanding the version gate. The base config uses `stubFiles` only to correct the `Swoole\Coroutine\Http\Client::recv()` return type. Neither file is loaded at runtime.

**kisscore lint rules (optional for apps):** With PHPStan 2.3 or 2.4, add `phpstan/phpstan-strict-rules:^2.0.12` as a dev dependency and include `vendor/muvon/kisscore/phpstan-rules.neon` in `phpstan.neon`. This enables `cast.useless`, the single-use field alias lint, and `kisscore.errorKey`. If you already include `phpstan-casts.neon`, replace that entry with `phpstan-rules.neon`; do not include both. The casts-only include still works on its own; the base config does not enable the optional lint rules. Do not load strict-rules’ own `rules.neon`. If you use `phpstan/extension-installer`, add `phpstan/phpstan-strict-rules` to `extra.phpstan/extension-installer.ignore` in `composer.json` before installing it.

Inline a trivial alias used once: prefer `return Plans::isPaid($Account['plan']);` over `$plan = $Account['plan']; return Plans::isPaid($plan);`. Keep a variable when you reuse it or when naming a nontrivial value makes the code clearer.

The alias lint checks only adjacent statements at the top level of a function or method body where a simple field alias is used as the sole positional argument to a resolvable by-value call. It does not autofix.

The error-key lint checks resolved calls to `err()`, `Result::err()`, and `new Result(...)`, including named arguments. It checks inferred constant keys (including finite alternatives) and rejects direct `getMessage()` keys or inline concatenation and interpolation that cannot be resolved to valid keys. It allows forwarding a dynamic key such as `err($result->err, $result->res)` after checking for failure. It does not trace arbitrary strings through variables or indirect calls, inspect unpacked arguments, or validate the safety of `$res`. It adds no runtime checks.

See [routing](routing.md), [models](model.md), [database](database.md), and the [HTTP client](http-client.md) for API details.
