<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ContentOptimization;

use iikiti\Extension\ContentOptimization\StructuredData\BuiltInStructuredDataCatalog;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataFieldSchema;
use PHPUnit\Framework\TestCase;

final class StructuredDataFieldSchemaTest extends TestCase
{
	public function testNormalizesAndIsStrictlyIdempotent(): void
	{
		$schema = BuiltInStructuredDataCatalog::fieldSchemaFor('product');
		$input = [
			'priceCurrency' => 'usd',
			'price' => 49.99,
			'name' => '  Widget Pro  ',
			'availability' => 'InStock',
			'url' => 'https://example.com/widget',
		];

		$once = StructuredDataFieldSchema::normalize($schema, $input);
		$twice = StructuredDataFieldSchema::normalize($schema, $once);

		self::assertSame($once, $twice);
		self::assertSame('USD', $once['priceCurrency']);
		self::assertSame('49.99', $once['price']);
		self::assertSame('Widget Pro', $once['name']);
	}

	public function testRejectsJavascriptUrl(): void
	{
		$schema = BuiltInStructuredDataCatalog::fieldSchemaFor('product');

		$this->expectException(\InvalidArgumentException::class);
		StructuredDataFieldSchema::normalize($schema, ['url' => 'javascript:alert(1)']);
	}

	public function testValidatesPropertyPathsAndRejectsDangerousKeys(): void
	{
		self::assertTrue(StructuredDataFieldSchema::isSafePropertyPath('offers.price'));
		self::assertTrue(StructuredDataFieldSchema::isSafePropertyPath('partOfSeries.name'));
		self::assertFalse(StructuredDataFieldSchema::isSafePropertyPath('@context'));
		self::assertFalse(StructuredDataFieldSchema::isSafePropertyPath('__proto__.pollute'));
		self::assertFalse(StructuredDataFieldSchema::isSafePropertyPath('a.b.c.d.e'));
	}
}
