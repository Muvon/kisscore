<?php declare(strict_types=1);

/** Application-owned resource-server policy. Never return a principal for an unverified bearer. */
interface McpAccess {
	/**
	 * Validate access token signature (or introspection), issuer, audience and expiry.
	 * Return the application's caller and granted scopes, or null for invalid credentials.
	 * @return array{caller:object,scopes:list<string>}|null
	 */
	public function authenticate(string $token, string $issuer, string $resource): ?array;

	public function allows(object $Caller, string $action): bool;
}
