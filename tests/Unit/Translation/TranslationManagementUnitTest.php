<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Translation;

use iikiti\Extension\Translation\Service\GlossaryService;
use iikiti\Extension\Translation\Service\JsonTranslationCodec;
use iikiti\Extension\Translation\Service\TranslationMemoryService;
use iikiti\Extension\Translation\Service\XliffCodec;
use iikiti\Extension\TranslationCrowdin\Client\CrowdinClient;
use iikiti\Extension\TranslationDeepL\Client\DeepLClient;
use PHPUnit\Framework\TestCase;

final class TranslationManagementUnitTest extends TestCase
{
	public function testXliffRoundTripAndXxeRejection(): void
	{
		$codec = new XliffCodec();
		$xml = $codec->encode('en-CA', 'fr-CA', [
			[
				'objectType' => 'page',
				'objectId' => 42,
				'sourceHash' => 'abc123',
				'units' => [
					['unitId' => 'prop:title', 'sourceText' => 'Hello {name}', 'targetText' => 'Bonjour {name}', 'isHtml' => false],
					['unitId' => 'block:blocks.main.b1.text', 'sourceText' => 'Skip empty', 'targetText' => null, 'isHtml' => true],
				],
			],
		]);

		$decoded = $codec->decode($xml);
		self::assertSame('en-CA', $decoded['sourceLocale']);
		self::assertSame('fr-CA', $decoded['targetLocale']);
		self::assertCount(1, $decoded['items']);
		self::assertSame('page', $decoded['items'][0]['objectType']);
		self::assertSame(42, $decoded['items'][0]['objectId']);
		self::assertCount(1, $decoded['items'][0]['units']);
		self::assertSame('Bonjour {name}', $decoded['items'][0]['units'][0]['targetText']);

		// Reject DTD / entity declarations
		$xxe = '<?xml version="1.0" encoding="UTF-8"?><!DOCTYPE xliff [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><xliff version="2.1" srcLang="en" trgLang="fr"><file id="page:1"><unit id="u1"><segment><source>&xxe;</source><target>x</target></segment></unit></file></xliff>';
		$this->expectException(\InvalidArgumentException::class);
		$codec->decode($xxe);
	}

	public function testXliffRejectsUtf16BomAndTruncatedMalformedXml(): void
	{
		$codec = new XliffCodec();
		try {
			$codec->decode("\xFF\xFE<xliff/>");
			self::fail('Expected UTF-16 BOM to be rejected.');
		} catch (\InvalidArgumentException $e) {
			self::assertStringContainsString('BOM', $e->getMessage());
		}

		$truncated = '<?xml version="1.0" encoding="UTF-8"?><xliff version="2.1" srcLang="en" trgLang="fr"><file id="page:1"><unit id="u1"><segment><source>Hi</source><target>Salut</target></segment></unit></file>';
		$this->expectException(\InvalidArgumentException::class);
		$codec->decode($truncated);
	}

	public function testJsonCodecRoundTripAndStrictObjectId(): void
	{
		$codec = new JsonTranslationCodec();
		$json = $codec->encode('en', 'de', [
			[
				'objectType' => 'page',
				'objectId' => 7,
				'sourceHash' => 'hash7',
				'units' => [
					['unitId' => 'prop:title', 'sourceText' => 'Welcome', 'targetText' => 'Willkommen', 'isHtml' => false],
				],
			],
		]);

		$decoded = $codec->decode($json);
		self::assertSame('en', $decoded['sourceLocale']);
		self::assertSame('de', $decoded['targetLocale']);
		self::assertSame('Willkommen', $decoded['items'][0]['units'][0]['targetText']);

		// Non-integer scientific notation objectId is skipped
		$badJson = json_encode([
			'schemaVersion' => 1,
			'sourceLocale' => 'en',
			'targetLocale' => 'fr',
			'items' => [
				['objectType' => 'page', 'objectId' => '1e3', 'sourceHash' => 'x', 'units' => [['unitId' => 'prop:title', 'sourceText' => 'a', 'targetText' => 'b']]],
			],
		], JSON_THROW_ON_ERROR);
		$badDecoded = $codec->decode($badJson);
		self::assertCount(0, $badDecoded['items']);
	}

	public function testTmNormalizationAndPlaceholderParity(): void
	{
		self::assertSame('Hello world', TranslationMemoryService::normalizeText("  Hello\n\t  world  "));
		self::assertSame(
			TranslationMemoryService::hashSource('Hello   world'),
			TranslationMemoryService::hashSource('Hello world'),
		);
		self::assertTrue(TranslationMemoryService::hasPlaceholderParity('Hi {name}, %d items', 'Bonjour {name}, %d éléments'));
		self::assertFalse(TranslationMemoryService::hasPlaceholderParity('Hi {name}', 'Bonjour'));
	}

	public function testGlossaryWholeTermWordBoundaryMatching(): void
	{
		$terms = [
			['sourceTerm' => 'AI', 'targetTerm' => null, 'doNotTranslate' => true, 'caseSensitive' => false],
			['sourceTerm' => 'Pro', 'targetTerm' => null, 'doNotTranslate' => true, 'caseSensitive' => true],
		];

		// Short DNT terms must NOT match inside longer words ("email", "product").
		self::assertSame([], GlossaryService::matchTermsInMemory($terms, 'Send an email about our product.'));
		$matched = GlossaryService::matchTermsInMemory($terms, 'Use AI in the Pro tier.');
		self::assertCount(2, $matched);
	}

	public function testDeepLEndpointAllowlistAndLanguageMapping(): void
	{
		self::assertSame('https://api.deepl.com', DeepLClient::assertAllowedEndpoint('https://api.deepl.com/'));
		self::assertSame('https://api-free.deepl.com', DeepLClient::assertAllowedEndpoint('https://api-free.deepl.com'));
		self::assertSame('EN-GB', DeepLClient::toDeepLLanguage('en-GB', isTarget: true));
		self::assertSame('EN-US', DeepLClient::toDeepLLanguage('en', isTarget: true));
		self::assertSame('PT-PT', DeepLClient::toDeepLLanguage('pt', isTarget: true));
		self::assertSame('FR', DeepLClient::toDeepLLanguage('fr-CA', isTarget: true));

		foreach (['https://evil.example.com', 'https://api.deepl.com/v2/other?x=1#', 'https://api.deepl.com:8443'] as $bad) {
			try {
				DeepLClient::assertAllowedEndpoint($bad);
				self::fail('Expected invalid DeepL endpoint to throw: '.$bad);
			} catch (\InvalidArgumentException) {
				self::addToAssertionCount(1);
			}
		}
	}

	public function testCrowdinEndpointAllowlistAndHmacVerification(): void
	{
		self::assertSame('https://api.crowdin.com', CrowdinClient::assertAllowedEndpoint('https://api.crowdin.com/'));
		self::assertSame('https://acme.api.crowdin.com', CrowdinClient::assertAllowedEndpoint('https://acme.api.crowdin.com'));

		foreach (['http://api.crowdin.com', 'https://a.b.api.crowdin.com', 'https://api.crowdin.com/api?foo=1'] as $bad) {
			try {
				CrowdinClient::assertAllowedEndpoint($bad);
				self::fail('Expected invalid Crowdin endpoint to throw: '.$bad);
			} catch (\InvalidArgumentException) {
				self::addToAssertionCount(1);
			}
		}

		$body = '{"event":"file.translated"}';
		$secret = 'top-secret';
		$sig = hash_hmac('sha256', $body, $secret);
		self::assertTrue(CrowdinClient::verifyWebhookSignature($body, $sig, $secret, time()));
		self::assertTrue(CrowdinClient::verifyWebhookSignature($body, 'sha256='.$sig, $secret, time()));
		self::assertFalse(CrowdinClient::verifyWebhookSignature($body, $sig, 'wrong-secret', time()));
		self::assertFalse(CrowdinClient::verifyWebhookSignature($body, $sig, $secret, time() - 600));
	}
}
