<?php

declare(strict_types=1);

namespace iikiti\Extension\GeoRouting\Firewall;

use iikiti\CMS\Security\Firewall\FirewallConditionIndexInterface;
use iikiti\CMS\Security\Firewall\FirewallConditionInterface;
use iikiti\CMS\Security\Firewall\FirewallRequestContext;
use iikiti\Extension\GeoRouting\Resolver\CompositeGeoResolver;

/**
 * Request Firewall condition `geo.match` matching visitor country, region
 * (`CC-RR`), continent, or EU membership using trusted CDN headers and/or
 * local MaxMind GeoLite2 lookups.
 *
 * Defaults `matchUnknown` to `false` so unresolved visitors do not trigger
 * accidental lockouts even when `negate: true`.
 */
final class FirewallGeoCondition implements FirewallConditionInterface, FirewallConditionIndexInterface
{
	private const int MAX_VALUES = 256;

	/** @var list<string> */
	private const array VALID_CONTINENTS = ['AF', 'AN', 'AS', 'EU', 'NA', 'OC', 'SA'];

	public function __construct(
		private readonly CompositeGeoResolver $geoResolver,
	) {
	}

	public function getName(): string
	{
		return 'geo.match';
	}

	public function validateOptions(array $options): void
	{
		$allowed = ['countries', 'regions', 'continents', 'isEu', 'negate', 'matchUnknown'];
		if ([] !== array_diff(array_keys($options), $allowed)) {
			throw new \InvalidArgumentException('Firewall geo.match contains unsupported options.');
		}

		$hasCriterion = false;
		if (isset($options['countries'])) {
			$this->normalizeCodeList($options['countries'], '/^[A-Z]{2}$/D', 'countries');
			$hasCriterion = true;
		}
		if (isset($options['regions'])) {
			$this->normalizeCodeList($options['regions'], '/^[A-Z]{2}-[A-Z0-9-]{1,10}$/D', 'regions');
			$hasCriterion = true;
		}
		if (isset($options['continents'])) {
			$continents = $this->normalizeCodeList($options['continents'], '/^[A-Z]{2}$/D', 'continents');
			foreach ($continents as $c) {
				if (!in_array($c, self::VALID_CONTINENTS, true)) {
					throw new \InvalidArgumentException(sprintf('Firewall geo.match invalid continent "%s".', $c));
				}
			}
			$hasCriterion = true;
		}
		if (isset($options['isEu'])) {
			if (!is_bool($options['isEu'])) {
				throw new \InvalidArgumentException('Firewall geo.match isEu must be a boolean.');
			}
			$hasCriterion = true;
		}
		if (isset($options['negate']) && !is_bool($options['negate'])) {
			throw new \InvalidArgumentException('Firewall geo.match negate must be a boolean.');
		}
		if (isset($options['matchUnknown']) && !is_bool($options['matchUnknown'])) {
			throw new \InvalidArgumentException('Firewall geo.match matchUnknown must be a boolean.');
		}

		if (!$hasCriterion) {
			throw new \InvalidArgumentException('Firewall geo.match requires at least one of countries, regions, continents, or isEu.');
		}
	}

	public function getRequestIndexKeys(array $options): array
	{
		// Only index on 'ip' (always present on FirewallRequestContext) so header-based
		// matches are never skipped when a particular header name is absent.
		return [FirewallRequestContext::indexKey('ip')];
	}

	public function couldMatchRequest(array $options, FirewallRequestContext $context): bool
	{
		return $context->hasValues('ip') || ($context->fromTrustedProxy && $context->hasValues('header'));
	}

	/** @param array<string, mixed> $options */
	public function matches(array $options, FirewallRequestContext $context): bool
	{
		$context->assertWithinBudget();

		if (!$this->geoResolver->isPluginActive()) {
			return false;
		}

		$geo = $this->geoResolver->resolveWithHeaders(
			$context->clientIp,
			static fn (string $name): ?string => $context->getValues('header', $name)[0] ?? null,
			$context->fromTrustedProxy,
		);

		$matchUnknown = (bool) ($options['matchUnknown'] ?? false);
		if ($geo->isEmpty()) {
			return $matchUnknown;
		}

		$matched = false;
		if (isset($options['countries'])) {
			$countries = $this->normalizeCodeList($options['countries'], '/^[A-Z]{2}$/D', 'countries');
			if (in_array(strtoupper((string) $geo->country), $countries, true)) {
				$matched = true;
			}
		}
		if (!$matched && isset($options['regions'])) {
			$regions = $this->normalizeCodeList($options['regions'], '/^[A-Z]{2}-[A-Z0-9-]{1,10}$/D', 'regions');
			$regionKey = $geo->getRegionKey();
			if (null !== $regionKey && in_array($regionKey, $regions, true)) {
				$matched = true;
			}
		}
		if (!$matched && isset($options['continents'])) {
			$continents = $this->normalizeCodeList($options['continents'], '/^[A-Z]{2}$/D', 'continents');
			if (null !== $geo->continent && in_array(strtoupper($geo->continent), $continents, true)) {
				$matched = true;
			}
		}
		if (!$matched && isset($options['isEu']) && $geo->isEu === (bool) $options['isEu']) {
			$matched = true;
		}

		return (bool) ($options['negate'] ?? false) ? !$matched : $matched;
	}

	/**
	 * @return list<string>
	 */
	private function normalizeCodeList(mixed $value, string $pattern, string $optionName): array
	{
		if (!is_array($value) || !array_is_list($value) || [] === $value || count($value) > self::MAX_VALUES) {
			throw new \InvalidArgumentException(sprintf('Firewall geo.match %s must be a non-empty list of up to %d strings.', $optionName, self::MAX_VALUES));
		}
		$out = [];
		foreach ($value as $entry) {
			if (!is_string($entry)) {
				throw new \InvalidArgumentException(sprintf('Firewall geo.match %s entries must be strings.', $optionName));
			}
			$code = strtoupper(trim($entry));
			if (1 !== preg_match($pattern, $code)) {
				throw new \InvalidArgumentException(sprintf('Firewall geo.match %s contains invalid code "%s".', $optionName, $code));
			}
			$out[] = $code;
		}

		return $out;
	}
}
