<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\RelatedContent;

use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\Extension\RelatedContent\Service\PropertyTextHelper;
use PHPUnit\Framework\TestCase;

final class PropertyTextHelperTest extends TestCase
{
	public function testReadStringHandlesPlainScalarStringWithoutCharSlicing(): void
	{
		$page = new Page();
		$prop = new ObjectProperty();
		$prop->setName('meta_description');
		$prop->setValue('Mountain Bike Pro');
		$page->getProperties()->set('meta_description', $prop);

		self::assertSame('Mountain Bike Pro', PropertyTextHelper::readString($page, 'meta_description'));
	}

	public function testReadStringHandlesLocalizedArrayMap(): void
	{
		$page = new Page();
		$prop = new ObjectProperty();
		$prop->setName('description');
		$prop->setValue(['en' => 'Trail helmet', 'fr' => 'Casque']);
		$page->getProperties()->set('description', $prop);

		self::assertSame('Trail helmet', PropertyTextHelper::readString($page, 'description'));
	}

	public function testReadPositiveIntRejectsZeroAndNonNumeric(): void
	{
		$page = new Page();
		$good = new ObjectProperty();
		$good->setName('featured_image_id');
		$good->setValue('42');
		$page->getProperties()->set('featured_image_id', $good);

		$bad = new ObjectProperty();
		$bad->setName('og_image_id');
		$bad->setValue(0);
		$page->getProperties()->set('og_image_id', $bad);

		self::assertSame(42, PropertyTextHelper::readPositiveInt($page, 'featured_image_id'));
		self::assertNull(PropertyTextHelper::readPositiveInt($page, 'og_image_id'));
		self::assertNull(PropertyTextHelper::readPositiveInt($page, 'missing'));
	}
}
