<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\DigitalAsset\PerceptualHash;

use iikiti\CMS\DigitalAsset\PerceptualHash\PerceptualHashEncoder;
use PHPUnit\Framework\TestCase;

final class PerceptualHashEncoderTest extends TestCase
{
	public function testIdenticalImagesHaveZeroHammingDistance(): void
	{
		$encoder = new PerceptualHashEncoder();
		$fileA = $this->createGradientPng(120, 80, false);
		$fileB = $this->createGradientPng(120, 80, false);

		try {
			$hashA = $encoder->encodeFromFile($fileA);
			$hashB = $encoder->encodeFromFile($fileB);

			self::assertNotNull($hashA);
			self::assertNotNull($hashB);
			self::assertTrue(PerceptualHashEncoder::isValidHexHash($hashA->dhash));
			self::assertTrue(PerceptualHashEncoder::isValidHexHash($hashA->phash));
			self::assertSame(0, PerceptualHashEncoder::hammingDistance($hashA->dhash, $hashB->dhash));
			self::assertSame(0, PerceptualHashEncoder::hammingDistance($hashA->phash, $hashB->phash));
			self::assertSame(1.0, PerceptualHashEncoder::similarityScore(0, 0));
		} finally {
			@unlink($fileA);
			@unlink($fileB);
		}
	}

	public function testResizedAndDistinctImagesProduceExpectedDistances(): void
	{
		$encoder = new PerceptualHashEncoder();
		$orig = $this->createGradientPng(160, 120, false);
		$resized = $this->createGradientPng(80, 60, false);
		$distinct = $this->createGradientPng(160, 120, true);

		try {
			$hOrig = $encoder->encodeFromFile($orig);
			$hResized = $encoder->encodeFromFile($resized);
			$hDistinct = $encoder->encodeFromFile($distinct);

			self::assertNotNull($hOrig);
			self::assertNotNull($hResized);
			self::assertNotNull($hDistinct);

			self::assertLessThanOrEqual(4, PerceptualHashEncoder::hammingDistance($hOrig->dhash, $hResized->dhash));
			self::assertLessThanOrEqual(4, PerceptualHashEncoder::hammingDistance($hOrig->phash, $hResized->phash));
			self::assertGreaterThan(15, PerceptualHashEncoder::hammingDistance($hOrig->dhash, $hDistinct->dhash));
		} finally {
			@unlink($orig);
			@unlink($resized);
			@unlink($distinct);
		}
	}

	public function testHammingDistanceRejectsInvalidHashes(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		PerceptualHashEncoder::hammingDistance('not-a-hash', '0123456789abcdef');
	}

	public function testLuminanceParityVectorMatchesKnownValue(): void
	{
		$grid = [];
		for ($y = 0; $y < 8; ++$y) {
			$row = [];
			for ($x = 0; $x < 9; ++$x) {
				$row[] = (float) (9 - $x); // strictly decreasing -> every bit is 1 -> ffffffffffffffff
			}
			$grid[] = $row;
		}
		self::assertSame('ffffffffffffffff', PerceptualHashEncoder::computeDhashFromLuminanceGrid($grid));

		// Non-symmetric parity vectors (must match tests/js/perceptualHash.test.mjs verbatim).
		$dGrid = [];
		for ($y = 0; $y < 8; ++$y) {
			$row = [];
			for ($x = 0; $x < 9; ++$x) {
				$row[] = (float) (($x * 37 + $y * 19 + ($x > 4 ? 50 : 0)) % 256);
			}
			$dGrid[] = $row;
		}
		self::assertSame('0404080808081010', PerceptualHashEncoder::computeDhashFromLuminanceGrid($dGrid));

		$pGrid = [];
		for ($y = 0; $y < 32; ++$y) {
			$row = [];
			for ($x = 0; $x < 32; ++$x) {
				$row[] = (float) (($x * 7 + $y * 13 + ($x > 15 ? 40 : 0) + ($y > 12 ? 30 : 0)) % 256);
			}
			$pGrid[] = $row;
		}
		self::assertSame('c61d4711b7ecc724', PerceptualHashEncoder::computePhashFromLuminanceGrid($pGrid));
	}

	public function testEdgeCasesForMissingFileAndSimilarityScore(): void
	{
		$encoder = new PerceptualHashEncoder();
		self::assertNull($encoder->encodeFromFile('/tmp/does-not-exist-'.uniqid('', true).'.png'));
		self::assertSame(0.0, PerceptualHashEncoder::similarityScore(null, null));
		self::assertSame(1.0, PerceptualHashEncoder::similarityScore(0, null));
		self::assertSame(0.0, PerceptualHashEncoder::similarityScore(64, 64));
	}

	private function createGradientPng(int $width, int $height, bool $invert): string
	{
		$img = imagecreatetruecolor($width, $height);
		self::assertInstanceOf(\GdImage::class, $img);

		for ($y = 0; $y < $height; ++$y) {
			for ($x = 0; $x < $width; ++$x) {
				// Use high-contrast geometric quadrants/stripes so DCT pHash has strong AC energy.
				$u = $x / max(1, $width - 1);
				$v = $y / max(1, $height - 1);
				$r = ($u < 0.45 && $v < 0.55) ? 240 : (int) round($u * 180);
				$g = ($u > 0.5 && $v > 0.35) ? 220 : (int) round($v * 140);
				$b = (($u + $v) > 1.1) ? 235 : 30;
				if ($invert) {
					$r = 255 - $r;
					$g = 255 - $g;
					$b = 255 - $b;
				}
				$color = imagecolorallocate($img, $r, $g, $b);
				if (false !== $color) {
					imagesetpixel($img, $x, $y, $color);
				}
			}
		}

		$tmp = tempnam(sys_get_temp_dir(), 'phash_test_');
		self::assertIsString($tmp);
		$path = $tmp.'.png';
		@unlink($tmp);
		imagepng($img, $path);

		return $path;
	}
}
