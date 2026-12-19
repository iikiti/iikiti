<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use iikiti\Extension\Forms\Field\FormSignatureValidator;
use PHPUnit\Framework\TestCase;

final class FormSignatureValidatorTest extends TestCase
{
	/** Minimal valid 1x1 transparent PNG */
	private const string VALID_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	public function testAcceptsValidDrawnPngDataUri(): void
	{
		$uri = 'data:image/png;base64,'.self::VALID_PNG_BASE64;
		$result = FormSignatureValidator::validate($uri, required: true);

		self::assertNull($result['error']);
		self::assertIsArray($result['value']);
		self::assertSame('drawn', $result['value']['mode']);
		self::assertSame('image/png', $result['value']['mime']);
		self::assertSame(1, $result['value']['width']);
		self::assertSame(1, $result['value']['height']);
		self::assertNotNull(FormSignatureValidator::decodeValidatedPngBytes($result['value']));
	}

	public function testRejectsSvgDataUriAndHtml(): void
	{
		$svg = 'data:image/svg+xml;base64,'.base64_encode('<svg onload="alert(1)"></svg>');
		$result = FormSignatureValidator::validate($svg, required: true);

		self::assertNotNull($result['error']);
		self::assertNull($result['value']);

		$html = '<script>alert(1)</script>';
		$result2 = FormSignatureValidator::validate($html, required: true);
		self::assertNotNull($result2['error']);
	}

	public function testRejectsSpoofedPngMagicHeader(): void
	{
		$fake = 'data:image/png;base64,'.base64_encode('NOT_A_REAL_PNG_FILE');
		$result = FormSignatureValidator::validate($fake, required: true);

		self::assertNotNull($result['error']);
		self::assertNull($result['value']);
	}

	public function testRejectsOversizedDrawnSignature(): void
	{
		$huge = 'data:image/png;base64,'.str_repeat('A', 400_000);
		$result = FormSignatureValidator::validate($huge, required: true);

		self::assertNotNull($result['error']);
		self::assertNull($result['value']);
	}

	public function testAcceptsValidTypedSignatureJsonAndStripsControlChars(): void
	{
		$json = json_encode([
			'mode' => 'typed',
			'text' => "Jane\x00 Doe\n",
			'font' => 'serif',
			'signedAt' => '2026-12-19T12:00:00Z',
		], JSON_THROW_ON_ERROR);

		$result = FormSignatureValidator::validate($json, required: true);

		self::assertNull($result['error']);
		self::assertIsArray($result['value']);
		self::assertSame('typed', $result['value']['mode']);
		self::assertSame('Jane Doe', $result['value']['text']);
		self::assertSame('serif', $result['value']['font']);
	}

	public function testRequiredEmptySignatureFails(): void
	{
		$result = FormSignatureValidator::validate('', required: true);

		self::assertSame('Signature is required.', $result['error']);
		self::assertNull($result['value']);
	}

	public function testOptionalEmptySignaturePasses(): void
	{
		$result = FormSignatureValidator::validate('', required: false);

		self::assertNull($result['error']);
		self::assertNull($result['value']);
	}

	public function testRejectsOversizedTypedTextAndMalformedJson(): void
	{
		$tooLong = json_encode(['mode' => 'typed', 'text' => str_repeat('A', 121), 'font' => 'script'], JSON_THROW_ON_ERROR);
		self::assertNotNull(FormSignatureValidator::validate($tooLong, required: true)['error']);

		self::assertNotNull(FormSignatureValidator::validate('{not-json', required: true)['error']);
	}

	public function testUnknownFontFallsBackToScript(): void
	{
		$json = json_encode(['mode' => 'typed', 'text' => 'Alice', 'font' => 'comic-sans-evil'], JSON_THROW_ON_ERROR);
		$result = FormSignatureValidator::validate($json, required: true);

		self::assertNull($result['error']);
		self::assertSame('script', $result['value']['font'] ?? null);
	}
}
