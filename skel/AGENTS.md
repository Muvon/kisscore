# kisscore application instructions

Read the [kisscore authoring reference](vendor/muvon/kisscore/doc/authoring.md) for worked examples and API details.

- **Actions are adapters.** Use PHP 8.5 files under `app/actions/`; start with `declare(strict_types=1);`, declare routes and methods, and return a result. Route aliases share a file only when method, input, policy and response match; otherwise use separate actions calling the same use case.
- **Declare automatic locals.** Use star-prefixed `@route` and `@method` lines in an ordinary `/* ... */` comment (kisscore scans the lines; PHPStan reads PHPDoc `@method` as a magic-method tag). Put typed `@var` imports in a separate `/** ... */` block directly before the action code:

  ```php
  <?php declare(strict_types=1);
  /*
   * @route user/([0-9]{1,9}): user_id
   * @method GET
   */

  /**
   * @var int $user_id
   * @var int $limit = 10
   */
  if ($user_id < 1 || $limit < 1 || $limit > 100) {
      return err('e_invalid_preview_input:400');
  }

  return ok(['user_id' => $user_id, 'limit' => $limit]);
  ```

  kisscore creates `$user_id` from the capture and `$limit` from input (default 10 if missing or null) before including the file. Don't rely on incidental include-scope variables; use `Request::current()`, `Response::current()` and `Input::get()`. Star-prefixed `@var` and `@param` lines anywhere in the file can become imports; keep unrelated annotations out of actions.
- **Validate at the right layer.** Imports coerce: check raw `Input::get()` values when representation matters. Resolve the actor from trusted auth state and pass it explicitly. The use case owns authorization and business rules; the model validates persisted fields. Build the save payload from fields approved for the operation and actor; never save the request map.
- **Keep the simple case simple.** A small action can call a model directly when checks and projection are trivial and local. Extract a typed domain service for shared policy, coordinated writes or multiple adapters, not a pass-through layer. Build public responses from an explicit allowlist of fields the actor may see, including nested fields; an internal model lookup is not a public read.
- **Respect model and Result contracts.** Declare one row shape with `@extends Model<array{...}>`, choose the matching ID trait and rebuild schema metadata after schema changes. Check `exists()` after `get()`. Consume Results: `$result->err` is tested by truthiness; use nonempty `e_` keys, and don't infer success from the payload. Apply HTTP status at the action boundary.
- **Bound work and protect writes.** Cap page sizes, batch related lookups, and index filters and stable ordering. Use database constraints, atomic updates or in-transaction row locks for shared writes. `DB::transaction()` covers shard 0; nested calls share it, and errors thrown by `unwrap()` roll it back and escape. Keep network calls outside locks; invalidate caches or enqueue resulting jobs only after the outermost transaction commits, not on nested success.
- **Treat cache and delivery as fallible.** Don't retain mutable request state in statics or `container()`. Cache only data safe for the key's scope; don't publish uncommitted data. `trigger_event()` runs inline. Check `Queue::add()`'s boolean; a successful enqueue is not job completion. Give outbound `Fetch` calls explicit deadlines and bound fan-out.
- **During development:** from the app root on PHP 8.5, use cheap, targeted checks as needed: `php -l app/actions/home.php` (substitute the changed PHP file), `bin/init --check` for route or import edits, and focused tests for the behavior affected.
- **At feature finalization only:** run `bin/codestyle-analyze` (PHPStan level 9 across `app/src` and `app/actions`) and `bin/codestyle-check` (PHPCS, when configured) on the integrated change, not after each edit. The scaffold does not install `vendor/bin/phpstan`. Narrow `mixed` with real checks; don't suppress findings.
- **Refresh and test.** Run `bin/init` after action, annotation, config or schema changes and restart long-lived workers to avoid stale maps. Test invalid inputs, access and projections, rollback, contention and delivery failures where applicable.
