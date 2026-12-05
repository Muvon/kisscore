<?php return [
	'common.zones' => ['www', 'api'],
	'common.domain' => 'example.com',
	// Id generation reads this. It has to live in the SHARED fixture rather
	// than a second one: config() memoizes on its first call, so whichever
	// suite calls first decides the config for the whole process.
	'common.epoch' => 1_700_000_000,
	// OAuthTest reads these. The database comes from DB_* env vars and is touched only when its
	// name ends in _test.
	'mysql.use_env' => true,
	'mysql.connect_timeout' => 5,
	'oauth' => [
		'issuer' => 'https://app.example',
		'resource' => 'https://app.example/mcp',
		'scopes' => ['read', 'write'],
		'models' => ['client' => 'TestOAuthClientModel', 'code' => 'TestOAuthCodeModel', 'token' => 'TestOAuthTokenModel'],
	],
];
