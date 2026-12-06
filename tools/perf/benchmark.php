#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Repeatable multi-regime HTTP + Symfony Profiler benchmark runner for local/staging testing.
 *
 * Usage:
 *   php tools/perf/benchmark.php [--origin=http://iikiti.localhost] [--warm-runs=10] [--skip-cold]
 */

require dirname(__DIR__, 2).'/vendor/autoload.php';

use Symfony\Component\HttpKernel\Profiler\FileProfilerStorage;

$origin = 'http://iikiti.localhost';
$warmRuns = 10;
$skipCold = false;

foreach (array_slice($argv, 1) as $arg) {
	if (str_starts_with($arg, '--origin=')) {
		$origin = rtrim(substr($arg, 9), '/');
	} elseif (str_starts_with($arg, '--warm-runs=')) {
		$warmRuns = max(1, (int) substr($arg, 12));
	} elseif ('--skip-cold' === $arg) {
		$skipCold = true;
	}
}

$endpoints = [
	'/',
	'/login',
	'/admin',
	'/robots.txt',
	'/sitemap.xml',
	'/api/docs',
];

$projectDir = dirname(__DIR__, 2);
$profilerDir = $projectDir.'/var/cache/dev/profiler';

/**
 * @return array{status:int,ttfb_ms:float,total_ms:float,bytes:int,token:?string,encoding:?string}
 */
function fetchUrl(string $url): array
{
	$ch = curl_init($url);
	if (false === $ch) {
		throw new RuntimeException('Failed to initialize cURL.');
	}

	$token = null;
	$encoding = null;
	curl_setopt_array($ch, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_TIMEOUT => 30,
		CURLOPT_ENCODING => '',
		CURLOPT_HEADERFUNCTION => static function ($ch, string $headerLine) use (&$token, &$encoding): int {
			if (preg_match('/^X-Debug-Token:\s*(\S+)/i', $headerLine, $m)) {
				$token = $m[1];
			} elseif (preg_match('/^Content-Encoding:\s*(\S+)/i', $headerLine, $m)) {
				$encoding = $m[1];
			}

			return strlen($headerLine);
		},
	]);

	$body = curl_exec($ch);
	if (false === $body) {
		$err = curl_error($ch);
		curl_close($ch);
		throw new RuntimeException(sprintf('cURL failed for %s: %s', $url, $err));
	}

	$info = curl_getinfo($ch);
	curl_close($ch);

	return [
		'status' => (int) ($info['http_code'] ?? 0),
		'ttfb_ms' => round(((float) ($info['starttransfer_time'] ?? 0.0)) * 1000, 2),
		'total_ms' => round(((float) ($info['total_time'] ?? 0.0)) * 1000, 2),
		'bytes' => (int) ($info['size_download'] ?? strlen((string) $body)),
		'token' => $token,
		'encoding' => $encoding,
	];
}

/**
 * @return array<string,mixed>|null
 */
function readProfile(?string $profilerDir, ?string $token): ?array
{
	if (null === $profilerDir || null === $token || '' === $token || !is_dir($profilerDir)) {
		return null;
	}

	// PHP-FPM persists profiler files in kernel.terminate after fastcgi_finish_request().
	$storage = new FileProfilerStorage('file:'.$profilerDir);
	$profile = null;
	for ($attempt = 0; $attempt < 5; ++$attempt) {
		$profile = $storage->read($token);
		if (null !== $profile) {
			break;
		}
		usleep(20_000);
	}
	if (null === $profile) {
		return null;
	}

	$time = $profile->getCollector('time');
	$db = $profile->hasCollector('db') ? $profile->getCollector('db') : null;
	$cache = $profile->hasCollector('cache') ? $profile->getCollector('cache') : null;
	$http = $profile->hasCollector('http_client') ? $profile->getCollector('http_client') : null;

	$events = $time->getEvents();
	$firewallMs = 0.0;
	$apiWaitMs = 0.0;
	$iikitiSpans = [];
	foreach ($events as $name => $event) {
		if (str_contains((string) $name, 'TraceableFirewallListener')) {
			$firewallMs = max($firewallMs, (float) $event->getDuration());
		} elseif (str_starts_with((string) $name, 'GET ') && str_contains((string) $name, '/api/public/render/')) {
			$apiWaitMs = max($apiWaitMs, (float) $event->getDuration());
		} elseif (str_starts_with((string) $name, 'iikiti.')) {
			$iikitiSpans[(string) $name] = round((float) $event->getDuration(), 2);
		}
	}

	$dbCacheStats = $cache?->getStatistics()['cache.database'] ?? null;

	return [
		'token' => $token,
		'total_ms' => round((float) $time->getDuration(), 2),
		'init_ms' => round((float) $time->getInitTime(), 2),
		'db_queries' => $db ? (int) $db->getQueryCount() : 0,
		'db_ms' => $db ? round((float) $db->getTime() * 1000, 2) : 0.0,
		'http_requests' => $http ? (int) $http->getRequestCount() : 0,
		'api_wait_ms' => round($apiWaitMs, 2),
		'firewall_ms' => round($firewallMs, 2),
		'db_cache_hits' => is_array($dbCacheStats) ? (int) ($dbCacheStats['hits'] ?? 0) : 0,
		'db_cache_misses' => is_array($dbCacheStats) ? (int) ($dbCacheStats['misses'] ?? 0) : 0,
		'iikiti_spans' => $iikitiSpans,
	];
}

/**
 * @param list<float> $values
 */
function percentile(array $values, float $p): float
{
	if ([] === $values) {
		return 0.0;
	}
	sort($values);
	$index = (int) ceil(($p / 100.0) * count($values)) - 1;
	$index = max(0, min(count($values) - 1, $index));

	return round($values[$index], 2);
}

echo sprintf("=== iikiti Benchmark (%s, warm_runs=%d) ===\n\n", $origin, $warmRuns);

// 1. Warm steady-state
echo "--- Regime 1: Warm Steady-State ---\n";
printf(
	"%-16s %6s %8s %8s %8s %7s %7s %8s %9s %10s\n",
	'Endpoint',
	'Status',
	'p50 TTFB',
	'p95 TTFB',
	'Prof ms',
	'Init ms',
	'DB q',
	'DB ms',
	'FW ms',
	'DB$ H/M'
);
foreach ($endpoints as $path) {
	$url = $origin.$path;
	// Prime once before sampling
	fetchUrl($url);
	$ttfbs = [];
	$last = null;
	$lastProf = null;
	for ($i = 0; $i < $warmRuns; ++$i) {
		$res = fetchUrl($url);
		$ttfbs[] = $res['ttfb_ms'];
		$last = $res;
		$lastProf = readProfile($profilerDir, $res['token']);
	}
	printf(
		"%-16s %6d %7.2fms %7.2fms %7.2fms %6.2fms %7d %7.2fms %8.2fms %4d/%-4d (tok=%s)\n",
		$path,
		$last['status'] ?? 0,
		percentile($ttfbs, 50),
		percentile($ttfbs, 95),
		$lastProf['total_ms'] ?? 0.0,
		$lastProf['init_ms'] ?? 0.0,
		$lastProf['db_queries'] ?? 0,
		$lastProf['db_ms'] ?? 0.0,
		$lastProf['firewall_ms'] ?? 0.0,
		$lastProf['db_cache_hits'] ?? 0,
		$lastProf['db_cache_misses'] ?? 0,
		$last['token'] ?? 'none',
	);
	if (!empty($lastProf['iikiti_spans'])) {
		echo '    iikiti spans: ';
		$parts = [];
		foreach ($lastProf['iikiti_spans'] as $k => $v) {
			$parts[] = sprintf('%s=%.2fms', $k, $v);
		}
		echo implode(', ', $parts)."\n";
	}
}

if (!$skipCold) {
	echo "\n--- Regime 2: Periodic TTL-Expiry Simulation (cache:pool:clear cache.database) ---\n";
	exec('php '.escapeshellarg($projectDir.'/bin/console').' cache:pool:clear cache.database --no-interaction 2>&1');
	$res = fetchUrl($origin.'/');
	$prof = readProfile($profilerDir, $res['token']);
	printf(
		"GET / after cache.database clear: status=%d ttfb=%.2fms prof=%.2fms db=%dq (%.2fms) fw=%.2fms api=%.2fms tok=%s\n",
		$res['status'],
		$res['ttfb_ms'],
		$prof['total_ms'] ?? 0.0,
		$prof['db_queries'] ?? 0,
		$prof['db_ms'] ?? 0.0,
		$prof['firewall_ms'] ?? 0.0,
		$prof['api_wait_ms'] ?? 0.0,
		$res['token'] ?? 'none'
	);

	echo "\n--- Regime 3: Post-Deploy Cold (cache:clear) ---\n";
	exec('php '.escapeshellarg($projectDir.'/bin/console').' cache:clear --no-interaction 2>&1');
	$res = fetchUrl($origin.'/');
	$prof = readProfile($profilerDir, $res['token']);
	printf(
		"GET / after cache:clear:          status=%d ttfb=%.2fms prof=%.2fms db=%dq (%.2fms) fw=%.2fms api=%.2fms tok=%s\n",
		$res['status'],
		$res['ttfb_ms'],
		$prof['total_ms'] ?? 0.0,
		$prof['db_queries'] ?? 0,
		$prof['db_ms'] ?? 0.0,
		$prof['firewall_ms'] ?? 0.0,
		$prof['api_wait_ms'] ?? 0.0,
		$res['token'] ?? 'none'
	);
}
