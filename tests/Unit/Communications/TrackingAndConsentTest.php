<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Communications;

use iikiti\Extension\Communications\Service\TokenSigner;
use iikiti\Extension\Communications\Tracking\NativeTrackingStrategy;
use iikiti\Extension\Communications\Tracking\NoneTrackingStrategy;
use PHPUnit\Framework\TestCase;

final class TrackingAndConsentTest extends TestCase
{
	public function testNativeTrackingRewritesLinksWithoutEmbeddingDestinationAndGatesPixelOnConsent(): void
	{
		$signer = new TokenSigner('test-secret');
		$strategy = new NativeTrackingStrategy($signer);

		$html = '<html><body><a href="https://example.com/offer">Offer</a></body></html>';
		$rewritten = $strategy->rewriteLinks($html, 42, 7, ['https://example.com/offer'], 'https://site.test');

		self::assertStringContainsString('https://site.test/communications/t/c/', $rewritten);
		self::assertStringNotContainsString('https://example.com/offer', $rewritten);

		// Without consent -> no open pixel
		$noPixel = $strategy->injectOpenPixel($rewritten, 42, 7, false, 'https://site.test');
		self::assertStringNotContainsString('/communications/t/o/', $noPixel);

		// With consent -> open pixel injected before </body>
		$withPixel = $strategy->injectOpenPixel($rewritten, 42, 7, true, 'https://site.test');
		self::assertStringContainsString('/communications/t/o/', $withPixel);
	}

	public function testNoneTrackingStrategyLeavesHtmlUntouched(): void
	{
		$strategy = new NoneTrackingStrategy();
		$html = '<html><body><a href="https://example.com">Hi</a></body></html>';

		self::assertSame($html, $strategy->rewriteLinks($html, 1, 1, ['https://example.com'], 'https://site.test'));
		self::assertSame($html, $strategy->injectOpenPixel($html, 1, 1, true, 'https://site.test'));
	}
}
