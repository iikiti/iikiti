<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Importers;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Importers\Service\ImportRedirectGenerator;
use PHPUnit\Framework\TestCase;

final class ImportRedirectGeneratorTest extends TestCase
{
	public function testSkipsWhenRedirectsPluginIsUnavailable(): void
	{
		$checker = new PluginActivationChecker(new PluginRegistry([]), $this->createStub(SiteRegistry::class));
		$generator = new ImportRedirectGenerator($checker, null);
		$site = new Site();

		self::assertFalse($generator->isAvailableForSite($site));
		$result = $generator->createLegacyRedirect($site, '/old', '/new');
		self::assertSame('skipped', $result['status']);
	}
}
