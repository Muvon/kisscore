<?php declare(strict_types=1);

namespace App;

/** The test issuer's opaque-token store, inaccessible to HTTP clients. */
final class Access implements \McpAccess {
	public function authenticate(string $token, string $issuer, string $resource): ?array {
		$file = getenv('CONFIG_DIR') . '/tokens.json';
		$tokens = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
		$row = $tokens[$token] ?? null;
		if (!$row || $row['iss'] !== $issuer || $row['aud'] !== $resource || $row['exp'] <= time()) {
			return null;
		}
		return ['caller' => (object)['name' => $row['sub']], 'scopes' => $row['scopes']];
	}

	public function allows(object $Caller, string $action): bool {
		return $action === 'home' || $Caller->name === 'alice';
	}
}
