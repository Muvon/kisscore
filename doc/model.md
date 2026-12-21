# Model (Plugin\Data\Model)

Models represent database rows; they do not authorize requests. This example uses an owner-only task on shard 0: the actor may create tasks for themselves, and the plain read returns `e_task_not_found` for both missing and inaccessible tasks. Locked updates and deletes throw `Error` if the row is missing. Only the title is writable; the response exposes only the ID and title.

## Task CRUD

Apply this schema to the configured MySQL database, copy the classes to the indicated paths, then run `bin/init` to build the model's field cache. Restart any running workers after refreshing it. The numeric ID trait generates the primary key; configure the app's epoch and distinct worker slots as described in the [authoring guide](authoring.md#models-and-reads-under-load).

```sql
CREATE TABLE personal_tasks (
    id BIGINT NOT NULL PRIMARY KEY,
    owner_id BIGINT NOT NULL,
    title VARCHAR(160) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

`app/src/Task/TaskModel.php`:

```php
<?php declare(strict_types=1);

namespace App\Task;

use Plugin\Data\Model;
use Plugin\Data\NumericIdTrait;
use Result;
use RuntimeException;

/** @extends Model<array{id: int, owner_id: int, title: string}> */
final class TaskModel extends Model {
    use NumericIdTrait;

    protected static string $table = 'personal_tasks';

    /**
     * Validate titles before persisting a task.
     *
     * @return array<string, callable(mixed): Result<null>> Field validators keyed by field name.
     */
    protected function rules(): array {
        return [
            'title' => static fn (mixed $value): Result =>
                is_string($value) && strlen($value) <= 160 && trim($value) !== ''
                    && preg_match('//u', $value) === 1
                    ? ok(null)
                    : err('e_invalid_title'),
        ];
    }

    /**
     * Delete the existing row locked by the caller’s transaction and mark this model as absent.
     *
     * @throws RuntimeException If exactly one row was not deleted.
     */
    public function delete(): void {
        if ($this->dbDeleteByIds([$this->getId()]) !== 1) {
            throw new RuntimeException('Expected to delete one locked task');
        }
        $this->setExists(false);
    }
}
```

`app/src/Task/TaskView.php`:

```php
<?php declare(strict_types=1);

namespace App\Task;

final readonly class TaskView {
    /**
     * Expose the task’s public fields without leaking its ownership data.
     *
     * @param string $id Task identifier represented as a string for clients.
     * @param string $title Stored title to display.
     */
    public function __construct(public string $id, public string $title) {
    }
}
```

`app/src/Task/TaskService.php`:

```php
<?php declare(strict_types=1);

namespace App\Task;

use Plugin\Data\DB;
use Result;

final class TaskService {
    /**
     * Create a task owned by the authenticated actor.
     *
     * @param int $actor_id Authenticated owner ID; nonpositive IDs are denied.
     * @param string $title Proposed title to validate before saving.
     * @return Result<TaskView> Created task, access denial or validation failure.
     */
    #[\NoDiscard]
    public static function create(int $actor_id, string $title): Result {
        if ($actor_id < 1) {
            return err('e_access_denied');
        }

        return self::saved(TaskModel::create(['owner_id' => $actor_id, 'title' => $title]));
    }

    /**
     * Read a task without revealing whether a different actor owns it.
     *
     * @param int $actor_id Authenticated owner ID to compare with the stored owner.
     * @param int $id Primary key of the requested task.
     * @return Result<TaskView> Visible task, or a not-found result for missing or inaccessible tasks.
     */
    #[\NoDiscard]
    public static function get(int $actor_id, int $id): Result {
        $task = TaskModel::get($id);
        if (!self::owns($task, $actor_id)) {
            return err('e_task_not_found');
        }

        return ok(self::project($task));
    }

    /**
     * Lock the task before checking ownership and changing its title.
     *
     * @param int $actor_id Authenticated owner ID checked against the locked row.
     * @param int $id Primary key of the task to lock and update.
     * @param string $title Replacement title to validate while saving the locked task.
     * @return Result<TaskView> Updated task, not-found result for an inaccessible task, or validation failure.
     * @throws \Error If the task does not exist.
     * @throws \Throwable If the transaction or other database work throws.
     */
    #[\NoDiscard]
    public static function update(int $actor_id, int $id, string $title): Result {
        return DB::transaction(static function () use ($actor_id, $id, $title): Result {
            $task = TaskModel::getForUpdate($id);
            if (!self::owns($task, $actor_id)) {
                return err('e_task_not_found');
            }

            return self::saved($task->save(['title' => $title]));
        });
    }

    /**
     * Lock and delete a task only if the actor owns it.
     *
     * @param int $actor_id Authenticated owner ID checked against the locked row.
     * @param int $id Primary key of the task to lock and delete.
     * @return Result<null> Success with no payload, or not-found for an inaccessible task.
     * @throws \Error If the task does not exist.
     * @throws \Throwable If deletion or other transaction work throws.
     */
    #[\NoDiscard]
    public static function delete(int $actor_id, int $id): Result {
        return DB::transaction(static function () use ($actor_id, $id): Result {
            $task = TaskModel::getForUpdate($id);
            if (!self::owns($task, $actor_id)) {
                return err('e_task_not_found');
            }

            $task->delete();
            return ok(null);
        });
    }

    /**
     * Check ownership without treating a missing row as a task the actor can access.
     *
     * @param TaskModel $task Loaded task or nonexisting model returned on a miss.
     * @param int $actor_id Candidate owner ID; nonpositive IDs cannot own the task.
     */
    private static function owns(TaskModel $task, int $actor_id): bool {
        return $actor_id > 0 && $task->exists() && $task['owner_id'] === $actor_id;
    }

    /**
     * Project a saved task while preserving validation failures and their context.
     *
     * @param Result<TaskModel> $saved Persistence outcome whose success payload can be projected.
     * @return Result<TaskView> Public task view on success, or the original error key and context.
     */
    private static function saved(Result $saved): Result {
        if ($saved->err) {
            // Recreate only the error: the two success types are unrelated.
            return err($saved->err, $saved->res);
        }

        return ok(self::project($saved->res));
    }

    /**
     * Expose only the task’s public fields and keep its ID in a client-safe string form.
     *
     * @param TaskModel $task Loaded or saved task whose ID and title are visible to the caller.
     */
    private static function project(TaskModel $task): TaskView {
        return new TaskView((string)$task->getId(), $task['title']);
    }
}
```

The action resolves the actor from trusted authentication, validates raw input, calls the service and maps status. See the [read action](routing.md#route-annotations). IDs are strings on the wire to preserve precision; this example doesn't enable the shared model cache.

A blank, over-160-byte or invalid UTF-8 title returns `e_error_list` with `['title_e_invalid_title']` as context: validation prefixes the rule key with its field name. On insert, missing rule fields receive null; on update, only supplied fields are checked. `create()`, `save()` and `DB::transaction()` are `#[\NoDiscard]`: consume or return their Results, and use `(void)` only for an intentional discard.

## Locking and data access

`getForUpdate()` queries shard 0 directly, bypassing cached reads. It returns the locked model on a hit and throws `Error` on a miss or when called outside a transaction. In the update and delete examples, a missing-row `Error` escapes the callback, so `DB::transaction()` rolls back and rethrows it rather than returning a not-found Result. See the [transaction contract and migration](authoring.md#transactions-cache-and-effects).

Use array access for individual fields or `getData()` for the full internal row. JSON serialization also returns the full row, not an authorized response; project explicitly as above. For field transforms, override `getTransformers()` with a field-to-`[encode, decode]` map and keep the row shape aligned with decoded values.

Use `getByIds()` for bounded batches (returns rows keyed by ID), or `getByFields()` for a single lookup. Use `getList()` for bounded, ordered reads; see [queries under load](authoring.md#models-and-reads-under-load).

## ID traits

`NumericIdTrait` generates numeric IDs and uses the `id` column by default. Use `StringIdTrait` for string keys. Field definitions and defaults come from schema metadata; rebuild with `bin/init` or the concrete model's `generateFieldsCache()`.
