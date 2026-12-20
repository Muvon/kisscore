<?php declare(strict_types=1);

namespace Plugin\Data;

use App;
use Exception;
use Result;
use Throwable;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;

final class DB {
	/**
	 * Swoole-safe per-coroutine connection model.
	 *
	 * `enable_coroutine` wraps every request in its own coroutine, and any
	 * coroutine switch (hooked I/O, Co::sleep, a realtime push, a deferred
	 * callback) can hand execution to another coroutine mid-flight. A single
	 * shared mysqli session is therefore unsafe: two coroutines would interleave
	 * queries on one connection and corrupt each other's results / transactions
	 * (and a half-read result wedges the very next query).
	 *
	 * So each coroutine gets its OWN connection for its lifetime, taken from a
	 * small per-shard free list (reused — not reconnected every time) and handed
	 * back on coroutine exit. Transaction state is tracked per coroutine too.
	 * Outside a coroutine (CLI, the cron loop, FPM) there is no concurrency, so a
	 * single long-lived connection is used under coroutine id -1.
	 *
	 * Swoole is detected at runtime — there is no compile-time dependency on the
	 * extension, so the same code runs unchanged without it.
	 */
	private const NO_CO = -1;
	/** Idle connections kept per shard for reuse; extras are closed on release. */
	private const MAX_IDLE = 32;

	/**
	 * Connection bound to a coroutine for its lifetime. Keyed [shard_id][cid].
	 * @var array<int,array<int,mysqli>>
	 */
	protected static array $bound = [];
	/**
	 * Idle connections available for reuse. Keyed [shard_id].
	 * @var array<int,list<mysqli>>
	 */
	protected static array $free = [];
	/**
	 * Reconnect-attempt counter. Keyed [shard_id][cid].
	 * @var array<int,array<int,int>>
	 */
	protected static array $try = [];
	/**
	 * Active transactions and their first nested failure, keyed by coroutine.
	 * @var array<int,true|Result<never>|Throwable>
	 */
	private static array $transactions = [];
	/** @var array<int,Exception> Shard-0 aborts that block work until the outer transaction exits. */
	private static array $transaction_aborts = [];
	/** @var array<int,string>|null */
	protected static ?array $shards = null;

	/** Current Swoole coroutine id, or -1 outside a coroutine. Runtime-detected. */
	private static function cid(): int {
		return \Coro::id();
	}

	/**
	 * Run a shard-0 transaction in the current coroutine. Nested calls share it without savepoints.
	 * The first nested failure prevents commit.
	 *
	 * @template V
	 * @param callable():Result<V> $func Database work whose result determines whether to commit.
	 * @param (callable():void)|null $rollback Optional notification after the outer rollback attempt,
	 *                                           even if rollback fails. Ignored for nested calls.
	 * @return Result<V> The callback’s result or the first recorded nested failure result.
	 * @throws Throwable If work or transaction control throws, or cleanup fails without a prior exception.
	 */
	#[\NoDiscard]
	public static function transaction(callable $func, ?callable $rollback = null): Result {
		$cid = self::cid();
		if (isset(self::$transaction_aborts[$cid])) {
			throw self::$transaction_aborts[$cid];
		}
		if (isset(self::$transactions[$cid])) {
			return self::nestedTransaction($func, $cid);
		}

		self::initShards();
		$DB = self::getConnection(0);
		$started = false;
		$committed = false;
		try {
			if (!$DB->begin_transaction()) {
				throw new \RuntimeException('Failed to start transaction');
			}
			$started = true;
			self::$transactions[$cid] = true;

			$result = self::resolveTransactionResult($func, $cid);
			if (!$result->err) {
				$committed = $DB->commit();
				if (!$committed) {
					throw new \RuntimeException('Failed to commit transaction');
				}
			}
		} finally {
			unset(self::$transactions[$cid], self::$transaction_aborts[$cid]);
			$cleanup_error = null;
			if (!$started) {
				self::discardTransactionConnection($DB, $cid);
			} elseif (!$committed) {
				$cleanup_error = self::rollbackTransaction($DB, $cid, $rollback);
			}
		}

		// Reached only when no exception is already propagating from the transaction.
		if ($cleanup_error !== null) {
			throw $cleanup_error;
		}
		return $result;
	}

	/**
	 * Resolve the transaction outcome and enforce its return type before commit.
	 *
	 * @template V
	 * @param callable():Result<V> $func Work to run before inspecting the transaction state it may have changed.
	 * @param int $cid Coroutine ID whose abort and first nested failure take precedence over the outer result.
	 * @return Result<V> Callback result or the first nested failure result.
	 * @throws Throwable If the callback, a nested call, or the connection fails.
	 */
	private static function resolveTransactionResult(callable $func, int $cid): Result {
		$result = $func();
		$failure = self::$transaction_aborts[$cid] ?? self::$transactions[$cid] ?? true;
		if ($failure instanceof Throwable) {
			throw $failure;
		}
		return $failure instanceof Result ? $failure : $result;
	}

	/**
	 * Run nested work in the existing transaction and retain its first failure for the outer call.
	 *
	 * @template V
	 * @param callable():Result<V> $func Work to run inline without opening another transaction or savepoint.
	 * @param int $cid Coroutine ID identifying the outer transaction that must observe the failure.
	 * @return Result<V> The nested callback’s original result.
	 * @throws Throwable Any exception from the nested callback, after recording it if it was the first failure.
	 */
	private static function nestedTransaction(callable $func, int $cid): Result {
		try {
			$result = $func();
			if ($result->err && (self::$transactions[$cid] ?? null) === true) {
				// A failed Result carries context, not a V.
				/** @var Result<never> $failure */
				$failure = $result;
				self::$transactions[$cid] = $failure;
			}
			return $result;
		} catch (Throwable $e) {
			if ((self::$transactions[$cid] ?? null) === true) {
				self::$transactions[$cid] = $e;
			}
			throw $e;
		}
	}

	/**
	 * Attempt rollback and notify the caller, discarding a connection whose rollback fails.
	 *
	 * @param mysqli $DB Connection on which the outer transaction was opened.
	 * @param int $cid Owning coroutine whose failed connection may need to be discarded.
	 * @param (callable():void)|null $rollback Notification to invoke after the attempt; null skips notification.
	 * @return Throwable|null First rollback or notification failure, or null if cleanup succeeds.
	 */
	private static function rollbackTransaction(mysqli $DB, int $cid, ?callable $rollback): ?Throwable {
		$failure = null;
		try {
			if (!$DB->rollback()) {
				$failure = new \RuntimeException('Failed to roll back transaction');
			}
		} catch (Throwable $e) {
			$failure = $e;
		}
		if ($failure !== null) {
			self::discardTransactionConnection($DB, $cid);
		}

		try {
			if ($rollback !== null) {
				$rollback();
			}
		} catch (Throwable $e) {
			$failure ??= $e;
		}
		return $failure;
	}

	/**
	 * Close a transaction connection that cannot be safely reused without unbinding a replacement.
	 *
	 * @param mysqli $DB Unsafe connection to close, whether or not it is still bound.
	 * @param int $cid Coroutine whose shard-0 binding and reconnect counter are cleared if they still match $DB.
	 */
	private static function discardTransactionConnection(mysqli $DB, int $cid): void {
		if ((self::$bound[0][$cid] ?? null) === $DB) {
			unset(self::$bound[0][$cid], self::$try[0][$cid]);
		}
		self::closeQuietly($DB);
	}

  /**
   * Execute SQL on the current coroutine's connection, opening it on first use.
   *
   * @param string $query SQL text with optional named placeholders.
   * @param array<string,mixed> $params Values to escape and substitute into the SQL.
   * @param int $shard_id Shard to query; only shard 0 participates in a transaction.
   * @return mixed Rows, affected-row count, inserted ID, or null, depending on the statement.
   * @throws Exception On a MySQL error or if an aborted transaction still owns the shard-0 scope.
   */
	public static function query(string $query, array $params = [], $shard_id = 0): mixed {
		assert($shard_id >= 0 && $shard_id < 2048);

		$cid = self::cid();
		if ($shard_id === 0 && isset(self::$transaction_aborts[$cid])) {
			throw self::$transaction_aborts[$cid];
		}

		$query = trim($query);
		$type = strtolower((string)strtok($query, ' '));

		static::initShards();
		static::validateShard($shard_id);

		$DB = static::getConnection($shard_id);

		$prepared = static::prepareQuery($query, $params, $DB);

		try {
			// STORE_RESULT (buffered): query() pulls the whole result client-side,
			// so the connection is never left mid-result — a half-read USE_RESULT
			// set would wedge the next query on this connection ("commands out of
			// sync"), which is what corrupts the sequential cron loop.
			$Result = $DB->query($prepared, MYSQLI_STORE_RESULT);
			if ($Result === false) {
				throw new mysqli_sql_exception($DB->error, $DB->errno);
			}
		} catch (mysqli_sql_exception $e) {
			return static::handleQueryException($e, $query, $params, $shard_id);
		} catch (Exception $e) {
			// A throwing PHP error handler interrupts warning-mode MySQLi before it can return false.
			if ($shard_id === 0 && isset(self::$transactions[$cid]) && in_array($DB->errno, [1213, 1205], true)) {
				self::$transaction_aborts[$cid] ??= $e;
			}
			throw $e;
		}
		// A successful round-trip proves the connection is live: the 2006 budget
		// counts CONSECUTIVE failures, so it resets here. Coroutines got this for
		// free via release(); the non-coroutine slot (-1) lives for the whole
		// process and would otherwise spend its budget once and never reconnect
		// again (a long-lived process died permanently on its second gone-away).
		static::$try[$shard_id][$cid] = 1;

		return static::processResult($Result, $type, $DB);
	}

	/**
	 * @return void
	 */
	private static function initShards(): void {
		if (static::$shards !== null) {
			return;
		}

		/** @var bool */
		$use_env = config('mysql.use_env');
		if ($use_env) {
			static::$shards = [
				'mysql:host=' . getenv('DB_IP')
					. ';port=' . getenv('DB_PORT')
					. ';dbname=' . getenv('DB_DATABASE')
					. ';user=' . getenv('DB_USER')
					. ';password=' . getenv('DB_PASSWORD'),
			];
		} else {
			/** @var array<int,string> $shard_config */
			$shard_config = config('mysql.shard');
			static::$shards = $shard_config;
		}
	}

	/**
	 * @param int $shard_id
	 * @return void
	 */
	private static function validateShard(int $shard_id): void {
		if (static::$shards !== null && isset(static::$shards[$shard_id])) {
			return;
		}

		trigger_error('No shards for mysql server specified');
	}

	/**
	 * Get (or open) the connection bound to the current coroutine for $shard_id.
	 * Reuses an idle connection from the per-shard free list when available.
	 *
	 * @param int $shard_id
	 * @return mysqli
	 */
	private static function getConnection(int $shard_id): mysqli {
		$cid = static::cid();

		if (isset(static::$bound[$shard_id][$cid])) {
			return static::$bound[$shard_id][$cid];
		}

		assert(static::$shards !== null);
		$DB = empty(static::$free[$shard_id])
		? static::createConnection(static::$shards[$shard_id])
		: array_pop(static::$free[$shard_id]);

		static::$bound[$shard_id][$cid] = $DB;
		static::$try[$shard_id][$cid] ??= 1;

		// Hand the connection back to the free list when the coroutine finishes,
		// so it is reused instead of churned. The non-coroutine slot (-1) lives
		// for the whole process and is never released here.
		if ($cid !== self::NO_CO && \class_exists('\Swoole\Coroutine', false)) {
			\Swoole\Coroutine::defer(
				static function () use ($shard_id, $cid): void {
					static::release($shard_id, $cid);
				}
			);
		}

		/** @var mysqli */
		return $DB;
	}

	/**
	 * Reset a finished coroutine’s connection before pooling it; drop it if the reset fails.
	 *
	 * @param int $shard_id Shard whose binding is released and whose idle pool can receive the connection.
	 * @param int $cid Finished coroutine whose connection, reconnect counter and transaction state are cleared.
	 */
	private static function release(int $shard_id, int $cid): void {
		$DB = static::$bound[$shard_id][$cid] ?? null;
		unset(static::$bound[$shard_id][$cid], static::$try[$shard_id][$cid]);
		if ($shard_id === 0) {
			unset(self::$transactions[$cid], self::$transaction_aborts[$cid]);
		}
		if (!($DB instanceof mysqli)) {
			return;
		}
		// Reset to a clean session before pooling: roll back anything dangling and
		// restore autocommit. A dead/erroring connection is dropped, not pooled.
		try {
			if (!$DB->rollback() || !$DB->autocommit(true)) {
				static::closeQuietly($DB);
				return;
			}
		} catch (Throwable) {
			static::closeQuietly($DB);
			return;
		}
		if (sizeof(static::$free[$shard_id] ?? []) >= self::MAX_IDLE) {
			static::closeQuietly($DB);
			return;
		}
		static::$free[$shard_id][] = $DB;
	}

	private static function closeQuietly(mysqli $DB): void {
		try {
			$DB->close();
		} catch (Throwable) {
			// connection already gone — nothing to do
		}
	}

	/**
	 * @param string $dsn
	 * @return mysqli
	 */
	private static function createConnection(string $dsn): mysqli {
		$dsn_key = function (string $key) use ($dsn): ?string {
			preg_match("|$key=([^;]+)|", $dsn, $m);
			return $m ? $m[1] : null;
		};

		$DB = mysqli_init();
		if ($DB === false) {
			throw new \RuntimeException('Failed to initialize mysqli');
		}
		/** @var int $connect_timeout */
		$connect_timeout = config('mysql.connect_timeout');
		$DB->options(MYSQLI_OPT_CONNECT_TIMEOUT, $connect_timeout);
		$DB->options(MYSQLI_OPT_INT_AND_FLOAT_NATIVE, 1);
		// Long-lived server connections must own their idle timeout: a shared MySQL
		// with a short global wait_timeout (seen: 60s) otherwise kills every
		// connection between ticks, turning each into a reconnect round-trip.
		$DB->options(MYSQLI_INIT_COMMAND, 'SET SESSION wait_timeout = 28800');
		$DB->real_connect(
			$dsn_key('host'),
			$dsn_key('user'),
			$dsn_key('password'),
			$dsn_key('dbname'),
			(int)$dsn_key('port'),
			'',
			MYSQLI_CLIENT_COMPRESS
		);
		return $DB;
	}

	/**
	 * @param string $query
	 * @param array<string,mixed> $params
	 * @param mysqli $DB
	 * @return string
	 */
	private static function prepareQuery(string $query, array $params, mysqli $DB): string {
		/** @var array<string,string|int|float> $placeholders */
		$placeholders = [];
		foreach ($params as $key => $value) {
			$placeholders[':' . $key] = is_array($value)
			? implode(
				',', array_map(
					function ($v) use ($DB) {
						return static::prepare($DB, $v);
					}, $value
				)
			)
			: static::prepare($DB, $value);
		}
		return $placeholders ? strtr($query, $placeholders) : $query;
	}

	/**
	 * Record server-side transaction aborts before they can be caught, or reconnect on error 2006 when allowed.
	 *
	 * @param mysqli_sql_exception $e MySQL query failure; its code determines whether to block SQL or reconnect.
	 * @param string $query Raw SQL to log or prepare again on the replacement connection.
	 * @param array<string,mixed> $params Original placeholder values to escape on the replacement connection.
	 * @param int $shard_id Shard whose idle pool and reconnect counter are affected by the retry.
	 * @return mixed Retried query result, in the same form as DB::query().
	 * @throws Throwable If reconnecting is not allowed, the retry budget is exhausted, or the retried query fails.
	 */
	private static function handleQueryException(
		mysqli_sql_exception $e,
		string $query,
		array $params,
		int $shard_id
	): mixed {
		$cid = static::cid();
		if ($shard_id === 0 && isset(self::$transactions[$cid]) && in_array($e->getCode(), [1213, 1205], true)) {
			// Deadlocks end the transaction; timeouts can too, depending on server configuration.
			self::$transaction_aborts[$cid] ??= $e;
		}
		if ($e->getCode() !== 2006 || isset(self::$transactions[$cid])) {
			// Not a reconnectable failure — and it must NOT spend the 2006 budget:
			// an unrelated SQL error (dup key, lock timeout, a KILL) would otherwise
			// burn the reconnect and leave the next real gone-away unrecoverable.
			App::log($e->getMessage(), ['query' => $query, 'trace' => $e->getTraceAsString()], 'db');
			throw $e;
		}
		// The connection is dead — never leave it bound, or every later query on
		// this cid replays the same 2006 with no path back even after the server
		// returns. The budget counts CONSECUTIVE gone-aways: it survives the retry
		// (getConnection preserves it with `??=`), resets on any successful query
		// (see query()) and below when exhausted, so the NEXT query starts fresh.
		static::$try[$shard_id][$cid] = (static::$try[$shard_id][$cid] ?? 1) + 1;
		$dead = static::$bound[$shard_id][$cid] ?? null;
		unset(static::$bound[$shard_id][$cid]);
		if ($dead instanceof mysqli) {
			static::closeQuietly($dead);
		}
		// A gone-away on one connection condemns the shard's whole IDLE pool: the
		// pooled handles shared the same server event and a longer idle window
		// (wait_timeout, server restart), and release()'s health check cannot see
		// a death that happens later. Without this, the retry pops the NEXT
		// corpse from the free list and the two-attempt budget exhausts without
		// ever reaching a live connection (seen in production). Flushing idle
		// handles is cheap and touches nothing bound to other coroutines — the
		// retry below then always CREATES a fresh connection.
		foreach (static::$free[$shard_id] ?? [] as $Idle) {
			static::closeQuietly($Idle);
		}
		static::$free[$shard_id] = [];
		if (static::$try[$shard_id][$cid] > 2) {
			App::log($e->getMessage(), ['query' => $query, 'trace' => $e->getTraceAsString()], 'db');
			unset(static::$try[$shard_id][$cid]);
			throw $e;
		}
		return static::query($query, $params, $shard_id);
	}

	/**
	 * @param mysqli_result|bool $Result
	 * @param string $type
	 * @param mysqli $DB
	 * @return mixed
	 */
	private static function processResult(mysqli_result|bool $Result, string $type, mysqli $DB): mixed {
		switch ($type) {
			case 'insert':
				return $DB->insert_id ?: $DB->affected_rows;
			case 'update':
			case 'delete':
				return $DB->affected_rows;
			case 'with':
			case 'select':
			case 'describe':
			case 'show':
				assert($Result instanceof mysqli_result);
				$result = $Result->fetch_all(MYSQLI_ASSOC);
				$Result->close();
				return $result;
			default:
				// Drain any result a non-standard statement (CALL/REPLACE/…) may
				// have produced, so the connection isn't left mid-result.
				if ($Result instanceof mysqli_result) {
					$Result->close();
				}
				return null;
		}
	}

	/**
	 * Simple ping and reconnect
	 * TODO: use ping and extract connection to separated func
	 * @param null|callable $init_fn
	 * @return void
	 */
	public static function ping(?callable $init_fn = null): void {
		static::query('SELECT 1');
		if (!$init_fn) {
			return;
		}

		$init_fn();
	}

	/**
	 * Close all connections and clear pool, reconnect and transaction state.
	 *
	 * Must be called before forking: a child that inherits a live mysqli socket
	 * shares it with the parent and corrupts the wire protocol for both. The
	 * next query in either process opens a fresh connection unless an outer
	 * transaction is still unwinding. Keep its first abort so shard 0 cannot reopen early.
	 */
	public static function disconnect(): void {
		foreach (array_keys(self::$transactions) as $cid) {
			self::$transaction_aborts[$cid] ??= new \RuntimeException('Disconnected during transaction');
		}
		self::$transactions = [];

		foreach ([static::$bound, static::$free] as $registry) {
			foreach ($registry as $connections) {
				foreach ($connections as $DB) {
					static::closeQuietly($DB);
				}
			}
		}

		static::$bound = [];
		static::$free = [];
		static::$try = [];
	}

	/**
	 * @param mysqli $DB
	 * @param mixed $item
	 * @return string|int|float
	 */
	protected static function prepare(mysqli $DB, mixed $item): string|int|float {
		if ($item === null) {
			return 'NULL';
		}
		if (is_bool($item)) {
			return $item ? 1 : 0;
		}
		if (is_int($item) || is_float($item)) {
			return $item;
		}
		/** @var string $str_item */
		$str_item = $item;
		return '"' . $DB->real_escape_string($str_item) . '"';
	}

	/**
	 * Report whether the current coroutine has an open transaction, including one with a recorded nested failure.
	 */
	public static function inTransaction(): bool {
		return isset(self::$transactions[self::cid()]);
	}
}
