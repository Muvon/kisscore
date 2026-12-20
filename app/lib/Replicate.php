<?php declare(strict_types=1);

namespace Lib;

use Fetch;
use Result;

/**
 * @phpstan-type ReplicateResponse array{id:string,error?:string,status:string}
 */
final class Replicate {
	private Fetch $Fetch;
	private string $api_token;

	private function __construct() {
	}

	/**
	 * Create a new instance of Replicate
	 * @param string $api_token
	 * @return Replicate
	 */
	public static function new(string $api_token): self {
		$Self = new self;
		$Self->Fetch = Fetch::new(['request_type' => 'json']);
		$Self->api_token = $api_token;
		return $Self;
	}

	/**
	 * Submit a prediction without waiting for it to finish.
	 *
	 * @param string $version Use `owner/name` for the model endpoint or `owner/name:version` for a pinned version.
	 * @param array<mixed> $input Model-specific values to send as prediction input.
	 * @return Result<string> Prediction ID on success, or an HTTP or API failure with its context.
	 */
	public function run(string $version, array $input): Result {
		if (strpos($version, ':') === false) {
			$api_url = "https://api.replicate.com/v1/models/$version/predictions";
			$payload = [
				'input' => $input,
			];
		} else {
			[, $version] = explode(':', $version);
			$api_url = 'https://api.replicate.com/v1/predictions';
			$payload = [
				'version' => $version,
				'input' => $input,
			];
		}
		$headers = [
			'Authorization: Bearer ' . $this->api_token,
			'Content-Type: application/json',
		];

		/** @var Result<ReplicateResponse> */
		$Res = $this->Fetch->request($api_url, $payload, 'POST', $headers);
		if ($Res->err) {
			/** @var Result<string> */
			return err('e_replicate_http_error', $Res->err);
		}
		$result = $Res->res;
		if (isset($result['error'])) {
			/** @var Result<string> */
			return err('e_replicate_response_error', $result['error']);
		}
		/** @var Result<string> */
		return ok($result['id']);
	}

	/**
	 * Submit a prediction and poll it unless submission fails.
	 *
	 * @param string $version Model reference (`owner/name` or `owner/name:version`) for the prediction.
	 * @param array<mixed> $input Model-specific values to send as prediction input.
	 * @param int $timeout Unix timestamp cutoff in seconds; omit or pass a nonpositive value for no cutoff.
	 * @return Result<ReplicateResponse> Final prediction record or a submission, polling or timeout error.
	 */
	public function runAndWait(string $version, array $input, int $timeout = -1): Result {
		$Res = $this->run($version, $input);
		if ($Res->err) {
			return err($Res->err, $Res->res);
		}

		return $this->wait($Res->res, $timeout);
	}

	/**
	 * Get the status of the job that returned by get method
	 * @param ReplicateResponse $info
	 * @return bool
	 */
	public function isDone(array $info): bool {
		return $info['status'] !== 'starting' && $info['status'] !== 'processing';
	}

	/**
	 * Poll until the prediction leaves the starting or processing state.
	 *
	 * @param string $id Prediction ID returned by submission, used to look up the same job on each poll.
	 * @param int $timeout Unix timestamp checked after each poll; omit or pass a nonpositive value for no cutoff.
	 * @return Result<ReplicateResponse> Final prediction (including failed jobs), or a request or timeout error.
	 */
	public function wait(string $id, int $timeout = -1): Result {
		$Res = $this->get($id);
		if ($Res->err) {
			return $Res;
		}

		$start = time();
		$info = $Res->res;

		while (!$this->isDone($info)) {
			sleep(1);
			$start += 1;
			$Res = $this->get($id);
			if ($Res->err) {
				return $Res;
			}
			$info = $Res->res;
			if ($timeout > 0 && $start > $timeout) {
				/** @var Result<ReplicateResponse> */
				return err('e_replicate_timeout');
			}
		}

		/** @var Result<ReplicateResponse> */
		return ok($info);
	}

	/**
	 * Get prediction result by its id
	 * @param string $id
	 * @return Result<ReplicateResponse>
	 */
	public function get(string $id): Result {
		$api_url = 'https://api.replicate.com/v1/predictions/' . $id;
		$headers = [
			'Authorization: Bearer ' . $this->api_token,
			'Content-Type: application/json',
		];
		/** @var Result<ReplicateResponse> */
		$Res = $this->Fetch->request($api_url, [], 'GET', $headers);
		if ($Res->err) {
			/** @var Result<ReplicateResponse> */
			return err('e_replicate_http_error');
		}
		return $Res;
	}
}
