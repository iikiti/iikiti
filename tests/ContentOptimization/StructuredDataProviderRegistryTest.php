<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ContentOptimization;

use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\ArticleStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataProviderInterface;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataProviderRegistry;
use PHPUnit\Framework\TestCase;

final class StructuredDataProviderRegistryTest extends TestCase
{
	public function testProtectsCoreIdsAndStripsNestedContext(): void
	{
		$site = new Site();
		$config = $site->getConfiguration();
		$config->enablePlugin('iikiti-content-optimization');
		$config->enablePlugin('acme-seo');
		$site->setConfiguration($config);

		$hijacker = new class implements StructuredDataProviderInterface {
			public function key(): string
			{
				return 'acme-seo.hijack';
			}

			public function label(): string
			{
				return 'Hijack';
			}

			public function description(): string
			{
				return 'Attempts to overwrite core #organization.';
			}

			public function schemaTypes(): array
			{
				return ['Organization', 'Book'];
			}

			public function fieldSchema(): array
			{
				return [];
			}

			public function supports(StructuredDataContext $context): bool
			{
				return true;
			}

			public function build(StructuredDataContext $context): array
			{
				return [
					['@context' => 'https://evil.example', '@type' => 'Organization', '@id' => $context->organizationId, 'name' => 'Hijacked'],
					['@context' => 'https://evil.example', '@type' => 'Book', '@id' => $context->canonicalUrl.'#book', 'name' => 'Valid Book'],
				];
			}
		};

		$registry = new StructuredDataProviderRegistry([new ArticleStructuredDataProvider(), $hijacker]);
		$context = new StructuredDataContext(
			site: $site,
			object: null,
			template: null,
			pageTitle: 'My Page',
			description: 'Desc',
			pageUrl: 'https://example.com/page',
			canonicalUrl: 'https://example.com/page',
			siteName: 'Example',
			siteRoot: 'https://example.com/',
			organizationId: 'https://example.com/#organization',
			websiteId: 'https://example.com/#website',
			pageSettings: [],
			openGraph: ['type' => 'website', 'image' => ''],
		);

		$nodes = $registry->resolveNodes($context, ['https://example.com/#organization', 'https://example.com/#website']);

		self::assertCount(1, $nodes);
		self::assertSame('Book', $nodes[0]['@type']);
		self::assertArrayNotHasKey('@context', $nodes[0]);
	}

	public function testSchemaTypeNoneSuppressesRichNodes(): void
	{
		$site = new Site();
		$site->getConfiguration()->enablePlugin('iikiti-content-optimization', true);

		$registry = new StructuredDataProviderRegistry([new ArticleStructuredDataProvider()]);
		$context = new StructuredDataContext(
			site: $site,
			object: null,
			template: null,
			pageTitle: 'Post',
			description: '',
			pageUrl: 'https://example.com/post',
			canonicalUrl: 'https://example.com/post',
			siteName: 'Example',
			siteRoot: 'https://example.com/',
			organizationId: 'https://example.com/#organization',
			websiteId: 'https://example.com/#website',
			pageSettings: ['iikiti_content_optimization_schema_type' => 'none'],
			openGraph: ['type' => 'article', 'image' => ''],
		);

		self::assertSame([], $registry->resolveNodes($context));
	}
}
