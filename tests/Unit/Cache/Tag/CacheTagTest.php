<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Cache\Tag;

use iikiti\CMS\Cache\Tag\CacheTag;
use PHPUnit\Framework\TestCase;

final class CacheTagTest extends TestCase
{
	public function testGeneratesCanonicalTagsWithoutPrefix(): void
	{
		$factory = new CacheTag('');

		self::assertSame('obj_42', $factory->object(42));
		self::assertSame('obj_42', $factory->object('42'));
		self::assertSame('site_7', $factory->site(7));
		self::assertSame('list_7_page', $factory->listing(7, 'Page'));
		self::assertSame('list_7_ct_blog', $factory->listing(7, 'ct_blog'));
		self::assertSame('reusable_block_9', CacheTag::legacyReusableBlock(9));
	}

	public function testAppliesValidPrefix(): void
	{
		$factory = new CacheTag('prod_');

		self::assertSame('prod_', $factory->getPrefix());
		self::assertSame('prod_obj_42', $factory->object(42));
		self::assertSame('prod_site_7', $factory->site(7));
		self::assertSame('prod_list_7_page', $factory->listing(7, 'page'));
	}

	public function testRejectsInvalidPrefix(): void
	{
		$this->expectException(\InvalidArgumentException::class);

		new CacheTag('bad prefix!');
	}

	public function testRejectsZeroOrNegativeIds(): void
	{
		$factory = new CacheTag('');

		$this->expectException(\InvalidArgumentException::class);
		$factory->object(0);
	}

	public function testValidatesGrammar(): void
	{
		self::assertTrue(CacheTag::isValid('obj_123'));
		self::assertTrue(CacheTag::isValid('env-1.site_2'));
		self::assertFalse(CacheTag::isValid(''));
		self::assertFalse(CacheTag::isValid('bad tag'));
		self::assertFalse(CacheTag::isValid("tag\r\nX-Injected: 1"));
		self::assertFalse(CacheTag::isValid(str_repeat('a', 129)));
	}
}
