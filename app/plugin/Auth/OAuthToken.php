<?php declare(strict_types=1);

namespace Plugin\Auth;

use Plugin\Data\Model;

/**
 * An access or refresh token, stored by its SHA-256 hash. Both tokens issued together share a
 * grant_id. Rows are kept after revoke: a rotated refresh token coming back must be found to revoke
 * the grant. The application declares the concrete model in its src and names it in
 * `oauth.models.token`; columns are listed in doc/oauth.md.
 *
 * @extends Model<array{
 *   token_hash:string,kind:string,grant_id:string,client_id:string,subject:string,scope:string,
 *   resource:string,expires_at:int,revoked:int
 * }>
 */
abstract class OAuthToken extends Model {
	public const KIND_ACCESS = 'access';
	public const KIND_REFRESH = 'refresh';

	protected static string $table = 'oauth_tokens';
	protected static string $id_field = 'token_hash';

	/** Every token of the grant stops working. */
	public static function revokeGrant(string $grant_id): void {
		static::dbQuery(
			'UPDATE ' . static::table() . ' SET revoked = 1 WHERE grant_id = :grant_id AND revoked = 0',
			['grant_id' => $grant_id],
		);
	}

	/**
	 * One conditional UPDATE: of concurrent calls (two rotations of one refresh token) only the
	 * first returns true.
	 */
	public function revoke(): bool {
		$revoked = static::dbQuery(
			'UPDATE ' . static::table() . ' SET revoked = 1 WHERE token_hash = :token_hash AND revoked = 0',
			['token_hash' => $this->getId()],
		) === 1;
		$this->data['revoked'] = 1;
		return $revoked;
	}
}
