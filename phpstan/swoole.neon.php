<?php

declare(strict_types=1);

if (phpversion('swoole') !== '6.3.0') {
	return [];
}

// PHPStan keys its container cache on the included config files.
return [
	'includes' => [__DIR__ . '/swoole.neon']
];
