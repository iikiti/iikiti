<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\BlockEditor;

use iikiti\CMS\Web\BlockEditor\BlockEditorTargetRegistry;
use iikiti\CMS\Web\BlockEditor\CoreBlockEditorTargetProvider;
use iikiti\CMS\Web\BlockEditor\ReusableBlockEditorTargetProvider;
use iikiti\CMS\Web\BlockEditor\TemplateBlockEditorTargetProvider;
use PHPUnit\Framework\TestCase;

final class BlockEditorTargetRegistryTest extends TestCase
{
	public function testCoreProvidersResolveCanonicalAndAliasTypes(): void
	{
		$registry = new BlockEditorTargetRegistry([
			new CoreBlockEditorTargetProvider(),
			new TemplateBlockEditorTargetProvider(),
			new ReusableBlockEditorTargetProvider(),
		]);

		self::assertSame('object', $registry->get('page')?->contextType());
		self::assertSame('object', $registry->get('object')?->contextType());
		self::assertSame('template', $registry->get('template')?->contextType());
		self::assertSame('reusable_block', $registry->get('reusable_block')?->contextType());
		self::assertNull($registry->get('unknown_type'));
		$templateProvider = $registry->get('template');
		self::assertNull($templateProvider->allowedBlockTypes());
	}
}
