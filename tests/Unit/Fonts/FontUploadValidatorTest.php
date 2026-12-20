<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Fonts;

use iikiti\Extension\Fonts\Service\FontUploadValidator;
use PHPUnit\Framework\TestCase;

final class FontUploadValidatorTest extends TestCase
{
	public function testDetectsValidMagicBytes(): void
	{
		$validator = new FontUploadValidator();

		self::assertSame('woff2', $validator->detectFormatByMagicBytes('wOF2'.str_repeat("\0", 16), 'inter.woff2'));
		self::assertSame('woff', $validator->detectFormatByMagicBytes('wOFF'.str_repeat("\0", 16), 'inter.woff'));
		self::assertSame('otf', $validator->detectFormatByMagicBytes('OTTO'.str_repeat("\0", 16), 'inter.otf'));
		self::assertSame('ttf', $validator->detectFormatByMagicBytes("\x00\x01\x00\x00".str_repeat("\0", 16), 'inter.ttf'));
	}

	public function testRejectsInvalidMagicBytes(): void
	{
		$validator = new FontUploadValidator();

		$this->expectException(\InvalidArgumentException::class);
		$validator->validateRawBytes('evil.woff2', '<?php echo 1;');
	}

	public function testRejectsZipSlipTraversal(): void
	{
		$tmp = tempnam(sys_get_temp_dir(), 'iikiti-zip-');
		self::assertIsString($tmp);
		$zip = new \ZipArchive();
		self::assertTrue($zip->open($tmp, \ZipArchive::OVERWRITE));
		$zip->addFromString('../escape.woff2', 'wOF2'.str_repeat("\0", 20));
		$zip->close();

		try {
			$validator = new FontUploadValidator();
			$uploaded = new \Symfony\Component\HttpFoundation\File\UploadedFile($tmp, 'pack.zip', 'application/zip', null, true);
			$this->expectException(\InvalidArgumentException::class);
			$this->expectExceptionMessage('path traversal');
			$validator->validateUploads([$uploaded]);
		} finally {
			@unlink($tmp);
		}
	}

	public function testExtractsValidWoff2FromZipAndSkipsDotfiles(): void
	{
		$tmp = tempnam(sys_get_temp_dir(), 'iikiti-zip-ok-');
		self::assertIsString($tmp);
		$zip = new \ZipArchive();
		self::assertTrue($zip->open($tmp, \ZipArchive::OVERWRITE));
		$zip->addFromString('fonts/Inter-Regular.woff2', 'wOF2'.pack('NNn', 0x00010000, 48, 2).str_repeat("\0", 34));
		$zip->addFromString('__MACOSX/._Inter-Regular.woff2', 'junk');
		$zip->addFromString('fonts/.hidden.woff2', 'junk');
		$zip->addFromString('fonts/README.txt', 'license');
		$zip->close();

		try {
			$validator = new FontUploadValidator();
			$uploaded = new \Symfony\Component\HttpFoundation\File\UploadedFile($tmp, 'inter.zip', 'application/zip', null, true);
			$files = $validator->validateUploads([$uploaded]);
			self::assertCount(1, $files);
			self::assertSame('Inter-Regular.woff2', $files[0]->originalFilename);
			self::assertSame('woff2', $files[0]->format);
		} finally {
			@unlink($tmp);
		}
	}
}
