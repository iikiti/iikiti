<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Transfer\Config;

use iikiti\CMS\Transfer\Config\CanonicalSerializer;
use PHPUnit\Framework\TestCase;

final class CanonicalSerializerTest extends TestCase
{
	private string $tmpDir;

	protected function setUp(): void
	{
		$this->tmpDir = sys_get_temp_dir().'/iikiti-canon-'.bin2hex(random_bytes(4));
		mkdir($this->tmpDir, 0o775, true);
	}

	protected function tearDown(): void
	{
		foreach (glob($this->tmpDir.'/*') ?: [] as $file) {
			@unlink($file);
		}
		@rmdir($this->tmpDir);
	}

	public function testCanonicalDumpAndHashAreDeterministicRegardlessOfKeyOrder(): void
	{
		$a = ['z' => 1, 'a' => ['d' => 'x', 'b' => [3, 2, 1]]];
		$b = ['a' => ['b' => [3, 2, 1], 'd' => 'x'], 'z' => 1];

		self::assertSame(CanonicalSerializer::hash($a), CanonicalSerializer::hash($b));
		self::assertSame(CanonicalSerializer::dumpYaml($a), CanonicalSerializer::dumpYaml($b));
		self::assertStringEndsWith("\n", CanonicalSerializer::dumpYaml($a));
		self::assertStringNotContainsString("\r\n", CanonicalSerializer::dumpYaml($a));
	}

	public function testParseYamlFileRejectsPathTraversal(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('parent traversal');
		CanonicalSerializer::parseYamlFile($this->tmpDir.'/../escape.yaml', $this->tmpDir);
	}

	public function testParseYamlFileRejectsSymlinkEscapingRoot(): void
	{
		$outside = sys_get_temp_dir().'/iikiti-outside-'.bin2hex(random_bytes(4)).'.yaml';
		file_put_contents($outside, "a: 1\n");
		$link = $this->tmpDir.'/escape.yaml';
		symlink($outside, $link);

		try {
			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionMessage('escapes allowed root');
			CanonicalSerializer::parseYamlFile($link, $this->tmpDir);
		} finally {
			@unlink($link);
			@unlink($outside);
		}
	}

	public function testParseYamlStringRejectsOversizedPayload(): void
	{
		$oversized = str_repeat('a', CanonicalSerializer::MAX_FILE_BYTES + 1);
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('byte limit');
		CanonicalSerializer::parseYamlString($oversized);
	}

	public function testStableFilenameNeverFlipsOnSlugCollision(): void
	{
		$file1 = CanonicalSerializer::stableFilename('01950000-0000-7000-8000-000000000001', 'hero-cta');
		$file2 = CanonicalSerializer::stableFilename('01950000-0000-7000-8000-000000000002', 'hero-cta');

		self::assertSame($file1, CanonicalSerializer::stableFilename('01950000-0000-7000-8000-000000000001', 'hero-cta'));
		self::assertStringStartsWith('hero-cta.', $file1);
		self::assertStringEndsWith('.yaml', $file1);
		self::assertNotSame('', $file2);
	}
}
