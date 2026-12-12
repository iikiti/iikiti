<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service;

use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ContentOptimization\Analytics\AnalyticsConnectorRegistry;
use iikiti\Extension\ContentOptimization\Analytics\BuiltInAnalyticsConnectorInterface;
use iikiti\Extension\ContentOptimization\StructuredData\BuiltInStructuredDataCatalog;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataFieldSchema;

final class ContentOptimizationSettings
{
	public const PLUGIN_SLUG = 'iikiti-content-optimization';

	private const MAX_TITLE_LENGTH = 200;
	private const MAX_DESCRIPTION_LENGTH = 1000;
	private const MAX_IMAGE_URL_LENGTH = 2048;
	private const MAX_LLMS_FULL_ENTRIES = 500;
	private const MAX_CUSTOM_SCHEMAS = 50;
	private const MAX_CUSTOM_SCHEMA_FIELDS = 30;
	private const MAX_CUSTOM_STATIC_PROPERTIES = 15;

	public function __construct(private readonly ?AnalyticsConnectorRegistry $analyticsConnectors = null)
	{
	}

	/**
	 * @return array<string,mixed>
	 */
	public function defaults(): array
	{
		return [
			'version' => 1,
			'seo' => [
				'titleTemplate' => '{pageTitle} | {siteName}',
				'defaultDescription' => '',
				'defaultSocialImage' => '',
				'defaultRobots' => ['index' => 'index', 'follow' => 'follow'],
			],
			'sitemap' => ['enabled' => true],
			'crawlers' => ['aiAccess' => 'allow'],
			'llms' => [
				'enabled' => true,
				'fullEnabled' => false,
				'summary' => '',
				'maxFullEntries' => 100,
			],
			'structuredData' => [
				'enabledTypes' => [],
				'customSchemas' => [],
			],
			'analytics' => [
				'ga4' => ['enabled' => false, 'measurementId' => ''],
				'clarity' => ['enabled' => false, 'projectId' => ''],
				'connectors' => [],
			],
		];
	}

	/** @return array<string,mixed> */
	public function validateApplicationSettings(\stdClass $input): array
	{
		$this->assertFields($input, ['version', 'seo', 'sitemap', 'crawlers', 'llms', 'structuredData', 'analytics', 'knowledgeGraph', 'breadcrumbs']);
		$this->assertVersion($input);

		$defaults = $this->defaults();

		$result = [
			'version' => 1,
			'seo' => $this->validateSeo($this->objectField($input, 'seo'), true),
			'sitemap' => $this->validateSitemap($this->objectField($input, 'sitemap'), true),
			'crawlers' => $this->validateCrawlers($this->objectField($input, 'crawlers'), true),
			'llms' => property_exists($input, 'llms') ?
				$this->validateLlms($this->objectField($input, 'llms'), true) :
				$defaults['llms'],
			'structuredData' => property_exists($input, 'structuredData') ?
				$this->validateStructuredData($this->objectField($input, 'structuredData'), true) :
				$defaults['structuredData'],
			'analytics' => $this->validateAnalytics($this->objectField($input, 'analytics'), true),
		];
		if (property_exists($input, 'knowledgeGraph')) {
			$result['knowledgeGraph'] = $this->validateKnowledgeGraph($this->objectField($input, 'knowledgeGraph'));
		}
		if (property_exists($input, 'breadcrumbs')) {
			$result['breadcrumbs'] = $this->validateBreadcrumbs($this->objectField($input, 'breadcrumbs'));
		}

		return $result;
	}

	/** @return array{version:int,overrides:array<string,mixed>} */
	public function validateSiteSettings(\stdClass $input, ?Site $site = null): array
	{
		$this->assertFields($input, ['version', 'overrides']);
		$this->assertVersion($input);
		$overrides = $this->objectField($input, 'overrides');
		$this->assertFields($overrides, ['seo', 'sitemap', 'crawlers', 'llms', 'structuredData', 'analytics', 'knowledgeGraph', 'breadcrumbs']);

		$validated = [];
		foreach (['seo', 'sitemap', 'crawlers', 'llms', 'structuredData', 'analytics', 'knowledgeGraph', 'breadcrumbs'] as $section) {
			if (!property_exists($overrides, $section)) {
				continue;
			}
			$sectionObject = $this->objectField($overrides, $section);
			$sectionValues = match ($section) {
				'seo' => $this->validateSeo($sectionObject, false),
				'sitemap' => $this->validateSitemap($sectionObject, false),
				'crawlers' => $this->validateCrawlers($sectionObject, false),
				'llms' => $this->validateLlms($sectionObject, false),
				'structuredData' => $this->validateStructuredData($sectionObject, false),
				'analytics' => $this->validateAnalytics($sectionObject, false, $site),
				'knowledgeGraph' => $this->validateKnowledgeGraph($sectionObject),
				'breadcrumbs' => $this->validateBreadcrumbs($sectionObject),
			};
			if ([] !== $sectionValues) {
				$validated[$section] = $sectionValues;
			}
		}

		return ['version' => 1, 'overrides' => $validated];
	}

	/** @return array<string,mixed> */
	public function applicationDefaults(Application $application): array
	{
		$stored = $this->objectFromStored((array) $application->getConfiguration()->getPluginConfiguration(self::PLUGIN_SLUG));
		if (null === $stored) {
			return $this->defaults();
		}
		$stored = $this->stripInvalidStoredConnectors($stored, null, false);
		$defaults = $this->defaults();
		if (!property_exists($stored, 'llms')) {
			$stored->llms = $this->storedValueToObject($defaults['llms']);
		}
		if (!property_exists($stored, 'structuredData')) {
			$stored->structuredData = $this->storedValueToObject($defaults['structuredData']);
		}

		try {
			return $this->validateApplicationSettings($stored);
		} catch (\InvalidArgumentException) {
			return $defaults;
		}
	}

	/** @return array<string,mixed> */
	public function siteOverrides(Site $site): array
	{
		$stored = (array) $site->getConfiguration()->getPluginConfiguration(self::PLUGIN_SLUG);
		if (!array_key_exists('version', $stored) || !array_key_exists('overrides', $stored)) {
			return [];
		}
		$storedObject = $this->objectFromStored($stored);
		if (null === $storedObject) {
			return [];
		}
		if (property_exists($storedObject, 'overrides') && $storedObject->overrides instanceof \stdClass) {
			$storedObject->overrides = $this->stripInvalidStoredConnectors($storedObject->overrides, $site, true);
		}

		try {
			return $this->validateSiteSettings($storedObject, $site)['overrides'];
		} catch (\InvalidArgumentException) {
			return [];
		}
	}

	/**
	 * @param array<string,mixed> $defaults
	 * @param array<string,mixed> $overrides
	 *
	 * @return array{effective:array<string,mixed>,sources:array<string,mixed>}
	 */
	public function resolve(array $defaults, array $overrides): array
	{
		$effective = [];
		$sources = [];
		foreach (array_unique([...array_keys($defaults), ...array_keys($overrides)]) as $key) {
			$hasDefault = array_key_exists($key, $defaults);
			$hasOverride = array_key_exists($key, $overrides);
			$defaultValue = $hasDefault ? $defaults[$key] : null;
			$overrideValue = $hasOverride ? $overrides[$key] : null;
			if ('customSchemas' === $key && (is_array($defaultValue) || is_array($overrideValue))) {
				$defaultMap = is_array($defaultValue) ? $defaultValue : [];
				$overrideMap = is_array($overrideValue) ? $overrideValue : [];
				$merged = $defaultMap;
				$mapSources = [];
				foreach (array_keys($defaultMap) as $slug) {
					$mapSources[$slug] = 'application';
				}
				foreach ($overrideMap as $slug => $template) {
					$merged[$slug] = $template;
					$mapSources[$slug] = 'site';
				}
				$effective[$key] = $merged;
				$sources[$key] = $mapSources;
				continue;
			}
			if (!in_array($key, ['defaultSocialImage', 'enabledTypes'], true) && (is_array($defaultValue) || is_array($overrideValue))) {
				$nested = $this->resolve(is_array($defaultValue) ? $defaultValue : [], is_array($overrideValue) ? $overrideValue : []);
				$effective[$key] = $nested['effective'];
				$sources[$key] = $nested['sources'];
				continue;
			}
			$effective[$key] = $hasOverride ? $overrideValue : $defaultValue;
			$sources[$key] = $hasOverride ? 'site' : 'application';
		}

		return ['effective' => $effective, 'sources' => $sources];
	}

	/** @param array<string,mixed> $settings */
	public function saveApplicationDefaults(Application $application, array $settings): void
	{
		$configuration = $application->getConfiguration();
		$configuration->setPluginConfiguration(self::PLUGIN_SLUG, $settings);
		$application->setConfiguration($configuration);
	}

	/** @param array<string,mixed> $overrides */
	public function saveSiteOverrides(Site $site, array $overrides): void
	{
		$configuration = $site->getConfiguration();
		$configuration->setPluginConfiguration(self::PLUGIN_SLUG, ['version' => 1, 'overrides' => $overrides]);
		$site->setConfiguration($configuration);
	}

	/** @return list<array{key:string,label:string,dashboardUrl:?string,settingSchema:array<string,array<string,mixed>>,cspRequirements:array<string,list<string>>}> */
	public function availableConnectors(?Site $site = null): array
	{
		if (null === $this->analyticsConnectors) {
			return [];
		}

		$connectors = null === $site ? $this->analyticsConnectors->all() : $this->analyticsConnectors->forSite($site);
		$descriptors = [];
		foreach ($connectors as $key => $connector) {
			if ($connector instanceof BuiltInAnalyticsConnectorInterface) {
				continue;
			}
			$descriptors[] = [
				'key' => $key,
				'label' => $connector->label(),
				'dashboardUrl' => $this->analyticsConnectors->dashboardUrl($key),
				'settingSchema' => $this->analyticsConnectors->settingSchema($key),
				'cspRequirements' => $this->analyticsConnectors->cspRequirements($key),
			];
		}

		return $descriptors;
	}

	/** @return array<string,mixed> */
	private function validateSeo(\stdClass $seo, bool $required): array
	{
		$this->assertFields($seo, ['titleTemplate', 'defaultDescription', 'defaultSocialImage', 'defaultRobots', 'objectTypeDefaults', 'templateTypeDefaults', 'social']);
		$values = [];
		foreach (['titleTemplate', 'defaultDescription', 'defaultSocialImage', 'defaultRobots'] as $field) {
			if (!$required && !property_exists($seo, $field)) {
				continue;
			}
			if (!property_exists($seo, $field)) {
				throw new \InvalidArgumentException(sprintf('SEO field "%s" is required.', $field));
			}
			$value = match ($field) {
				'titleTemplate' => $this->stringField($seo, $field, self::MAX_TITLE_LENGTH),
				'defaultDescription' => $this->stringField($seo, $field, self::MAX_DESCRIPTION_LENGTH),
				'defaultSocialImage' => $this->socialImageField($seo, $field),
				'defaultRobots' => $this->validateRobots($this->objectField($seo, $field), $required),
			};
			if (!is_array($value) || [] !== $value) {
				$values[$field] = $value;
			}
		}
		foreach (['objectTypeDefaults', 'templateTypeDefaults'] as $mapField) {
			if (property_exists($seo, $mapField)) {
				$mapObj = $this->objectField($seo, $mapField);
				$parsedMap = [];
				foreach (get_object_vars($mapObj) as $typeKey => $typeVal) {
					if (!$typeVal instanceof \stdClass) {
						throw new \InvalidArgumentException(sprintf('SEO "%s.%s" must be an object.', $mapField, $typeKey));
					}
					$this->assertFields($typeVal, ['robots', 'ogType', 'titleTemplate']);
					$entry = [];
					if (property_exists($typeVal, 'robots')) {
						$entry['robots'] = $this->validateRobots($this->objectField($typeVal, 'robots'), false);
					}
					if (property_exists($typeVal, 'ogType')) {
						$entry['ogType'] = $this->stringField($typeVal, 'ogType', 24);
					}
					if (property_exists($typeVal, 'titleTemplate')) {
						$entry['titleTemplate'] = $this->stringField($typeVal, 'titleTemplate', self::MAX_TITLE_LENGTH);
					}
					if ([] !== $entry) {
						$parsedMap[$typeKey] = $entry;
					}
				}
				$values[$mapField] = $parsedMap;
			}
		}
		if (property_exists($seo, 'social')) {
			$socialObj = $this->objectField($seo, 'social');
			$this->assertFields($socialObj, ['twitterSite', 'defaultTwitterCreator']);
			$social = [];
			if (property_exists($socialObj, 'twitterSite')) {
				$social['twitterSite'] = $this->stringField($socialObj, 'twitterSite', 64);
			}
			if (property_exists($socialObj, 'defaultTwitterCreator')) {
				$social['defaultTwitterCreator'] = $this->stringField($socialObj, 'defaultTwitterCreator', 64);
			}
			if ([] !== $social) {
				$values['social'] = $social;
			}
		}

		return $values;
	}

	/** @return array<string,string|bool> */
	private function validateRobots(\stdClass $robots, bool $required): array
	{
		$this->assertFields($robots, ['index', 'follow', 'noarchive', 'noimageindex', 'nosnippet']);
		$values = [];
		foreach (['index' => ['index', 'noindex'], 'follow' => ['follow', 'nofollow']] as $field => $allowed) {
			if (!$required && !property_exists($robots, $field)) {
				continue;
			}
			$value = $this->stringField($robots, $field, 8);
			if (!in_array($value, $allowed, true)) {
				throw new \InvalidArgumentException(sprintf('SEO robots "%s" value is invalid.', $field));
			}
			$values[$field] = $value;
		}
		foreach (['noarchive', 'noimageindex', 'nosnippet'] as $flag) {
			if (property_exists($robots, $flag)) {
				$values[$flag] = $this->booleanField($robots, $flag);
			}
		}

		return $values;
	}

	/** @return array<string,mixed> */
	private function validateSitemap(\stdClass $sitemap, bool $required): array
	{
		$this->assertFields($sitemap, ['enabled', 'news', 'video']);
		$values = [];
		if ($required || property_exists($sitemap, 'enabled')) {
			$values['enabled'] = $this->booleanField($sitemap, 'enabled');
		}
		if (property_exists($sitemap, 'news')) {
			$newsObj = $this->objectField($sitemap, 'news');
			$this->assertFields($newsObj, ['enabled', 'publicationName', 'publicationLanguage']);
			$news = [];
			if (property_exists($newsObj, 'enabled')) {
				$news['enabled'] = $this->booleanField($newsObj, 'enabled');
			}
			if (property_exists($newsObj, 'publicationName')) {
				$news['publicationName'] = $this->stringField($newsObj, 'publicationName', 160);
			}
			if (property_exists($newsObj, 'publicationLanguage')) {
				$news['publicationLanguage'] = $this->stringField($newsObj, 'publicationLanguage', 16);
			}
			if ([] !== $news) {
				$values['news'] = $news;
			}
		}
		if (property_exists($sitemap, 'video')) {
			$videoObj = $this->objectField($sitemap, 'video');
			$this->assertFields($videoObj, ['enabled']);
			if (property_exists($videoObj, 'enabled')) {
				$values['video'] = ['enabled' => $this->booleanField($videoObj, 'enabled')];
			}
		}

		return $values;
	}

	/** @return array<string,string> */
	private function validateCrawlers(\stdClass $crawlers, bool $required): array
	{
		$this->assertFields($crawlers, ['aiAccess', 'customRobotsPrepend', 'customRobotsAppend']);
		$values = [];
		if ($required || property_exists($crawlers, 'aiAccess')) {
			$value = $this->stringField($crawlers, 'aiAccess', 8);
			if (!in_array($value, ['allow', 'disallow'], true)) {
				throw new \InvalidArgumentException('Crawler AI access must be allow or disallow.');
			}
			$values['aiAccess'] = $value;
		}
		foreach (['customRobotsPrepend', 'customRobotsAppend'] as $customField) {
			if (property_exists($crawlers, $customField)) {
				$raw = $crawlers->$customField;
				if (!is_string($raw) || 1 !== preg_match('//u', $raw) || strlen($raw) > 16384) {
					throw new \InvalidArgumentException(sprintf('Crawler field "%s" must be valid UTF-8 up to 16 KiB.', $customField));
				}
				$values[$customField] = str_replace(["\r\n", "\r"], "\n", $raw);
			}
		}

		return $values;
	}

	/** @return array<string,mixed> */
	private function validateLlms(\stdClass $llms, bool $required): array
	{
		$this->assertFields($llms, ['enabled', 'fullEnabled', 'summary', 'maxFullEntries', 'customIntroMarkdown', 'customSectionsMarkdown']);
		$values = [];
		if ($required || property_exists($llms, 'enabled')) {
			$values['enabled'] = $this->requiredBoolean($llms, 'enabled');
		}
		if ($required || property_exists($llms, 'fullEnabled')) {
			$values['fullEnabled'] = $this->requiredBoolean($llms, 'fullEnabled');
		}
		if ($required || property_exists($llms, 'summary')) {
			if (!property_exists($llms, 'summary')) {
				throw new \InvalidArgumentException('LLMs field "summary" is required.');
			}
			$values['summary'] = $this->stringField($llms, 'summary', self::MAX_DESCRIPTION_LENGTH);
		}
		if ($required || property_exists($llms, 'maxFullEntries')) {
			$rawMax = $llms->maxFullEntries ?? null;
			if (!is_int($rawMax) || $rawMax < 1 || $rawMax > self::MAX_LLMS_FULL_ENTRIES) {
				throw new \InvalidArgumentException(sprintf('LLMs field "maxFullEntries" must be an integer between 1 and %d.', self::MAX_LLMS_FULL_ENTRIES));
			}
			$values['maxFullEntries'] = $rawMax;
		}
		foreach (['customIntroMarkdown', 'customSectionsMarkdown'] as $mdField) {
			if (property_exists($llms, $mdField)) {
				$raw = $llms->$mdField;
				if (!is_string($raw) || 1 !== preg_match('//u', $raw) || strlen($raw) > 32768) {
					throw new \InvalidArgumentException(sprintf('LLMs field "%s" must be valid UTF-8 up to 32 KiB.', $mdField));
				}
				$values[$mdField] = str_replace(["\r\n", "\r"], "\n", $raw);
			}
		}

		return $values;
	}

	/** @return array<string,mixed> */
	private function validateKnowledgeGraph(\stdClass $kg): array
	{
		$this->assertFields($kg, ['entityKind', 'source', 'businessId', 'locationId', 'userId', 'name', 'legalName', 'alternateName', 'description', 'logoUrl', 'sameAs', 'jobTitle', 'websiteSearchAction', 'searchUrlTemplate', 'subsetRules']);
		$values = [];
		if (property_exists($kg, 'entityKind')) {
			$kind = $this->stringField($kg, 'entityKind', 16);
			if (!in_array($kind, ['organization', 'person'], true)) {
				throw new \InvalidArgumentException('Knowledge Graph entityKind must be organization or person.');
			}
			$values['entityKind'] = $kind;
		}
		if (property_exists($kg, 'source')) {
			$src = $this->stringField($kg, 'source', 24);
			if (!in_array($src, ['manual', 'business_entity', 'user'], true)) {
				throw new \InvalidArgumentException('Knowledge Graph source is invalid.');
			}
			$values['source'] = $src;
		}
		foreach (['businessId', 'locationId', 'userId'] as $idField) {
			if (property_exists($kg, $idField) && null !== $kg->$idField) {
				if (!is_int($kg->$idField) || $kg->$idField < 1) {
					throw new \InvalidArgumentException(sprintf('Knowledge Graph "%s" must be a positive integer.', $idField));
				}
				$values[$idField] = $kg->$idField;
			}
		}
		foreach (['name' => 200, 'legalName' => 200, 'alternateName' => 200, 'description' => 1000, 'jobTitle' => 120, 'searchUrlTemplate' => 255] as $f => $max) {
			if (property_exists($kg, $f)) {
				$values[$f] = $this->stringField($kg, $f, $max);
			}
		}
		if (property_exists($kg, 'logoUrl')) {
			$logo = $this->stringField($kg, 'logoUrl', self::MAX_IMAGE_URL_LENGTH);
			if ('' !== $logo && !UriHelper::isSafeInternalPath($logo) && null === UriHelper::parseAbsoluteAuthorityUrl($logo, ['https'], allowCredentials: false)) {
				throw new \InvalidArgumentException('Knowledge Graph logoUrl must be an HTTPS or root-relative URL.');
			}
			$values['logoUrl'] = $logo;
		}
		if (property_exists($kg, 'websiteSearchAction')) {
			$values['websiteSearchAction'] = $this->booleanField($kg, 'websiteSearchAction');
		}
		if (property_exists($kg, 'sameAs') && is_array($kg->sameAs)) {
			$urls = [];
			foreach (array_slice($kg->sameAs, 0, 20) as $u) {
				if (is_string($u) && '' !== trim($u) && null !== UriHelper::parseAbsoluteAuthorityUrl(trim($u), ['https', 'http'], allowCredentials: false)) {
					$urls[] = trim($u);
				}
			}
			$values['sameAs'] = $urls;
		}
		if (property_exists($kg, 'subsetRules') && is_array($kg->subsetRules)) {
			$rules = [];
			foreach (array_slice($kg->subsetRules, 0, 30) as $r) {
				if ($r instanceof \stdClass) {
					$rules[] = (array) $r;
				} elseif (is_array($r)) {
					$rules[] = $r;
				}
			}
			$values['subsetRules'] = $rules;
		}

		return $values;
	}

	/** @return array<string,mixed> */
	private function validateBreadcrumbs(\stdClass $bc): array
	{
		$this->assertFields($bc, ['homeLabel', 'separator', 'showCurrent']);
		$values = [];
		if (property_exists($bc, 'homeLabel')) {
			$values['homeLabel'] = $this->stringField($bc, 'homeLabel', 120);
		}
		if (property_exists($bc, 'separator')) {
			$values['separator'] = $this->stringField($bc, 'separator', 16);
		}
		if (property_exists($bc, 'showCurrent')) {
			$values['showCurrent'] = $this->booleanField($bc, 'showCurrent');
		}

		return $values;
	}

	/** @return array<string,mixed> */
	private function validateStructuredData(\stdClass $sd, bool $required): array
	{
		$this->assertFields($sd, ['enabledTypes', 'customSchemas']);
		$values = [];

		if ($required || property_exists($sd, 'enabledTypes')) {
			$rawEnabled = property_exists($sd, 'enabledTypes') ? $sd->enabledTypes : [];
			if ($rawEnabled instanceof \stdClass && [] === get_object_vars($rawEnabled)) {
				$rawEnabled = [];
			}
			if (!is_array($rawEnabled) || !array_is_list($rawEnabled)) {
				throw new \InvalidArgumentException('Field "enabledTypes" must be a list of built-in schema type keys.');
			}
			$validatedTypes = [];
			foreach ($rawEnabled as $typeKey) {
				if (!is_string($typeKey) || !in_array($typeKey, BuiltInStructuredDataCatalog::TYPE_KEYS, true)) {
					throw new \InvalidArgumentException(sprintf('Unknown built-in structured data type "%s".', (string) $typeKey));
				}
				if (!in_array($typeKey, $validatedTypes, true)) {
					$validatedTypes[] = $typeKey;
				}
			}
			$values['enabledTypes'] = $validatedTypes;
		}

		if ($required || property_exists($sd, 'customSchemas')) {
			$rawMap = property_exists($sd, 'customSchemas') ? $sd->customSchemas : new \stdClass();
			if (is_array($rawMap) && [] === $rawMap) {
				$rawMap = new \stdClass();
			}
			if (!$rawMap instanceof \stdClass) {
				throw new \InvalidArgumentException('Field "customSchemas" must be an object map.');
			}
			$customSchemas = $this->validateCustomSchemas($rawMap);
			if ([] !== $customSchemas || $required || property_exists($sd, 'customSchemas')) {
				$values['customSchemas'] = $customSchemas;
			}
		}

		return $values;
	}

	/** @return array<string, array<string, mixed>> */
	private function validateCustomSchemas(\stdClass $map): array
	{
		$vars = get_object_vars($map);
		if (count($vars) > self::MAX_CUSTOM_SCHEMAS) {
			throw new \InvalidArgumentException(sprintf('Custom schemas must not exceed %d templates.', self::MAX_CUSTOM_SCHEMAS));
		}

		$validated = [];
		foreach ($vars as $slug => $template) {
			if (
				!is_string($slug) ||
				1 !== preg_match('/^[a-z][a-z0-9_-]{1,47}$/D', $slug) ||
				in_array($slug, ['constructor', 'prototype', '__proto__', 'proto', 'tostring', 'valueof'], true)
			) {
				throw new \InvalidArgumentException(sprintf('Custom schema slug "%s" is invalid.', (string) $slug));
			}
			if (!$template instanceof \stdClass) {
				throw new \InvalidArgumentException(sprintf('Custom schema "%s" must be an object.', $slug));
			}
			$this->assertFields($template, ['label', 'schemaType', 'description', 'fields', 'staticProperties']);
			$label = $this->stringField($template, 'label', 100);
			if ('' === $label) {
				throw new \InvalidArgumentException(sprintf('Custom schema "%s" label is required.', $slug));
			}
			$schemaType = $this->stringField($template, 'schemaType', 64);
			if (!StructuredDataFieldSchema::isSafeSchemaTypeName($schemaType)) {
				throw new \InvalidArgumentException(sprintf('Custom schema "%s" schemaType must be a valid Schema.org type name.', $slug));
			}
			$description = property_exists($template, 'description') ? $this->stringField($template, 'description', 300) : '';

			$rawFields = property_exists($template, 'fields') ? $template->fields : [];
			if ($rawFields instanceof \stdClass && [] === get_object_vars($rawFields)) {
				$rawFields = [];
			}
			if (!is_array($rawFields) || !array_is_list($rawFields)) {
				throw new \InvalidArgumentException(sprintf('Custom schema "%s" fields must be a list.', $slug));
			}
			if (count($rawFields) > self::MAX_CUSTOM_SCHEMA_FIELDS) {
				throw new \InvalidArgumentException(sprintf('Custom schema "%s" must not exceed %d fields.', $slug, self::MAX_CUSTOM_SCHEMA_FIELDS));
			}

			$fields = [];
			$declaredPaths = [];
			foreach ($rawFields as $idx => $fieldObj) {
				if (!$fieldObj instanceof \stdClass) {
					throw new \InvalidArgumentException(sprintf('Custom schema "%s" field #%d must be an object.', $slug, $idx));
				}
				$this->assertFields($fieldObj, ['property', 'label', 'type', 'nestedType', 'required', 'placeholder', 'options']);
				$property = $this->stringField($fieldObj, 'property', 128);
				if (!StructuredDataFieldSchema::isSafePropertyPath($property)) {
					throw new \InvalidArgumentException(sprintf('Custom schema "%s" field property "%s" is invalid.', $slug, $property));
				}
				if (isset($declaredPaths[$property])) {
					throw new \InvalidArgumentException(sprintf('Custom schema "%s" has duplicate field property "%s".', $slug, $property));
				}
				$fieldLabel = $this->stringField($fieldObj, 'label', 100);
				if ('' === $fieldLabel) {
					throw new \InvalidArgumentException(sprintf('Custom schema "%s" field "%s" requires a label.', $slug, $property));
				}
				$fieldType = $this->stringField($fieldObj, 'type', 24);
				if (!in_array($fieldType, StructuredDataFieldSchema::ALLOWED_TYPES, true) || 'repeater' === $fieldType) {
					throw new \InvalidArgumentException(sprintf('Custom schema "%s" field "%s" has unsupported type "%s".', $slug, $property, $fieldType));
				}
				$entry = [
					'property' => $property,
					'label' => $fieldLabel,
					'type' => $fieldType,
				];
				if (property_exists($fieldObj, 'nestedType') && '' !== ($nestedType = $this->stringField($fieldObj, 'nestedType', 64))) {
					if (!StructuredDataFieldSchema::isSafeSchemaTypeName($nestedType)) {
						throw new \InvalidArgumentException(sprintf('Custom schema "%s" field "%s" has invalid nestedType.', $slug, $property));
					}
					$entry['nestedType'] = $nestedType;
				}
				if (property_exists($fieldObj, 'required')) {
					$entry['required'] = $this->booleanField($fieldObj, 'required');
				}
				if (property_exists($fieldObj, 'placeholder') && '' !== ($placeholder = $this->stringField($fieldObj, 'placeholder', 150))) {
					$entry['placeholder'] = $placeholder;
				}
				if ('select' === $fieldType) {
					$rawOpts = property_exists($fieldObj, 'options') ? $fieldObj->options : new \stdClass();
					if (is_array($rawOpts) && [] === $rawOpts) {
						$rawOpts = new \stdClass();
					}
					if (!$rawOpts instanceof \stdClass || [] === get_object_vars($rawOpts)) {
						throw new \InvalidArgumentException(sprintf('Custom schema "%s" select field "%s" requires options.', $slug, $property));
					}
					$opts = [];
					foreach (get_object_vars($rawOpts) as $optKey => $optLabel) {
						if (!is_string($optKey) || '' === trim($optKey) || !is_string($optLabel) || '' === trim($optLabel)) {
							throw new \InvalidArgumentException(sprintf('Custom schema "%s" select field "%s" has invalid options.', $slug, $property));
						}
						$opts[trim($optKey)] = trim($optLabel);
					}
					$entry['options'] = $opts;
				}
				$declaredPaths[$property] = true;
				$fields[] = $entry;
			}

			$staticProperties = [];
			if (property_exists($template, 'staticProperties')) {
				$rawStatic = $template->staticProperties;
				if (is_array($rawStatic) && [] === $rawStatic) {
					$rawStatic = new \stdClass();
				}
				if (!$rawStatic instanceof \stdClass) {
					throw new \InvalidArgumentException(sprintf('Custom schema "%s" staticProperties must be an object.', $slug));
				}
				$staticVars = get_object_vars($rawStatic);
				if (count($staticVars) > self::MAX_CUSTOM_STATIC_PROPERTIES) {
					throw new \InvalidArgumentException(sprintf('Custom schema "%s" must not exceed %d static properties.', $slug, self::MAX_CUSTOM_STATIC_PROPERTIES));
				}
				foreach ($staticVars as $propKey => $propVal) {
					if (!is_string($propKey) || !StructuredDataFieldSchema::isSafePropertyPath($propKey)) {
						throw new \InvalidArgumentException(sprintf('Custom schema "%s" static property "%s" is invalid.', $slug, (string) $propKey));
					}
					if (is_string($propVal)) {
						if (1 !== preg_match('//u', $propVal) || 1 === preg_match('/\p{Cc}/u', $propVal) || mb_strlen(trim($propVal), 'UTF-8') > 300) {
							throw new \InvalidArgumentException(sprintf('Custom schema "%s" static property "%s" has invalid text.', $slug, $propKey));
						}
						$staticProperties[$propKey] = trim($propVal);
					} elseif (is_bool($propVal) || is_int($propVal) || (is_float($propVal) && is_finite($propVal))) {
						$staticProperties[$propKey] = $propVal;
					} else {
						throw new \InvalidArgumentException(sprintf('Custom schema "%s" static property "%s" must be scalar.', $slug, $propKey));
					}
					$declaredPaths[$propKey] = true;
				}
			}

			// Reject scalar-vs-object dot-notation collisions (e.g. `author` and `author.name`).
			$allPaths = array_keys($declaredPaths);
			foreach ($allPaths as $pathA) {
				$prefix = $pathA.'.';
				foreach ($allPaths as $pathB) {
					if (str_starts_with($pathB, $prefix)) {
						throw new \InvalidArgumentException(sprintf('Custom schema "%s" has conflicting property paths "%s" and "%s".', $slug, $pathA, $pathB));
					}
				}
			}

			$validated[$slug] = [
				'label' => $label,
				'schemaType' => $schemaType,
				'description' => $description,
				'fields' => $fields,
				'staticProperties' => $staticProperties,
			];
		}

		return $validated;
	}

	/** @return array<string,mixed> */
	private function validateAnalytics(\stdClass $analytics, bool $required, ?Site $site = null): array
	{
		$this->assertFields($analytics, ['ga4', 'clarity', 'connectors']);
		$values = [];
		foreach (['ga4', 'clarity'] as $provider) {
			if (!$required && !property_exists($analytics, $provider)) {
				continue;
			}
			$providerObject = $this->objectField($analytics, $provider);
			if ('ga4' === $provider) {
				$this->assertFields($providerObject, ['enabled', 'measurementId']);
				$providerValues = [];
				if ($required || property_exists($providerObject, 'enabled')) {
					$providerValues['enabled'] = $this->requiredBoolean($providerObject, 'enabled');
				}
				if ($required || property_exists($providerObject, 'measurementId')) {
					$providerValues['measurementId'] = $this->identifierField($providerObject, 'measurementId', '/^G-[A-Z0-9]{4,20}$/D', 22);
				}
				if ([] !== $providerValues) {
					$values[$provider] = $providerValues;
				}
				continue;
			}
			$this->assertFields($providerObject, ['enabled', 'projectId']);
			$providerValues = [];
			if ($required || property_exists($providerObject, 'enabled')) {
				$providerValues['enabled'] = $this->requiredBoolean($providerObject, 'enabled');
			}
			if ($required || property_exists($providerObject, 'projectId')) {
				$providerValues['projectId'] = $this->identifierField($providerObject, 'projectId', '/^[a-z0-9]{6,20}$/D', 20);
			}
			if ([] !== $providerValues) {
				$values[$provider] = $providerValues;
			}
		}
		if ($required || property_exists($analytics, 'connectors')) {
			$connectorMap = property_exists($analytics, 'connectors') ? $this->connectorMapField($analytics) : new \stdClass();
			$connectors = $this->validateConnectors($connectorMap, $required, $site);
			if ([] !== $connectors || $required) {
				$values['connectors'] = $connectors;
			}
		}

		return $values;
	}

	/** @return array<string,array<string,array{enabled?:bool,settings?:array<string,scalar>}>> */
	private function validateConnectors(\stdClass $input, bool $application, ?Site $site): array
	{
		$registered = null === $this->analyticsConnectors ? [] : (null === $site ? $this->analyticsConnectors->all() : $this->analyticsConnectors->forSite($site));
		$validated = [];
		foreach (get_object_vars($input) as $pluginSlug => $connectorMap) {
			if (!is_string($pluginSlug) || 1 !== preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $pluginSlug) || !$connectorMap instanceof \stdClass) {
				throw new \InvalidArgumentException('Analytics connectors must be mapped by plugin slug and connector ID.');
			}
			foreach (get_object_vars($connectorMap) as $connectorId => $config) {
				$key = $pluginSlug.'.'.$connectorId;
				if (!is_string($connectorId) || 1 !== preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $connectorId) || !array_key_exists($key, $registered)) {
					throw new \InvalidArgumentException(sprintf('Analytics connector "%s" is unknown or inactive for this owner.', $key));
				}
				if (!$config instanceof \stdClass) {
					throw new \InvalidArgumentException(sprintf('Analytics connector "%s" config must be an object.', $key));
				}
				$this->assertFields($config, ['enabled', 'settings']);
				$entry = [];
				$enabled = false;
				if ($application || property_exists($config, 'enabled')) {
					$entry['enabled'] = $this->requiredBoolean($config, 'enabled');
					$enabled = $entry['enabled'];
				}
				if ($application || property_exists($config, 'settings')) {
					if (!property_exists($config, 'settings') && $application && $enabled) {
						throw new \InvalidArgumentException(sprintf('Analytics connector "%s" settings must be an object.', $key));
					}
					$settingsObject = property_exists($config, 'settings') ? $this->objectField($config, 'settings') : new \stdClass();
					$entry['settings'] = $this->analyticsConnectors->validateConfig($key, get_object_vars($settingsObject), !$application || !$enabled);
				}
				$validated[$pluginSlug][$connectorId] = $entry;
			}
		}

		return $validated;
	}

	private function stripInvalidStoredConnectors(\stdClass $settings, ?Site $site = null, bool $isSiteOverride = false): \stdClass
	{
		if (!property_exists($settings, 'analytics') || !$settings->analytics instanceof \stdClass) {
			return $settings;
		}

		$analytics = $settings->analytics;
		if (!property_exists($analytics, 'connectors')) {
			return $settings;
		}
		if (!$analytics->connectors instanceof \stdClass) {
			if ($isSiteOverride) {
				unset($analytics->connectors);
			} else {
				$analytics->connectors = new \stdClass();
			}

			return $settings;
		}

		$available = null === $this->analyticsConnectors ?
			[] :
			(null === $site ? $this->analyticsConnectors->all() : $this->analyticsConnectors->forSite($site));
		$connectorMap = $analytics->connectors;
		$validatedMap = new \stdClass();

		foreach (get_object_vars($connectorMap) as $pluginSlug => $connectors) {
			if (!is_string($pluginSlug) || !$connectors instanceof \stdClass) {
				continue;
			}
			$validConnectors = new \stdClass();
			foreach (get_object_vars($connectors) as $connectorId => $configuration) {
				$key = $pluginSlug.'.'.$connectorId;
				if (!is_string($connectorId) || !isset($available[$key]) || !$configuration instanceof \stdClass) {
					continue;
				}

				try {
					$this->assertFields($configuration, ['enabled', 'settings']);
					$entry = new \stdClass();
					$enabled = false;
					if (!$isSiteOverride) {
						$enabled = $this->requiredBoolean($configuration, 'enabled');
						$entry->enabled = $enabled;
					} elseif (property_exists($configuration, 'enabled')) {
						$enabled = $this->booleanField($configuration, 'enabled');
						$entry->enabled = $enabled;
					}

					if (!$isSiteOverride || property_exists($configuration, 'settings')) {
						if (!property_exists($configuration, 'settings') && !$isSiteOverride && $enabled) {
							throw new \InvalidArgumentException('Connector settings are required when enabled.');
						}
						$rawSettings = property_exists($configuration, 'settings') ? $this->objectField($configuration, 'settings') : new \stdClass();
						$validatedSettings = $this->analyticsConnectors->validateConfig($key, get_object_vars($rawSettings), $isSiteOverride || !$enabled);
						$entry->settings = (object) $validatedSettings;
					}

					if ([] !== get_object_vars($entry)) {
						$validConnectors->{$connectorId} = $entry;
					}
				} catch (\InvalidArgumentException) {
					// Ignore a stale/bad connector entry without discarding SEO or crawler settings.
				}
			}
			if ([] !== get_object_vars($validConnectors)) {
				$validatedMap->{$pluginSlug} = $validConnectors;
			}
		}

		if ($isSiteOverride && [] === get_object_vars($validatedMap)) {
			unset($analytics->connectors);
		} else {
			$analytics->connectors = $validatedMap;
		}

		return $settings;
	}

	private function requiredBoolean(\stdClass $object, string $field): bool
	{
		if (!property_exists($object, $field)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" is required.', $field));
		}

		return $this->booleanField($object, $field);
	}

	private function booleanField(\stdClass $object, string $field): bool
	{
		$value = $object->{$field} ?? null;
		if (!is_bool($value)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a boolean.', $field));
		}

		return $value;
	}

	private function identifierField(\stdClass $object, string $field, string $pattern, int $maximumLength): string
	{
		$value = $this->stringField($object, $field, $maximumLength);
		if ('' !== $value && 1 !== preg_match($pattern, $value)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" has an invalid identifier.', $field));
		}

		return $value;
	}

	/** @return string|array<string,mixed> */
	private function socialImageField(\stdClass $object, string $field): string|array
	{
		$raw = $object->{$field} ?? null;
		if (null === $raw) {
			return '';
		}
		if (is_string($raw)) {
			return $this->urlField($object, $field);
		}
		if (!$raw instanceof \stdClass) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a URL string or media object.', $field));
		}

		$this->assertFields($raw, [
			'source',
			'assetId',
			'publicToken',
			'url',
			'previewUrl',
			'thumbnailUrl',
			'mimeType',
			'width',
			'height',
			'focalPoint',
			'dominantColor',
			'defaultAlt',
		]);
		$source = strtolower($this->stringField($raw, 'source', 16));

		if ('empty' === $source) {
			return '';
		}

		if ('asset' === $source) {
			$rawAssetId = property_exists($raw, 'assetId') ? $raw->assetId : null;
			if (null === $rawAssetId || '' === $rawAssetId) {
				return '';
			}
			$assetId = null;
			if (is_int($rawAssetId) && $rawAssetId > 0) {
				$assetId = $rawAssetId;
			} elseif (is_string($rawAssetId) && ctype_digit(trim($rawAssetId)) && (int) trim($rawAssetId) > 0) {
				$assetId = (int) trim($rawAssetId);
			}
			if (null === $assetId) {
				throw new \InvalidArgumentException(sprintf('Field "%s" assetId must be a positive integer.', $field));
			}

			$result = [
				'source' => 'asset',
				'assetId' => $assetId,
			];

			if (property_exists($raw, 'publicToken') && null !== $raw->publicToken && '' !== $raw->publicToken) {
				$token = strtolower($this->stringField($raw, 'publicToken', 64));
				if (1 !== preg_match('/^[a-f0-9]{64}$/', $token)) {
					throw new \InvalidArgumentException(sprintf('Field "%s" publicToken is invalid.', $field));
				}
				$result['publicToken'] = $token;
			}

			foreach (['url', 'previewUrl', 'thumbnailUrl'] as $urlKey) {
				if (property_exists($raw, $urlKey) && null !== $raw->{$urlKey} && '' !== $raw->{$urlKey}) {
					$url = $this->urlField($raw, $urlKey);
					if ('' !== $url) {
						$result[$urlKey] = $url;
					}
				}
			}

			if (property_exists($raw, 'focalPoint') && null !== $raw->focalPoint) {
				$focal = $raw->focalPoint;
				if (
					!$focal instanceof \stdClass ||
					!property_exists($focal, 'x') ||
					!property_exists($focal, 'y') ||
					(!is_int($focal->x) && !is_float($focal->x)) ||
					(!is_int($focal->y) && !is_float($focal->y))
				) {
					throw new \InvalidArgumentException(sprintf('Field "%s" focalPoint must provide numeric x and y coordinates.', $field));
				}
				$x = (float) $focal->x;
				$y = (float) $focal->y;
				if (!is_finite($x) || !is_finite($y) || $x < 0.0 || $x > 1.0 || $y < 0.0 || $y > 1.0) {
					throw new \InvalidArgumentException(sprintf('Field "%s" focalPoint coordinates must be between 0.0 and 1.0.', $field));
				}
				$result['focalPoint'] = ['x' => $x, 'y' => $y];
			}

			return $result;
		}

		if ('url' === $source) {
			if (!property_exists($raw, 'url') || null === $raw->url) {
				return '';
			}
			$url = $this->urlField($raw, 'url');
			if ('' === $url) {
				return '';
			}

			return [
				'source' => 'url',
				'url' => $url,
			];
		}

		throw new \InvalidArgumentException(sprintf('Field "%s" media source must be "asset" or "url".', $field));
	}

	private function urlField(\stdClass $object, string $field): string
	{
		$value = $this->stringField($object, $field, self::MAX_IMAGE_URL_LENGTH);
		if ('' === $value) {
			return '';
		}
		if (1 === preg_match('/\s/u', $value) || str_contains($value, '\\') || 1 === preg_match('/%(?![A-F0-9]{2})/i', $value)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a safe URL.', $field));
		}
		if (str_starts_with($value, '/')) {
			if (!UriHelper::isSafeInternalPath($value)) {
				throw new \InvalidArgumentException(sprintf('Field "%s" must be HTTPS or root-relative.', $field));
			}

			return $value;
		}
		if (null === UriHelper::parseAbsoluteAuthorityUrl($value, ['https'], allowCredentials: false)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be HTTPS or root-relative.', $field));
		}

		return $value;
	}

	private function stringField(\stdClass $object, string $field, int $maximumLength): string
	{
		$value = $object->{$field} ?? null;
		if (!is_string($value) || 1 !== preg_match('//u', $value) || 1 === preg_match('/\p{Cc}/u', $value)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be valid text.', $field));
		}
		$value = trim($value);
		$length = preg_match_all('/./us', $value);
		if (false === $length || $length > $maximumLength) {
			throw new \InvalidArgumentException(sprintf('Field "%s" exceeds its maximum length.', $field));
		}

		return $value;
	}

	private function objectField(\stdClass $object, string $field): \stdClass
	{
		$value = $object->{$field} ?? null;
		if (!$value instanceof \stdClass) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be an object.', $field));
		}

		return $value;
	}

	private function connectorMapField(\stdClass $analytics): \stdClass
	{
		$value = $analytics->connectors;
		if ($value instanceof \stdClass) {
			return $value;
		}
		if (is_array($value) && [] === $value) {
			return new \stdClass();
		}

		throw new \InvalidArgumentException('Field "connectors" must be an object map.');
	}

	/** @param list<string> $allowed */
	private function assertFields(\stdClass $object, array $allowed): void
	{
		foreach (array_keys(get_object_vars($object)) as $field) {
			if (!in_array($field, $allowed, true)) {
				throw new \InvalidArgumentException(sprintf('Unknown settings field "%s".', $field));
			}
		}
	}

	private function assertVersion(\stdClass $object): void
	{
		if (!property_exists($object, 'version') || 1 !== $object->version) {
			throw new \InvalidArgumentException('Settings version must be 1.');
		}
	}

	/** @param array<array-key,mixed> $values */
	private function objectFromStored(array $values): ?\stdClass
	{
		$object = new \stdClass();
		foreach ($values as $key => $value) {
			if (!is_string($key)) {
				return null;
			}
			$object->{$key} = $this->storedValueToObject($value);
		}

		return $object;
	}

	private function storedValueToObject(mixed $value): mixed
	{
		if (!is_array($value)) {
			return $value;
		}
		if ([] !== $value && array_is_list($value)) {
			return array_map(fn (mixed $item): mixed => $this->storedValueToObject($item), $value);
		}
		$object = new \stdClass();
		foreach ($value as $key => $nested) {
			if (!is_string($key)) {
				return $value;
			}
			$object->{$key} = $this->storedValueToObject($nested);
		}

		return $object;
	}
}
