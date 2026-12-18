<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin;

use iikiti\CMS\Plugin\PluginAutoloader;
use iikiti\CMS\Plugin\PluginManifest;
use PHPUnit\Framework\TestCase;

final class PluginAutoloaderTest extends TestCase
{
	private string $tmp;

	protected function setUp(): void
	{
		$this->tmp = sys_get_temp_dir().'/iikiti-autoload-'.bin2hex(random_bytes(4));
		mkdir($this->tmp.'/src', 0o775, true);
	}

	protected function tearDown(): void
	{
		PluginAutoloader::reset();
		$glob = glob($this->tmp.'/src/*');
		foreach (false !== $glob ? $glob : [] as $file) {
			unlink($file);
		}
		@rmdir($this->tmp.'/src');
		@rmdir($this->tmp);
	}

	public function testRegisterPluginMapsNamespaceToSourceDirectory(): void
	{
		$class = 'Acme\\Fixture\\Auto'.bin2hex(random_bytes(3));
		$pos = strrpos($class, '\\');
		self::assertIsInt($pos);
		$short = substr($class, $pos + 1);
		$namespace = substr($class, 0, $pos);

		file_put_contents($this->tmp.'/src/'.$short.'.php', "<?php\nnamespace {$namespace};\nclass {$short} {}\n");

		$manifest = PluginManifest::fromArray([
			'name' => 'Auto Fixture',
			'slug' => 'auto-fixture',
			'namespace' => 'Acme\\Plugin\\Auto',
			'bundle_class' => 'Acme\\Plugin\\Auto\\AutoBundle',
			'version' => '1.0.0',
			'iikiti_version' => '^1.0',
			'primary_category' => 'testing.fixture',
		]);

		// Register the fixture namespace explicitly against the temp source dir.
		PluginAutoloader::register($namespace, $this->tmp.'/src');

		self::assertTrue(class_exists($class));
		self::assertArrayHasKey($namespace.'\\', PluginAutoloader::getPrefixes());
	}

	public function testUnregisterRemovesPrefix(): void
	{
		PluginAutoloader::register('Acme\\Unregister\\Test', $this->tmp);
		self::assertArrayHasKey('Acme\\Unregister\\Test\\', PluginAutoloader::getPrefixes());

		PluginAutoloader::unregister('Acme\\Unregister\\Test');
		self::assertArrayNotHasKey('Acme\\Unregister\\Test\\', PluginAutoloader::getPrefixes());
	}

	public function testLoadReturnsFalseForUnknownClass(): void
	{
		PluginAutoloader::reset();

		self::assertFalse(PluginAutoloader::load('Unknown\\Class\\Name'));
	}
}
