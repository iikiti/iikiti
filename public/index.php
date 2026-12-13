<?php

declare(strict_types=1);

use iikiti\CMS\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\ErrorHandler\Debug;
use Symfony\Component\HttpFoundation\Request;

define('PSR4LOADER', require dirname(__DIR__).'/vendor/autoload.php');

new Dotenv()->bootEnv(dirname(__DIR__).'/.env');

$debug = filter_var($_SERVER['APP_DEBUG'] ?? false, FILTER_VALIDATE_BOOL);
if ($debug) {
	umask(0o000);

	Debug::enable();
}

if ($trustedProxies = $_SERVER['TRUSTED_PROXIES'] ?? '') {
	Request::setTrustedProxies(
		explode(',', $trustedProxies),
		Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT |
		Request::HEADER_X_FORWARDED_PREFIX | Request::HEADER_X_FORWARDED_PROTO
	);
}

$trustedHostsRaw = trim((string) ($_SERVER['TRUSTED_HOSTS'] ?? ''));
if ('' !== $trustedHostsRaw) {
	$trustedHosts = array_values(array_filter(
		array_map('trim', explode(',', $trustedHostsRaw)),
		static fn (string $host): bool => '' !== $host,
	));
	if ([] !== $trustedHosts) {
		Request::setTrustedHosts($trustedHosts);
	}
}

$appEnv = trim((string) ($_SERVER['APP_ENV'] ?? ''));
$kernel = new Kernel('' !== $appEnv ? $appEnv : 'prod', $debug);
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
