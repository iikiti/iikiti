<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Importers;

use iikiti\Extension\Importers\Service\ImportStagingService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ImportStagingServiceTest extends TestCase
{
	private string $root;
	private ImportStagingService $staging;

	protected function setUp(): void
	{
		$this->root = sys_get_temp_dir().'/iikiti-imp-stage-'.bin2hex(random_bytes(4));
		$this->staging = new ImportStagingService($this->root);
	}

	protected function tearDown(): void
	{
		new Filesystem()->remove($this->root);
	}

	public function testRejectsZipSlipEntries(): void
	{
		if (!class_exists(\ZipArchive::class)) {
			self::markTestSkipped('ext-zip is not installed.');
		}

		$zipPath = $this->root.'/evil.zip';
		new Filesystem()->mkdir($this->root);
		$zip = new \ZipArchive();
		self::assertTrue($zip->open($zipPath, \ZipArchive::CREATE));
		$zip->addFromString('../escape.txt', 'pwned');
		$zip->close();

		$this->expectException(\InvalidArgumentException::class);
		$this->staging->extractZipSafely($zipPath, $this->root.'/out');
	}

	public function testRoundTripsNdjsonRecordsByByteOffset(): void
	{
		$runDir = $this->staging->createRunDir(1, 'run_test');
		$records = [
			new \iikiti\Extension\Importers\Dto\NormalizedImportRecord('content', 'a', 'item_a', 'First', ['title' => 'Alpha']),
			new \iikiti\Extension\Importers\Dto\NormalizedImportRecord('content', 'b', 'item_b', 'Second', ['title' => 'Beta', 'body' => str_repeat('x', 80_000)]),
		];

		$descriptors = $this->staging->writeRecordsNdjson($runDir, $records);
		self::assertCount(2, $descriptors);

		$second = $this->staging->readRecordAt($runDir, $descriptors[1]['offset'], $descriptors[1]['length']);
		self::assertSame('b', $second->sourceId);
		self::assertSame('Beta', $second->data['title']);
		self::assertSame(80_000, strlen((string) $second->data['body']));

		$this->staging->cleanupRunDir($runDir);
		self::assertDirectoryDoesNotExist($runDir);
	}
}
