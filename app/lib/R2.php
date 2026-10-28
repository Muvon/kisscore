<?php declare(strict_types=1);

namespace Lib;

use Result;

/**
 * Cloudflare R2 over its S3 API, signed with SigV4 and sent without any SDK.
 *
 * Inside a Swoole coroutine the request goes through the coroutine HTTP client so a slow
 * bucket yields instead of blocking the worker; outside one (CLI, cron) it goes through curl.
 * The secret key lives only in this object and never reaches an error message.
 *
 * @phpstan-type Response array{status:int,headers:array<string,string>,body:string,failure:?string}
 * @package Lib
 */
final class R2 {
	private const ALGORITHM = 'AWS4-HMAC-SHA256';
	private const SERVICE = 's3';
	private const SCOPE_TERMINATOR = 'aws4_request';
	private const AMZ_DATE_FORMAT = 'Ymd\THis\Z';
	/** A presigned URL has no body to hash, so S3 takes this literal in place of the payload digest. */
	private const UNSIGNED_PAYLOAD = 'UNSIGNED-PAYLOAD';
	/** SigV4 refuses presigned URLs valid for longer than seven days. */
	private const MAX_PRESIGN_TTL_S = 604800;
	/** Uploads and downloads are buffered whole, so this must outlast the slowest large object. */
	private const TIMEOUT_S = 60;
	private const DEFAULT_CONTENT_TYPE = 'application/octet-stream';
	private const HTTP_OK_MIN = 200;
	private const HTTP_OK_MAX = 299;
	private const HTTP_NOT_FOUND = 404;
	private const DEFAULT_HTTP_PORT = 80;
	private const DEFAULT_HTTPS_PORT = 443;

	private string $access_key;
	private string $secret;
	private string $region;
	/** scheme://host[:port], the prefix of every URL we send. */
	private string $origin;
	private string $hostname;
	private int $port;
	private bool $tls;
	/** The signed Host must equal the one sent, and clients add the port only when it is not the default. */
	private string $host;

	private function __construct() {
	}

	/**
	 * @param string $public
	 * @param string $secret
	 * @param string $region R2 accepts only 'auto'
	 * @param string $endpoint the account's S3 origin; a test double may be plain http
	 * @return self
	 */
	public static function new(string $public, string $secret, string $region, string $endpoint): self {
		$scheme = (string)parse_url($endpoint, PHP_URL_SCHEME);
		$hostname = (string)parse_url($endpoint, PHP_URL_HOST);
		if (!in_array($scheme, ['http', 'https'], true) || $hostname === '') {
			throw new \InvalidArgumentException('R2 endpoint must be an http(s) URL');
		}
		$explicit_port = (int)parse_url($endpoint, PHP_URL_PORT);

		$Self = new self;
		$Self->access_key = $public;
		$Self->secret = $secret;
		$Self->region = $region;
		$Self->tls = $scheme === 'https';
		$Self->hostname = $hostname;
		$Self->port = $explicit_port ?: ($Self->tls ? self::DEFAULT_HTTPS_PORT : self::DEFAULT_HTTP_PORT);
		$Self->host = $explicit_port ? $hostname . ':' . $explicit_port : $hostname;
		$Self->origin = $scheme . '://' . $Self->host;
		return $Self;
	}

	/**
	 * Get upload URL for single file to bucket
	 * @param  string $bucket
	 * @param  string $key
	 * @param  int $ttl
	 * @param  int $maxFileSize
	 * @return Result<string>
	 */
	public function getUploadUrl(string $bucket, string $key, $ttl = 1800, $maxFileSize = 10485760): Result {
		$ttl = (int)$ttl;
		if ($ttl < 1 || $ttl > self::MAX_PRESIGN_TTL_S) {
			/** @var Result<string> */
			return err('e_upload_url_error', 'ttl out of range');
		}

		$path = self::path($bucket, $key);
		// content-length is signed so the URL only accepts a body of exactly this size, as the SDK's ContentLength did.
		$query = self::presign(
			'PUT', $this->host, $path, ['content-length' => (string)(int)$maxFileSize], $ttl,
			$this->access_key, $this->secret, $this->region, gmdate(self::AMZ_DATE_FORMAT)
		);

		/** @var Result<string> */
		return ok($this->origin . $path . '?' . $query);
	}

	/**
	 * Upload the file to Cloudflare and return url
	 * @param  string $file
	 * @param  string $path
	 * @return Result<string>
	 */
	public function upload(string $file, string $path): Result {
		$data = file_get_contents($file);
		if ($data === false) {
			/** @var Result<string> */
			return err('e_upload_failed', 'unreadable file');
		}

		/** @var string $bucket */
		$bucket = config('cloudflare.files_bucket');
		/** @var string $url_prefix */
		$url_prefix = config('cloudflare.files_url_prefix');

		$content_type = (new \finfo(FILEINFO_MIME_TYPE))->file($file) ?: self::DEFAULT_CONTENT_TYPE;
		$put = $this->put($bucket, $path, $data, $content_type);
		if ($put->err) {
			/** @var Result<string> */
			return err('e_upload_failed', $put->res);
		}

		/** @var Result<string> */
		return ok($url_prefix . '/' . $path);
	}

	/**
	 * Store the object. Cache-Control is sent only when given.
	 * @param  string $bucket
	 * @param  string $key
	 * @param  string $data
	 * @param  string $content_type
	 * @param  string $cache_control
	 * @return Result<bool>
	 */
	public function put(
		string $bucket,
		string $key,
		string $data,
		string $content_type,
		string $cache_control = ''
	): Result {
		$extra = ['Content-Type' => $content_type];
		if ($cache_control !== '') {
			$extra['Cache-Control'] = $cache_control;
		}

		$response = $this->request('PUT', self::path($bucket, $key), '', $data, $extra);
		if ($response['failure'] !== null) {
			/** @var Result<bool> */
			return err('e_put_failed', $response['failure']);
		}

		/** @var Result<bool> */
		return ok(true);
	}

	/**
	 * Remove the object. Already gone (404) is the same outcome.
	 * @param  string $bucket
	 * @param  string $key
	 * @return Result<bool>
	 */
	public function delete(string $bucket, string $key): Result {
		$response = $this->request('DELETE', self::path($bucket, $key), '', '', [], [self::HTTP_NOT_FOUND]);
		if ($response['failure'] !== null) {
			/** @var Result<bool> */
			return err('e_delete_failed', $response['failure']);
		}

		/** @var Result<bool> */
		return ok(true);
	}

	/**
	 * Get list of keys by prefix in specified bucket
	 * @param  string $bucket
	 * @param  string $prefix
	 * @return Result<array<int,string>> List of object keys
	 */
	public function getObjectKeys(string $bucket, string $prefix): Result {
		$keys = [];
		$token = null;

		// One page holds at most 1000 keys; the token says where the next one starts.
		do {
			$params = ['list-type' => '2', 'prefix' => $prefix];
			if ($token !== null) {
				$params['continuation-token'] = $token;
			}

			$response = $this->request('GET', self::path($bucket, ''), self::query($params), '', []);
			if ($response['failure'] !== null) {
				/** @var Result<array<int,string>> */
				return err('e_list_keys_error', $response['failure']);
			}

			try {
				$page = self::parseKeys($response['body']);
			} catch (\UnexpectedValueException $e) {
				/** @var Result<array<int,string>> */
				return err('e_list_keys_error', $e->getMessage());
			}
			array_push($keys, ...$page['keys']);
			$token = $page['next'];
		} while ($token !== null);

		/** @var Result<array<int,string>> */
		return ok($keys);
	}

	/**
	 * Download objects by keys specified
	 * @param string $bucket
	 * @param  array<string>  $keys
	 * @param string $save_to Path where to download objects
	 * @return Result<bool>
	 */
	public function downloadByKeys(string $bucket, array $keys, string $save_to): Result {
		foreach ($keys as $key) {
			$response = $this->request('GET', self::path($bucket, $key), '', '', []);
			if ($response['failure'] !== null) {
				/** @var Result<bool> */
				return err('e_download_error', $response['failure']);
			}

			if (file_put_contents($save_to . DIRECTORY_SEPARATOR . basename($key), $response['body']) === false) {
				/** @var Result<bool> */
				return err('e_download_error', 'cannot write file');
			}
		}

		/** @var Result<bool> */
		return ok(true);
	}

	/**
	 * Create bucket for the user
	 * @param  string $bucket
	 * @return Result<bool>
	 */
	public function createBucket(string $bucket): Result {
		$response = $this->request('PUT', self::path($bucket, ''), '', '', []);
		if ($response['failure'] !== null) {
			/** @var Result<bool> */
			return err('e_create_bucket_error', $response['failure']);
		}

		/** @var Result<bool> */
		return ok(true);
	}

	/**
	 * Get file information by key
	 * @param  string $bucket
	 * @param  string $key
	 * @return Result<int> Size of the file
	 */
	public function getFileInfo(string $bucket, string $key): Result {
		$response = $this->request('HEAD', self::path($bucket, $key), '', '', [], [self::HTTP_NOT_FOUND]);
		if ($response['failure'] !== null) {
			/** @var Result<int> */
			return err('e_file_info_error', $response['failure']);
		}
		if ($response['status'] === self::HTTP_NOT_FOUND) {
			/** @var Result<int> */
			return err('e_file_not_found');
		}
		if (!isset($response['headers']['content-length'])) {
			/** @var Result<int> */
			return err('e_file_info_error', 'no content-length');
		}

		/** @var Result<int> */
		return ok((int)$response['headers']['content-length']);
	}

	/**
	 * The Authorization header of a SigV4 request.
	 * @param string $path already URI-encoded, as sent
	 * @param string $query canonical query string (sorted, encoded), '' for none
	 * @param array<string,string> $headers every header to sign except Host, which is added
	 */
	public static function sign(
		string $method,
		string $host,
		string $path,
		string $query,
		array $headers,
		string $payload_sha256,
		string $access_key,
		string $secret,
		string $region,
		string $amz_date,
	): string {
		$canonical = self::canonicalHeaders($host, $headers);
		$signature = self::signature($method, $path, $query, $canonical, $payload_sha256, $secret, $region, $amz_date);

		return self::ALGORITHM . ' Credential=' . $access_key . '/' . self::scope($region, $amz_date)
		. ',SignedHeaders=' . implode(';', array_keys($canonical)) . ',Signature=' . $signature;
	}

	/**
	 * The query string of a presigned URL: query auth carries the signature in the URL, not in a header.
	 * @param string $path already URI-encoded, as sent
	 * @param array<string,string> $headers headers to sign besides Host, which the client must then send
	 * @param int $ttl seconds the URL stays valid
	 */
	public static function presign(
		string $method,
		string $host,
		string $path,
		array $headers,
		int $ttl,
		string $access_key,
		string $secret,
		string $region,
		string $amz_date,
	): string {
		$canonical = self::canonicalHeaders($host, $headers);
		$query = self::query(
			[
			'X-Amz-Algorithm' => self::ALGORITHM,
			'X-Amz-Credential' => $access_key . '/' . self::scope($region, $amz_date),
			'X-Amz-Date' => $amz_date,
			'X-Amz-Expires' => (string)$ttl,
			'X-Amz-SignedHeaders' => implode(';', array_keys($canonical)),
			]
		);
		$signature = self::signature(
			$method, $path, $query, $canonical, self::UNSIGNED_PAYLOAD, $secret, $region, $amz_date
		);

		return $query . '&X-Amz-Signature=' . $signature;
	}

	/**
	 * Keys of one ListObjectsV2 page and the token of the next one.
	 * @return array{keys:array<int,string>,next:?string} next is null on the last page
	 * @throws \UnexpectedValueException when the body is not a valid listing
	 */
	public static function parseKeys(string $xml): array {
		// Internal errors keep a bad body from raising warnings; it surfaces as the exception below.
		$previous = libxml_use_internal_errors(true);
		$Xml = simplexml_load_string($xml);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		if ($Xml === false) {
			throw new \UnexpectedValueException('malformed listing');
		}

		// local-name() because the listing declares a default namespace that plain property access would miss.
		$keys = [];
		foreach ((array)$Xml->xpath('//*[local-name()="Contents"]/*[local-name()="Key"]') as $Key) {
			$keys[] = (string)$Key;
		}

		$truncated = (array)$Xml->xpath('/*/*[local-name()="IsTruncated"]');
		if ((string)($truncated[0] ?? '') !== 'true') {
			return ['keys' => $keys, 'next' => null];
		}

		$token = (array)$Xml->xpath('/*/*[local-name()="NextContinuationToken"]');
		if (!isset($token[0])) {
			throw new \UnexpectedValueException('truncated listing without continuation token');
		}
		return ['keys' => $keys, 'next' => (string)$token[0]];
	}

	/**
	 * Path-style: the bucket is the first path segment, so the endpoint serves every bucket.
	 * Each segment is encoded once, which is what S3 signs.
	 */
	private static function path(string $bucket, string $key): string {
		$path = '/' . rawurlencode($bucket);
		if ($key !== '') {
			$path .= '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
		}
		return $path;
	}

	/**
	 * Canonical query string: sorted by name, RFC 3986 encoded.
	 * @param array<string,string> $params
	 */
	private static function query(array $params): string {
		ksort($params, SORT_STRING);
		$pairs = [];
		foreach ($params as $name => $value) {
			$pairs[] = rawurlencode($name) . '=' . rawurlencode($value);
		}
		return implode('&', $pairs);
	}

	private static function scope(string $region, string $amz_date): string {
		return substr($amz_date, 0, 8) . '/' . $region . '/' . self::SERVICE . '/' . self::SCOPE_TERMINATOR;
	}

	/**
	 * @param array<string,string> $headers
	 * @return array<string,string> lowercase name => trimmed value, Host included, sorted by name
	 */
	private static function canonicalHeaders(string $host, array $headers): array {
		$canonical = ['host' => $host];
		foreach ($headers as $name => $value) {
			$canonical[strtolower($name)] = trim((string)preg_replace('/\s+/', ' ', $value));
		}
		ksort($canonical, SORT_STRING);
		return $canonical;
	}

	/**
	 * @param array<string,string> $canonical from canonicalHeaders()
	 */
	private static function signature(
		string $method,
		string $path,
		string $query,
		array $canonical,
		string $payload_sha256,
		string $secret,
		string $region,
		string $amz_date,
	): string {
		$header_block = '';
		foreach ($canonical as $name => $value) {
			$header_block .= $name . ':' . $value . "\n";
		}
		$signed_headers = implode(';', array_keys($canonical));

		$canonical_request = implode("\n", [$method, $path, $query, $header_block, $signed_headers, $payload_sha256]);
		$string_to_sign = implode(
			"\n", [
			self::ALGORITHM, $amz_date, self::scope($region, $amz_date), hash('sha256', $canonical_request),
			]
		);

		$signing_key = 'AWS4' . $secret;
		foreach ([substr($amz_date, 0, 8), $region, self::SERVICE, self::SCOPE_TERMINATOR] as $part) {
			$signing_key = hash_hmac('sha256', $part, $signing_key, true);
		}
		return hash_hmac('sha256', $string_to_sign, $signing_key);
	}

	/**
	 * @param non-empty-string $method
	 * @param array<string,string> $extra headers that are sent but not signed
	 * @param array<int,int> $tolerated statuses outside 2xx that are not a failure
	 * @return Response failure is null on success, else "<status> <S3 error code>" or "unreachable"
	 */
	private function request(
		string $method,
		string $path,
		string $query,
		string $payload,
		array $extra,
		array $tolerated = []
	): array {
		$amz_date = gmdate(self::AMZ_DATE_FORMAT);
		$signed = ['x-amz-content-sha256' => hash('sha256', $payload), 'x-amz-date' => $amz_date];
		$headers = $signed + $extra + ['Authorization' => self::sign(
			$method, $this->host, $path, $query, $signed, $signed['x-amz-content-sha256'],
			$this->access_key, $this->secret, $this->region, $amz_date
		)];

		$response = $this->send($method, $query === '' ? $path : $path . '?' . $query, $headers, $payload);

		$failure = null;
		$success = $response['status'] >= self::HTTP_OK_MIN && $response['status'] <= self::HTTP_OK_MAX;
		if (!$success && !in_array($response['status'], $tolerated, true)) {
			$failure = 'unreachable';
			if ($response['status'] > 0) {
				// Only the S3 error code is surfaced: the raw body can echo keys and request details.
				$has_code = preg_match('~<Code>([A-Za-z0-9]+)</Code>~', $response['body'], $match) === 1;
				$failure = $response['status'] . ($has_code ? ' ' . $match[1] : '');
			}
		}

		return $response + ['failure' => $failure];
	}

	/**
	 * Inside a coroutine Swoole's client yields instead of blocking the worker; outside one there is no
	 * scheduler to yield to, so curl.
	 * @param non-empty-string $method
	 * @param string $target path plus query, as sent
	 * @param array<string,string> $headers
	 * @return array{status:int,headers:array<string,string>,body:string}
	 *   status is 0 or below when R2 could not be reached
	 */
	private function send(string $method, string $target, array $headers, string $payload): array {
		if (\Swoole\Coroutine::getCid() >= 0) {
			$Client = new \Swoole\Coroutine\Http\Client($this->hostname, $this->port, $this->tls);
			$Client->set(['timeout' => self::TIMEOUT_S]);
			$Client->setHeaders($headers);
			$Client->setMethod($method);
			if ($payload !== '') {
				$Client->setData($payload);
			}
			$Client->execute($target);
			$response = [
				'status' => (int)$Client->statusCode,
				'headers' => array_map('strval', (array)$Client->headers),
				'body' => (string)$Client->body,
			];
			$Client->close();
			return $response;
		}

		$curl = curl_init($this->origin . $target);
		if ($curl === false) {
			return ['status' => 0, 'headers' => [], 'body' => ''];
		}

		$response_headers = [];
		$options = [
			CURLOPT_HTTPHEADER => array_map(
				static fn (string $name, string $value): string => "$name: $value",
				array_keys($headers),
				$headers
			),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => self::TIMEOUT_S,
			// phpcs:ignore SlevomatCodingStandard.Functions.UnusedParameter, Generic.CodeAnalysis.UnusedFunctionParameter
			CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$response_headers): int {
				$parts = explode(':', $line, 2);
				if (sizeof($parts) === 2) {
					$response_headers[strtolower(trim($parts[0]))] = trim($parts[1]);
				}
				return strlen($line);
			},
		];
		// A HEAD has no body to wait for; a custom HEAD verb would make curl hang on the declared Content-Length.
		if ($method === 'HEAD') {
			$options[CURLOPT_NOBODY] = true;
		} else {
			$options[CURLOPT_CUSTOMREQUEST] = $method;
		}
		if ($payload !== '') {
			$options[CURLOPT_POSTFIELDS] = $payload;
			// Empty Expect stops curl waiting for a 100-continue round trip before sending large bodies.
			$options[CURLOPT_HTTPHEADER][] = 'Expect:';
		}
		curl_setopt_array($curl, $options);

		$body = curl_exec($curl);
		return [
			'status' => (int)curl_getinfo($curl, CURLINFO_HTTP_CODE),
			'headers' => $response_headers,
			'body' => is_string($body) ? $body : '',
		];
	}
}
