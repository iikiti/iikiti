<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin;

use iikiti\CMS\Async\FiberHttpClient;
use iikiti\CMS\Async\FiberTaskRunner;
use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\Exception\PluginNotFoundException;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches plugin packages from the configured store and verifies their
 * integrity, authenticity and review state before they are installed.
 *
 * Only the iikiti store may be used on production servers. Third-party store
 * URLs are accepted in development/testing only and still route through the
 * iikiti store infrastructure for review and distribution.
 */
class PluginDownloader
{
	public const API_PREFIX = '/api/v1/plugins';

	public function __construct(
		private readonly HttpClientInterface $httpClient,
		private readonly PluginValidator $validator,
		#[Autowire('%kernel.project_dir%')]
		private readonly string $projectDir,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment,
		#[Autowire('%iikiti.plugin.store_url%')]
		private readonly string $storeUrl,
		#[Autowire('%iikiti.plugin.allow_non_approved%')]
		private readonly bool $allowNonApproved = false,
		#[Autowire('%iikiti.plugin.allow_third_party_updates%')]
		private readonly bool $allowThirdParty = false,
		#[Autowire('%iikiti.plugin.require_signature%')]
		private readonly bool $requireSignature = true,
		#[Autowire('%iikiti.plugin.store_public_key%')]
		private readonly string $storePublicKey = '',
		#[Autowire('%iikiti.plugin.store_timeout%')]
		private readonly int $timeout = 30,
		private readonly ?FiberTaskRunner $fiberTaskRunner = null,
		/** @var list<string> */
		#[Autowire('%iikiti.plugin.allowed_download_hosts%')]
		private readonly array $allowedDownloadHosts = [],
		private readonly bool $allowPrivateNetwork = false,
	) {
	}

	public function getStoreUrl(): string
	{
		return rtrim($this->storeUrl, '/');
	}

	/**
	 * Determine whether a store URL is the configured (trusted) store.
	 */
	public function isTrustedStore(?string $storeUrl): bool
	{
		if (null === $storeUrl) {
			return true;
		}

		return rtrim($storeUrl, '/') === $this->getStoreUrl();
	}

	/**
	 * Resolve the source for a store URL, refusing third-party sources on
	 * production and when not explicitly allowed.
	 *
	 * @throws SecurityViolationException
	 */
	public function resolveSource(?string $storeUrl): PluginSource
	{
		if ($this->isTrustedStore($storeUrl)) {
			return PluginSource::IikitiStore;
		}

		if (!$this->allowThirdParty) {
			throw new SecurityViolationException('Third-party plugin stores are disabled. Set PLUGIN_ALLOW_THIRD_PARTY_UPDATES=true in a non-production environment to enable them.');
		}

		if ($this->validator->isProduction($this->environment)) {
			throw new SecurityViolationException('Third-party plugin stores cannot be used on a production server.');
		}

		return PluginSource::ThirdParty;
	}

	/**
	 * Fetch a catalog page of plugins and themes from the configured store.
	 *
	 * @param array<string, scalar|null> $filters
	 *
	 * @return array{items: list<array<string, mixed>>, total: int, categories: list<string>}
	 *
	 * @throws PluginException
	 */
	public function fetchCatalog(array $filters = [], ?string $storeUrl = null): array
	{
		$source = $this->resolveSource($storeUrl);
		$baseUrl = $this->resolveBaseStoreUrl($storeUrl);

		$query = [];
		foreach (['q', 'kind', 'category', 'edition', 'sort', 'page', 'per_page'] as $key) {
			if (isset($filters[$key]) && '' !== trim((string) $filters[$key])) {
				$query[$key] = trim((string) $filters[$key]);
			}
		}

		$url = $baseUrl.self::API_PREFIX.([] !== $query ? '?'.http_build_query($query) : '');
		$client = $this->createOutboundHttpClient();

		try {
			$response = $client->request('GET', $url, [
				'timeout' => $this->timeout,
				'max_redirects' => 0,
				'headers' => ['Accept' => 'application/json'],
			]);

			$status = $response->getStatusCode();
			if ($status < 200 || $status >= 300) {
				throw new PluginException(sprintf('Plugin store catalog returned HTTP %d.', $status));
			}

			$data = $response->toArray(false);
		} catch (PluginException $exception) {
			throw $exception;
		} catch (\Throwable $exception) {
			throw new PluginException(sprintf('Could not reach the plugin store catalog: %s', $exception->getMessage()), 0, $exception);
		}

		$rawItems = is_array($data['items'] ?? null) ? $data['items'] : (array_is_list($data) ? $data : []);
		$items = [];
		foreach ($rawItems as $raw) {
			if (!is_array($raw) || !is_string($raw['slug'] ?? null) || '' === trim($raw['slug'])) {
				continue;
			}
			$items[] = $this->normalizeCatalogItem($raw, $source);
		}

		$categories = [];
		if (is_array($data['categories'] ?? null)) {
			foreach ($data['categories'] as $cat) {
				if (is_string($cat) && '' !== trim($cat)) {
					$categories[] = strtolower(trim($cat));
				}
			}
		}

		return [
			'items' => $items,
			'total' => is_int($data['total'] ?? null) ? $data['total'] : count($items),
			'categories' => array_values(array_unique($categories)),
		];
	}

	/**
	 * @param array<string, mixed> $raw
	 *
	 * @return array<string, mixed>
	 */
	private function normalizeCatalogItem(array $raw, PluginSource $source): array
	{
		$slug = trim($raw['slug']);
		$kind = in_array($raw['kind'] ?? null, [PluginManifest::KIND_PLUGIN, PluginManifest::KIND_THEME], true) ?
			$raw['kind'] :
			PluginManifest::KIND_PLUGIN;

		$tags = [];
		if (is_array($raw['tags'] ?? null)) {
			foreach ($raw['tags'] as $tag) {
				if (is_string($tag) && '' !== trim($tag)) {
					$tags[] = strtolower(trim($tag));
				}
			}
		}

		$screenshots = [];
		if (is_array($raw['screenshots'] ?? null)) {
			foreach ($raw['screenshots'] as $shot) {
				if (is_string($shot) && null !== ($safe = $this->sanitizeAssetUrl($shot))) {
					$screenshots[] = $safe;
				}
			}
		}

		$authors = [];
		if (is_array($raw['authors'] ?? null)) {
			foreach ($raw['authors'] as $author) {
				if (is_array($author)) {
					$authors[] = array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $author);
				}
			}
		}

		$primaryCategory = '';
		$rawPrimary = $raw['primary_category'] ?? ($raw['primaryCategory'] ?? null);
		if (is_string($rawPrimary)) {
			$normalizedPrimary = strtolower(trim($rawPrimary));
			if (
				'' !== $normalizedPrimary &&
				strlen($normalizedPrimary) <= PluginManifest::MAX_CATEGORY_LENGTH &&
				1 === preg_match(PluginManifest::HIERARCHICAL_CATEGORY_PATTERN, $normalizedPrimary)
			) {
				$primaryCategory = $normalizedPrimary;
			}
		}

		$secondaryCategories = [];
		$rawSecondary = $raw['secondary_categories'] ?? ($raw['secondaryCategories'] ?? null);
		if (is_array($rawSecondary)) {
			foreach ($rawSecondary as $entry) {
				if (!is_string($entry)) {
					continue;
				}
				$normalizedSecondary = strtolower(trim($entry));
				if (
					'' !== $normalizedSecondary &&
					$normalizedSecondary !== $primaryCategory &&
					strlen($normalizedSecondary) <= PluginManifest::MAX_CATEGORY_LENGTH &&
					1 === preg_match(PluginManifest::HIERARCHICAL_CATEGORY_PATTERN, $normalizedSecondary)
				) {
					$secondaryCategories[] = $normalizedSecondary;
				}
			}
			$secondaryCategories = array_slice(array_values(array_unique($secondaryCategories)), 0, PluginManifest::MAX_SECONDARY_CATEGORIES);
		}

		$rawCategory = is_string($raw['category'] ?? null) ? strtolower(trim($raw['category'])) : '';
		$category = '' !== $rawCategory &&
			strlen($rawCategory) <= PluginManifest::MAX_CATEGORY_LENGTH &&
			1 === preg_match(PluginManifest::HIERARCHICAL_CATEGORY_PATTERN, $rawCategory) ?
			$rawCategory :
			'';
		if ('' === $category && '' !== $primaryCategory) {
			$dotPos = strpos($primaryCategory, '.');
			$category = false === $dotPos ? $primaryCategory : substr($primaryCategory, 0, $dotPos);
		}

		return [
			'slug' => $slug,
			'name' => is_string($raw['name'] ?? null) && '' !== trim($raw['name']) ? trim($raw['name']) : $slug,
			'description' => is_string($raw['description'] ?? null) ? trim($raw['description']) : '',
			'kind' => $kind,
			'category' => $category,
			'primaryCategory' => $primaryCategory,
			'secondaryCategories' => $secondaryCategories,
			'tags' => array_values(array_unique($tags)),
			'latestVersion' => is_string($raw['latest_version'] ?? ($raw['version'] ?? null)) ?
				trim((string) ($raw['latest_version'] ?? $raw['version'])) :
				'0.0.0',
			'edition' => is_string($raw['edition'] ?? null) ? trim($raw['edition']) : PluginManifest::EDITION_STANDARD,
			'source' => $source->value,
			'state' => PluginState::fromStore(isset($raw['state']) ? (string) $raw['state'] : null)->value,
			'authors' => $authors,
			'license' => is_string($raw['license'] ?? null) ? trim($raw['license']) : '',
			'iconUrl' => is_string($raw['icon_url'] ?? null) ? $this->sanitizeAssetUrl($raw['icon_url']) : null,
			'screenshots' => $screenshots,
			'signedBy' => is_string($raw['signed_by'] ?? null) ? trim($raw['signed_by']) : null,
			'verifiedSignature' => false,
			'iikitiVersion' => is_string($raw['iikiti_version'] ?? null) ? trim($raw['iikiti_version']) : '',
			'scope' => is_string($raw['scope'] ?? null) ? trim($raw['scope']) : PluginManifest::SCOPE_SITE,
			'activationMode' => is_string($raw['activation_mode'] ?? null) ? trim($raw['activation_mode']) : PluginManifest::ACTIVATION_OPT_IN,
		];
	}

	private function sanitizeAssetUrl(string $url): ?string
	{
		$allowedSchemes = $this->validator->isProduction($this->environment) ? ['https'] : ['https', 'http'];

		return UriHelper::sanitizeWebUrl($url, allowedSchemes: $allowedSchemes, allowRootRelative: true, allowCredentials: false);
	}

	private function resolveBaseStoreUrl(?string $storeUrl): string
	{
		$baseUrl = null !== $storeUrl && '' !== trim($storeUrl) ? rtrim(trim($storeUrl), '/') : $this->getStoreUrl();
		$allowedSchemes = $this->validator->isProduction($this->environment) ? ['https'] : ['https', 'http'];
		if (null === UriHelper::parseAbsoluteAuthorityUrl($baseUrl, $allowedSchemes, allowCredentials: false, allowQuery: false, allowFragment: false)) {
			throw new SecurityViolationException(sprintf('Plugin store URL "%s" is not allowed.', $baseUrl));
		}

		return $baseUrl;
	}

	private function createOutboundHttpClient(): HttpClientInterface
	{
		return ($this->allowPrivateNetwork || $this->httpClient instanceof \Symfony\Component\HttpClient\MockHttpClient) ?
			$this->httpClient :
			new NoPrivateNetworkHttpClient($this->httpClient);
	}

	/**
	 * Fetch store metadata for a plugin version.
	 *
	 * @return array<string,mixed>
	 *
	 * @throws PluginNotFoundException
	 */
	public function fetchMetadata(string $slug, string $version, ?string $storeUrl = null): array
	{
		$url = $this->resolveBaseStoreUrl($storeUrl).self::API_PREFIX.'/'.rawurlencode($slug).'/'.rawurlencode($version).'/download';
		$client = $this->createOutboundHttpClient();

		try {
			$response = $client->request('GET', $url, [
				'timeout' => $this->timeout,
				'max_redirects' => 0,
				'headers' => ['Accept' => 'application/json'],
			]);

			if (404 === $response->getStatusCode()) {
				throw new PluginNotFoundException(sprintf('Plugin "%s" version "%s" was not found in the store.', $slug, $version));
			}

			if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
				throw new PluginException(sprintf('Store returned HTTP %d for plugin "%s".', $response->getStatusCode(), $slug));
			}

			$data = $response->toArray(false);
		} catch (PluginException $exception) {
			throw $exception;
		} catch (\Throwable $exception) {
			throw new PluginException(sprintf('Could not reach the plugin store: %s', $exception->getMessage()), 0, $exception);
		}

		if (!isset($data['download_url']) || !is_string($data['download_url'])) {
			throw new PluginException('Store response is missing a download_url.');
		}

		return $data;
	}

	/**
	 * Download, verify and return a plugin package ready for installation.
	 *
	 * @throws PluginException on network, integrity, authenticity or state failure
	 */
	public function download(string $slug, string $version, ?string $storeUrl = null): PluginPackage
	{
		if (1 !== preg_match(PluginManifest::SLUG_PATTERN, $slug)) {
			throw new SecurityViolationException(sprintf('Invalid plugin slug "%s".', $slug));
		}
		if (1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,63}$/D', $version) || str_contains($version, '..')) {
			throw new SecurityViolationException(sprintf('Invalid plugin version "%s".', $version));
		}

		$source = $this->resolveSource($storeUrl);
		$metadata = $this->fetchMetadata($slug, $version, $storeUrl);

		$state = PluginState::fromStore(isset($metadata['state']) ? (string) $metadata['state'] : null);
		$this->validator->enforceState($state, $this->allowNonApproved, $this->environment);

		$downloadUrl = (string) $metadata['download_url'];
		$filePath = $this->cachePath($slug, $version);

		$this->downloadFile($downloadUrl, $filePath);

		$checksum = isset($metadata['checksum']) ? (string) $metadata['checksum'] : null;
		$this->verifyChecksum($filePath, $checksum);

		$signature = isset($metadata['signature']) ? (string) $metadata['signature'] : null;
		$this->verifySignature($filePath, $signature);

		return new PluginPackage(
			slug: $slug,
			version: $version,
			filePath: $filePath,
			source: $source,
			state: $state,
			checksum: $checksum,
			signature: $signature,
			signedBy: isset($metadata['signed_by']) ? (string) $metadata['signed_by'] : null,
		);
	}

	/**
	 * Ask the store whether a newer version is available.
	 *
	 * @return array<string,mixed>|null null when already up to date
	 */
	public function checkForUpdate(string $slug, string $currentVersion, ?string $storeUrl = null): ?array
	{
		if (null !== $this->fiberTaskRunner) {
			$result = $this->checkForUpdates([$slug => $currentVersion], $storeUrl)[$slug] ?? null;
			if ($result instanceof PluginException) {
				throw $result;
			}

			return $result;
		}

		return $this->checkForUpdateSynchronously($slug, $currentVersion, $storeUrl);
	}

	/**
	 * Checks independent plugin versions concurrently while keeping package
	 * downloads and installation sequential.
	 *
	 * @param array<string,string> $currentVersions keyed by plugin slug
	 *
	 * @return array<string,array<string,mixed>|PluginException|null>
	 */
	public function checkForUpdates(array $currentVersions, ?string $storeUrl = null): array
	{
		if ([] === $currentVersions) {
			return [];
		}

		$this->resolveSource($storeUrl);
		if (null === $this->fiberTaskRunner) {
			$updates = [];
			foreach ($currentVersions as $slug => $currentVersion) {
				try {
					$updates[$slug] = $this->checkForUpdateSynchronously($slug, $currentVersion, $storeUrl);
				} catch (PluginException $exception) {
					$updates[$slug] = $exception;
				}
			}

			return $updates;
		}

		$baseUrl = $this->resolveBaseStoreUrl($storeUrl);
		$updates = [];
		foreach (array_chunk($currentVersions, 32, true) as $versionGroup) {
			$operations = [];
			foreach ($versionGroup as $slug => $currentVersion) {
				$url = $baseUrl.self::API_PREFIX.'/'.rawurlencode($slug).'/updates?current='.rawurlencode($currentVersion);
				$operations[$slug] = function (FiberHttpClient $http) use ($slug, $currentVersion, $url): array|PluginException|null {
					try {
						$response = $http->request('GET', $url, [
							'timeout' => $this->timeout,
							'max_redirects' => 0,
							'headers' => ['Accept' => 'application/json'],
						]);
						if (404 === $response->getStatusCode()) {
							return null;
						}
						if ($response->getStatusCode() >= 400) {
							throw new PluginException(sprintf('Store returned HTTP %d while checking for updates to "%s".', $response->getStatusCode(), $slug));
						}

						return $this->parseUpdateResponse($response->toArray(false), $currentVersion);
					} catch (PluginException $exception) {
						return $exception;
					} catch (\Throwable $exception) {
						return new PluginException(sprintf('Could not reach the plugin store: %s', $exception->getMessage()), 0, $exception);
					}
				};
			}

			$updates += $this->fiberTaskRunner->run($operations, (float) $this->timeout);
		}

		return $updates;
	}

	/** @return array<string,mixed>|null */
	private function checkForUpdateSynchronously(string $slug, string $currentVersion, ?string $storeUrl): ?array
	{
		$this->resolveSource($storeUrl);
		$url = $this->resolveBaseStoreUrl($storeUrl).self::API_PREFIX.'/'.rawurlencode($slug).'/updates?current='.rawurlencode($currentVersion);
		$client = $this->createOutboundHttpClient();
		try {
			$response = $client->request('GET', $url, [
				'timeout' => $this->timeout,
				'max_redirects' => 0,
				'headers' => ['Accept' => 'application/json'],
			]);
			if (404 === $response->getStatusCode()) {
				return null;
			}
			if ($response->getStatusCode() >= 400) {
				throw new PluginException(sprintf('Store returned HTTP %d while checking for updates to "%s".', $response->getStatusCode(), $slug));
			}

			return $this->parseUpdateResponse($response->toArray(false), $currentVersion);
		} catch (PluginException $exception) {
			throw $exception;
		} catch (\Throwable $exception) {
			throw new PluginException(sprintf('Could not reach the plugin store: %s', $exception->getMessage()), 0, $exception);
		}
	}

	/** @param array<string,mixed> $data
	 * @return array<string,mixed>|null
	 */
	private function parseUpdateResponse(array $data, string $currentVersion): ?array
	{
		if (!isset($data['version']) || (string) $data['version'] === $currentVersion) {
			return null;
		}

		return $data;
	}

	private function cachePath(string $slug, string $version): string
	{
		if (1 !== preg_match(PluginManifest::SLUG_PATTERN, $slug)) {
			throw new SecurityViolationException(sprintf('Invalid plugin slug "%s".', $slug));
		}
		if (1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,63}$/D', $version) || str_contains($version, '..')) {
			throw new SecurityViolationException(sprintf('Invalid plugin version "%s".', $version));
		}
		$dir = $this->projectDir.'/'.PluginLoader::CACHE_DIR;
		if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
			throw new PluginException(sprintf('Could not create plugin cache directory "%s".', $dir));
		}

		return $dir.'/pkg-'.$slug.'-'.bin2hex(random_bytes(8)).'.zip';
	}

	private function downloadFile(string $url, string $targetPath): void
	{
		$client = ($this->allowPrivateNetwork || $this->httpClient instanceof \Symfony\Component\HttpClient\MockHttpClient) ?
			$this->httpClient :
			new NoPrivateNetworkHttpClient($this->httpClient);
		$currentUrl = $url;
		$maxRedirects = 3;

		try {
			$contents = null;
			for ($hop = 0; $hop <= $maxRedirects; ++$hop) {
				$this->assertAllowedDownloadUrl($currentUrl);
				$response = $client->request('GET', $currentUrl, [
					'timeout' => $this->timeout,
					'max_redirects' => 0,
				]);
				$statusCode = $response->getStatusCode();
				if (in_array($statusCode, [301, 302, 303, 307, 308], true)) {
					if ($hop === $maxRedirects) {
						throw new SecurityViolationException('Plugin download exceeded maximum redirect hops.');
					}
					$headers = $response->getHeaders(false);
					$location = $headers['location'][0] ?? null;
					if (!is_string($location) || '' === trim($location)) {
						throw new SecurityViolationException('Plugin download redirect is missing a Location header.');
					}
					$currentUrl = $this->resolveRedirectUrl($currentUrl, $location);
					continue;
				}
				if ($statusCode >= 400) {
					throw new PluginException(sprintf('Could not download plugin package: HTTP %d.', $statusCode));
				}
				$contents = $response->getContent();
				break;
			}
			if (null === $contents) {
				throw new PluginException('Could not download plugin package.');
			}
		} catch (PluginException $exception) {
			throw $exception;
		} catch (\Throwable $exception) {
			throw new PluginException(sprintf('Could not download plugin package: %s', $exception->getMessage()), 0, $exception);
		}

		$tmpFile = $targetPath.'.tmp.'.bin2hex(random_bytes(4));
		if (false === file_put_contents($tmpFile, $contents) || !@rename($tmpFile, $targetPath)) {
			@unlink($tmpFile);

			throw new PluginException(sprintf('Could not write plugin package to "%s".', $targetPath));
		}
	}

	private function assertAllowedDownloadUrl(string $url): void
	{
		$allowedSchemes = $this->validator->isProduction($this->environment) ? ['https'] : ['https', 'http'];
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($url, $allowedSchemes, allowCredentials: false);
		if (null === $parsed) {
			throw new SecurityViolationException(sprintf('Plugin download URL "%s" is not allowed.', $url));
		}

		$host = strtolower((string) $parsed->getAsciiHost());
		$allowedHosts = $this->resolvedAllowedDownloadHosts();
		if (!in_array($host, $allowedHosts, true)) {
			throw new SecurityViolationException(sprintf('Plugin download host "%s" is not in the allowed download hosts list.', $host));
		}
	}

	/** @return list<string> */
	private function resolvedAllowedDownloadHosts(): array
	{
		$hosts = [];
		$storeParsed = UriHelper::parseAbsoluteAuthorityUrl($this->getStoreUrl(), ['https', 'http'], allowCredentials: false);
		if (null !== $storeParsed) {
			$storeHost = strtolower((string) $storeParsed->getAsciiHost());
			if ('' !== $storeHost) {
				$hosts[] = $storeHost;
			}
		}
		foreach ($this->allowedDownloadHosts as $host) {
			$normalized = strtolower(trim($host));
			if ('' !== $normalized) {
				$hosts[] = $normalized;
			}
		}

		return array_values(array_unique($hosts));
	}

	private function resolveRedirectUrl(string $baseUrl, string $location): string
	{
		if (1 === preg_match('#^https?://#i', $location)) {
			return $location;
		}
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($baseUrl, ['https', 'http'], allowCredentials: false);
		if (null === $parsed) {
			throw new SecurityViolationException('Invalid base URL for plugin download redirect.');
		}
		$port = $parsed->getPort();
		$origin = $parsed->getScheme().'://'.(string) $parsed->getAsciiHost().(null !== $port ? ':'.$port : '');
		if (str_starts_with($location, '/')) {
			return $origin.$location;
		}

		return $origin.'/'.ltrim($location, '/');
	}

	/**
	 * Verify a "sha256:<hex>" or bare hex checksum.
	 *
	 * @throws SecurityViolationException
	 */
	private function verifyChecksum(string $filePath, ?string $checksum): void
	{
		if (null === $checksum || '' === $checksum) {
			return;
		}

		[$algorithm, $expected] = str_contains($checksum, ':') ?
			explode(':', $checksum, 2) :
			['sha256', $checksum];

		$algorithm = strtolower(trim($algorithm));
		if (!in_array($algorithm, ['sha256', 'sha384', 'sha512'], true)) {
			@unlink($filePath);

			throw new SecurityViolationException(sprintf('Store returned an unsupported checksum algorithm "%s".', $algorithm));
		}

		$actual = hash_file($algorithm, $filePath);
		if (false === $actual || !hash_equals(strtolower($expected), strtolower($actual))) {
			@unlink($filePath);

			throw new SecurityViolationException(sprintf('Checksum mismatch for plugin package. Expected %s, got %s.', $expected, (string) $actual));
		}
	}

	/**
	 * Verify an Ed25519 signature over the raw package bytes.
	 *
	 * @throws SecurityViolationException
	 */
	private function verifySignature(string $filePath, ?string $signature): void
	{
		$hasSignature = null !== $signature && '' !== $signature;

		if (!$hasSignature) {
			if ($this->requireSignature) {
				@unlink($filePath);

				throw new SecurityViolationException('Plugin package is not signed and signatures are required.');
			}

			return;
		}

		if ('' === $this->storePublicKey) {
			@unlink($filePath);

			throw new SecurityViolationException('Plugin package is signed but no store public key is configured (PLUGIN_STORE_PUBLIC_KEY).');
		}

		if (!function_exists('sodium_crypto_sign_verify_detached')) {
			@unlink($filePath);

			throw new SecurityViolationException('The sodium extension is required to verify plugin signatures.');
		}

		$publicKey = base64_decode($this->storePublicKey, true);
		$decodedSignature = base64_decode($signature, true);
		$message = file_get_contents($filePath);

		if (false === $publicKey || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen($publicKey) ||
			false === $decodedSignature || SODIUM_CRYPTO_SIGN_BYTES !== strlen($decodedSignature) ||
			false === $message
		) {
			@unlink($filePath);

			throw new SecurityViolationException('Plugin signature or public key is malformed.');
		}

		if (!sodium_crypto_sign_verify_detached($decodedSignature, $message, $publicKey)) {
			@unlink($filePath);

			throw new SecurityViolationException('Plugin signature verification failed.');
		}
	}
}
