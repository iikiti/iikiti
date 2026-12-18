<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Importers;

use iikiti\Extension\Importers\Driver\CsvDriver;
use iikiti\Extension\Importers\Driver\DrupalDriver;
use iikiti\Extension\Importers\Driver\MarkdownDriver;
use iikiti\Extension\Importers\Driver\WordPressWxrDriver;
use iikiti\Extension\Importers\Dto\ImportMapping;
use iikiti\Extension\Importers\Dto\ImportOptions;
use iikiti\Extension\Importers\Dto\ImportSource;
use iikiti\Extension\Importers\Dto\NormalizedImportRecord;
use iikiti\Extension\Importers\Service\FrontmatterParser;
use iikiti\Extension\Importers\Service\ImportSourceIdMapper;
use iikiti\Extension\Importers\Service\ImportUrlValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;

final class DriversTest extends TestCase
{
	private string $tmpDir;

	protected function setUp(): void
	{
		$this->tmpDir = sys_get_temp_dir().'/iikiti-imp-drivers-'.bin2hex(random_bytes(4));
		new Filesystem()->mkdir($this->tmpDir);
	}

	protected function tearDown(): void
	{
		new Filesystem()->remove($this->tmpDir);
	}

	public function testWordPressWxrDriverInspectsAndStreamsRecordsWithDependencies(): void
	{
		$wxr = <<<'XML'
			<?xml version="1.0" encoding="UTF-8"?>
			<rss version="2.0"
				xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/"
				xmlns:content="http://purl.org/rss/1.0/modules/content/"
				xmlns:wp="http://wordpress.org/export/1.2/">
			<channel>
				<wp:category>
					<wp:category_nicename>news</wp:category_nicename>
					<wp:cat_name><![CDATA[News]]></wp:cat_name>
				</wp:category>
				<item>
					<title>Hello WP</title>
					<link>https://old.example.com/2025/hello-wp/</link>
					<content:encoded><![CDATA[<p>Welcome to WordPress.</p>]]></content:encoded>
					<wp:post_id>10</wp:post_id>
					<wp:post_name>hello-wp</wp:post_name>
					<wp:status>publish</wp:status>
					<wp:post_type>post</wp:post_type>
					<wp:post_parent>0</wp:post_parent>
					<category domain="category" nicename="news"><![CDATA[News]]></category>
				</item>
			</channel>
			</rss>
			XML;
		$path = $this->tmpDir.'/export.xml';
		file_put_contents($path, $wxr);

		$driver = new WordPressWxrDriver(new ImportSourceIdMapper());
		$source = new ImportSource('upload', $this->tmpDir, $path);
		$options = new ImportOptions(createRedirects: true);

		$inspection = $driver->inspect($source, $options);
		self::assertSame(1, $inspection->sourceTypes[0]['count']);
		self::assertSame('category', $inspection->taxonomies[0]['slug']);

		$records = iterator_to_array($driver->streamRecords($source, new ImportMapping(), $options));
		$kinds = array_column(array_map(static fn (NormalizedImportRecord $r): array => ['kind' => $r->kind], $records), 'kind');
		self::assertContains(NormalizedImportRecord::KIND_TAXONOMY, $kinds);
		self::assertContains(NormalizedImportRecord::KIND_TAXONOMY_TERM, $kinds);
		self::assertContains(NormalizedImportRecord::KIND_CONTENT, $kinds);
		self::assertContains(NormalizedImportRecord::KIND_REDIRECT, $kinds);

		$content = array_values(array_filter($records, static fn (NormalizedImportRecord $r): bool => NormalizedImportRecord::KIND_CONTENT === $r->kind));
		self::assertNotEmpty($content[0]->dependsOnKeys);
	}

	public function testWordPressWxrHandlesEmptyDraftSlugAndBreaksParentCycles(): void
	{
		$wxr = <<<'XML'
			<?xml version="1.0" encoding="UTF-8"?>
			<rss version="2.0"
				xmlns:content="http://purl.org/rss/1.0/modules/content/"
				xmlns:wp="http://wordpress.org/export/1.2/">
			<channel>
				<item>
					<title>Draft One</title>
					<content:encoded><![CDATA[<p>One</p>]]></content:encoded>
					<wp:post_id>1</wp:post_id>
					<wp:post_name></wp:post_name>
					<wp:status>draft</wp:status>
					<wp:post_type>page</wp:post_type>
					<wp:post_parent>2</wp:post_parent>
				</item>
				<item>
					<title>Draft Two</title>
					<content:encoded><![CDATA[<p>Two</p>]]></content:encoded>
					<wp:post_id>2</wp:post_id>
					<wp:post_name></wp:post_name>
					<wp:status>draft</wp:status>
					<wp:post_type>page</wp:post_type>
					<wp:post_parent>1</wp:post_parent>
				</item>
			</channel>
			</rss>
			XML;
		$path = $this->tmpDir.'/cycle.xml';
		file_put_contents($path, $wxr);

		$driver = new WordPressWxrDriver(new ImportSourceIdMapper());
		$records = iterator_to_array($driver->streamRecords(new ImportSource('upload', $this->tmpDir, $path), new ImportMapping(), new ImportOptions(createRedirects: false)));
		$content = array_values(array_filter($records, static fn (NormalizedImportRecord $r): bool => NormalizedImportRecord::KIND_CONTENT === $r->kind));

		self::assertCount(2, $content);
		self::assertSame('draft-one', $content[0]->data['slug']);
		self::assertNull($content[0]->data['parentSourceId']);
		self::assertNull($content[1]->data['parentSourceId']);
	}

	public function testDrupalJsonApiRejectsCrossOriginEndpoint(): void
	{
		$driver = new DrupalDriver(new ImportSourceIdMapper(), new ImportUrlValidator(), new MockHttpClient());
		$source = new ImportSource(
			inputMode: 'remote_url',
			stagingDir: $this->tmpDir,
			remoteBaseUrl: 'https://legacy.example.com',
			remoteConfig: ['endpoint' => 'https://attacker.example/steal-token'],
			authHeader: 'Bearer secret',
		);

		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('same origin');
		$driver->inspect($source, new ImportOptions());
	}

	public function testCsvDriverDeduplicatesSharedMediaAndDuplicateIds(): void
	{
		$csv = "id,title,media\n1,First,https://cdn.example.com/shared.png\n1,Second,https://cdn.example.com/shared.png\n";
		$path = $this->tmpDir.'/dups.csv';
		file_put_contents($path, $csv);

		$driver = new CsvDriver(new ImportSourceIdMapper());
		$records = iterator_to_array($driver->streamRecords(
			new ImportSource('upload', $this->tmpDir, $path),
			new ImportMapping(),
			new ImportOptions(downloadRemoteMedia: true, createRedirects: false),
		));

		$keys = array_map(static fn (NormalizedImportRecord $r): string => $r->messageKey, $records);
		self::assertCount(count(array_unique($keys)), $keys, 'All emitted BatchMessage keys must be unique.');
		$media = array_filter($records, static fn (NormalizedImportRecord $r): bool => NormalizedImportRecord::KIND_MEDIA === $r->kind);
		self::assertCount(1, $media);
	}

	public function testDrupalJsonDriverParsesJsonApiDump(): void
	{
		$json = json_encode([
			'data' => [[
				'type' => 'node--article',
				'id' => '11111111-2222-3333-4444-555555555555',
				'attributes' => [
					'title' => 'Drupal Article',
					'body' => ['processed' => '<p>From Drupal</p>'],
					'status' => true,
					'path' => ['alias' => '/articles/drupal-article'],
				],
				'relationships' => [
					'field_tags' => ['data' => [['type' => 'taxonomy_term--tags', 'id' => 'term-uuid-1']]],
				],
			]],
			'included' => [[
				'type' => 'taxonomy_term--tags',
				'id' => 'term-uuid-1',
				'attributes' => ['name' => 'Migration'],
			]],
		], JSON_THROW_ON_ERROR);
		$path = $this->tmpDir.'/drupal.json';
		file_put_contents($path, $json);

		$driver = new DrupalDriver(new ImportSourceIdMapper(), new ImportUrlValidator(), new MockHttpClient());
		$source = new ImportSource('upload', $this->tmpDir, $path);
		$records = iterator_to_array($driver->streamRecords($source, new ImportMapping(), new ImportOptions(createRedirects: true)));

		$content = array_values(array_filter($records, static fn (NormalizedImportRecord $r): bool => NormalizedImportRecord::KIND_CONTENT === $r->kind));
		self::assertCount(1, $content);
		self::assertSame('Drupal Article', $content[0]->data['title']);
		self::assertSame('/articles/drupal-article', $content[0]->data['legacyPath']);
	}

	public function testMarkdownDriverParsesFrontmatterAndAliases(): void
	{
		$md = "---\ntitle: Guide\nslug: guide\ntags:\n  - docs\naliases:\n  - /old-guide\n---\n\n# Heading\n\nBody text.\n";
		$path = $this->tmpDir.'/guide.md';
		file_put_contents($path, $md);

		$driver = new MarkdownDriver(new FrontmatterParser(), new ImportSourceIdMapper());
		$source = new ImportSource('upload', $this->tmpDir, $path);
		$records = iterator_to_array($driver->streamRecords($source, new ImportMapping(), new ImportOptions(createRedirects: true)));

		$redirects = array_values(array_filter($records, static fn (NormalizedImportRecord $r): bool => NormalizedImportRecord::KIND_REDIRECT === $r->kind));
		self::assertCount(1, $redirects);
		self::assertSame('/old-guide', $redirects[0]->data['oldPath']);
	}

	public function testCsvDriverStreamsWithBomAndTaxonomies(): void
	{
		$csv = "\xEF\xBB\xBFtitle,slug,body,categories,legacy_url\n\"First Post\",first-post,\"<p>Hello</p>\",\"News,Updates\",/old/first\n";
		$path = $this->tmpDir.'/rows.csv';
		file_put_contents($path, $csv);

		$driver = new CsvDriver(new ImportSourceIdMapper());
		$source = new ImportSource('upload', $this->tmpDir, $path);
		$records = iterator_to_array($driver->streamRecords($source, new ImportMapping(), new ImportOptions(createRedirects: true)));

		$terms = array_values(array_filter($records, static fn (NormalizedImportRecord $r): bool => NormalizedImportRecord::KIND_TAXONOMY_TERM === $r->kind));
		self::assertCount(2, $terms);
		$content = array_values(array_filter($records, static fn (NormalizedImportRecord $r): bool => NormalizedImportRecord::KIND_CONTENT === $r->kind));
		self::assertSame('First Post', $content[0]->data['title']);
	}
}
