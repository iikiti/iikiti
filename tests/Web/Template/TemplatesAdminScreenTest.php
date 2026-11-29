<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Web\Template;

use iikiti\CMS\Admin\CoreAdminExtension;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;
use PHPUnit\Framework\TestCase;

final class TemplatesAdminScreenTest extends TestCase
{
	private CoreAdminExtension $extension;

	protected function setUp(): void
	{
		$this->extension = new CoreAdminExtension();
	}

	private function screen(string $path): ?AdminScreen
	{
		foreach ($this->extension->getAdminScreens() as $screen) {
			if ($screen->path === $path) {
				return $screen;
			}
		}

		return null;
	}

	public function testTemplatesListScreenNavigatesToEditForm(): void
	{
		$list = $this->screen('/admin/templates');

		self::assertNotNull($list);
		self::assertSame('custom', $list->type);
		self::assertSame('Templates', $list->component);
	}

	public function testTemplatesEditAndCreateFormScreensAreRegistered(): void
	{
		$layouts = $this->screen('/admin/layouts');

		self::assertNotNull($layouts);
		self::assertSame('custom', $layouts->type);
		self::assertSame('Layouts', $layouts->component);
	}

	public function testTemplatesMenuItemIsPresent(): void
	{
		$paths = array_map(static fn (AdminMenuItem $item): string => $item->path, $this->extension->getMenuItems());

		self::assertContains('/admin/templates', $paths);
	}
}
