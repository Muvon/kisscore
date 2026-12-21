<?php declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Plugin\Data\DB;
use Plugin\Data\Model;
use Plugin\Data\NumericIdTrait;

/** @extends Model<array{id: int, balance: int}> */
final class TransactionTestModel extends Model {
	use NumericIdTrait;

	protected static string $table = 'kisscore_transaction_test';
}

final class TransactionTest extends TestCase {
	/**
	 * @return array<string,array{class-string,string}> API owner and method name for each result that must not be discarded.
	 */
	public static function resultMethods(): array {
		return [
			'transaction' => [DB::class, 'transaction'],
			'create' => [Model::class, 'create'],
			'save' => [Model::class, 'save'],
		];
	}

	/**
	 * Require transaction and persistence callers to acknowledge their results.
	 *
	 * @param class-string $class Class that exposes the result-returning API.
	 * @param string $method Method whose NoDiscard attribute is checked.
	 */
	#[DataProvider('resultMethods')]
	public function testResultMethodsAreNoDiscard(string $class, string $method): void {
		self::assertNotEmpty(new ReflectionMethod($class, $method)->getAttributes(NoDiscard::class));
	}

	public function testLockedReadRequiresATransaction(): void {
		$this->expectException(Error::class);
		$this->expectExceptionMessage('You must be in transaction to use getForUpdate');
		TransactionTestModel::getForUpdate(1);
	}

	/**
	 * Build a connection mock that checks transaction boundaries without a real database.
	 *
	 * @param int $commits Expected committed transactions; each must have been opened once.
	 * @param int $rollbacks Expected rolled-back transactions; each must also have been opened once.
	 */
	private function connection(int $commits, int $rollbacks): mysqli&MockObject {
		$connection = $this->createMock(mysqli::class);
		$connection->expects(self::exactly($commits + $rollbacks))->method('begin_transaction')->willReturn(true);
		$connection->expects(self::exactly($commits))->method('commit')->willReturn(true);
		$connection->expects(self::exactly($rollbacks))->method('rollback')->willReturn(true);
		$connection->expects(self::never())->method('autocommit');
		return $connection;
	}

	/**
	 * Temporarily bind a test connection to shard 0 in the current coroutine and restore the previous registries.
	 *
	 * @param mysqli $connection Connection to use instead of opening one from the pool.
	 * @param callable():void $test Assertions or operations to run with the temporary binding.
	 */
	private static function withConnection(mysqli $connection, callable $test): void {
		$bound = new ReflectionProperty(DB::class, 'bound');
		$attempts = new ReflectionProperty(DB::class, 'try');
		$previous = $bound->getValue();
		$previous_attempts = $attempts->getValue();
		$connections = $previous;
		$connections[0][Coro::id()] = $connection;
		$bound->setValue(null, $connections);
		try {
			$test();
		} finally {
			$bound->setValue(null, $previous);
			$attempts->setValue(null, $previous_attempts);
		}
	}

	/**
	 * @return array<string,array{string|null}> Falsey error values that must not prevent a commit.
	 */
	public static function successfulErrorValues(): array {
		return [
			'absent' => [null],
			'empty' => [''],
			'zero string' => ['0'],
		];
	}

	/**
	 * Verify that successful nested work shares the outer transaction and preserves result identity.
	 *
	 * @param string|null $err Falsey error field on a successful result; null means no error key.
	 */
	#[RequiresPhpExtension('mysqli')]
	#[DataProvider('successfulErrorValues')]
	public function testSuccessCommitsAndReturnsTheOriginalResult(?string $err): void {
		self::withConnection($this->connection(1, 0), static function () use ($err): void {
			$success = new Result($err, 'saved');
			$result = DB::transaction(static function () use ($success): Result {
				self::assertTrue(DB::inTransaction());
				self::assertSame($success, DB::transaction(static fn (): Result => $success));
				return $success;
			}, static fn () => self::fail('Successful transaction notified rollback'));

			self::assertSame($success, $result);
			self::assertFalse(DB::inTransaction());
		});
	}

	#[RequiresPhpExtension('mysqli')]
	public function testErrorRollsBackAndPreservesResultAndContext(): void {
		self::withConnection($this->connection(1, 1), static function (): void {
			$error = err('1', ['reason' => 'invalid']);
			$notifications = 0;
			$result = DB::transaction(static fn (): Result => $error, static function () use (&$notifications): void {
				$notifications++;
				self::assertFalse(DB::inTransaction());
			});

			self::assertSame($error, $result);
			self::assertSame(1, $notifications);
			self::assertFalse(DB::inTransaction());
			self::assertTrue(DB::transaction(static fn (): Result => ok(DB::inTransaction()))->unwrap());
		});
	}

	#[RequiresPhpExtension('mysqli')]
	public function testIgnoredNestedErrorsForceRollbackAndFirstErrorWins(): void {
		self::withConnection($this->connection(0, 1), static function (): void {
			$first = err('e_first', ['step' => 1]);
			$second = err('e_second');
			$notifications = 0;
			$result = DB::transaction(static function () use ($first, $second): Result {
				self::assertSame($first, DB::transaction(
					static fn (): Result => $first,
					static fn () => self::fail('Nested rollback callback ran'),
				));
				self::assertSame($second, DB::transaction(static fn (): Result => $second));
				return ok();
			}, static function () use (&$notifications): void {
				$notifications++;
			});

			self::assertSame($first, $result);
			self::assertSame(1, $notifications);
		});
	}

	#[RequiresPhpExtension('mysqli')]
	public function testCaughtNestedExceptionStillRollsBackAndRethrows(): void {
		self::withConnection($this->connection(0, 1), static function (): void {
			$exception = new RuntimeException('nested failure');
			$notified = false;
			try {
				(void) DB::transaction(static function () use ($exception): Result {
					try {
						(void) DB::transaction(static function () use ($exception): Result {
							throw $exception;
						});
					} catch (RuntimeException $caught) {
						self::assertSame($exception, $caught);
					}
					return err('e_later');
				}, static function () use (&$notified): void {
					$notified = true;
					throw new LogicException('rollback callback failed');
				});
				self::fail('Expected the original exception');
			} catch (RuntimeException $caught) {
				self::assertSame($exception, $caught);
			}

			self::assertTrue($notified);
			self::assertFalse(DB::inTransaction());
		});
	}

	#[RequiresPhpExtension('mysqli')]
	#[RequiresPhpExtension('swoole')]
	public function testTransactionStateIsIsolatedAcrossCoroutines(): void {
		$parent = $this->connection(0, 1);
		$child = $this->connection(1, 0);
		$observed = [];
		Swoole\Coroutine\run(static function () use ($parent, $child, &$observed): void {
			self::withConnection($parent, static function () use ($child, &$observed): void {
				$observed['parent'] = DB::transaction(static function () use ($child, &$observed): Result {
					(void) DB::transaction(static fn (): Result => err('e_parent'));
					Swoole\Coroutine::create(static function () use ($child, &$observed): void {
						self::withConnection($child, static function () use (&$observed): void {
							$observed['child_before'] = DB::inTransaction();
							$observed['child'] = DB::transaction(static fn (): Result => ok('committed'))->unwrap();
						});
					});
					$observed['parent_resumed'] = DB::inTransaction();
					return ok();
				})->err;
			});
		});

		self::assertSame([
			'child_before' => false,
			'child' => 'committed',
			'parent_resumed' => true,
			'parent' => 'e_parent',
		], $observed);
	}

	#[RequiresPhpExtension('mysqli')]
	public function testFailedRollbackDiscardsConnectionWithoutHidingTheOriginalException(): void {
		$connection = $this->createMock(mysqli::class);
		$connection->expects(self::once())->method('begin_transaction')->willReturn(true);
		$connection->expects(self::never())->method('commit');
		$connection->expects(self::once())->method('rollback')->willReturn(false);
		$connection->expects(self::never())->method('autocommit');
		$connection->expects(self::once())->method('close')->willReturn(true);

		self::withConnection($connection, static function (): void {
			$exception = new RuntimeException('primary transaction failure');
			$notifications = 0;
			try {
				(void) DB::transaction(static function () use ($exception): Result {
					throw $exception;
				}, static function () use (&$notifications): void {
					$notifications++;
				});
				self::fail('Expected the original exception');
			} catch (RuntimeException $caught) {
				self::assertSame($exception, $caught);
			}

			self::assertSame(1, $notifications);
			self::assertFalse(DB::inTransaction());
			$bound = new ReflectionProperty(DB::class, 'bound');
			self::assertArrayNotHasKey(Coro::id(), $bound->getValue()[0]);
		});
	}

	#[RequiresPhpExtension('mysqli')]
	public function testDisconnectDuringFailureDoesNotHideTheExceptionOrLeaveTransactionState(): void {
		$bound = new ReflectionProperty(DB::class, 'bound');
		$free = new ReflectionProperty(DB::class, 'free');
		$previous_bound = $bound->getValue();
		$previous_free = $free->getValue();

		$connection = $this->createMock(mysqli::class);
		$connection->expects(self::once())->method('begin_transaction')->willReturn(true);
		$connection->expects(self::never())->method('commit');
		$connection->expects(self::once())->method('rollback')->willThrowException(new Error('mysqli connection is closed'));
		$closed = false;
		$connection->method('close')->willReturnCallback(static function () use (&$closed): true {
			return $closed = true;
		});

		// disconnect() closes the entire pool, so leave other tests' connections out of it.
		$bound->setValue(null, []);
		$free->setValue(null, []);
		try {
			self::withConnection($connection, static function () use (&$closed): void {
				$exception = new RuntimeException('primary transaction failure');
				$notifications = 0;
				try {
					(void) DB::transaction(static function () use ($exception, &$closed): Result {
						DB::disconnect();
						self::assertTrue($closed);
						self::assertFalse(DB::inTransaction());
						throw $exception;
					}, static function () use (&$notifications): void {
						$notifications++;
					});
					self::fail('Expected the original exception');
				} catch (RuntimeException $caught) {
					self::assertSame($exception, $caught);
				}

				self::assertSame(1, $notifications);
				self::assertFalse(DB::inTransaction());
			});

			self::withConnection($this->connection(1, 0), static function (): void {
				self::assertTrue(DB::transaction(static fn (): Result => ok(DB::inTransaction()))->unwrap());
			});
		} finally {
			$bound->setValue(null, $previous_bound);
			$free->setValue(null, $previous_free);
		}
	}

	/** @return array<string,array{?int}> Optional MySQL error number to raise before disconnecting. */
	public static function disconnectAborts(): array {
		return ['manual' => [null], 'deadlock' => [1213], 'lock timeout' => [1205]];
	}

	/**
	 * A disconnect must not let shard 0 reopen before the outer transaction unwinds.
	 *
	 * @param int|null $code Server abort to preserve, or null to test manual disconnect alone.
	 */
	#[RequiresPhpExtension('mysqli')]
	#[DataProvider('disconnectAborts')]
	public function testDisconnectBlocksShardZeroUntilTransactionUnwinds(?int $code): void {
		$bound = new ReflectionProperty(DB::class, 'bound');
		$free = new ReflectionProperty(DB::class, 'free');
		$previous_bound = $bound->getValue();
		$previous_free = $free->getValue();
		$previous_log_dir = getenv('LOG_DIR');
		$log_dir = sys_get_temp_dir() . '/kisscore-disconnect-' . bin2hex(random_bytes(6));
		mkdir($log_dir, 0700);
		putenv('LOG_DIR=' . $log_dir);
		$bound->setValue(null, []);
		$free->setValue(null, []);

		try {
			$connection = $this->connection(0, 1);
			$connection->expects(self::once())->method('close')->willReturn(true);
			$replacement = $this->connection(1, 0);
			$replacement->expects(self::once())->method('query')->with('DO 3')->willReturn(true);
			$abort = $code === null ? null : new mysqli_sql_exception('server abort', $code);
			if ($abort !== null) {
				$connection->expects(self::once())->method('query')->with('DO 1')->willThrowException($abort);
			}
			self::withConnection($connection, static function () use ($abort, $replacement): void {
				$failure = $abort;
				try {
					(void) DB::transaction(static function () use ($abort, $replacement, &$failure): Result {
						if ($abort !== null) {
							try {
								DB::query('DO 1');
								self::fail('Expected the server abort');
							} catch (mysqli_sql_exception $caught) {
								self::assertSame($abort, $caught);
							}
						}

						DB::disconnect();
						DB::disconnect();
						self::assertFalse(DB::inTransaction());
						self::withConnection($replacement, static function () use (&$failure): void {
							try {
								DB::query('DO 2');
								self::fail('SQL escaped after disconnect');
							} catch (RuntimeException $caught) {
								$failure ??= $caught;
								self::assertSame($failure, $caught);
							}
							try {
								(void) DB::transaction(static fn (): Result => self::fail('Nested work escaped'));
								self::fail('Expected the disconnect guard');
							} catch (RuntimeException $caught) {
								self::assertSame($failure, $caught);
							}
						});
						return ok();
					});
					self::fail('Expected the abort at the outer boundary');
				} catch (RuntimeException $caught) {
					self::assertSame($failure, $caught);
				}
			});
			self::assertFalse(DB::inTransaction());
			self::withConnection($replacement, static function (): void {
				DB::transaction(static function (): Result {
					DB::query('DO 3');
					return ok();
				})->unwrap();
			});
		} finally {
			$bound->setValue(null, $previous_bound);
			$free->setValue(null, $previous_free);
			putenv($previous_log_dir === false ? 'LOG_DIR' : 'LOG_DIR=' . $previous_log_dir);
			array_map('unlink', glob($log_dir . '/*-db.log') ?: []);
			rmdir($log_dir);
		}
	}

	/** @return array<string,array{int,bool}> MySQL error number and whether it occurs in nested work. */
	public static function serverAborts(): array {
		return [
			'caught deadlock' => [1213, false],
			'caught nested deadlock after a failed Result' => [1213, true],
			'caught rollback-on-timeout' => [1205, false],
		];
	}

	/**
	 * Check that catching the server error cannot let a later statement escape the transaction.
	 *
	 * @param int $code MySQL error number for a deadlock or a lock wait timeout.
	 * @param bool $nested Whether the failed query runs inside a nested callback after a business error.
	 */
	#[RequiresPhpExtension('mysqli')]
	#[DataProvider('serverAborts')]
	public function testCaughtServerAbortBlocksSqlUntilRollback(int $code, bool $nested): void {
		$exception = new mysqli_sql_exception('transaction aborted', $code);
		$connection = $this->connection(1, 1);
		$calls = [];
		$connection->method('query')->willReturnCallback(static function (string $sql) use ($exception, &$calls): bool {
			$calls[] = $sql;
			if ($sql === 'DO 0' || $sql === 'DO 1') {
				throw $exception;
			}
			return true;
		});

		$previous = getenv('LOG_DIR');
		$dir = sys_get_temp_dir() . '/kisscore-db-log-' . bin2hex(random_bytes(6));
		mkdir($dir, 0700);
		putenv('LOG_DIR=' . $dir);
		try {
			self::withConnection($connection, static function () use ($exception, $nested, &$calls): void {
				try {
					DB::query('DO 0');
					self::fail('Expected a SQL exception outside the transaction');
				} catch (mysqli_sql_exception $caught) {
					self::assertSame($exception, $caught);
				}

				$work = static function (): Result {
					DB::query('DO 1');
					return ok();
				};
				$notifications = 0;
				try {
					(void) DB::transaction(static function () use ($exception, $nested, $work): Result {
						try {
							if ($nested) {
								(void) DB::transaction(static fn (): Result => err('e_nested'));
								(void) DB::transaction($work);
							} else {
								(void) $work();
							}
							self::fail('Expected the original SQL exception');
						} catch (mysqli_sql_exception $caught) {
							self::assertSame($exception, $caught);
						}
						try {
							DB::query('DO 2');
							self::fail('A query escaped the aborted transaction');
						} catch (mysqli_sql_exception $caught) {
							self::assertSame($exception, $caught);
						}
						return ok();
					}, static function () use (&$notifications): void {
						$notifications++;
					});
					self::fail('Expected the original abort at the transaction boundary');
				} catch (mysqli_sql_exception $caught) {
					self::assertSame($exception, $caught);
				}

				self::assertSame(1, $notifications);
				self::assertFalse(DB::inTransaction());
				DB::transaction(static function (): Result {
					DB::query('DO 3');
					return ok();
				})->unwrap();
				self::assertSame(['DO 0', 'DO 1', 'DO 3'], $calls);
			});
		} finally {
			putenv($previous === false ? 'LOG_DIR' : 'LOG_DIR=' . $previous);
			array_map('unlink', glob($dir . '/*-db.log') ?: []);
			rmdir($dir);
		}
	}

	#[RequiresPhpExtension('mysqli')]
	public function testInvalidCallbackResultRollsBackWithoutCommitting(): void {
		$connection = $this->connection(0, 1);
		$this->expectException(TypeError::class);
		self::withConnection(
			$connection,
			static function (): void {
				(void) DB::transaction(static fn () => (object)['err' => null]);
			}
		);
	}

	#[RequiresPhpExtension('mysqli')]
	public function testFalseQueryResultThrowsAndRollsBack(): void {
		// Initialize the native handle so errno and error can be read without connecting.
		$connection = $this->getMockBuilder(mysqli::class)->enableOriginalConstructor()->getMock();
		$connection->expects(self::once())->method('begin_transaction')->willReturn(true);
		$connection->expects(self::never())->method('commit');
		$connection->expects(self::once())->method('rollback')->willReturn(true);
		$connection->expects(self::once())->method('query')->with('DO 1', MYSQLI_STORE_RESULT)->willReturn(false);

		$previous = getenv('LOG_DIR');
		$dir = sys_get_temp_dir() . '/kisscore-db-log-' . bin2hex(random_bytes(6));
		mkdir($dir, 0700);
		putenv('LOG_DIR=' . $dir);
		try {
			$this->expectException(mysqli_sql_exception::class);
			$work = static function (): Result {
				DB::query('DO 1');
				return ok();
			};
			self::withConnection(
				$connection,
				static function () use ($work): void {
					(void) DB::transaction($work);
				}
			);
		} finally {
			putenv($previous === false ? 'LOG_DIR' : 'LOG_DIR=' . $previous);
			array_map('unlink', glob($dir . '/*-db.log') ?: []);
			rmdir($dir);
		}
	}

	#[RequiresPhpExtension('mysqli')]
	public function testWarningOnlyServerAbortBlocksSqlUntilRollback(): void {
		self::withTable(
			static function (): void {
				$driver = new mysqli_driver();
				$previous_mode = $driver->report_mode;
				mysqli_report(MYSQLI_REPORT_ERROR);
				set_error_handler(App::handleError(...), E_WARNING);
				try {
					foreach ([1213, 1205] as $code) {
						try {
							(void) DB::transaction(
								static function () use ($code): Result {
									try {
										DB::query("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = $code");
										self::fail('Expected a query warning converted to an exception');
									} catch (Exception $caught) {
										self::assertSame(Exception::class, $caught::class);
										self::assertStringContainsString("/$code)", $caught->getMessage());
									}

									try {
										DB::query('SELECT 1');
										self::fail('A query escaped the aborted transaction');
									} catch (Exception $blocked) {
										self::assertSame($caught, $blocked);
									}
									return ok();
								}
							);
							self::fail('Expected the recorded abort at the transaction boundary');
						} catch (Exception $abort) {
							self::assertSame(Exception::class, $abort::class);
							self::assertStringContainsString("/$code)", $abort->getMessage());
						}
						self::assertFalse(DB::inTransaction());
					}
				} finally {
					restore_error_handler();
					mysqli_report($previous_mode);
				}
			}
		);
	}

	/**
	 * Create and drop a temporary InnoDB fixture table, skipping unless a test database is configured.
	 *
	 * @param callable():void $test Database operations to run while the temporary table exists.
	 */
	private static function withTable(callable $test): void {
		$database = getenv('DB_DATABASE');
		if ($database === false || !str_ends_with($database, '_test')) {
			self::markTestSkipped('Needs a MySQL database named *_test');
		}
		DB::query('CREATE TEMPORARY TABLE kisscore_transaction_test (id INT PRIMARY KEY, balance INT NOT NULL) ENGINE=InnoDB');
		try {
			$test();
		} finally {
			DB::query('DROP TEMPORARY TABLE kisscore_transaction_test');
		}
	}

	#[RequiresPhpExtension('mysqli')]
	public function testLockedHitReturnsExistingModelAndCanBeUpdated(): void {
		self::withTable(static function (): void {
			$previous = getenv('ENV_DIR');
			$dir = sys_get_temp_dir() . '/kisscore-transaction-' . bin2hex(random_bytes(6));
			mkdir($dir . '/etc/model', 0700, true);
			putenv('ENV_DIR=' . $dir);
			try {
				TransactionTestModel::generateFieldsCache();
				DB::query('INSERT INTO kisscore_transaction_test (id, balance) VALUES (1, 10)');
				DB::transaction(static function (): Result {
					$locked = TransactionTestModel::getForUpdate(1);
					self::assertTrue($locked->exists());
					self::assertSame(10, $locked['balance']);
					return $locked->save(['balance' => 30]);
				})->unwrap();
				self::assertSame([['balance' => 30]], DB::query('SELECT balance FROM kisscore_transaction_test'));
			} finally {
				putenv($previous === false ? 'ENV_DIR' : 'ENV_DIR=' . $previous);
				array_map('unlink', glob($dir . '/etc/model/*.php') ?: []);
				rmdir($dir . '/etc/model');
				rmdir($dir . '/etc');
				rmdir($dir);
			}
		});
	}

	#[RequiresPhpExtension('mysqli')]
	public function testLockedMissThrowsAndRollsBack(): void {
		$rows = $this->createStub(mysqli_result::class);
		$rows->method('fetch_all')->willReturn([]);
		$connection = $this->connection(0, 1);
		$connection->expects(self::once())
			->method('query')
			->with('SELECT * FROM kisscore_transaction_test WHERE id = 999 FOR UPDATE', MYSQLI_STORE_RESULT)
			->willReturn($rows);

		self::withConnection($connection, static function (): void {
			try {
				(void) DB::transaction(static function (): Result {
					TransactionTestModel::getForUpdate(999);
					self::fail('Expected getForUpdate to throw on a missing row');
				});
			} catch (Error $error) {
				self::assertSame(Error::class, $error::class);
				self::assertSame('Cant find row with requested id in database for update', $error->getMessage());
			}
			self::assertFalse(DB::inTransaction());
		});
	}
}
