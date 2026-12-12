<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ContentOptimization;

use iikiti\CMS\Entity\Object\Site;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\ArticleStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\CourseStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\CustomSchemaStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\EventStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\FaqPageStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\HowToStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\JobPostingStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\LocalBusinessStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\PersonStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\ProductStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\RecipeStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\ReviewStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\ServiceStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\SoftwareApplicationStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\Provider\VideoObjectStructuredDataProvider;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataProviderRegistry;
use PHPUnit\Framework\TestCase;

final class RichStructuredDataProvidersTest extends TestCase
{
	private function registry(): StructuredDataProviderRegistry
	{
		return new StructuredDataProviderRegistry([
			new ArticleStructuredDataProvider(),
			new FaqPageStructuredDataProvider(),
			new HowToStructuredDataProvider(),
			new ProductStructuredDataProvider(),
			new EventStructuredDataProvider(),
			new LocalBusinessStructuredDataProvider(),
			new PersonStructuredDataProvider(),
			new RecipeStructuredDataProvider(),
			new CourseStructuredDataProvider(),
			new JobPostingStructuredDataProvider(),
			new SoftwareApplicationStructuredDataProvider(),
			new VideoObjectStructuredDataProvider(),
			new ReviewStructuredDataProvider(),
			new ServiceStructuredDataProvider(),
			new CustomSchemaStructuredDataProvider(),
		]);
	}

	/**
	 * @param array<string, mixed> $schemaData
	 * @param array<string, mixed> $sdSettings
	 */
	private function context(string $schemaType, array $schemaData, array $sdSettings = []): StructuredDataContext
	{
		$site = new Site();
		$site->getConfiguration()->enablePlugin('iikiti-content-optimization', true);

		return new StructuredDataContext(
			site: $site,
			object: null,
			template: null,
			pageTitle: 'Sample Title',
			description: 'Sample Description',
			pageUrl: 'https://example.com/item',
			canonicalUrl: 'https://example.com/item',
			siteName: 'Example',
			siteRoot: 'https://example.com/',
			organizationId: 'https://example.com/#organization',
			websiteId: 'https://example.com/#website',
			pageSettings: [
				'iikiti_content_optimization_schema_type' => $schemaType,
				'iikiti_content_optimization_schema_data' => $schemaData,
			],
			openGraph: ['type' => 'website', 'image' => 'https://example.com/img.jpg'],
			locale: 'en-US',
			structuredDataSettings: $sdSettings,
		);
	}

	public function testEmitsFaqPageAndEventAndFailsClosedOnIncompleteEvent(): void
	{
		$registry = $this->registry();

		$faqNodes = $registry->resolveNodes($this->context('faq_page', [
			'items' => [['question' => 'What is iikiti?', 'answer' => 'A modern CMS.']],
		]));
		self::assertCount(1, $faqNodes);
		self::assertSame('FAQPage', $faqNodes[0]['@type']);
		self::assertSame('What is iikiti?', $faqNodes[0]['mainEntity'][0]['name']);

		$eventNodes = $registry->resolveNodes($this->context('event', [
			'startDate' => '2026-12-20T18:00:00Z',
			'locationName' => 'Main Hall',
		]));
		self::assertCount(1, $eventNodes);
		self::assertSame('Event', $eventNodes[0]['@type']);

		// Incomplete Event without startDate fails closed to empty.
		self::assertSame([], $registry->resolveNodes($this->context('event', ['locationName' => 'No Date'])));
	}

	public function testEmitsCustomSchemaWithDotNotationAndNestedType(): void
	{
		$registry = $this->registry();
		$sdSettings = [
			'enabledTypes' => [],
			'customSchemas' => [
				'podcast-episode' => [
					'label' => 'Podcast Episode',
					'schemaType' => 'PodcastEpisode',
					'description' => '',
					'fields' => [
						['property' => 'episodeNumber', 'label' => 'Episode #', 'type' => 'number'],
						['property' => 'partOfSeries.name', 'label' => 'Series', 'type' => 'text', 'nestedType' => 'PodcastSeries'],
					],
					'staticProperties' => ['inLanguage' => 'en'],
				],
			],
		];

		$nodes = $registry->resolveNodes($this->context('custom:podcast-episode', [
			'episodeNumber' => '42',
			'partOfSeries.name' => 'The CMS Show',
		], $sdSettings));

		self::assertCount(1, $nodes);
		self::assertSame('PodcastEpisode', $nodes[0]['@type']);
		self::assertSame('42', $nodes[0]['episodeNumber']);
		self::assertSame('en', $nodes[0]['inLanguage']);
		self::assertSame(['@type' => 'PodcastSeries', 'name' => 'The CMS Show'], $nodes[0]['partOfSeries']);
	}

	public function testEmitsAllRemainingBuiltInSchemaTypes(): void
	{
		$registry = $this->registry();

		$cases = [
			['article', ['articleType' => 'BlogPosting', 'authorName' => 'Jane'], 'BlogPosting'],
			['how_to', ['steps' => [['text' => 'Step 1']]], 'HowTo'],
			['product', ['sku' => 'SKU-1', 'price' => '19.99', 'priceCurrency' => 'USD'], 'Product'],
			['local_business', ['businessType' => 'Restaurant', 'telephone' => '555-0100'], 'Restaurant'],
			['person', ['jobTitle' => 'Engineer'], 'Person'],
			['recipe', ['ingredients' => ['Flour'], 'instructions' => [['text' => 'Mix']]], 'Recipe'],
			['course', ['courseCode' => 'CS101'], 'Course'],
			['job_posting', ['title' => 'Senior Dev', 'datePosted' => '2026-12-12'], 'JobPosting'],
			['software_application', ['applicationCategory' => 'DeveloperApplication'], 'SoftwareApplication'],
			['video_object', ['name' => 'Demo', 'uploadDate' => '2026-12-12'], 'VideoObject'],
			['review', ['itemReviewedName' => 'Widget', 'ratingValue' => '5'], 'Review'],
			['service', ['serviceType' => 'Consulting'], 'Service'],
		];

		foreach ($cases as [$typeKey, $data, $expectedType]) {
			$nodes = $registry->resolveNodes($this->context($typeKey, $data));
			self::assertCount(1, $nodes, sprintf('Expected 1 node for "%s".', $typeKey));
			self::assertSame($expectedType, $nodes[0]['@type']);
		}
	}
}
