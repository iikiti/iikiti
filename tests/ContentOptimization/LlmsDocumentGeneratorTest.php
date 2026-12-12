<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ContentOptimization;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Web\BlockEditor\EditorSettingsManager;
use iikiti\Extension\ContentOptimization\Service\LlmsDocumentGenerator;
use PHPUnit\Framework\TestCase;

final class LlmsDocumentGeneratorTest extends TestCase
{
	public function testGeneratesCuratedIndexGroupingPagesAndCustomContentEntries(): void
	{
		$site = new Site();
		$site->setProperty('name', 'Acme Docs');
		$site->setProperty(Site::DOMAIN_PROPERTY_KEY, 'acme.example');
		$ref = new \ReflectionProperty($site, 'id');
		$ref->setValue($site, 7);

		$pages = self::createStub(PageRepository::class);
		$pages->method('findPublicDiscoveryBatchForSite')->willReturn([
			[
				'id' => 10,
				'path' => 'about',
				'title' => 'About Us',
				'settings' => ['iikiti_content_optimization_description' => 'Learn about Acme'],
				'blocks' => null,
				'localizedBlocks' => null,
			],
			[
				'id' => 11,
				'path' => 'secret-page',
				'title' => 'Excluded Page',
				'settings' => ['iikiti_content_optimization_llms_exclude' => 'exclude'],
				'blocks' => null,
				'localizedBlocks' => null,
			],
			[
				'id' => 12,
				'path' => 'noindex-page',
				'title' => 'Noindex Page',
				'settings' => ['iikiti_content_optimization_robots_index' => 'noindex'],
				'blocks' => null,
				'localizedBlocks' => null,
			],
			[
				'id' => 13,
				'path' => 'bad/(paren)',
				'title' => 'Unsafe Path',
				'settings' => [],
				'blocks' => null,
				'localizedBlocks' => null,
			],
		]);

		$def = new ContentTypeDefinition();
		$def->setSlug('article');
		$def->setLabel('Article');
		$def->setPluralLabel('Articles');
		$def->setHasPublicRoutes(true);
		$def->setFieldSchema([
			['name' => 'summary', 'label' => 'Summary', 'type' => 'textarea'],
			['name' => 'author_email', 'label' => 'Email', 'type' => 'email'],
		]);

		$contentTypes = self::createStub(ContentTypeDefinitionRepository::class);
		$contentTypes->method('findAvailableForSite')->willReturn([$def]);

		$entries = self::createStub(CustomContentEntryRepository::class);
		$entries->method('findPublicDiscoveryBatchForSite')->willReturn([
			[
				'id' => 20,
				'contentTypeSlug' => 'article',
				'path' => 'blog/launch',
				'title' => 'Launch Post',
				'settings' => ['iikiti_content_optimization_description' => 'We launched!'],
				'properties' => ['summary' => 'Full launch summary', 'author_email' => 'hidden@acme.example'],
				'blocks' => [['type' => 'paragraph', 'props' => ['text' => 'Hello world']]],
				'localizedBlocks' => null,
			],
		]);

		$editorSettings = new EditorSettingsManager(self::createStub(EntityManagerInterface::class));
		$site->setProperty('settings', ['iikiti_content_optimization_description' => 'Welcome home']);

		$generator = new LlmsDocumentGenerator($pages, $editorSettings, $entries, $contentTypes);
		$doc = $generator->generate(
			$site,
			'https://acme.example',
			['llms' => ['enabled' => true, 'fullEnabled' => true, 'summary' => 'Official Acme knowledge base.', 'maxFullEntries' => 50]],
			full: false,
			unconditionalNoindex: false,
			hasNoindexHeader: static fn (string $url): bool => false,
		);

		self::assertSame('text/markdown; charset=UTF-8', $doc['contentType']);
		self::assertStringContainsString('# Acme Docs', $doc['body']);
		self::assertStringContainsString('> Official Acme knowledge base.', $doc['body']);
		self::assertStringContainsString('## Pages', $doc['body']);
		self::assertStringContainsString('- [Home](https://acme.example/): Welcome home', $doc['body']);
		self::assertStringContainsString('- [About Us](https://acme.example/about): Learn about Acme', $doc['body']);
		self::assertStringContainsString('## Articles', $doc['body']);
		self::assertStringContainsString('- [Launch Post](https://acme.example/blog/launch): We launched!', $doc['body']);
		self::assertStringNotContainsString('secret-page', $doc['body']);
		self::assertStringNotContainsString('noindex-page', $doc['body']);
		self::assertStringNotContainsString('bad/(paren)', $doc['body']);

		$fullDoc = $generator->generate(
			$site,
			'https://acme.example',
			['llms' => ['enabled' => true, 'fullEnabled' => true, 'summary' => '', 'maxFullEntries' => 50]],
			full: true,
			unconditionalNoindex: false,
			hasNoindexHeader: static fn (string $url): bool => false,
		);

		self::assertStringContainsString('Source: https://acme.example/blog/launch', $fullDoc['body']);
		self::assertStringContainsString('**Summary:** Full launch summary', $fullDoc['body']);
		self::assertStringContainsString('Hello world', $fullDoc['body']);
		self::assertStringNotContainsString('hidden@acme.example', $fullDoc['body']);
	}
}
