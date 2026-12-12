<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;

/**
 * Immutable context passed to {@see StructuredDataProviderInterface} services
 * during JSON-LD `@graph` resolution.
 */
final readonly class StructuredDataContext
{
	/**
	 * @param array<string, mixed> $pageSettings           Normalized page SEO settings
	 * @param array<string, mixed> $openGraph              Resolved OpenGraph metadata
	 * @param array<string, mixed> $structuredDataSettings Resolved `structuredData` site/app settings
	 */
	public function __construct(
		public Site $site,
		public ?DbObject $object,
		public ?Template $template,
		public string $pageTitle,
		public string $description,
		public string $pageUrl,
		public string $canonicalUrl,
		public string $siteName,
		public string $siteRoot,
		public string $organizationId,
		public string $websiteId,
		public array $pageSettings,
		public array $openGraph,
		public ?string $locale = null,
		public array $structuredDataSettings = [],
	) {
	}

	public function schemaType(): string
	{
		$raw = $this->pageSettings['iikiti_content_optimization_schema_type'] ?? '';

		return is_string($raw) ? trim($raw) : '';
	}

	/** @return array<string, mixed> */
	public function schemaData(): array
	{
		$raw = $this->pageSettings['iikiti_content_optimization_schema_data'] ?? [];

		return is_array($raw) ? $raw : [];
	}

	public function openGraphType(): string
	{
		$raw = $this->openGraph['type'] ?? '';

		return is_string($raw) ? trim($raw) : '';
	}

	public function openGraphImage(): string
	{
		$raw = $this->openGraph['image'] ?? '';

		return is_string($raw) ? trim($raw) : '';
	}

	public function customContentTypeSlug(): ?string
	{
		return $this->object instanceof CustomContentEntry ? $this->object->getContentTypeSlug() : null;
	}

	/**
	 * Read a non-secret scalar string property from a CustomContentEntry as a
	 * smart fallback when an explicit editor override is not set.
	 */
	public function entryStringProperty(string ...$names): string
	{
		if (!$this->object instanceof CustomContentEntry) {
			return '';
		}
		foreach ($names as $name) {
			$prop = $this->object->getProperties()->get($name);
			if (null === $prop || $prop->isSecret()) {
				continue;
			}
			$val = $prop->getValue();
			if (is_string($val) && '' !== trim($val)) {
				return trim($val);
			}
			if (is_int($val) || is_float($val)) {
				return (string) $val;
			}
		}

		return '';
	}
}
