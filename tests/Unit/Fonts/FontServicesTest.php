<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Fonts;

use iikiti\Extension\Fonts\Service\FontMetadataInspector;
use iikiti\Extension\Fonts\Service\FontStylesheetCompiler;
use iikiti\Extension\Fonts\Service\PageGlyphSubsetter;
use iikiti\Extension\Fonts\Service\Woff2Subsetter;
use PHPUnit\Framework\TestCase;

final class FontServicesTest extends TestCase
{
	public function testFallbackMetadataDetectsWeightStyleAndVariableFromFilename(): void
	{
		$inspector = new FontMetadataInspector(pyftsubsetBin: '');
		$meta = $inspector->inspect('wOF2'.str_repeat("\0", 16), 'woff2', 'Playfair_Display-SemiBoldItalic.woff2');

		self::assertSame('Playfair Display', $meta->familyName);
		self::assertSame('600', $meta->weight);
		self::assertSame('italic', $meta->style);
		self::assertSame('serif', $meta->categoryGuess);

		$vf = $inspector->inspect('wOF2'.str_repeat("\0", 16), 'woff2', 'Inter-Variable.woff2');
		self::assertTrue($vf->isVariable);
		self::assertSame('100 900', $vf->weight);
	}

	public function testStorageKeyMatchesLocalAssetStoragePattern(): void
	{
		$token = hash('sha256', 'example-font');
		$key = Woff2Subsetter::storageKeyForToken($token);

		self::assertMatchesRegularExpression('~^[a-f0-9]{2}/[a-f0-9]{64}\.[a-z0-9]{1,12}$~', $key);
		self::assertSame(substr($token, 0, 2).'/'.$token.'.woff2', $key);
	}

	public function testStylesheetCompilerWritesDotHashedCssAndBlocksUnsafeOutput(): void
	{
		$dir = sys_get_temp_dir().'/iikiti-font-css-test-'.bin2hex(random_bytes(4));
		try {
			$compiler = new FontStylesheetCompiler(outputDirOverride: $dir);
			$href = $compiler->compile("@font-face{font-family:'Inter';src:url('/plugin-assets/iikiti-fonts/f/".str_repeat('a', 64).".woff2') format('woff2');font-display:swap;}");

			self::assertIsString($href);
			self::assertMatchesRegularExpression('~^/build/fonts/f\.[0-9a-f]{16}\.css$~', $href);

			$this->expectException(\RuntimeException::class);
			$compiler->compile("@font-face{font-family:'X';}</style><script>alert(1)</script>");
		} finally {
			foreach (glob($dir.'/*') ?: [] as $file) {
				@unlink($file);
			}
			@rmdir($dir);
		}
	}

	public function testPageGlyphSubsetterExtractsBoundedSortedUniqueCodepoints(): void
	{
		$subsetter = new PageGlyphSubsetter();
		$cps = $subsetter->extractCodepointsFromHtml('<html><head><style>.a{content:"ZZ"}</style><script>var x=1;</script></head><body><p>Hello Hello!</p></body></html>');

		self::assertContains(ord(' '), $cps);
		self::assertContains(ord('H'), $cps);
		self::assertContains(ord('!'), $cps);
		self::assertNotContains(ord('Z'), $cps);
		$sorted = $cps;
		sort($sorted);
		self::assertSame($sorted, $cps);
	}

	public function testParsesSyntheticSfntMetadataTables(): void
	{
		// Minimal SFNT with `name` (ID 1 = "Acme Sans") and `OS/2` (weight=600, italic flag).
		$nameStr = mb_convert_encoding('Acme Sans', 'UTF-16BE', 'UTF-8');
		$nameTable = pack('nnn', 0, 1, 18).
			pack('nnnnnn', 3, 1, 0x0409, 1, strlen($nameStr), 0).
			$nameStr;
		$os2Table = pack('nnnn', 4, 500, 600, 5).
			str_repeat("\0", 54).
			pack('n', 0x0001); // italic

		$offset1 = 12 + (2 * 16);
		$offset2 = $offset1 + strlen($nameTable);
		$sfnt = pack('Nnnnn', 0x00010000, 2, 0, 0, 0).
			'name'.pack('NNN', 0, $offset1, strlen($nameTable)).
			'OS/2'.pack('NNN', 0, $offset2, strlen($os2Table)).
			$nameTable.
			$os2Table;

		$inspector = new FontMetadataInspector(pyftsubsetBin: '');
		$meta = $inspector->inspect($sfnt, 'ttf', 'ignored.ttf');
		self::assertSame('Acme Sans', $meta->familyName);
		self::assertSame('600', $meta->weight);
		self::assertSame('italic', $meta->style);
	}
}
