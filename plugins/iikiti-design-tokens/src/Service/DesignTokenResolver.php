<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\SiteGroup;
use iikiti\CMS\Repository\Object\SiteGroupRepository;
use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;
use iikiti\Extension\DesignTokens\Model\DesignTokenDefaults;
use iikiti\Extension\DesignTokens\Model\ResolvedDesignTokens;
use iikiti\Extension\DesignTokens\Repository\DesignTokenSetRepository;

/**
 * Resolves effective design tokens for a Site using deterministic inheritance:
 * Defaults -> SiteGroup(s) (priority ASC, id ASC) -> Site overrides.
 */
final readonly class DesignTokenResolver
{
	private const string PALETTE_REF_PATTERN = '/^\{palette\.([a-z][a-z0-9-]{0,31})\.(50|[1-9]00|950)\}$/';

	public function __construct(
		private DesignTokenSetRepository $tokenSets,
		private SiteGroupRepository $siteGroups,
	) {
	}

	/**
	 * Resolves the effective token set for a Site, optionally substituting an
	 * unsaved draft override for a specific scope (used for live previews and
	 * pre-save WCAG enforcement).
	 *
	 * @param array{
	 *     scopeType: string,
	 *     scopeId: int,
	 *     name?: string,
	 *     priority?: int,
	 *     active?: bool,
	 *     enforceWcagAa?: bool,
	 *     tokens: array<string, mixed>,
	 *     fontFaces?: list<array<string, mixed>>
	 * }|null $draftOverride
	 */
	public function resolveForSite(Site $site, ?array $draftOverride = null, bool $strictPaletteRefs = true): ResolvedDesignTokens
	{
		$siteId = (int) ($site->getId() ?? 0);
		$allSets = $this->tokenSets->findAllActive();

		if ([] === $allSets && null === $draftOverride) {
			return $this->mergeLayers([], $strictPaletteRefs);
		}

		$hasGroupSets = (null !== $draftOverride && DesignTokenSet::SCOPE_SITE_GROUP === $draftOverride['scopeType']);
		if (!$hasGroupSets) {
			foreach ($allSets as $set) {
				if (DesignTokenSet::SCOPE_SITE_GROUP === $set->getScopeType()) {
					$hasGroupSets = true;
					break;
				}
			}
		}

		$groupById = [];
		if ($hasGroupSets) {
			foreach ($this->findGroupsContainingSite($siteId) as $group) {
				$gid = (int) ($group->getId() ?? 0);
				if ($gid > 0) {
					$groupById[$gid] = $group;
				}
			}
		}

		$layers = [];
		foreach ($allSets as $set) {
			if (null !== $draftOverride &&
				$set->getScopeType() === $draftOverride['scopeType'] &&
				$set->getScopeId() === $draftOverride['scopeId']
			) {
				continue;
			}

			if (DesignTokenSet::SCOPE_SITE_GROUP === $set->getScopeType() && isset($groupById[$set->getScopeId()])) {
				$group = $groupById[$set->getScopeId()];
				$layers[] = [
					'rank' => 1,
					'priority' => $set->getPriority(),
					'id' => (int) ($set->getId() ?? 0),
					'source' => sprintf('site_group:%d:%s', $set->getScopeId(), $group->getLabel() ?? $group->getName() ?? ('Group #'.$set->getScopeId())),
					'scopeType' => DesignTokenSet::SCOPE_SITE_GROUP,
					'scopeId' => $set->getScopeId(),
					'enforceWcagAa' => $set->isEnforceWcagAa(),
					'tokens' => $set->getTokens(),
					'fontFaces' => $set->getFontFaces(),
				];
			} elseif (DesignTokenSet::SCOPE_SITE === $set->getScopeType() && $set->getScopeId() === $siteId) {
				$layers[] = [
					'rank' => 2,
					'priority' => $set->getPriority(),
					'id' => (int) ($set->getId() ?? 0),
					'source' => sprintf('site:%d', $siteId),
					'scopeType' => DesignTokenSet::SCOPE_SITE,
					'scopeId' => $siteId,
					'enforceWcagAa' => $set->isEnforceWcagAa(),
					'tokens' => $set->getTokens(),
					'fontFaces' => $set->getFontFaces(),
				];
			}
		}

		if (null !== $draftOverride && ($draftOverride['active'] ?? true)) {
			$isMatchingSite = DesignTokenSet::SCOPE_SITE === $draftOverride['scopeType'] && $draftOverride['scopeId'] === $siteId;
			$isMatchingGroup = DesignTokenSet::SCOPE_SITE_GROUP === $draftOverride['scopeType'] && isset($groupById[$draftOverride['scopeId']]);
			if ($isMatchingSite || $isMatchingGroup) {
				$layers[] = [
					'rank' => $isMatchingSite ? 2 : 1,
					'priority' => (int) ($draftOverride['priority'] ?? 100),
					'id' => PHP_INT_MAX,
					'source' => $isMatchingSite ?
						sprintf('site:%d', $siteId) :
						sprintf('site_group:%d:%s', $draftOverride['scopeId'], $draftOverride['name'] ?? ('Group #'.$draftOverride['scopeId'])),
					'scopeType' => $draftOverride['scopeType'],
					'scopeId' => $draftOverride['scopeId'],
					'enforceWcagAa' => (bool) ($draftOverride['enforceWcagAa'] ?? false),
					'tokens' => $draftOverride['tokens'],
					'fontFaces' => $draftOverride['fontFaces'] ?? [],
				];
			}
		}

		usort($layers, static fn (array $a, array $b): int => [$a['rank'], $a['priority'], $a['id']] <=> [$b['rank'], $b['priority'], $b['id']]);

		return $this->mergeLayers($layers, $strictPaletteRefs);
	}

	/**
	 * Resolves a standalone token payload on top of defaults (used for SiteGroup
	 * preview when a group has no member sites yet).
	 *
	 * @param array<string, mixed>       $tokens
	 * @param list<array<string, mixed>> $fontFaces
	 */
	public function resolveStandalone(
		array $tokens,
		array $fontFaces = [],
		string $source = 'draft',
		bool $enforceWcagAa = false,
	): ResolvedDesignTokens {
		return $this->mergeLayers([[
			'rank' => 1,
			'priority' => 100,
			'id' => 0,
			'source' => $source,
			'scopeType' => 'draft',
			'scopeId' => 0,
			'enforceWcagAa' => $enforceWcagAa,
			'tokens' => $tokens,
			'fontFaces' => $fontFaces,
		]]);
	}

	/**
	 * @return list<SiteGroup>
	 */
	public function findGroupsContainingSite(int $siteId): array
	{
		if ($siteId <= 0) {
			return [];
		}

		/** @var list<SiteGroup> $allGroups */
		$allGroups = $this->siteGroups->findBy([], ['id' => 'ASC'], null, null, [
			'filterBySite' => false,
		]);

		$siteIdStr = (string) $siteId;
		$matched = [];
		foreach ($allGroups as $group) {
			$ids = array_map('strval', $group->getSiteIds());
			if (in_array($siteIdStr, $ids, true)) {
				$matched[] = $group;
			}
		}

		return $matched;
	}

	/**
	 * @param list<array{
	 *     rank: int,
	 *     priority: int,
	 *     id: int,
	 *     source: string,
	 *     scopeType: string,
	 *     scopeId: int,
	 *     enforceWcagAa: bool,
	 *     tokens: array<string, mixed>,
	 *     fontFaces: list<array<string, mixed>>
	 * }> $layers
	 */
	private function mergeLayers(array $layers, bool $strictPaletteRefs = true): ResolvedDesignTokens
	{
		$merged = DesignTokenDefaults::defaults();
		$provenance = [];
		$this->recordProvenance($merged, 'default', '', $provenance);

		$fontFaceMap = [];
		$enforceWcagAa = false;
		$appliedLayers = [];

		foreach ($layers as $layer) {
			$this->deepMerge($merged, $layer['tokens'], $layer['source'], '', $provenance);
			if ($layer['enforceWcagAa']) {
				$enforceWcagAa = true;
			}
			foreach ($layer['fontFaces'] as $face) {
				$key = strtolower((string) ($face['family'] ?? '')).'|'.((string) ($face['weight'] ?? '400')).'|'.((string) ($face['style'] ?? 'normal'));
				$fontFaceMap[$key] = $face;
			}
			$appliedLayers[] = [
				'scopeType' => $layer['scopeType'],
				'scopeId' => $layer['scopeId'],
				'source' => $layer['source'],
				'priority' => $layer['priority'],
			];
		}

		$resolved = $this->resolvePaletteReferences($merged, $strictPaletteRefs);

		return new ResolvedDesignTokens(
			tokens: $resolved,
			provenance: $provenance,
			fontFaces: array_values($fontFaceMap),
			enforceWcagAa: $enforceWcagAa,
			hasCustomOverrides: [] !== $layers,
			appliedLayers: $appliedLayers,
		);
	}

	/**
	 * @param array<string, mixed>  $base
	 * @param array<string, mixed>  $override
	 * @param array<string, string> $provenance
	 */
	private function deepMerge(array &$base, array $override, string $source, string $prefix, array &$provenance): void
	{
		foreach ($override as $key => $val) {
			if (null === $val) {
				continue;
			}
			$path = '' === $prefix ? (string) $key : $prefix.'.'.$key;
			if (is_array($val) && !array_is_list($val) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($base[$key])) {
				$this->deepMerge($base[$key], $val, $source, $path, $provenance);
			} else {
				$base[$key] = $val;
				$provenance[$path] = $source;
			}
		}
	}

	/**
	 * @param array<string, mixed>  $tree
	 * @param array<string, string> $provenance
	 */
	private function recordProvenance(array $tree, string $source, string $prefix, array &$provenance): void
	{
		foreach ($tree as $key => $val) {
			$path = '' === $prefix ? (string) $key : $prefix.'.'.$key;
			if (is_array($val) && !array_is_list($val)) {
				$this->recordProvenance($val, $source, $path, $provenance);
			} else {
				$provenance[$path] = $source;
			}
		}
	}

	/**
	 * @param array<string, mixed> $tokens
	 *
	 * @return array<string, mixed>
	 */
	private function resolvePaletteReferences(array $tokens, bool $strictPaletteRefs = true): array
	{
		$palettes = is_array($tokens['palettes'] ?? null) ? $tokens['palettes'] : [];
		$defaults = DesignTokenDefaults::defaults();
		if (!isset($tokens['semantic']) || !is_array($tokens['semantic'])) {
			return $tokens;
		}

		foreach (['light', 'dark'] as $mode) {
			if (!isset($tokens['semantic'][$mode]) || !is_array($tokens['semantic'][$mode])) {
				continue;
			}
			foreach ($tokens['semantic'][$mode] as $key => $value) {
				if (!is_string($value)) {
					continue;
				}
				if (1 === preg_match(self::PALETTE_REF_PATTERN, $value, $matches)) {
					$group = $matches[1];
					$step = $matches[2];
					$resolved = $palettes[$group][$step] ?? null;
					if (!is_string($resolved)) {
						if ($strictPaletteRefs) {
							throw new \InvalidArgumentException(sprintf('Unresolved palette reference "%s" for semantic.%s.%s.', $value, $mode, (string) $key));
						}
						$fallback = $defaults['semantic'][$mode][$key] ?? '#000000';
						$tokens['semantic'][$mode][$key] = is_string($fallback) ? $fallback : '#000000';
						continue;
					}
					$tokens['semantic'][$mode][$key] = $resolved;
				}
			}
		}

		return $tokens;
	}
}
