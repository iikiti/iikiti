<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\LogicalObjectTypeInterface;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\StructuredData\BusinessEntityKnowledgeGraphProviderInterface;

/**
 * Builds the site Knowledge Graph (`Organization` or `Person` + `WebSite` with
 * optional `SearchAction`), supporting ordered subsetting rules by object type,
 * categories, or tags.
 */
final readonly class KnowledgeGraphBuilder
{
	public function __construct(
		private ?BusinessEntityKnowledgeGraphProviderInterface $businessEntities = null,
	) {
	}

	/**
	 * @param array<string, mixed> $kgSettings
	 * @param list<int>            $objectTermIds
	 *
	 * @return array{nodes: list<array<string, mixed>>, entityId: string, websiteId: string}
	 */
	public function buildBaseGraph(
		string $siteRoot,
		string $siteName,
		array $kgSettings = [],
		?Site $site = null,
		?DbObject $object = null,
		array $objectTermIds = [],
	): array {
		$effective = $this->matchSubsetRule($kgSettings, $object, $objectTermIds) ?? $kgSettings;
		$entityKind = 'person' === ($effective['entityKind'] ?? null) ? 'person' : 'organization';
		$entityId = 'person' === $entityKind ? $siteRoot.'#person' : $siteRoot.'#organization';
		$websiteId = $siteRoot.'#website';

		$entityNode = null;
		if ('business_entity' === ($effective['source'] ?? null) && null !== $site && null !== $this->businessEntities) {
			$bizId = is_numeric($effective['businessId'] ?? null) ? (int) $effective['businessId'] : null;
			$locId = is_numeric($effective['locationId'] ?? null) ? (int) $effective['locationId'] : null;
			$kind = null !== $locId ? 'business_location' : 'business';
			$entityNode = $this->businessEntities->resolveKnowledgeGraphNode($site, $kind, $locId ?? $bizId, $entityId);
		}

		if (null === $entityNode) {
			$name = is_string($effective['name'] ?? null) && '' !== trim($effective['name']) ? trim($effective['name']) : $siteName;
			$url = is_string($effective['url'] ?? null) && '' !== trim($effective['url']) ? trim($effective['url']) : $siteRoot;
			$entityNode = [
				'@type' => 'person' === $entityKind ? 'Person' : 'Organization',
				'@id' => $entityId,
				'name' => $name,
				'url' => $url,
			];
			if ('organization' === $entityKind && is_string($effective['legalName'] ?? null) && '' !== trim($effective['legalName'])) {
				$entityNode['legalName'] = trim($effective['legalName']);
			}
			if (is_string($effective['alternateName'] ?? null) && '' !== trim($effective['alternateName'])) {
				$entityNode['alternateName'] = trim($effective['alternateName']);
			}
			if (is_string($effective['description'] ?? null) && '' !== trim($effective['description'])) {
				$entityNode['description'] = trim($effective['description']);
			}
			if ('person' === $entityKind && is_string($effective['jobTitle'] ?? null) && '' !== trim($effective['jobTitle'])) {
				$entityNode['jobTitle'] = trim($effective['jobTitle']);
			}
			if (is_string($effective['logoUrl'] ?? null) && '' !== trim($effective['logoUrl'])) {
				$entityNode['person' === $entityKind ? 'image' : 'logo'] = [
					'@type' => 'ImageObject',
					'url' => trim($effective['logoUrl']),
				];
			}
			$sameAs = is_array($effective['sameAs'] ?? null) ? array_values(array_filter($effective['sameAs'], static fn (mixed $v): bool => is_string($v) && '' !== trim($v))) : [];
			if ([] !== $sameAs) {
				$entityNode['sameAs'] = $sameAs;
			}
		}

		$websiteNode = [
			'@type' => 'WebSite',
			'@id' => $websiteId,
			'url' => $siteRoot,
			'name' => $siteName,
			'publisher' => ['@id' => $entityId],
		];

		if (true === ($kgSettings['websiteSearchAction'] ?? false)) {
			$template = is_string($kgSettings['searchUrlTemplate'] ?? null) && '' !== trim($kgSettings['searchUrlTemplate'])
				? trim($kgSettings['searchUrlTemplate'])
				: '/search?q={search_term_string}';
			$targetUrl = str_starts_with($template, 'http://') || str_starts_with($template, 'https://')
				? $template
				: rtrim($siteRoot, '/').'/'.ltrim($template, '/');
			$websiteNode['potentialAction'] = [
				'@type' => 'SearchAction',
				'target' => $targetUrl,
				'query-input' => 'required name=search_term_string',
			];
		}

		return [
			'nodes' => [$entityNode, $websiteNode],
			'entityId' => $entityId,
			'websiteId' => $websiteId,
		];
	}

	/**
	 * @param array<string, mixed> $kgSettings
	 * @param list<int>            $objectTermIds
	 *
	 * @return array<string, mixed>|null
	 */
	private function matchSubsetRule(array $kgSettings, ?DbObject $object, array $objectTermIds): ?array
	{
		$rules = is_array($kgSettings['subsetRules'] ?? null) ? $kgSettings['subsetRules'] : [];
		if ([] === $rules || null === $object) {
			return null;
		}

		$logicalType = $object instanceof LogicalObjectTypeInterface
			? $object->getLogicalObjectType()
			: ($object instanceof Page ? 'page' : strtolower((new \ReflectionClass($object))->getShortName()));

		foreach ($rules as $rule) {
			if (!is_array($rule)) {
				continue;
			}
			$ruleTypes = is_array($rule['objectTypes'] ?? null) ? array_values(array_filter($rule['objectTypes'], 'is_string')) : [];
			$ruleTerms = is_array($rule['taxonomyTerms'] ?? null) ? array_map('intval', array_filter($rule['taxonomyTerms'], 'is_numeric')) : [];

			if ([] === $ruleTypes && [] === $ruleTerms) {
				continue;
			}
			$typeMatches = [] === $ruleTypes || in_array($logicalType, $ruleTypes, true);
			$termMatches = [] === $ruleTerms || [] !== array_intersect($objectTermIds, $ruleTerms);

			if ($typeMatches && $termMatches) {
				return $rule;
			}
		}

		return null;
	}
}
