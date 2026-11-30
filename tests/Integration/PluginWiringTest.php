<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration;

use iikiti\CMS\Plugin\PluginDownloader;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Plugin\PluginValidator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Verifies the plugin subsystem is wired into the kernel container.
 */
final class PluginWiringTest extends KernelTestCase
{
	public function testPluginServicesAreRegistered(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		self::assertInstanceOf(PluginManager::class, $container->get(PluginManager::class));
		self::assertInstanceOf(PluginDownloader::class, $container->get(PluginDownloader::class));
		self::assertInstanceOf(PluginRegistry::class, $container->get(PluginRegistry::class));
		self::assertInstanceOf(PluginLoader::class, $container->get(PluginLoader::class));
		self::assertInstanceOf(PluginValidator::class, $container->get(PluginValidator::class));
	}

	public function testPluginsParameterIsArray(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		self::assertIsArray($container->getParameter('iikiti.plugins'));
		self::assertIsArray($container->getParameter('iikiti.plugins.errors'));
	}

	public function testStoreUrlParameterResolved(): void
	{
		self::bootKernel();
		$container = self::getContainer();

		/** @var PluginDownloader $downloader */
		$downloader = $container->get(PluginDownloader::class);

		self::assertNotSame('', $downloader->getStoreUrl());
		self::assertTrue($downloader->isTrustedStore(null));
	}

	public function testPluginCommandsAreRegistered(): void
	{
		self::bootKernel();
		self::assertNotNull(self::$kernel);
		$application = new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel);

		$names = array_keys($application->all('iikiti:plugin'));

		self::assertContains('iikiti:plugin:list', $names);
		self::assertContains('iikiti:plugin:install', $names);
		self::assertContains('iikiti:plugin:enable', $names);
		self::assertContains('iikiti:plugin:disable', $names);
		self::assertContains('iikiti:plugin:update', $names);
		self::assertContains('iikiti:plugin:remove', $names);
		self::assertContains('iikiti:plugin:verify', $names);
		self::assertContains('iikiti:plugin:configure', $names);
		self::assertContains('iikiti:plugin:migrate', $names);
	}
}
