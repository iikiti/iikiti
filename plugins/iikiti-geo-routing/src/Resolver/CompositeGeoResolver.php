<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Resolver;

use iikiti\CMS\Geo\EuCountryList;
use iikiti\CMS\Geo\GeoLocation;
use iikiti\CMS\Geo\GeoResolverInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\GeoRouting\GeoRoutingBundle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Composite privacy-safe geo resolver combining trusted CDN headers and local
 * MaxMind GeoLite2 (.mmdb) lookups with per-request memoization.
 */
final class CompositeGeoResolver implements GeoResolverInterface, ResetInterface
{
	public const string REQUEST_ATTRIBUTE = '_iikiti_geo_location';
	private const int MAX_IP_CACHE = 64;

	/** @var array<string, GeoLocation> */
	private array $ipCache = [];

	public function __construct(
		private readonly GeoAppSettings $settings,
		private readonly TrustedHeaderGeoProvider $headerProvider,
		private readonly MaxMindMmdbGeoProvider $mmdbProvider,
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function resolve(Request $request): GeoLocation
	{
		$cached = $request->attributes->get(self::REQUEST_ATTRIBUTE);
		if ($cached instanceof GeoLocation) {
			return $cached;
		}

		if (!$this->isPluginActive()) {
			return GeoLocation::empty();
		}

		$geo = $this->resolveWithHeaders(
			$request->getClientIp() ?? '',
			static fn (string $name): ?string => $request->headers->get($name),
			$request->isFromTrustedProxy(),
		);
		$request->attributes->set(self::REQUEST_ATTRIBUTE, $geo);

		return $geo;
	}

	public function resolveIp(string $ip): GeoLocation
	{
		if (!$this->isPluginActive()) {
			return GeoLocation::empty();
		}

		return $this->resolveIpInternal($ip);
	}

	/**
	 * Resolves geo context using both an explicit header getter and client IP,
	 * strictly honoring `$fromTrustedProxy`. Used by FirewallGeoCondition and
	 * the Admin simulator without needing a global Request object.
	 *
	 * @param callable(string): ?string $headerGetter
	 */
	public function resolveWithHeaders(string $clientIp, callable $headerGetter, bool $fromTrustedProxy, bool $bypassActivationCheck = false): GeoLocation
	{
		if (!$bypassActivationCheck && !$this->isPluginActive()) {
			return GeoLocation::empty();
		}

		$order = $this->settings->getProviderOrder();
		$geo = match ($order) {
			GeoAppSettings::ORDER_HEADERS_ONLY => $this->headerProvider->resolveFromValues($headerGetter, $fromTrustedProxy),
			GeoAppSettings::ORDER_MMDB_ONLY => $this->resolveIpInternal($clientIp),
			GeoAppSettings::ORDER_MMDB_FIRST => $this->firstNonEmpty(
				fn (): GeoLocation => $this->resolveIpInternal($clientIp),
				fn (): GeoLocation => $this->headerProvider->resolveFromValues($headerGetter, $fromTrustedProxy),
			),
			default => $this->firstNonEmpty(
				fn (): GeoLocation => $this->headerProvider->resolveFromValues($headerGetter, $fromTrustedProxy),
				fn (): GeoLocation => $this->resolveIpInternal($clientIp),
			),
		};

		if (!$geo->isEmpty()) {
			return $geo;
		}

		$defaultCountry = $this->settings->getDefaultCountry();
		if (null !== $defaultCountry && 1 === preg_match('/^[A-Z]{2}$/D', $defaultCountry)) {
			return new GeoLocation(
				country: $defaultCountry,
				region: $this->settings->getDefaultRegion(),
				continent: EuCountryList::countryToContinent($defaultCountry),
				isEu: EuCountryList::isEu($defaultCountry),
				source: 'env',
			);
		}

		return GeoLocation::empty();
	}

	public function reset(): void
	{
		$this->ipCache = [];
		$this->mmdbProvider->reset();
		$this->settings->reset();
	}

	private function resolveIpInternal(string $ip): GeoLocation
	{
		$key = trim($ip);
		if ('' === $key) {
			return GeoLocation::empty();
		}
		if (isset($this->ipCache[$key])) {
			return $this->ipCache[$key];
		}

		$geo = $this->mmdbProvider->resolveIp($key);
		if (count($this->ipCache) >= self::MAX_IP_CACHE) {
			array_shift($this->ipCache);
		}
		$this->ipCache[$key] = $geo;

		return $geo;
	}

	/**
	 * @param callable(): GeoLocation $primary
	 * @param callable(): GeoLocation $secondary
	 */
	private function firstNonEmpty(callable $primary, callable $secondary): GeoLocation
	{
		$first = $primary();
		if (!$first->isEmpty()) {
			return $first;
		}

		return $secondary();
	}

	public function isPluginActive(): bool
	{
		if (null === $this->activationChecker) {
			return true;
		}

		if (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$site = SiteRegistry::getCurrent();

			return $this->activationChecker->isActiveForSite(GeoRoutingBundle::PLUGIN_SLUG, $site);
		}

		return $this->activationChecker->isActiveForApplication(GeoRoutingBundle::PLUGIN_SLUG);
	}
}
