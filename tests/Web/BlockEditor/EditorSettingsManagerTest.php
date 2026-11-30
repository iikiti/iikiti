<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Web\BlockEditor;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Web\BlockEditor\EditorSettingsManager;
use PHPUnit\Framework\TestCase;

final class EditorSettingsManagerTest extends TestCase
{
	public function testStatePrefersDraftAndPreservesPublishedSettingsWhenNoDraftExists(): void
	{
		$page = $this->object(Page::class);
		$page->setProperty('settings', ['title' => 'Published', 'plugin' => ['keep' => true]]);
		$page->setProperty('settings_draft', ['title' => 'Draft', 'plugin' => ['keep' => true]]);
		$page->setProperty('settings_version', 4);
		$manager = new EditorSettingsManager(self::createStub(EntityManagerInterface::class));

		self::assertSame([
			'values' => ['title' => 'Draft', 'plugin' => ['keep' => true]],
			'version' => 4,
			'hasDraft' => true,
		], $manager->state($page));

		$page->setProperty('settings_draft', null);
		self::assertSame(['title' => 'Published', 'plugin' => ['keep' => true]], $manager->state($page)['values']);
	}

	public function testFindTargetRestrictsSiteHomeToCurrentSite(): void
	{
		$page = $this->object(Page::class);
		$template = $this->object(Template::class);
		$repository = self::createStub(EntityRepository::class);
		$repository->method('find')->willReturnCallback(fn (int $id) => 10 === $id ? $page : $template);
		$entityManager = self::createStub(EntityManagerInterface::class);
		$entityManager->method('getRepository')->willReturn($repository);
		$manager = new EditorSettingsManager($entityManager);

		self::assertSame($page, $manager->findTarget('page', 10));
		self::assertSame($template, $manager->findTarget('template', 11));
		self::assertNull($manager->findTarget('template', 10));
		self::assertNull($manager->findTarget('object', 10));

		$site = $this->object(Site::class);
		$id = (new \ReflectionClass(DbObject::class))->getProperty('id');
		$id->setValue($site, 12);
		self::assertSame($site, $manager->findTarget('site_home', 12, $site));
		self::assertNull($manager->findTarget('site_home', 13, $site));
		self::assertNull($manager->findTarget('site_home', 12));
	}

	public function testSaveRejectsStaleSettingsVersionWithoutReplacingDraft(): void
	{
		$page = $this->object(Page::class);
		$page->setProperty('settings_draft', ['title' => 'Existing']);
		$page->setProperty('settings_version', 3);
		$entityManager = self::createStub(EntityManagerInterface::class);
		$manager = new EditorSettingsManager($entityManager);

		$result = $manager->save($page, ['title' => 'Stale'], '2');

		self::assertSame(['ok' => false, 'version' => 3, 'conflict' => true], $result);
		self::assertSame(['title' => 'Existing'], $page->getProperties()->get('settings_draft')?->getValue());
	}

	public function testSaveAndPublishMoveSettingsThroughDraftLifecycle(): void
	{
		$template = $this->object(Template::class);
		$template->setSettings(['legacy' => 'preserved']);
		$entityManager = self::createStub(EntityManagerInterface::class);
		$manager = new EditorSettingsManager($entityManager);

		$saved = $manager->save($template, ['legacy' => 'updated', 'seoTitle' => 'Home'], '0');
		self::assertSame(['ok' => true, 'version' => 1, 'conflict' => false], $saved);
		self::assertSame(['legacy' => 'preserved'], $template->getSettings());
		self::assertSame(['legacy' => 'updated', 'seoTitle' => 'Home'], $manager->state($template)['values']);

		$published = $manager->publish($template, '1');
		self::assertSame(['ok' => true, 'version' => 2, 'conflict' => false, 'hasDraft' => false], $published);
		self::assertSame(['legacy' => 'updated', 'seoTitle' => 'Home'], $template->getSettings());
		self::assertNull($template->getProperties()->get('settings_draft'));
		self::assertFalse($manager->state($template)['hasDraft']);
	}

	/**
	 * @template TObject of DbObject
	 *
	 * @param class-string<TObject> $class
	 *
	 * @return TObject
	 */
	private function object(string $class): DbObject
	{
		$object = new $class();
		$properties = (new \ReflectionClass(DbObject::class))->getProperty('properties');
		$properties->setValue($object, new ArrayCollection());

		return $object;
	}
}
