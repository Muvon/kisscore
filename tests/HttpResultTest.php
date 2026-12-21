<?php declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HttpResultTest extends TestCase {
	/**
	 * Reuse the router fixture while isolating HTTP action configuration and defaulting to production mode.
	 */
	protected function setUp(): void {
		// Reuse the annotated route from the shared router fixture.
		Router::init();
		putenv('CONFIG_DIR=' . __DIR__ . '/fixtures/http');
		App::$debug = false;
	}

	/**
	 * Confirm that diagnostic formatting never consumes the object's first serialization.
	 *
	 * @param ?string $key Optional key that wraps the object in an array.
	 */
	#[DataProvider('objectContextKeys')]
	public function testObjectFailureSerializesOnceOnBothHttpPaths(?string $key): void {
		$payload = $key === null ? 1 : [$key => 1];

		$this->request(static fn(): Result => err('e_failure:409', self::countingContext($key)));
		$returned = App::process();

		self::assertSame(['e_failure', $payload], json_decode($returned, true, 512, JSON_THROW_ON_ERROR));
		self::assertSame(409, Response::current()->getStatus());

		$this->request(static fn(): mixed => err('e_failure:409', self::countingContext($key))->unwrap());

		self::assertSame($returned, App::process());
		self::assertSame(409, Response::current()->getStatus());
	}

	/** @return iterable<string, array{?string}> Direct and array-wrapped context cases. */
	public static function objectContextKeys(): iterable {
		yield 'direct' => [null];
		yield 'array-wrapped' => ['object'];
	}

	/**
	 * Create fresh context so each action starts with zero serializer calls.
	 *
	 * @param ?string $key Optional key that wraps the object in an array.
	 * @return JsonSerializable|array<string, JsonSerializable> Context with an observable serialization count.
	 */
	private static function countingContext(?string $key): JsonSerializable|array {
		$Object = new class implements JsonSerializable {
			private int $calls = 0;

			public function jsonSerialize(): int {
				return ++$this->calls;
			}
		};

		return $key === null ? $Object : [$key => $Object];
	}

	/**
	 * Exercise explicit HTTP statuses and failure context, including falsey values.
	 *
	 * @return iterable<string,array{string,mixed,int,3?:int}> Error key, context, expected status and optional initial status.
	 */
	public static function failureCases(): iterable {
		yield 'default' => ['e_failure', ['name' => 'café'], 400];
		yield 'explicit client status and false' => ['e_failure:409', false, 409];
		yield 'explicit server status and zero' => ['e_failure:503', 0, 503];
		yield 'last supported status before 400 defaults to 400' => ['e_failure', null, 400, 307];
		yield 'first error status is preserved' => ['e_failure:400', null, 400];
		yield 'highest supported error status and string zero' => ['e_failure:505', '0', 505];
		yield 'empty string' => ['e_failure', '', 400];
		yield 'empty array' => ['e_failure', [], 400];
		yield 'null' => ['e_failure', null, 400];
	}

	/**
	 * Check that returning and unwrapping the same failure produces the same HTTP response.
	 *
	 * @param string $error Failure key, optionally suffixed with a status override.
	 * @param mixed $context Payload to preserve verbatim, including null and falsey values.
	 * @param int $status Expected HTTP status after processing either failure path.
	 * @param int $initial_status Preexisting status set before each action; defaults to 200.
	 */
	#[DataProvider('failureCases')]
	public function testUnwrappedFailureMatchesReturnedFailure(
		string $error,
		mixed $context,
		int $status,
		int $initial_status = 200,
	): void {
		$this->request(static fn(): Result => err($error, $context));
		Response::current()->status($initial_status);
		$returned = App::process();

		self::assertSame($status, Response::current()->getStatus());
		self::assertSame(['e_failure', $context], json_decode($returned, true, 512, JSON_THROW_ON_ERROR));

		$this->request(static fn(): mixed => err($error, $context)->unwrap());
		Response::current()->status($initial_status);

		self::assertSame($returned, App::process());
		self::assertSame($status, Response::current()->getStatus());
		self::assertSame('application/json;charset=utf-8', Response::current()->getHeaders()['Content-type']);
	}

	public function testManualRefusalRemainsPublicAndUses400(): void {
		$this->request(static fn(): never => throw new ResultError('e_refused: please sign in', 7));

		self::assertSame(['e_refused: please sign in', null], $this->exceptionPayload());
		self::assertSame(400, Response::current()->getStatus());
	}

	/**
	 * Verify unexpected exceptions always become HTTP 500 and expose details only in debug mode.
	 *
	 * @param bool $debug Controls whether the response should contain the exception detail and trace.
	 */
	#[DataProvider('debugModes')]
	public function testUnexpectedExceptionUses500AndOnlyExposesDetailsInDebug(bool $debug): void {
		App::$debug = $debug;
		$this->request(static function (): never {
			Response::current()->status(409);
			throw new RuntimeException('private detail');
		});

		[$key, $details] = $this->exceptionPayload();

		self::assertSame(500, Response::current()->getStatus());
		self::assertSame('e_error', $key);
		if ($debug) {
			self::assertIsString($details);
			self::assertStringStartsWith('private detail' . PHP_EOL, $details);
		} else {
			self::assertNull($details);
		}
	}

	/**
	 * @return iterable<string,array{bool}> Production and debug settings for the same unexpected exception.
	 */
	public static function debugModes(): iterable {
		yield 'production' => [false];
		yield 'debug' => [true];
	}

	#[DataProvider('unmatchedRoutes')]
	public function testUnmatchedRouteReturns404(string $uri, string $host): void {
		$this->request(static fn(): string => 'home', uri: $uri, host: $host);

		$body = App::process();

		self::assertSame(404, Response::current()->getStatus());
		self::assertSame(['e_route_not_found', null], json_decode($body, true, 512, JSON_THROW_ON_ERROR));
		self::assertSame('application/json;charset=utf-8', Response::current()->getHeaders()['Content-type']);
		self::assertSame('', Request::current()->getRoute());
		self::assertSame('', Request::current()->getAction());
	}

	/** @return iterable<string, array{string, string}> URI and host for each miss. */
	public static function unmatchedRoutes(): iterable {
		yield 'unknown path in www' => ['/does/not/exist', 'www.example.com'];
		yield 'unknown path in api' => ['/does/not/exist', 'api.example.com'];
		yield 'api route in www' => ['/users/42', 'www.example.com'];
		yield 'repeated leading slashes in www' => ['//unknown/home', 'www.example.com'];
	}

	public function testMatchedRootExecutesHomeAction(): void {
		$this->request(static fn(): string => 'home', 'GET', '/', 'www.example.com');

		self::assertSame('home', App::process());
		self::assertSame(200, Response::current()->getStatus());
		self::assertSame('home', Request::current()->getRoute());
		self::assertSame('home', Request::current()->getAction());
	}

	public function testMethodNotAllowedDoesNotExecuteAction(): void {
		$this->request(static fn(): never => throw new LogicException('action ran'), 'GET');

		self::assertSame('{"error":"e_method_not_allowed"}', App::process());
		self::assertSame(405, Response::current()->getStatus());
		self::assertSame('POST', Response::current()->getHeaders()['Allow']);
	}

	/**
	 * @return iterable<string,array{string|null}> Falsey error keys that leave an action result successful.
	 */
	public static function falseyKeys(): iterable {
		yield 'no error' => [null];
		yield 'empty error' => [''];
		yield 'string zero' => ['0'];
	}

	/**
	 * Check that a falsey error key preserves success whether the result is returned or unwrapped.
	 *
	 * @param string|null $key Error field to exercise; null represents no error key.
	 */
	#[DataProvider('falseyKeys')]
	public function testFalseyErrorKeyDoesNotTurnSuccessIntoFailure(?string $key): void {
		$this->request(static fn(): Result => new Result($key, 0));

		self::assertSame([$key, 0], json_decode(App::process(), true, 512, JSON_THROW_ON_ERROR));
		self::assertSame(200, Response::current()->getStatus());

		$this->request(static fn(): mixed => (new Result($key, 0))->unwrap());

		self::assertSame('0', App::process());
		self::assertSame(200, Response::current()->getStatus());
	}

	/**
	 * Run the current request through the normal processor and encode the exception that escapes it.
	 *
	 * @return array{string, ?string} Public error key or message and optional debug details.
	 * @throws JsonException If the exception response is not valid JSON.
	 */
	private function exceptionPayload(): array {
		try {
			App::process();
		} catch (Throwable $Error) {
			return json_decode(App::processHttpException($Error), true, 512, JSON_THROW_ON_ERROR);
		}

		self::fail('Expected the action to throw');
	}

	/**
	 * Reset response state and dispatch the supplied callback through the annotated action fixture.
	 *
	 * @param Closure():mixed $action Callback whose result or exception the HTTP processor handles.
	 */
	private function request(
		Closure $action,
		string $method = 'POST',
		string $uri = '/users/42',
		string $host = 'api.example.com',
	): void {
		Response::current(true);
		Input::setParser(static fn(): array => ['action' => $action]);
		Request::current(static fn() => Request::init(request_uri: $uri, method: $method, host: $host));
	}
}
