<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\RelatedContent;

use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\Extension\RelatedContent\Presenter\CustomContentEntryPresenter;
use iikiti\Extension\RelatedContent\Presenter\PagePresenter;
use iikiti\Extension\RelatedContent\Service\DbObjectTypeResolver;
use PHPUnit\Framework\TestCase;

final class PresentersTest extends TestCase
{
	public function testDbObjectTypeResolverResolvesPageDiscriminatorWithoutOrmMetadata(): void
	{
		$page = new Page();
		self::assertSame('page', DbObjectTypeResolver::resolve($page));
	}

	public function testPagePresenterUsesNativeGettersAndDoesNotSliceStrings(): void
	{
		$page = new Page();
		$ref = new \ReflectionProperty($page, 'id');
		$ref->setValue($page, 12);
		$title = new ObjectProperty();
		$title->setName('title');
		$title->setValue('Trail Bikes');
		$page->getProperties()->set('title', $title);
		$page->setPagePath('bikes/trail');

		$desc = new ObjectProperty();
		$desc->setName('meta_description');
		$desc->setValue('Full-suspension bikes for rugged trails.');
		$page->getProperties()->set('meta_description', $desc);

		$presenter = new PagePresenter();
		self::assertTrue($presenter->supports('page'));
		self::assertTrue($presenter->isEligible($page));

		$views = $presenter->presentMany([$page]);
		self::assertArrayHasKey(12, $views);
		self::assertSame('Trail Bikes', $views[12]->title);
		self::assertSame('/bikes/trail', $views[12]->url);
		self::assertSame('Full-suspension bikes for rugged trails.', $views[12]->excerpt);
	}

	public function testCustomContentEntryPresenterUsesPathAndTitle(): void
	{
		$entry = new CustomContentEntry();
		$ref = new \ReflectionProperty($entry, 'id');
		$ref->setValue($entry, 55);
		$entry->setTitle('Maintenance Guide');
		$entry->setPath('docs/maintenance-guide');

		$presenter = new CustomContentEntryPresenter();
		self::assertTrue($presenter->supports('customcontententry'));
		self::assertTrue($presenter->isEligible($entry));

		$views = $presenter->presentMany([$entry]);
		self::assertArrayHasKey(55, $views);
		self::assertSame('Maintenance Guide', $views[55]->title);
		self::assertSame('/docs/maintenance-guide', $views[55]->url);
	}
}
