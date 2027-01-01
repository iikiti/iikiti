<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Service;

use iikiti\CMS\Service\Log\SystemLogReader;
use PHPUnit\Framework\TestCase;

final class SystemLogReaderTest extends TestCase
{
	private string $tempDir;

	protected function setUp(): void
	{
		$this->tempDir = sys_get_temp_dir().'/iikiti_log_reader_'.bin2hex(random_bytes(6));
		mkdir($this->tempDir, 0o700, true);
	}

	protected function tearDown(): void
	{
		if (is_dir($this->tempDir)) {
			foreach (scandir($this->tempDir) ?: [] as $entry) {
				if ('.' === $entry || '..' === $entry) {
					continue;
				}
				@unlink($this->tempDir.'/'.$entry);
			}
			@rmdir($this->tempDir);
		}
	}

	public function testListsRegularLogChannelsAndSkipsSymlinks(): void
	{
		file_put_contents($this->tempDir.'/app.log', "line1\n");
		file_put_contents($this->tempDir.'/security.log', "line2\n");
		file_put_contents($this->tempDir.'/ignore.txt', "ignored\n");
		symlink($this->tempDir.'/app.log', $this->tempDir.'/linked.log');

		$reader = new SystemLogReader($this->tempDir);
		$channels = array_column($reader->listChannels(), 'channel');

		self::assertSame(['app', 'security'], $channels);
	}

	public function testRejectsPathTraversalAndSymlinks(): void
	{
		file_put_contents($this->tempDir.'/app.log', "ok\n");
		symlink($this->tempDir.'/app.log', $this->tempDir.'/linked.log');
		$reader = new SystemLogReader($this->tempDir);

		foreach (['../etc/passwd', 'app/../secret', 'linked'] as $bad) {
			try {
				$reader->readChannel($bad);
				self::fail(sprintf('Expected channel "%s" to be rejected.', $bad));
			} catch (\InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testFiltersReverseChronologicallyAndRedactsSecrets(): void
	{
		$lines = [
			json_encode(['level_name' => 'INFO', 'message' => 'Started ok', 'context' => ['password' => 'hunter2']]),
			json_encode(['level_name' => 'ERROR', 'message' => 'Auth failed with Bearer supersecret123 and iik_mcp_abcdef123456 and v2_xyz-999', 'correlationId' => 'corr-1']),
			json_encode(['level_name' => 'WARNING', 'message' => 'Disk 80%']),
		];
		file_put_contents($this->tempDir.'/app.log', implode("\n", $lines)."\n");

		$reader = new SystemLogReader($this->tempDir);
		$errors = $reader->readChannel('app', limit: 10, level: 'ERROR');

		self::assertCount(1, $errors);
		self::assertStringContainsString('Bearer [REDACTED]', (string) $errors[0]['message']);
		self::assertStringNotContainsString('supersecret123', (string) $errors[0]['message']);
		self::assertStringNotContainsString('iik_mcp_abcdef123456', (string) $errors[0]['message']);
		self::assertStringNotContainsString('v2_xyz-999', (string) $errors[0]['message']);

		$all = $reader->readChannel('app', limit: 10);
		self::assertSame('WARNING', $all[0]['level_name']);
		self::assertSame('[REDACTED]', $all[2]['context']['password']);
	}
}
