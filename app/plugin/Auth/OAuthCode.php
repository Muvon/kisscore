<?php declare(strict_types=1);

namespace Plugin\Auth;

use Plugin\Data\Model;

/**
 * A one-time authorization code, stored by its SHA-256 hash. The row is kept after use: a second
 * redemption must find it to revoke the grant. The application declares the concrete model in its
 * src and names it in `oauth.models.code`; columns are listed in doc/oauth.md.
 *
 * @extends Model<array{
 *   code_hash:string,grant_id:string,client_id:string,subject:string,redirect_uri:string,scope:string,
 *   resource:string,code_challenge:string,expires_at:int,used:int
 * }>
 */
abstract class OAuthCode extends Model {
	protected static string $table = 'oauth_codes';
	protected static string $id_field = 'code_hash';

	/**
	 * Mark the code used. One conditional UPDATE decides the winner of concurrent redemptions:
	 * only the first call returns true.
	 */
	public function redeem(): bool {
		$redeemed = static::dbQuery(
			'UPDATE ' . static::table() . ' SET used = 1 WHERE code_hash = :code_hash AND used = 0',
			['code_hash' => $this->getId()],
		) === 1;
		$this->data['used'] = 1;
		return $redeemed;
	}
}
