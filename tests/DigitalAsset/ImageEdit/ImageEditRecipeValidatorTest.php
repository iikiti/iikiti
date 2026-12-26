<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\DigitalAsset\ImageEdit;

use iikiti\CMS\DigitalAsset\ImageEdit\ImageEditRecipeValidator;
use PHPUnit\Framework\TestCase;

final class ImageEditRecipeValidatorTest extends TestCase
{
	public function testValidRecipePassesAndNormalizes(): void
	{
		$validator = new ImageEditRecipeValidator();
		$recipe = $validator->validate([
			'version' => 1,
			'rotate' => 90,
			'flipH' => true,
			'flipV' => false,
			'aspectRatio' => '16:9',
			'crop' => ['x' => 0.1, 'y' => 0.1, 'width' => 0.8, 'height' => 0.8],
			'redactions' => [
				['shape' => 'rect', 'x' => 0.2, 'y' => 0.2, 'width' => 0.2, 'height' => 0.1, 'mode' => 'blur', 'color' => '#112233', 'strength' => 65],
			],
			'watermark' => [
				'type' => 'text',
				'text' => "  © Test\nBrand  ",
				'color' => '#FFFFFF',
				'opacity' => 0.4,
				'position' => 'bottom-right',
				'scale' => 0.25,
				'margin' => 0.05,
			],
			'output' => ['format' => 'jpg', 'quality' => 88, 'maxWidth' => 1600],
		]);

		self::assertSame(90, $recipe->rotate);
		self::assertTrue($recipe->flipH);
		self::assertSame('16:9', $recipe->aspectRatio);
		self::assertCount(1, $recipe->redactions);
		self::assertSame('© Test Brand', $recipe->watermark['text'] ?? null);
		self::assertSame('#ffffff', $recipe->watermark['color'] ?? null);
		self::assertSame('jpeg', $recipe->output['format']);
		self::assertSame(1600, $recipe->output['maxWidth']);
	}

	public function testVariantKeyValidation(): void
	{
		$validator = new ImageEditRecipeValidator();
		self::assertSame('edit_hero_16x9', $validator->validateVariantKey('EDIT_Hero_16x9'));

		$this->expectException(\InvalidArgumentException::class);
		$validator->validateVariantKey('thumbnail');
	}

	public function testRejectsOutOfBoundsCrop(): void
	{
		$validator = new ImageEditRecipeValidator();
		$this->expectException(\InvalidArgumentException::class);
		$validator->validate(['crop' => ['x' => 0.8, 'y' => 0.0, 'width' => 0.5, 'height' => 0.5]]);
	}

	public function testRejectsInvalidRedactionColor(): void
	{
		$validator = new ImageEditRecipeValidator();
		$this->expectException(\InvalidArgumentException::class);
		$validator->validate([
			'redactions' => [
				['shape' => 'rect', 'x' => 0.1, 'y' => 0.1, 'width' => 0.2, 'height' => 0.2, 'mode' => 'solid', 'color' => 'red'],
			],
		]);
	}

	public function testRejectsTooManyRedactions(): void
	{
		$validator = new ImageEditRecipeValidator();
		$many = array_fill(0, ImageEditRecipeValidator::MAX_REDACTIONS + 1, [
			'shape' => 'rect',
			'x' => 0.1,
			'y' => 0.1,
			'width' => 0.1,
			'height' => 0.1,
			'mode' => 'solid',
			'color' => '#000000',
		]);

		$this->expectException(\InvalidArgumentException::class);
		$validator->validate(['redactions' => $many]);
	}
}
