<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\DynamicVariable;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableDefinition;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableProviderInterface;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolutionResult;
use iikiti\Extension\BusinessLocations\Admin\BusinessLocationsAdminExtension;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\BusinessLocations\Repository\BusinessLocationRepository;

/**
 * Provides `{{location.*}}` dynamic variables for local business locations.
 */
final readonly class LocationDynamicVariableProvider implements DynamicVariableProviderInterface
{
	public function __construct(
		private BusinessLocationRepository $locations,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function getNamespace(): string
	{
		return 'location';
	}

	public function definitionsForSite(?Site $site): array
	{
		if (null !== $site && null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(BusinessLocationsAdminExtension::PLUGIN_SLUG, $site)) {
			return [];
		}
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		$all = $siteId > 0 ? $this->locations->findForSite($siteId) : [];

		$primary = $all[0] ?? null;
		foreach ($all as $candidate) {
			if ($candidate->isPrimary()) {
				$primary = $candidate;
				break;
			}
		}

		$defs = $this->definitionsForPrefix('primary', 'Primary Location', $primary);
		foreach ($all as $loc) {
			$slug = $loc->getSlug();
			if ('' === $slug) {
				continue;
			}
			foreach ($this->definitionsForPrefix($slug, 'Location: '.$loc->getLocationName(), $loc) as $def) {
				$defs[] = $def;
			}
		}

		return $defs;
	}

	public function resolveBatch(array $requests, ?Site $site): DynamicVariableResolutionResult
	{
		if (null !== $site && null !== $this->activationChecker && !$this->activationChecker->isActiveForSite(BusinessLocationsAdminExtension::PLUGIN_SLUG, $site)) {
			return new DynamicVariableResolutionResult();
		}
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		if ($siteId < 1 || [] === $requests) {
			return new DynamicVariableResolutionResult();
		}

		$all = $this->locations->findForSite($siteId);
		if ([] === $all) {
			return new DynamicVariableResolutionResult();
		}

		$primary = $all[0];
		$bySlug = [];
		foreach ($all as $loc) {
			if ($loc->isPrimary()) {
				$primary = $loc;
			}
			$bySlug[strtolower($loc->getSlug())] = $loc;
		}

		$values = [];
		$htmlTokens = [];
		foreach ($requests as $req) {
			$parts = explode('.', $req['key'], 2);
			if (2 !== count($parts)) {
				continue;
			}
			[$target, $field] = $parts;
			$loc = 'primary' === $target ? $primary : ($bySlug[strtolower($target)] ?? null);
			if (null === $loc) {
				continue;
			}
			[$val, $isHtml] = $this->extractFieldValue($loc, $field, $req['format']);
			if (null !== $val) {
				$values[$req['token']] = $val;
				if ($isHtml) {
					$htmlTokens[$req['token']] = true;
				}
			}
		}

		return new DynamicVariableResolutionResult($values, $htmlTokens, ['site:'.$siteId.':locations']);
	}

	/** @return list<DynamicVariableDefinition> */
	private function definitionsForPrefix(string $prefix, string $group, ?BusinessLocation $loc): array
	{
		$defs = [
			new DynamicVariableDefinition('location', $prefix.'.name', 'Location Name', $group, 'Location display name', ['plain', 'microdata'], $loc?->getLocationName() ?? ''),
			new DynamicVariableDefinition('location', $prefix.'.phone', 'Location Phone', $group, 'Location phone number', ['plain', 'tel', 'microdata'], $loc?->getPrimaryPhone() ?? ''),
			new DynamicVariableDefinition('location', $prefix.'.email', 'Location Email', $group, 'Location email address', ['plain', 'mailto', 'microdata'], $loc?->getPrimaryEmail() ?? ''),
			new DynamicVariableDefinition('location', $prefix.'.address', 'Location Address', $group, 'Formatted location address', ['plain', 'address_inline', 'address_multiline', 'microdata']),
			new DynamicVariableDefinition('location', $prefix.'.website', 'Location Website', $group, 'Location URL', ['plain'], $loc?->getWebsiteUrl() ?? ''),
		];

		if (null !== $loc) {
			foreach ($loc->getCustomFields() as $cf) {
				$defs[] = new DynamicVariableDefinition('location', $prefix.'.custom.'.$cf['key'], $cf['label'], $group, 'Custom location field', ['plain'], $cf['value']);
			}
		}

		return $defs;
	}

	/** @return array{0: ?string, 1: bool} */
	private function extractFieldValue(BusinessLocation $loc, string $field, ?string $format): array
	{
		$fmt = null !== $format ? strtolower(trim($format)) : 'plain';
		if (str_starts_with($field, 'custom.')) {
			$customKey = substr($field, 7);
			foreach ($loc->getCustomFields() as $cf) {
				if ($cf['key'] === $customKey) {
					return [$cf['value'], false];
				}
			}

			return [null, false];
		}

		return match ($field) {
			'name' => 'microdata' === $fmt ?
				['<span itemprop="name">'.htmlspecialchars($loc->getLocationName(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</span>', true] :
				[$loc->getLocationName(), false],
			'website' => [$loc->getWebsiteUrl(), false],
			'phone' => BusinessLocationDynamicVariableProvider::formatPhone($loc->getPrimaryPhone(), $fmt),
			'email' => BusinessLocationDynamicVariableProvider::formatEmail($loc->getPrimaryEmail(), $fmt),
			'address' => BusinessLocationDynamicVariableProvider::formatAddress($loc->getAddress(), $fmt),
			default => [null, false],
		};
	}
}
