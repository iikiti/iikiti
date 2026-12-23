<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Resolver;

use iikiti\CMS\Geo\EuCountryList;
use iikiti\CMS\Geo\GeoLocation;
use iikiti\CMS\Profiler\ProfilerTimer;
use MaxMind\Db\Reader;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Local MaxMind GeoLite2 / GeoIP2 `.mmdb` reader with strict post-realpath
 * path validation, base-directory confinement for admin-supplied paths,
 * private-IP bypass, lazy reader opening, and fail-closed error handling.
 */
final class MaxMindMmdbGeoProvider implements ResetInterface
{
	private ?Reader $reader = null;
	private ?string $openedPath = null;
	private bool $openFailed = false;
	private bool $loggedFailure = false;

	public function __construct(
		private readonly GeoAppSettings $settings,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?ProfilerTimer $profilerTimer = null,
		#[Autowire('%kernel.project_dir%/var/geoip')]
		private readonly string $mmdbBaseDir = '',
	) {
	}

	public function __destruct()
	{
		$this->closeReader();
	}

	public function resolveIp(string $ip): GeoLocation
	{
		$ip = trim($ip);
		if ('' === $ip) {
			return GeoLocation::empty();
		}

		// Skip private, loopback, reserved, and malformed IPs before touching disk.
		if (false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return GeoLocation::empty();
		}

		$reader = $this->getReader();
		if (null === $reader) {
			return GeoLocation::empty();
		}

		$lookup = function () use ($reader, $ip): GeoLocation {
			try {
				$record = $reader->get($ip);
			} catch (\Throwable $exception) {
				$this->logOnce('GeoIP MMDB lookup failed: '.$exception->getMessage());

				return GeoLocation::empty();
			}

			if (!is_array($record)) {
				return GeoLocation::empty();
			}

			$country = $this->extractNestedString($record, ['country', 'iso_code']);
			if (null === $country) {
				$country = $this->extractNestedString($record, ['registered_country', 'iso_code']);
			}
			if (null === $country || 1 !== preg_match('/^[A-Z]{2}$/D', strtoupper($country))) {
				return GeoLocation::empty();
			}
			$country = strtoupper($country);

			$region = null;
			if (isset($record['subdivisions']) && is_array($record['subdivisions']) && isset($record['subdivisions'][0]) && is_array($record['subdivisions'][0])) {
				$rawRegion = $record['subdivisions'][0]['iso_code'] ?? null;
				if (is_string($rawRegion)) {
					$candidate = strtoupper(trim($rawRegion));
					if (1 === preg_match('/^[A-Z0-9-]{1,10}$/D', $candidate)) {
						$region = $candidate;
					}
				}
			}

			$continent = $this->extractNestedString($record, ['continent', 'code']);
			$continent = null !== $continent ? strtoupper($continent) : EuCountryList::countryToContinent($country);

			$isEuFlag = $record['country']['is_in_european_union'] ?? null;
			$isEu = is_bool($isEuFlag) ? $isEuFlag : EuCountryList::isEu($country);

			return new GeoLocation(
				country: $country,
				region: $region,
				continent: $continent,
				isEu: $isEu,
				source: 'mmdb',
			);
		};

		if (null !== $this->profilerTimer) {
			return $this->profilerTimer->measure('iikiti.geo.mmdb_lookup', $lookup, 'geo');
		}

		return $lookup();
	}

	/**
	 * @return array{configured: bool, readable: bool, path: ?string, databaseType: ?string, buildEpoch: ?int, ipVersion: ?int, error: ?string}
	 */
	public function getDatabaseStatus(?string $overridePath = null): array
	{
		$configuredPath = $overridePath ?? $this->settings->getMmdbPath();
		$enforceBaseDir = null !== $overridePath || !$this->settings->isMmdbFromEnv();
		if (null === $configuredPath || '' === trim($configuredPath)) {
			return [
				'configured' => false,
				'readable' => false,
				'path' => null,
				'databaseType' => null,
				'buildEpoch' => null,
				'ipVersion' => null,
				'error' => null,
			];
		}

		$resolved = $this->validateMmdbPath($configuredPath, $enforceBaseDir);
		if (null === $resolved) {
			return [
				'configured' => true,
				'readable' => false,
				'path' => basename($configuredPath),
				'databaseType' => null,
				'buildEpoch' => null,
				'ipVersion' => null,
				'error' => 'Invalid, missing, or unreadable .mmdb file path.',
			];
		}

		$reader = null;
		try {
			$reader = new Reader($resolved);
			$meta = $reader->metadata();

			return [
				'configured' => true,
				'readable' => true,
				'path' => basename($resolved),
				'databaseType' => $meta->databaseType,
				'buildEpoch' => (int) $meta->buildEpoch,
				'ipVersion' => $meta->ipVersion,
				'error' => null,
			];
		} catch (\Throwable $exception) {
			$this->logger?->warning('GeoIP MMDB status check failed.', ['error' => $exception->getMessage()]);

			return [
				'configured' => true,
				'readable' => false,
				'path' => basename($resolved),
				'databaseType' => null,
				'buildEpoch' => null,
				'ipVersion' => null,
				'error' => 'Unable to read GeoIP database.',
			];
		} finally {
			if (null !== $reader) {
				try {
					$reader->close();
				} catch (\Throwable) {
				}
			}
		}
	}

	/**
	 * Validates an MMDB path AFTER resolving symlinks via `realpath()`.
	 *
	 * When `$enforceBaseDir` is true (admin UI / HTTP-configured paths), the
	 * resolved file must reside strictly inside `$mmdbBaseDir` (`var/geoip/`).
	 */
	public function validateMmdbPath(string $path, bool $enforceBaseDir = false): ?string
	{
		$trimmed = trim($path);
		if ('' === $trimmed || str_contains($trimmed, '://') || str_contains($trimmed, "\0")) {
			return null;
		}
		$real = realpath($trimmed);
		if (false === $real || !is_file($real) || !is_readable($real)) {
			return null;
		}
		if (!str_ends_with(strtolower($real), '.mmdb')) {
			return null;
		}
		if ($enforceBaseDir) {
			$base = '' !== $this->mmdbBaseDir ? realpath($this->mmdbBaseDir) : false;
			if (false === $base || !str_starts_with($real, rtrim($base, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
				return null;
			}
		}

		return $real;
	}

	public function reset(): void
	{
		$this->closeReader();
		$this->openFailed = false;
		$this->loggedFailure = false;
	}

	private function getReader(): ?Reader
	{
		$configuredPath = $this->settings->getMmdbPath();
		if (null === $configuredPath || '' === trim($configuredPath)) {
			return null;
		}

		if (null !== $this->reader && $this->openedPath === $configuredPath) {
			return $this->reader;
		}
		if ($this->openFailed && $this->openedPath === $configuredPath) {
			return null;
		}

		$this->closeReader();
		$this->openedPath = $configuredPath;

		$resolved = $this->validateMmdbPath($configuredPath, enforceBaseDir: !$this->settings->isMmdbFromEnv());
		if (null === $resolved) {
			$this->openFailed = true;
			$this->logOnce('Configured GeoIP MMDB path is invalid or unreadable.');

			return null;
		}

		try {
			$this->reader = new Reader($resolved);
			$this->openFailed = false;

			return $this->reader;
		} catch (\Throwable $exception) {
			$this->openFailed = true;
			$this->logOnce('Failed to open GeoIP MMDB database: '.$exception->getMessage());

			return null;
		}
	}

	private function closeReader(): void
	{
		if (null !== $this->reader) {
			try {
				$this->reader->close();
			} catch (\Throwable) {
			}
			$this->reader = null;
		}
		$this->openedPath = null;
	}

	/**
	 * @param array<mixed> $data
	 * @param list<string> $path
	 */
	private function extractNestedString(array $data, array $path): ?string
	{
		$cursor = $data;
		foreach ($path as $segment) {
			if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
				return null;
			}
			$cursor = $cursor[$segment];
		}

		return is_string($cursor) && '' !== trim($cursor) ? trim($cursor) : null;
	}

	private function logOnce(string $message): void
	{
		if ($this->loggedFailure) {
			return;
		}
		$this->loggedFailure = true;
		$this->logger?->warning($message);
	}
}
