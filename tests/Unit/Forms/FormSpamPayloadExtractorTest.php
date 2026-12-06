<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use iikiti\CMS\Forms\Spam\FormSpamPayloadExtractor;
use PHPUnit\Framework\TestCase;

final class FormSpamPayloadExtractorTest extends TestCase
{
	public function testExtractEmailsNormalizesDeduplicatesAndSupportsStrictMode(): void
	{
		$payload = [
			'email' => '  Spammer@Example.COM ',
			'message' => 'Contact me at spammer@example.com or victim@Test.org!',
		];
		$schema = [['name' => 'email', 'type' => 'email']];

		self::assertSame(['spammer@example.com', 'victim@test.org'], FormSpamPayloadExtractor::extractEmails($payload, $schema));
		self::assertSame(['spammer@example.com'], FormSpamPayloadExtractor::extractEmails($payload, $schema, strictFieldsOnly: true));
	}

	public function testExtractPhonesNormalizesAndAvoidsFalsePositiveKeys(): void
	{
		$payload = [
			'phone' => '+1 (555) 123-4567',
			'mobile_number' => '555.987.6543',
			'hotel_id' => '9876543210',
			'cellar_num' => '1234567890',
			'year' => '2026',
			'tel_short' => '12345',
		];
		$schema = [['name' => 'phone', 'type' => 'tel']];

		$phones = FormSpamPayloadExtractor::extractPhones($payload, $schema);

		self::assertSame(['+15551234567', '5559876543'], $phones);
	}

	public function testMaskHelpersRedactShortAndNormalValues(): void
	{
		self::assertSame('sp***@example.com', FormSpamPayloadExtractor::maskEmail('spammer@example.com'));
		self::assertSame('a***@example.com', FormSpamPayloadExtractor::maskEmail('ab@example.com'));
		self::assertSame('***@example.com', FormSpamPayloadExtractor::maskEmail('a@example.com'));
		self::assertSame('+***-***-4567', FormSpamPayloadExtractor::maskPhone('+15551234567'));
		self::assertSame('***-***-6543', FormSpamPayloadExtractor::maskPhone('5559876543'));
	}

	public function testExtractContentSummaryExcludesSensitiveFields(): void
	{
		$summary = FormSpamPayloadExtractor::extractContentSummary(
			[
				'full_name' => 'Jane Doe',
				'email' => 'Jane@Example.com',
				'website' => 'https://example.com',
				'password' => 'super-secret-pass',
				'csrf_token' => 'tok_123456',
				'message' => 'Hello world',
			],
			[
				['name' => 'email', 'type' => 'email'],
				['name' => 'website', 'type' => 'url'],
				['name' => 'password', 'type' => 'password'],
			],
		);

		self::assertSame('Jane Doe', $summary['authorName']);
		self::assertSame('jane@example.com', $summary['authorEmail']);
		self::assertSame('https://example.com', $summary['authorUrl']);
		self::assertStringContainsString('Hello world', $summary['content']);
		self::assertStringNotContainsString('super-secret-pass', $summary['content']);
		self::assertStringNotContainsString('tok_123456', $summary['content']);
	}
}
