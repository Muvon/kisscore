# Project instructions

<!-- Add project-specific conventions, commands, and constraints here. -->

## kisscore

Before editing, read the references relevant to your task:

- Actions, input, Results, and worker state: [Authoring](vendor/muvon/kisscore/doc/authoring.md)
- Routes and captures: [Routing](vendor/muvon/kisscore/doc/routing.md)
- Tool exports: [MCP](vendor/muvon/kisscore/doc/mcp.md)
- Models and queries: [Models](vendor/muvon/kisscore/doc/model.md) and [Database](vendor/muvon/kisscore/doc/database.md)
- Outbound requests: [HTTP client](vendor/muvon/kisscore/doc/http-client.md)

- Keep PHP 8.5+ actions strict and thin. Put star-prefixed `@route` and `@method` lines in an ordinary block comment before the separate typed `@var` import PHPDoc. Return Results; check errors before reading payloads.
- Validate raw input when coercion could hide invalid values. Authorize with a trusted actor; allowlist fields for writes and public responses. Avoid needless pass-through wrappers.
- Trust schema-aligned model row types; fix mismatches at the source, not with casts. Check `exists()` before updating a fetched model. Protect concurrent writes; publish side effects only after the outermost commit. Keep request state out of statics and `container()`.
- During edits, use `php -l` on changed PHP files, `bin/init --check` for route or import changes, and focused tests. At feature finalization only, run `bin/codestyle-analyze` (PHPStan level 9) and `bin/codestyle-check` (when configured).
- Run `bin/init` after action, annotation, config, or schema changes, then restart long-lived workers. `--check` does not refresh generated files.
