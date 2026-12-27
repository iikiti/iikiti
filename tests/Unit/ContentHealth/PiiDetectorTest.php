<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\ContentHealth;

use iikiti\CMS\Content\Compliance\ContentTextSegment;
use iikiti\Extension\ContentHealth\Dto\BrandLintFinding;
use iikiti\Extension\ContentHealth\Service\BrandLint\PiiDetector;
use PHPUnit\Framework\TestCase;

final class PiiDetectorTest extends TestCase
{
	private PiiDetector $detector;

	#[\Override]
	protected function setUp(): void
	{
		$this->detector = new PiiDetector();
	}

	public function testDetectsAndMasksValidPaymentCardWithoutLeakingRawDigits(): void
	{
		$pan = '4532'.'-0151-'.'1283-0366';
		$findings = $this->detector->analyze([new ContentTextSegment('Card: '.$pan, 'blk_1', 'content')]);

		self::assertCount(1, $findings);
		self::assertSame('pii_payment_card', $findings[0]->code);
		self::assertSame(BrandLintFinding::CATEGORY_PII, $findings[0]->category);
		self::assertSame(BrandLintFinding::SEVERITY_ERROR, $findings[0]->severity);
		self::assertSame('****-****-****-0366', $findings[0]->matchedText);
		self::assertStringNotContainsString('4532', $findings[0]->message);
		self::assertStringNotContainsString('0151', $findings[0]->message);
	}

	public function testIgnoresInvalidLuhnNumber(): void
	{
		$findings = $this->detector->analyze([new ContentTextSegment('Ref: 4532-0151-1283-0367', 'blk_1', 'content')]);

		self::assertSame([], $findings);
	}

	public function testDetectsAndMasksSsn(): void
	{
		$findings = $this->detector->analyze([new ContentTextSegment('SSN 123-45-6789 on file', 'blk_2', 'content')]);

		self::assertCount(1, $findings);
		self::assertSame('pii_ssn', $findings[0]->code);
		self::assertSame('[REDACTED_SSN]', $findings[0]->matchedText);
	}

	public function testDetectsAndMasksValidIban(): void
	{
		$iban = 'GB82 WEST 1234 5698 7654 32';
		$findings = $this->detector->analyze([new ContentTextSegment('IBAN: '.$iban, 'blk_3', 'content')]);

		self::assertCount(1, $findings);
		self::assertSame('pii_iban', $findings[0]->code);
		self::assertSame('[REDACTED_IBAN]', $findings[0]->matchedText);
	}

	public function testDetectsSecrets(): void
	{
		$key = 'sk_live_'.'1234567890abcdef1234';
		$findings = $this->detector->analyze([new ContentTextSegment('Key='.$key, 'blk_4', 'content')]);

		self::assertCount(1, $findings);
		self::assertSame('pii_secret_detected', $findings[0]->code);
		self::assertSame('[REDACTED_SECRET]', $findings[0]->matchedText);
	}

	public function testOptionalEmailAndPhoneFlags(): void
	{
		$seg = new ContentTextSegment('Contact test@example.com or (555) 123-4567.', 'blk_5', 'content');

		self::assertSame([], $this->detector->analyze([$seg], flagEmails: false, flagPhones: false));

		$findings = $this->detector->analyze([$seg], flagEmails: true, flagPhones: true);
		self::assertCount(2, $findings);
		self::assertSame('pii_email', $findings[0]->code);
		self::assertSame('pii_phone', $findings[1]->code);
	}

	public function testRedactRemovesAllSensitivePatterns(): void
	{
		$raw = 'SSN 123-45-6789 Card 4532-0151-1283-0366 Email a@b.co Phone 555-234-5678';
		$redacted = $this->detector->redact($raw);

		self::assertStringNotContainsString('123-45-6789', $redacted);
		self::assertStringNotContainsString('4532', $redacted);
		self::assertStringNotContainsString('a@b.co', $redacted);
		self::assertStringNotContainsString('555-234-5678', $redacted);
		self::assertStringContainsString('[REDACTED_SSN]', $redacted);
		self::assertStringContainsString('[REDACTED_CARD]', $redacted);
		self::assertStringContainsString('[REDACTED_EMAIL]', $redacted);
		self::assertStringContainsString('[REDACTED_PHONE]', $redacted);
	}

	public function testRedactStripsEntirePemPrivateKeyBody(): void
	{
		$pem = "-----BEGIN RSA PRIVATE KEY-----\nMIIEpAIBAAKCAQEA1234567890ABCDEF\nXYZSECRETKEYBODYLINE2==\n-----END RSA PRIVATE KEY-----";
		$redacted = $this->detector->redact('Leak: '.$pem.' done');

		self::assertStringNotContainsString('MIIEpAIBAAKCAQEA', $redacted);
		self::assertStringNotContainsString('XYZSECRETKEYBODYLINE2', $redacted);
		self::assertStringNotContainsString('BEGIN RSA PRIVATE KEY', $redacted);
		self::assertStringContainsString('[REDACTED_SECRET]', $redacted);
	}

	public function testDetectsLowercaseIbanAndModernSecretPrefixes(): void
	{
		$findings = $this->detector->analyze([
			new ContentTextSegment('iban gb82 west 1234 5698 7654 32', 'blk_1', 'content'),
			new ContentTextSegment('tok github_pat_1234567890abcdefghij', 'blk_2', 'content'),
		]);

		self::assertCount(2, $findings);
		self::assertSame('pii_iban', $findings[0]->code);
		self::assertSame('pii_secret_detected', $findings[1]->code);
	}
}
