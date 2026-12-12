<?php

declare(strict_types=1);

/**
 * Re-provisions the local test database (`<dbname>_test`) cleanly from the dev
 * database schema + seed rows (excluding `audit_log_entries`), then runs all
 * pending Doctrine migrations against `APP_ENV=test`.
 *
 * Fail-closed: refuses to run unless the target database name ends with `_test`
 * (or `_test<digits>`) and differs from the source database.
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

use Doctrine\DBAL\DriverManager;
use Symfony\Component\Dotenv\Dotenv;

$rootDir = dirname(__DIR__, 2);
if (file_exists($rootDir.'/.env')) {
	new Dotenv()->bootEnv($rootDir.'/.env');
}
if (file_exists($rootDir.'/.env.test')) {
	new Dotenv()->overload($rootDir.'/.env.test');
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

$host = $parts['host'] ?? '127.0.0.1';
$port = $parts['port'] ?? 5432;
$user = urldecode($parts['user'] ?? 'root');
$pass = urldecode($parts['pass'] ?? '');
$baseDb = ltrim($parts['path'] ?? '/root', '/');
$sourceDb = str_ends_with($baseDb, '_test') ? substr($baseDb, 0, -5) : $baseDb;
$targetDb = str_ends_with($baseDb, '_test') ? $baseDb : $baseDb.'_test';

if (1 !== preg_match('/_test\d*$/', $targetDb) || $targetDb === $sourceDb) {
	fwrite(STDERR, sprintf("Refusing to reset non-test database \"%s\" (source: \"%s\").\n", $targetDb, $sourceDb));
	exit(1);
}

$adminConnection = DriverManager::getConnection([
	'driver' => 'pdo_pgsql',
	'host' => $host,
	'port' => $port,
	'user' => $user,
	'password' => $pass,
	'dbname' => 'postgres',
]);

$adminConnection->executeStatement(
	'SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = :db AND pid <> pg_backend_pid()',
	['db' => $targetDb],
);
$quotedTarget = $adminConnection->quoteSingleIdentifier($targetDb);
$adminConnection->executeStatement(sprintf('DROP DATABASE IF EXISTS %s', $quotedTarget));
$adminConnection->executeStatement(sprintf('CREATE DATABASE %s TEMPLATE template0', $quotedTarget));
$adminConnection->close();

$envPrefix = sprintf('PGPASSWORD=%s ', escapeshellarg($pass));
$dumpCmd = sprintf(
	'%spg_dump -h %s -p %d -U %s --exclude-table-data=%s %s | %spsql -h %s -p %d -U %s -d %s -v ON_ERROR_STOP=1 -q',
	$envPrefix,
	escapeshellarg($host),
	$port,
	escapeshellarg($user),
	escapeshellarg('iikiti_iikiti.audit_log_entries'),
	escapeshellarg($sourceDb),
	$envPrefix,
	escapeshellarg($host),
	$port,
	escapeshellarg($user),
	escapeshellarg($targetDb),
);

passthru($dumpCmd, $dumpExit);
if (0 !== $dumpExit) {
	fwrite(STDERR, "Failed to clone schema/seed data into {$targetDb}.\n");
	exit($dumpExit);
}

$testConnection = DriverManager::getConnection([
	'driver' => 'pdo_pgsql',
	'host' => $host,
	'port' => $port,
	'user' => $user,
	'password' => $pass,
	'dbname' => $targetDb,
]);

// Ensure digital_asset_site_grants lives in iikiti_iikiti (matches ORM/search queries).
$publicGrantExists = (bool) $testConnection->fetchOne(
	"SELECT 1 FROM pg_tables WHERE schemaname = 'public' AND tablename = 'digital_asset_site_grants'",
);
if ($publicGrantExists) {
	$testConnection->executeStatement('ALTER TABLE public.digital_asset_site_grants SET SCHEMA iikiti_iikiti');
}
$testConnection->close();

passthru(
	sprintf('APP_ENV=test php %s doctrine:migrations:migrate --no-interaction', escapeshellarg($rootDir.'/bin/console')),
	$migrateExit,
);
if (0 !== $migrateExit) {
	exit($migrateExit);
}

fwrite(STDOUT, sprintf("Reset and migrated test database \"%s\" cleanly from \"%s\".\n", $targetDb, $sourceDb));
