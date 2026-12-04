<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\BlockEditor\Collaboration;

use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockKey;
use PHPUnit\Framework\TestCase;

final class EditorLockKeyTest extends TestCase
{
	public function testNormalizesPageToObject(): void
	{
		$fromObject = EditorLockKey::for(3, 'object', 42, 'en-US');
		$fromPage = EditorLockKey::for(3, 'page', 42, 'en-US');

		self::assertSame($fromObject, $fromPage);
		self::assertSame('3:object:42:en-US', $fromObject);
	}

	public function testUsesDefaultLocaleWhenUnset(): void
	{
		self::assertSame('1:template:7:default', EditorLockKey::for(1, 'template', 7, null));
		self::assertSame('1:template:7:default', EditorLockKey::for(1, 'template', 7, ''));
	}
}
