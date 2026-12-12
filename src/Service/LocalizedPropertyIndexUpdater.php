<?php

declare(strict_types=1);

namespace iikiti\CMS\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Doctrine\ObjectPartitionManager;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Plugin\ObjectPropertyDefinition;
use iikiti\CMS\Plugin\ObjectPropertyDefinitionRegistry;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Value\LocalizedValue;

/** Maintains locale-resolved searchable/sortable text projections per write. */
class LocalizedPropertyIndexUpdater
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly ObjectPropertyDefinitionRegistry $definitions,
		private readonly LocaleResolver $locales,
		private readonly LocaleCollationManager $collations,
		private readonly PostgreSQLTextSearchConfigResolver $textSearchConfigs,
		private readonly SiteRepository $sites,
		private readonly ?EntityManagerInterface $entityManager = null,
		private readonly ?ProfilerTimer $profilerTimer = null,
	) {
	}

	public function refresh(ObjectProperty $property): void
	{
		$propertyId = (int) $property->getId();
		$index = $this->tableNames->resolve('object_property_locale_index');
		$this->connection->delete($index, ['object_property_id' => $propertyId]);
		if ($property->isSecret()) {
			return;
		}

		$object = $property->getObject();
		if (null === $object) {
			return;
		}

		$objectSiteId = ObjectPartitionManager::normalizeSiteId($object->getSiteId());
		foreach ($this->contexts($object, $objectSiteId) as $context) {
			$this->projectPropertyInContext($property, $object, $objectSiteId, $context);
		}
	}

	public function refreshObject(DbObject $object): void
	{
		foreach ($object->getProperties() as $property) {
			$this->refresh($property);
		}
	}

	public function rebuildAll(): int
	{
		$work = fn (): int => $this->rebuildProperties('1 = 1', []);

		return null !== $this->profilerTimer ?
			$this->profilerTimer->measure('iikiti.locale_index.rebuild_all', $work, 'doctrine') :
			$work();
	}

	public function rebuildSite(int|string $siteId): int
	{
		return $this->rebuildSiteContext($siteId);
	}

	/**
	 * Rebuilds projections scoped strictly to a single site context (`site_id = :siteId`),
	 * including global (`object.site_id = 0`) properties projected into that site and
	 * the site's own properties, without disturbing other sites' projections.
	 */
	public function rebuildSiteContext(int|string $siteId): int
	{
		$normalizedSiteId = ObjectPartitionManager::normalizeSiteId($siteId);
		$work = function () use ($normalizedSiteId): int {
			if (null === $this->entityManager) {
				throw new \LogicException('An entity manager is required to rebuild localized property indexes.');
			}

			$index = $this->tableNames->resolve('object_property_locale_index');
			$this->connection->delete($index, ['site_id' => (int) $normalizedSiteId]);

			$site = $this->resolveSiteFresh($normalizedSiteId);
			if ('0' !== $normalizedSiteId && null === $site) {
				return 0;
			}

			$context = [
				'siteId' => $normalizedSiteId,
				'site' => $site,
				'application' => null === $site ? null : $this->resolveApplicationFresh($site),
			];

			$names = $this->searchableOrSortablePropertyNames();
			if ([] === $names) {
				return 0;
			}

			$cursor = 0;
			$rebuilt = 0;
			$properties = $this->tableNames->resolve('object_properties');
			$identities = $this->tableNames->resolve('object_identity');
			$propertyRepo = $this->entityManager->getRepository(ObjectProperty::class);

			do {
				$ids = $this->connection->fetchFirstColumn(
					sprintf(
						'SELECT property.id FROM %s property INNER JOIN %s object ON object.id = property.object_id WHERE object.site_id IN (0, :site_id) AND property.name IN (:names) AND property.id > :cursor ORDER BY property.id LIMIT 250',
						$properties,
						$identities,
					),
					[
						'site_id' => (int) $normalizedSiteId,
						'names' => $names,
						'cursor' => $cursor,
					],
					[
						'site_id' => ParameterType::INTEGER,
						'names' => ArrayParameterType::STRING,
						'cursor' => ParameterType::INTEGER,
					],
				);

				if ([] === $ids) {
					break;
				}

				$intIds = array_map(static fn (mixed $v): int => (int) $v, $ids);
				$cursor = max($intIds);

				$loaded = $propertyRepo->findBy(['id' => $intIds]);
				foreach ($loaded as $property) {
					if ($property->isSecret()) {
						continue;
					}
					$object = $property->getObject();
					if (null === $object) {
						continue;
					}
					$objectSiteId = ObjectPartitionManager::normalizeSiteId($object->getSiteId());
					$this->projectPropertyInContext($property, $object, $objectSiteId, $context);
					++$rebuilt;
				}
			} while (250 === count($ids));

			return $rebuilt;
		};

		return null !== $this->profilerTimer ?
			$this->profilerTimer->measure('iikiti.locale_index.rebuild_site_context', $work, 'doctrine') :
			$work();
	}

	/**
	 * Rebuilds localized property projections only for sites linked to the given Application.
	 */
	public function rebuildApplicationSites(int|string $applicationId): int
	{
		$appIdInt = (int) $applicationId;
		$siteIds = $this->connection->fetchFirstColumn(
			sprintf(
				"SELECT DISTINCT p.object_id FROM %s p INNER JOIN %s o ON o.id = p.object_id WHERE o.type = 'site' AND p.name = 'application' AND (p.value::text = :app_int OR p.value::text = :app_str)",
				$this->tableNames->resolve('object_properties'),
				$this->tableNames->resolve('object_lookup'),
			),
			[
				'app_int' => (string) $appIdInt,
				'app_str' => '"'.$appIdInt.'"',
			],
		);

		$total = 0;
		foreach ($siteIds as $siteId) {
			$total += $this->rebuildSiteContext((int) $siteId);
		}

		return $total;
	}

	/**
	 * @param array{siteId:string,site:?Site,application:?Application} $context
	 */
	private function projectPropertyInContext(
		ObjectProperty $property,
		DbObject $object,
		string $objectSiteId,
		array $context,
	): void {
		$name = $property->getName();
		$definition = $this->definition($object, $name);
		if (null === $definition || (!$definition->searchable && !$definition->sortable)) {
			return;
		}

		$localized = $property->getLocalizedValue();
		$segments = null !== $localized ? $localized->getSegments() : [];
		$text = $this->valueText($property->getValue(), $localized);
		if (null === $text || '' === trim($text)) {
			return;
		}

		$propertyId = (int) $property->getId();
		$objectType = $object instanceof \iikiti\CMS\Entity\LogicalObjectTypeInterface ?
			$object->getLogicalObjectType() :
			($object->getType() ?? strtolower(new \ReflectionClass($object)->getShortName()));
		$objectLocale = $object->getDefaultLocale() ?? $definition->defaultLocale;
		$objectLocales = $object->getSupportedContentLocales();

		$site = $context['site'];
		$application = $context['application'];
		$siteLocale = $site?->getDefaultLocale();
		$applicationLocale = $application?->getDefaultLocale();
		$scopedLocales = $objectLocales ?? $site?->getSupportedContentLocales() ?? $application?->getSupportedContentLocales();
		$availableLocales = $this->availableLocales($localized, $definition, $scopedLocales);
		$targets = $this->targetLocales($localized, $definition, $scopedLocales, $objectLocale, $siteLocale, $applicationLocale, $segments);

		foreach ($targets as $targetLocale) {
			if (!$definition->supportsLocale($targetLocale->getTag()) &&
				!([] !== $segments && 'und' === $targetLocale->getTag() && $definition->allowMixedLanguage)
			) {
				continue;
			}
			if (null !== $scopedLocales &&
				!$this->locales->isLocaleAllowed($targetLocale, $scopedLocales) &&
				!([] !== $segments && 'und' === $targetLocale->getTag())
			) {
				continue;
			}
			if ([] !== $segments && 'und' !== $targetLocale->getTag()) {
				continue;
			}

			$sourceLocale = LocaleTag::fromString('und');
			$resolvedText = $text;
			if (null !== $localized && [] === $segments) {
				if ([] === $availableLocales) {
					continue;
				}
				$sourceLocale = $this->locales->resolveContentLocale(
					$availableLocales,
					$targetLocale,
					$objectLocale,
					$siteLocale,
					$applicationLocale,
				);
				$resolvedText = $localized->getTranslations()[$sourceLocale->getTag()] ?? $text;
			}

			$this->collations->ensure($targetLocale);
			$this->insertProjection(
				$propertyId,
				(int) $object->getId(),
				(int) $objectSiteId,
				(int) $context['siteId'],
				$objectType,
				$name,
				$targetLocale,
				$sourceLocale,
				$resolvedText,
				$definition,
			);
		}
	}

	/** @param array<string,int|string> $parameters */
	private function rebuildProperties(string $scope, array $parameters): int
	{
		if (null === $this->entityManager) {
			throw new \LogicException('An entity manager is required to rebuild localized property indexes.');
		}
		$names = $this->searchableOrSortablePropertyNames();
		if ([] === $names) {
			return 0;
		}

		$cursor = 0;
		$rebuilt = 0;
		$properties = $this->tableNames->resolve('object_properties');
		$identities = $this->tableNames->resolve('object_identity');
		$propertyRepo = $this->entityManager->getRepository(ObjectProperty::class);

		// Cache all site contexts once for the duration of rebuildAll().
		$globalContexts = $this->buildGlobalContexts();
		/** @var array<string, array{siteId:string,site:?Site,application:?Application}> $siteContextById */
		$siteContextById = [];
		foreach ($globalContexts as $ctx) {
			$siteContextById[$ctx['siteId']] = $ctx;
		}

		do {
			$queryParams = array_merge($parameters, ['names' => $names, 'cursor' => $cursor]);
			$queryTypes = ['names' => ArrayParameterType::STRING, 'cursor' => ParameterType::INTEGER];
			$ids = $this->connection->fetchFirstColumn(sprintf(
				'SELECT property.id FROM %s property INNER JOIN %s object ON object.id = property.object_id WHERE %s AND property.name IN (:names) AND property.id > :cursor ORDER BY property.id LIMIT 250',
				$properties,
				$identities,
				$scope,
			), $queryParams, $queryTypes);

			if ([] === $ids) {
				break;
			}

			$intIds = array_map(static fn (mixed $v): int => (int) $v, $ids);
			$cursor = max($intIds);

			$loaded = $propertyRepo->findBy(['id' => $intIds]);
			$index = $this->tableNames->resolve('object_property_locale_index');
			foreach ($loaded as $property) {
				$this->connection->delete($index, ['object_property_id' => (int) $property->getId()]);
				if ($property->isSecret()) {
					continue;
				}
				$object = $property->getObject();
				if (null === $object) {
					continue;
				}
				$objectSiteId = ObjectPartitionManager::normalizeSiteId($object->getSiteId());
				$contexts = '0' === $objectSiteId ?
					$globalContexts :
					(isset($siteContextById[$objectSiteId]) ? [$siteContextById[$objectSiteId]] : $this->contexts($object, $objectSiteId));

				foreach ($contexts as $ctx) {
					$this->projectPropertyInContext($property, $object, $objectSiteId, $ctx);
				}
				++$rebuilt;
			}
		} while (250 === count($ids));

		return $rebuilt;
	}

	/** @return list<string> */
	private function searchableOrSortablePropertyNames(): array
	{
		$names = [];
		foreach ($this->definitions->all() as $definition) {
			if ($definition->searchable || $definition->sortable) {
				$names[$definition->propertyName] = true;
			}
		}

		return array_keys($names);
	}

	private function definition(DbObject $object, string $name): ?ObjectPropertyDefinition
	{
		$siteId = (int) $object->getSiteId();
		if ($object instanceof \iikiti\CMS\Entity\LogicalObjectTypeInterface) {
			$logical = $this->definitions->get($object->getLogicalObjectType(), $name, $siteId);
			if (null !== $logical) {
				return $logical;
			}
		}
		$type = $object->getType() ?? strtolower(new \ReflectionClass($object)->getShortName());

		return $this->definitions->get($type, $name, $siteId) ?? $this->definitions->get($object::class, $name, $siteId);
	}

	/** @return list<array{siteId:string,site:?Site,application:?Application}> */
	private function contexts(DbObject $object, string $objectSiteId): array
	{
		if ('0' !== $objectSiteId) {
			$site = $this->resolveSiteFresh($objectSiteId);

			return [[
				'siteId' => $objectSiteId,
				'site' => $site,
				'application' => null === $site ? null : $this->resolveApplicationFresh($site),
			]];
		}

		return $this->buildGlobalContexts();
	}

	/** @return list<array{siteId:string,site:?Site,application:?Application}> */
	private function buildGlobalContexts(): array
	{
		$contexts = [[
			'siteId' => '0',
			'site' => null,
			'application' => null,
		]];
		foreach ($this->sites->findAll() as $site) {
			if (null === $site->getId()) {
				continue;
			}
			$contexts[] = [
				'siteId' => ObjectPartitionManager::normalizeSiteId($site->getId()),
				'site' => $site,
				'application' => $this->resolveApplicationFresh($site),
			];
		}

		return $contexts;
	}

	private function resolveSiteFresh(string $siteId): ?Site
	{
		if ('0' === $siteId) {
			return null;
		}
		if (null !== $this->entityManager) {
			$found = $this->entityManager->find(Site::class, (int) $siteId);
			if ($found instanceof Site) {
				return $found;
			}
		}

		return $this->getCurrentSite($siteId) ?? $this->sites->find($siteId);
	}

	private function resolveApplicationFresh(Site $site): ?Application
	{
		$applicationProperty = $site->getProperties()->get('application');
		$applicationId = $applicationProperty?->getValue();
		if (null !== $applicationId && !is_array($applicationId) && null !== $this->entityManager) {
			$found = $this->entityManager->find(Application::class, (int) $applicationId);
			if ($found instanceof Application) {
				return $found;
			}
		}

		return $this->sites->getApplicationBySite($site);
	}

	private function getCurrentSite(string $siteId): ?Site
	{
		try {
			$current = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		} catch (\Error) {
			return null;
		}

		return $current instanceof Site && (string) $current->getId() === $siteId ? $current : null;
	}

	/** @param list<LocaleTag>|null $scopedLocales
	 * @return list<LocaleTag>
	 */
	private function availableLocales(?LocalizedValue $localized, ObjectPropertyDefinition $definition, ?array $scopedLocales): array
	{
		if (null === $localized || [] !== $localized->getSegments()) {
			return [];
		}

		return array_values(array_filter(
			array_map(LocaleTag::fromString(...), $localized->getLocales()),
			fn (LocaleTag $locale): bool => $definition->supportsLocale($locale->getTag()) &&
				(null === $scopedLocales || $this->locales->isLocaleAllowed($locale, $scopedLocales)),
		));
	}

	/** @param list<LocaleTag>|null $scopedLocales
	 * @param list<array{text:string,locale:string}> $segments
	 *
	 * @return list<LocaleTag>
	 */
	private function targetLocales(
		?LocalizedValue $localized,
		ObjectPropertyDefinition $definition,
		?array $scopedLocales,
		?LocaleTag $objectLocale,
		?LocaleTag $siteLocale,
		?LocaleTag $applicationLocale,
		array $segments,
	): array {
		if ([] !== $segments) {
			return [LocaleTag::fromString('und')];
		}

		$targets = [];
		foreach ([
			...$definition->locales,
			...($localized?->getLocales() ?? []),
			...array_map(static fn (LocaleTag $locale): string => $locale->getTag(), $scopedLocales ?? []),
			$objectLocale?->getTag(),
			$siteLocale?->getTag(),
			$applicationLocale?->getTag(),
			'und',
		] as $tag) {
			if (is_string($tag)) {
				$targets[$tag] = LocaleTag::fromString($tag);
			}
		}

		return array_values($targets);
	}

	private function valueText(mixed $value, ?LocalizedValue $localized): ?string
	{
		if (null !== $localized) {
			if ([] !== $localized->getSegments()) {
				$text = implode('', array_column($localized->getSegments(), 'text'));
			} else {
				$text = implode(' ', $localized->getTranslations());
			}
		} elseif (is_string($value) || is_int($value) || is_float($value)) {
			$text = (string) $value;
		} elseif (is_array($value) && array_is_list($value)) {
			$parts = [];
			foreach ($value as $part) {
				if (!is_string($part) && !is_int($part) && !is_float($part)) {
					return null;
				}
				$parts[] = (string) $part;
			}
			$text = implode(' ', $parts);
		} else {
			return null;
		}

		return html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private function insertProjection(
		int $propertyId,
		int $objectId,
		int $objectSiteId,
		int $siteId,
		string $objectType,
		string $propertyName,
		LocaleTag $queryLocale,
		LocaleTag $sourceLocale,
		string $text,
		ObjectPropertyDefinition $definition,
	): void {
		$this->connection->executeStatement(sprintf(
			'INSERT INTO %s (object_property_id, object_id, object_site_id, site_id, object_type, property_name, query_locale, source_locale, value, is_searchable, is_sortable, search_vector) VALUES (:property_id, :object_id, :object_site_id, :site_id, :object_type, :property_name, :query_locale, :source_locale, :value, :searchable, :sortable, to_tsvector(CAST(:text_config AS regconfig), :search_value))',
			$this->tableNames->resolve('object_property_locale_index'),
		), [
			'property_id' => $propertyId,
			'object_id' => $objectId,
			'object_site_id' => $objectSiteId,
			'site_id' => $siteId,
			'object_type' => $objectType,
			'property_name' => $propertyName,
			'query_locale' => $queryLocale->getTag(),
			'source_locale' => $sourceLocale->getTag(),
			'value' => $text,
			'searchable' => $definition->searchable,
			'sortable' => $definition->sortable,
			'text_config' => $this->textSearchConfigs->resolve($queryLocale),
			'search_value' => $text,
		], [
			'searchable' => ParameterType::BOOLEAN,
			'sortable' => ParameterType::BOOLEAN,
		]);
	}
}
