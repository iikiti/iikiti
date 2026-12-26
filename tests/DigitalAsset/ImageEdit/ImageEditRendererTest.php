<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\DigitalAsset\ImageEdit;

use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditRecipe;
use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditRenderer;
use PHPUnit\Framework\TestCase;

final class ImageEditRendererTest extends TestCase
{
	public function testEscapesWatermarkTextAgainstImageMagickExpansion(): void
	{
		self::assertSame('100%% safe', ImageEditRenderer::escapeWatermarkText('100% safe'));
		self::assertSame(' @/etc/passwd', ImageEditRenderer::escapeWatermarkText('@/etc/passwd'));
		self::assertSame(' @%%f', ImageEditRenderer::escapeWatermarkText('@%f'));
	}

	public function testBuildsDeterministicCommandWithRedactionAndTextWatermark(): void
	{
		$renderer = new ImageEditRenderer();
		$recipe = new ImageEditRecipe(
			rotate: 90,
			flipH: true,
			crop: ['x' => 0.1, 'y' => 0.1, 'width' => 0.5, 'height' => 0.5],
			redactions: [
				['shape' => 'rect', 'x' => 0.2, 'y' => 0.2, 'width' => 0.4, 'height' => 0.2, 'mode' => 'solid', 'color' => '#000000', 'strength' => 50],
			],
			watermark: [
				'type' => 'text',
				'text' => '@%d secret',
				'color' => '#ffffff',
				'opacity' => 0.5,
				'position' => 'bottom-right',
				'scale' => 0.2,
				'margin' => 0.05,
			],
			output: ['format' => 'webp', 'quality' => 80, 'maxWidth' => null, 'maxHeight' => null],
		);

		$cmd = $renderer->buildCommand('/tmp/src.png', '/tmp/out.webp', 1000, 800, 'webp', $recipe);

		self::assertSame('magick', $cmd[0]);
		self::assertContains('-auto-orient', $cmd);
		self::assertContains('!icc,*', $cmd);
		self::assertContains('-rotate', $cmd);
		self::assertContains('90', $cmd);
		self::assertContains('-flop', $cmd);
		self::assertContains('-crop', $cmd);
		self::assertContains('-draw', $cmd);
		self::assertContains(' @%%d secret', $cmd);
		self::assertSame('/tmp/out.webp', $cmd[count($cmd) - 1]);
	}

	public function testEndToEndSolidRedactionOverwritesPixelsWithImageMagick(): void
	{
		$img = imagecreatetruecolor(100, 100);
		self::assertInstanceOf(\GdImage::class, $img);
		$red = imagecolorallocate($img, 255, 0, 0);
		self::assertIsInt($red);
		imagefilledrectangle($img, 0, 0, 99, 99, $red);

		$tmp = tempnam(sys_get_temp_dir(), 'edit_src_');
		self::assertIsString($tmp);
		$srcPath = $tmp.'.png';
		@unlink($tmp);
		imagepng($img, $srcPath);

		$renderer = new ImageEditRenderer();
		$recipe = new ImageEditRecipe(
			redactions: [
				['shape' => 'rect', 'x' => 0.2, 'y' => 0.2, 'width' => 0.6, 'height' => 0.6, 'mode' => 'solid', 'color' => '#000000', 'strength' => 100],
			],
			output: ['format' => 'png', 'quality' => 100, 'maxWidth' => null, 'maxHeight' => null],
		);

		$rendered = null;
		try {
			$rendered = $renderer->render($srcPath, 'image/png', $recipe);
			self::assertSame(100, $rendered['width']);
			self::assertSame(100, $rendered['height']);
			self::assertSame('image/png', $rendered['mimeType']);

			$outImg = imagecreatefrompng($rendered['path']);
			self::assertInstanceOf(\GdImage::class, $outImg);
			$centerIdx = imagecolorat($outImg, 50, 50);
			$cornerIdx = imagecolorat($outImg, 5, 5);
			self::assertIsInt($centerIdx);
			self::assertIsInt($cornerIdx);
			$center = imagecolorsforindex($outImg, $centerIdx);
			$corner = imagecolorsforindex($outImg, $cornerIdx);

			// Center must be permanently black (redacted), corner remains red.
			self::assertSame(0, $center['red']);
			self::assertSame(0, $center['green']);
			self::assertSame(0, $center['blue']);
			self::assertSame(255, $corner['red']);
		} finally {
			@unlink($srcPath);
			if (is_array($rendered)) {
				@unlink($rendered['path']);
			}
		}
	}

	public function testTiledImageWatermarkPreservesRedactionsEndToEnd(): void
	{
		$srcPath = $this->createSolidPng(100, 100, 255, 0, 0);
		$wmPath = $this->createSolidPng(16, 16, 0, 0, 255);

		$renderer = new ImageEditRenderer();
		$recipe = new ImageEditRecipe(
			redactions: [
				['shape' => 'rect', 'x' => 0.2, 'y' => 0.2, 'width' => 0.6, 'height' => 0.6, 'mode' => 'solid', 'color' => '#000000', 'strength' => 100],
			],
			watermark: [
				'type' => 'image',
				'assetId' => 1,
				'opacity' => 0.15,
				'position' => 'tile',
				'scale' => 0.2,
				'margin' => 0.04,
			],
			output: ['format' => 'png', 'quality' => 100, 'maxWidth' => null, 'maxHeight' => null],
		);

		$cmd = $renderer->buildCommand($srcPath, 'PNG:/tmp/unused.png', 100, 100, 'png', $recipe, $wmPath);
		$drawIdx = array_search('-draw', $cmd, true);
		$tileIdx = array_search('tile:mpr:wm_tile', $cmd, true);
		self::assertIsInt($drawIdx, 'Solid redaction -draw must be present with tiled image watermark.');
		self::assertIsInt($tileIdx, 'Tiled watermark stage must be present.');
		self::assertLessThan($tileIdx, $drawIdx, 'Redactions MUST run before tiled watermark.');
		self::assertContains('-limit', $cmd);
		self::assertContains('+set', $cmd);

		$rendered = null;
		try {
			$rendered = $renderer->render($srcPath, 'image/png', $recipe, $wmPath);
			$outImg = imagecreatefrompng($rendered['path']);
			self::assertInstanceOf(\GdImage::class, $outImg);
			$centerIdx = imagecolorat($outImg, 50, 50);
			self::assertIsInt($centerIdx);
			$center = imagecolorsforindex($outImg, $centerIdx);
			// Even with semi-transparent tiled blue watermark over black redaction, red channel stays near 0 (not 255).
			self::assertLessThan(20, $center['red']);
		} finally {
			@unlink($srcPath);
			@unlink($wmPath);
			if (is_array($rendered)) {
				@unlink($rendered['path']);
			}
		}
	}

	public function testBlurSigmaIsCappedAndSvgSourceIsRejected(): void
	{
		$renderer = new ImageEditRenderer();
		$recipe = new ImageEditRecipe(
			redactions: [
				['shape' => 'rect', 'x' => 0.0, 'y' => 0.0, 'width' => 1.0, 'height' => 1.0, 'mode' => 'blur', 'color' => '#000000', 'strength' => 100],
			],
		);
		$cmd = $renderer->buildCommand('/tmp/src.png', 'PNG:/tmp/out.png', 4096, 4096, 'png', $recipe);
		$blurIdx = array_search('-blur', $cmd, true);
		self::assertIsInt($blurIdx);
		self::assertSame('0x40.00', $cmd[$blurIdx + 1]);

		$this->expectException(\InvalidArgumentException::class);
		$renderer->render('/tmp/fake.svg', 'image/svg+xml', new ImageEditRecipe());
	}

	private function createSolidPng(int $width, int $height, int $r, int $g, int $b): string
	{
		$img = imagecreatetruecolor($width, $height);
		self::assertInstanceOf(\GdImage::class, $img);
		$color = imagecolorallocate($img, $r, $g, $b);
		self::assertIsInt($color);
		imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $color);

		$tmp = tempnam(sys_get_temp_dir(), 'edit_solid_');
		self::assertIsString($tmp);
		imagepng($img, $tmp);

		return $tmp;
	}
}
