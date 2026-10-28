<?php declare(strict_types=1);

use Lib\R2;
use PHPUnit\Framework\TestCase;

/**
 * Signing and listing are pure, so they are pinned to AWS's published SigV4 examples
 * (https://docs.aws.amazon.com/AmazonS3/latest/API/sig-v4-header-based-auth.html) with no network.
 */
final class R2Test extends TestCase {
	private const ACCESS_KEY = 'AKIAIOSFODNN7EXAMPLE';
	private const SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';
	private const REGION = 'us-east-1';
	private const HOST = 'examplebucket.s3.amazonaws.com';
	private const AMZ_DATE = '20130524T000000Z';

	public function testSignMatchesAwsHeaderExample(): void {
		$empty_sha256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

		$authorization = R2::sign(
			'GET', self::HOST, '/test.txt', '',
			['Range' => 'bytes=0-9', 'x-amz-content-sha256' => $empty_sha256, 'x-amz-date' => self::AMZ_DATE],
			$empty_sha256, self::ACCESS_KEY, self::SECRET, self::REGION, self::AMZ_DATE
		);

		$this->assertSame(
			'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20130524/us-east-1/s3/aws4_request,'
			. 'SignedHeaders=host;range;x-amz-content-sha256;x-amz-date,'
			. 'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
			$authorization
		);
	}

	public function testPresignMatchesAwsPresignedUrlExample(): void {
		$query = R2::presign(
			'GET', self::HOST, '/test.txt', [], 86400,
			self::ACCESS_KEY, self::SECRET, self::REGION, self::AMZ_DATE
		);

		$this->assertSame(
			'X-Amz-Algorithm=AWS4-HMAC-SHA256'
			. '&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request'
			. '&X-Amz-Date=20130524T000000Z&X-Amz-Expires=86400&X-Amz-SignedHeaders=host'
			. '&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404',
			$query
		);
	}

	public function testUploadUrlSignsContentLengthAndTtl(): void {
		$R2 = R2::new('key', 'secret', 'auto', 'https://acct.r2.cloudflarestorage.com');

		$url = $R2->getUploadUrl('files', 'a b/c.png', 600, 2048)->unwrap();

		$this->assertStringStartsWith('https://acct.r2.cloudflarestorage.com/files/a%20b/c.png?', $url);
		$this->assertStringContainsString('X-Amz-Expires=600', $url);
		$this->assertStringContainsString('X-Amz-SignedHeaders=content-length%3Bhost', $url);
		$this->assertMatchesRegularExpression('/X-Amz-Signature=[0-9a-f]{64}$/', $url);
	}

	public function testUploadUrlRejectsTtlBeyondSevenDays(): void {
		$R2 = R2::new('key', 'secret', 'auto', 'https://acct.r2.cloudflarestorage.com');

		$this->assertSame('e_upload_url_error', $R2->getUploadUrl('files', 'k', 604801)->err);
	}

	public function testParseKeysReturnsContinuationTokenOfTruncatedPage(): void {
		$xml = '<?xml version="1.0" encoding="UTF-8"?>'
		. '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
		. '<Name>files</Name><IsTruncated>true</IsTruncated>'
		. '<NextContinuationToken>1ueGcxLPRx1Tr/XYExHnhbYLgveDs2J/wm36Hy4vbOwM=</NextContinuationToken>'
		. '<Contents><Key>a/one.png</Key><Size>1</Size></Contents>'
		. '<Contents><Key>a/two &amp; three.png</Key><Size>2</Size></Contents>'
		. '</ListBucketResult>';

		$this->assertSame(
			['keys' => ['a/one.png', 'a/two & three.png'], 'next' => '1ueGcxLPRx1Tr/XYExHnhbYLgveDs2J/wm36Hy4vbOwM='],
			R2::parseKeys($xml)
		);
	}

	public function testParseKeysLastPageHasNoToken(): void {
		$xml = '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
		. '<IsTruncated>false</IsTruncated><Contents><Key>last.png</Key></Contents></ListBucketResult>';

		$this->assertSame(['keys' => ['last.png'], 'next' => null], R2::parseKeys($xml));
	}

	public function testParseKeysEmptyListing(): void {
		$xml = '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
		. '<IsTruncated>false</IsTruncated></ListBucketResult>';

		$this->assertSame(['keys' => [], 'next' => null], R2::parseKeys($xml));
	}

	public function testParseKeysRejectsTruncatedPageWithoutToken(): void {
		$this->expectException(UnexpectedValueException::class);
		R2::parseKeys('<ListBucketResult><IsTruncated>true</IsTruncated></ListBucketResult>');
	}

	public function testParseKeysRejectsMalformedXml(): void {
		$this->expectException(UnexpectedValueException::class);
		R2::parseKeys('<not-closed');
	}
}
