<?php declare(strict_types=1);

/**
 * Read a numbered record.
 * @route record/(\d+): id
 * @method POST
 * @mcp
 * @var int $id
 * @var string $action="default"
 */

file_put_contents(getenv('RUN_DIR') . '/calls', "read\n", FILE_APPEND | LOCK_EX);
if ($id === 404) {
	Response::current()->status(404);
	return err('e_missing', ['id' => $id]);
}
return ok([$id, $action, Request::method(), Request::uri(), McpTools::caller()->name ?? null]);
