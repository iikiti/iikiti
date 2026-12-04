<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Scaffold;

use iikiti\CMS\Plugin\Scaffold\PluginContractStubCatalog;
use PHPUnit\Framework\TestCase;

final class PluginContractStubCatalogTest extends TestCase
{
	public function testContainsAllElevenCuratedContractsAndAllExist(): void
	{
		$catalog = new PluginContractStubCatalog();
		$keys = PluginContractStubCatalog::knownKeys();

		self::assertSame([
			'page-render',
			'frontend-config',
			'block-type',
			'block-validator',
			'response-filter',
			'csp',
			'audit-actions',
			'admin',
			'flow',
			'api-controller',
			'dbobject',
			'plugin-table',
		], $keys);

		$catalog->assertContractsExist($keys);

		foreach ($catalog->all() as $key => $entry) {
			self::assertSame($key, $entry['key']);
			self::assertNotEmpty($entry['contracts']);
			self::assertNotEmpty($entry['files']);
			self::assertNotSame('', $entry['testTemplate']);
			self::assertNotSame('', $entry['testFilename']);
		}
	}

	public function testRejectsUnknownStubKey(): void
	{
		$catalog = new PluginContractStubCatalog();

		$this->expectException(\InvalidArgumentException::class);
		$catalog->get('unknown-contract');
	}
}
