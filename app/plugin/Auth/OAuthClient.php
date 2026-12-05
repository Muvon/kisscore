<?php declare(strict_types=1);

namespace Plugin\Auth;

use Plugin\Data\Model;

/**
 * A registered public client (RFC 7591). The application declares the concrete model in its src
 * and names it in `oauth.models.client`; columns are listed in doc/oauth.md.
 *
 * @extends Model<array{client_id:string,client_name:string,redirect_uris:list<string>}>
 */
abstract class OAuthClient extends Model {
	protected static string $table = 'oauth_clients';
	protected static string $id_field = 'client_id';

	/** @return array<string,array{0:callable,1:callable}> */
	protected static function getTransformers(): array {
		return [
			'redirect_uris' => [
				static fn(array $uris): string => json_encode($uris, JSON_THROW_ON_ERROR),
				static fn(string $json): mixed => json_decode($json, true, flags: JSON_THROW_ON_ERROR),
			],
		];
	}
}
