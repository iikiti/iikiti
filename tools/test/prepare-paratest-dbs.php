<?php

declare(strict_types=1);

/**
 * Provisions or refreshes ParaTest worker databases (`<dbname>_test1`..`<dbname>_testN`)
 * by cloning `<dbname>_test` via PostgreSQL `CREATE DATABASE ... WITH TEMPLATE`.
 *
 * Matches `config/packages/test/doctrine.yaml`: `dbname_suffix: '_test%env(default::TEST_TOKEN)%'`.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

use Doctrine\DBAL\DriverManager;
use Symfony\Component\Dotenv\Dotenv;

if (file_exists(dirname(__DIR__, 2).'/.env')) {
	(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');
}
if (file_exists(dirname(__DIR__, 2).'/.env.test')) {
	(new Dotenv())->overload(dirname(__DIR__, 2).'/.env.test');
}

$databaseUrl = $_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? getenv('DATABASE_URL');
if (!is_string($databaseUrl) || '' === $databaseUrl) {
	fwrite(STDERR, "DATABASE_URL is not configured.\n");
	exit(1);
}

$parts = parse_url($databaseUrl);
if (!is_array($parts)) {
	fwrite(STDERR, "Unable to parse DATABASE_URL.\n");
	exit(1);
}

$baseDb = ltrim((string) ($parts['path'] ?? '/root'), '/');
$templateDb = str_ends_with($baseDb, '_test') ? $baseDb : $baseDb.'_test';

$processes = (int) ($argv[1] ?? 0);
if ($processes <= 0) {
	$cpuCount = (int) trim((string) @shell_exec('nproc 2>/dev/null'));
	$processes = max(2, min(16, $cpuCount > 0 ? $cpuCount : 4));
}

$adminConnection = DriverManager::getConnection([
	'driver' => 'pdo_pgsql',
	'host' => $parts['host'] ?? '127.0.0.1',
	'port' => $parts['port'] ?? 5432,
	'user' => urldecode((string) ($parts['user'] ?? 'root')),
	'password' => urldecode((string) ($parts['pass'] ?? '')),
	'dbname' => 'postgres',
]);

// PostgreSQL rejects CREATE DATABASE ... WITH TEMPLATE while any session is connected to the template DB.
$adminConnection->executeStatement(
	'SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = :db AND pid <> pg_backend_pid()',
	['db' => $templateDb],
);

for ($i = 1; $i <= $processes; ++$i) {
	$workerDb = $templateDb.$i;
	$adminConnection->executeStatement(
		'SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = :db AND pid <> pg_backend_pid()',
		['db' => $workerDb],
	);
	$quotedWorker = $adminConnection->quoteSingleIdentifier($workerDb);
	$quotedTemplate = $adminConnection->quoteSingleIdentifier($templateDb);
	$adminConnection->executeStatement(sprintf('DROP DATABASE IF EXISTS %s', $quotedWorker));
	$adminConnection->executeStatement(sprintf('CREATE DATABASE %s WITH TEMPLATE %s', $quotedWorker, $quotedTemplate));
}

fwrite(STDOUT, sprintf("Prepared %d ParaTest worker databases (%s1..%s%d).\n", $processes, $templateDb, $templateDb, $processes));
