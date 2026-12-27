<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\External;

use iikiti\CMS\Plugin\Exception\PluginStateException;
use iikiti\CMS\Plugin\External\Archive\ArchiveUploadExternalPluginProvider;
use iikiti\CMS\Plugin\External\Archive\StagedArchiveManager;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginSource;
use iikiti\CMS\Plugin\PluginState;
use iikiti\CMS\Plugin\PluginValidator;
use PHPUnit\Framework\TestCase;

final class ArchiveUploadExternalPluginProviderTest extends TestCase
{
	private string $tempProjectDir;

	protected function setUp(): void
	{
		$this->tempProjectDir = sys_get_temp_dir().'/iikiti-ext-archive-test-'.bin2hex(random_bytes(6));
		mkdir($this->tempProjectDir.'/'.PluginLoader::CACHE_DIR, 0o775, true);
	}

	protected function tearDown(): void
	{
		if (!is_dir($this->tempProjectDir)) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->tempProjectDir, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);
		foreach ($iterator as $item) {
			/** @var \SplFileInfo $item */
			$item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
		}
		@rmdir($this->tempProjectDir);
	}

	public function testStageAndFetchValidArchiveAndEnforceOwnership(): void
	{
		$zipFile = $this->tempProjectDir.'/sample.zip';
		$zip = new \ZipArchive();
		self::assertTrue($zip->open($zipFile, \ZipArchive::CREATE));
		$zip->addFromString('plugin.json', json_encode([
			'name' => 'Custom Widget',
			'slug' => 'acme-widget',
			'namespace' => 'Acme\\Plugin\\Widget',
			'bundle_class' => 'Acme\\Plugin\\Widget\\WidgetBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'content.widget',
		], JSON_THROW_ON_ERROR));
		$zip->close();

		$manager = new StagedArchiveManager($this->tempProjectDir, 10 * 1024 * 1024);
		$staged = $manager->stageFile($zipFile, 'sample.zip', '42');

		$provider = new ArchiveUploadExternalPluginProvider($manager);
		$config = $provider->validateConfig(['stagedUploadId' => $staged['id'], 'actorUserId' => '42']);
		$target = $provider->resolveTarget($config, null, null, null, null);
		$package = $provider->fetchPackage($config, $target, null);

		self::assertSame('acme-widget', $package->slug);
		self::assertSame('1.0.0', $package->version);
		self::assertSame(PluginSource::ExternalArchive, $package->source);
		self::assertSame(PluginState::UnverifiedExternal, $package->state);
		self::assertFileExists($package->filePath);
		@unlink($package->filePath);

		// Different owner is rejected.
		$wrongOwnerConfig = $provider->validateConfig(['stagedUploadId' => $staged['id'], 'actorUserId' => '99']);
		$this->expectException(\iikiti\CMS\Plugin\Exception\SecurityViolationException::class);
		$provider->resolveTarget($wrongOwnerConfig, null, null, null, null);
	}

	public function testUnverifiedExternalStateGating(): void
	{
		$validator = new PluginValidator();

		// Allowed in prod only when explicitly enabled.
		$validator->enforceState(PluginState::UnverifiedExternal, allowNonApproved: false, environment: 'prod', allowExternalSources: true);
		$this->addToAssertionCount(1);

		// Blocked when disabled even in dev.
		$this->expectException(PluginStateException::class);
		$validator->enforceState(PluginState::UnverifiedExternal, allowNonApproved: true, environment: 'dev', allowExternalSources: false);
	}
}
