<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\BlockEditor\Collaboration;

use Doctrine\Common\Collections\ArrayCollection;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Service\Configuration;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeOverride;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeResolver;
use PHPUnit\Framework\TestCase;

final class EditingModeResolverTest extends TestCase
{
	public function testDefaultsToCollaborative(): void
	{
		$resolver = new EditingModeResolver();
		$app = $this->makeApplication([]);
		$site = $this->makeSite([]);
		$template = $this->makeTemplate(null);

		$resolved = $resolver->resolveForTarget($template, $site, $app);

		self::assertSame(EditingMode::Collaborative, $resolved->effectiveMode);
		self::assertSame('default', $resolved->source);
		self::assertSame(EditingModeOverride::Inherit, $resolved->targetSetting);
		self::assertSame(EditingModeOverride::Inherit, $resolved->siteSetting);
		self::assertSame(EditingMode::Collaborative, $resolved->applicationSetting);
	}

	public function testApplicationSettingAppliesWhenSiteAndTargetInherit(): void
	{
		$resolver = new EditingModeResolver();
		$app = $this->makeApplication([EditingModeResolver::CONFIG_KEY => 'exclusive']);
		$site = $this->makeSite([]);
		$template = $this->makeTemplate('inherit');

		$resolved = $resolver->resolveForTarget($template, $site, $app);

		self::assertSame(EditingMode::Exclusive, $resolved->effectiveMode);
		self::assertSame('application', $resolved->source);
		self::assertSame(EditingMode::Exclusive, $resolved->applicationSetting);
	}

	public function testSiteOverrideBeatsApplicationSetting(): void
	{
		$resolver = new EditingModeResolver();
		$app = $this->makeApplication([EditingModeResolver::CONFIG_KEY => 'exclusive']);
		$site = $this->makeSite([EditingModeResolver::CONFIG_KEY => 'collaborative']);
		$template = $this->makeTemplate('inherit');

		$resolved = $resolver->resolveForTarget($template, $site, $app);

		self::assertSame(EditingMode::Collaborative, $resolved->effectiveMode);
		self::assertSame('site', $resolved->source);
		self::assertSame(EditingModeOverride::Collaborative, $resolved->siteSetting);
		self::assertSame(EditingMode::Exclusive, $resolved->applicationSetting);
	}

	public function testTargetOverrideBeatsSiteAndApplication(): void
	{
		$resolver = new EditingModeResolver();
		$app = $this->makeApplication([EditingModeResolver::CONFIG_KEY => 'collaborative']);
		$site = $this->makeSite([EditingModeResolver::CONFIG_KEY => 'collaborative']);
		$template = $this->makeTemplate('exclusive');

		$resolved = $resolver->resolveForTarget($template, $site, $app);

		self::assertSame(EditingMode::Exclusive, $resolved->effectiveMode);
		self::assertSame('target', $resolved->source);
		self::assertSame(EditingModeOverride::Exclusive, $resolved->targetSetting);
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private function makeApplication(array $config): Application
	{
		$app = new Application();
		$app->setProperties(new ArrayCollection());
		$app->setConfiguration(new Configuration($config));

		return $app;
	}

	/**
	 * @param array<string, mixed> $config
	 */
	private function makeSite(array $config): Site
	{
		$site = new Site();
		$site->setProperties(new ArrayCollection());
		$site->setConfiguration(new Configuration($config));

		return $site;
	}

	private function makeTemplate(?string $editingMode): Template
	{
		$template = new Template();
		$template->setProperties(new ArrayCollection());
		if (null !== $editingMode) {
			$template->setProperty(EditingModeResolver::TARGET_PROPERTY_KEY, $editingMode);
		}

		return $template;
	}
}
