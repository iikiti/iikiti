<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\DamEnrichment;

use iikiti\Extension\DamEnrichment\Service\EnrichmentResultSanitizer;
use PHPUnit\Framework\TestCase;

final class EnrichmentResultSanitizerTest extends TestCase
{
	public function testEnforcesWcagBoundsLocalesAndTagSlugs(): void
	{
		$sanitizer = new EnrichmentResultSanitizer();
		$longAlt = str_repeat('a', 200);

		$result = $sanitizer->sanitize(
			[
				'alt' => [
					'en-ca' => '<b>'.$longAlt.'</b>',
					'zz-unknown' => 'Should be ignored',
					'invalid_locale!' => 'Ignored',
				],
				'description' => [
					'en-CA' => "  A detailed\n\tcaption   with <script>alert(1)</script> text.  ",
				],
				'tags' => ['Cloud Computing', 'cloud-computing', 'AI & ML', ''],
				'decorative' => false,
				'ocr_text' => "Line 1\x00\nLine 2",
			],
			['en-CA', 'fr-CA'],
			maxTags: 2,
			maxOcrBytes: 100,
		);

		self::assertArrayHasKey('en-CA', $result['alt']);
		self::assertArrayNotHasKey('zz-unknown', $result['alt']);
		self::assertSame(150, mb_strlen($result['alt']['en-CA'], 'UTF-8'));
		self::assertSame('A detailed caption with alert(1) text.', $result['description']['en-CA']);
		self::assertSame(['cloud computing', 'ai & ml'], $result['tags']);
		self::assertFalse($result['decorative']);
		self::assertSame("Line 1\nLine 2", $result['ocrText']);
	}

	public function testStripsControlAndBidiCharsFromAltAndReviewNotes(): void
	{
		$sanitizer = new EnrichmentResultSanitizer();
		$result = $sanitizer->sanitize(
			[
				'alt' => ['en' => "Safe\u{202E}alt\x07text"],
				'description' => ['en' => "Desc\x1B[31m"],
				'tags' => ["tag\x00one"],
			],
			['en'],
		);

		self::assertSame('Safe alt text', $result['alt']['en']);
		self::assertSame('Desc [31m', $result['description']['en']);
		self::assertSame('tagone', $result['tags'][0]);
		self::assertSame('Notes here', $sanitizer->sanitizePlainText("<b>Notes</b>\x07 here", 50));
	}
}
