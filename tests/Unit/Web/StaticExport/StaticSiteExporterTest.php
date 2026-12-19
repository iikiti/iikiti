<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\StaticExport;

use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Web\BlockEditor\PageRendering;
use iikiti\CMS\Web\StaticExport\StaticSiteExporter;
use PHPUnit\Framework\TestCase;

final class StaticSiteExporterTest extends TestCase
{
	public function testSanitizeRelativePathRejectsTraversal(): void
	{
		$exporter = $this->makeExporter();

		self::assertSame('', $exporter->sanitizeRelativePath('/'));
		self::assertSame('blog/hello-world', $exporter->sanitizeRelativePath('/blog/hello-world/'));
		self::assertNull($exporter->sanitizeRelativePath('../etc/passwd'));
		self::assertNull($exporter->sanitizeRelativePath('blog/../secret'));
		self::assertNull($exporter->sanitizeRelativePath("blog\0evil"));
		self::assertNull($exporter->sanitizeRelativePath('blog\\win'));
	}

	public function testFailsClosedOnIntranetSite(): void
	{
		$site = new Site();
		$site->getConfiguration()->set('intranet', ['defaultAccessMode' => 'authenticated']);

		$exporter = $this->makeExporter();

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('intranet');
		$exporter->export($site);
	}

	private function makeExporter(): StaticSiteExporter
	{
		$guard = new \ReflectionClass(ContentObjectAccessGuard::class)->newInstanceWithoutConstructor();
		$pageRendering = new \ReflectionClass(PageRendering::class)->newInstanceWithoutConstructor();

		return new StaticSiteExporter(
			$this->createStub(PageRepository::class),
			$guard,
			$pageRendering,
			new PublishedContentContext(),
		);
	}
}
