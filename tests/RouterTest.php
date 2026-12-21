<?php declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Router matching against a fixture route map + config (no app bootstrap).
 * CONFIG_DIR is set in tests/bootstrap.php: config() memoizes per process, so
 * it has to be pointed at the fixtures before ANY suite reads config, not just
 * before this one.
 */
final class RouterTest extends TestCase {
	protected function setUp(): void {
		Router::clearCache();
	}

	public function testMatchExactHome(): void {
		$match = Router::match('home', '');
		$this->assertNotNull($match);
		$this->assertSame('home', $match['action']);
		$this->assertSame('www', $match['zone']);
	}

	public function testEmptyUrlDefaultsToHome(): void {
		$match = Router::match('/', '');
		$this->assertNotNull($match);
		$this->assertSame('home', $match['action']);
	}

	public function testMatchWithNumericParam(): void {
		$match = Router::match('users/42', 'api.example.com');
		$this->assertNotNull($match);
		$this->assertSame('users/get', $match['action']);
		$this->assertSame('api', $match['zone']);
		$this->assertSame(['id' => '42'], $match['params']);
	}

	public function testZoneSelectsDifferentAction(): void {
		$match = Router::match('users', 'api.example.com');
		$this->assertNotNull($match);
		$this->assertSame('users/list', $match['action']);
	}

	public function testMultiParamRoute(): void {
		$match = Router::match('blog/hello/5', '');
		$this->assertNotNull($match);
		$this->assertSame('blog/post', $match['action']);
		$this->assertSame(['slug' => 'hello', 'id' => '5'], $match['params']);
	}

	public function testUnknownRouteReturnsNull(): void {
		$this->assertNull(Router::match('does/not/exist', ''));
	}

	#[DataProvider('unknownPathsWithRepeatedLeadingSlashes')]
	public function testUnknownPathWithRepeatedLeadingSlashesReturnsNull(string $path): void {
		$this->assertNull(Router::match($path, ''));
	}

	/** @return iterable<string, array{string}> */
	public static function unknownPathsWithRepeatedLeadingSlashes(): iterable {
		yield 'double slash' => ['//unknown'];
		yield 'triple slash' => ['///unknown'];
		yield 'first segment cannot be discarded' => ['//unknown/home'];
	}

	public function testPathAndAbsoluteUrlKeepPathNormalization(): void {
		$match = Router::match('blog/hello/5', '');
		$this->assertNotNull($match);
		$this->assertSame($match, Router::match('//blog/hello/5/?q=1#fragment', ''));
		$this->assertSame($match, Router::match('//blog/hello/5/#fragment', ''));
		$this->assertSame($match, Router::match('https://example.com/blog/hello/5/?q=1#fragment', ''));
	}

	public function testRouteMatchesOnlyWithinItsZone(): void {
		// "users/(\d+)" lives in the api zone; the www zone must not match it.
		$this->assertNull(Router::match('users/42', ''));
	}

	public function testMatchCarriesRouteMethod(): void {
		$match = Router::match('users/42', 'api.example.com');
		$this->assertNotNull($match);
		$this->assertSame('POST', $match['method'], 'method annotation flows through to the match');
	}

	public function testMatchDefaultsToAnyMethodWhenUnset(): void {
		$match = Router::match('home', '');
		$this->assertNotNull($match);
		$this->assertSame('', $match['method'], "no @method => '' (any method allowed)");
	}
}
