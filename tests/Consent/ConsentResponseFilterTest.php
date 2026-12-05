<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Consent;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentDecision;
use iikiti\CMS\Consent\ConsentDeclarationRegistry;
use iikiti\CMS\Consent\NullConsentGate;
use iikiti\Extension\ConsentManagement\Filter\ConsentResponseFilter;
use PHPUnit\Framework\TestCase;

final class ConsentResponseFilterTest extends TestCase
{
	public function testNeutralizesScriptsPreconnectsAndIframesWithoutInlineStyles(): void
	{
		$filter = new ConsentResponseFilter(
			new NullConsentGate(),
			new ConsentDeclarationRegistry(),
		);

		$html = '<html><head><link rel="preconnect" href="https://www.googletagmanager.com"><script src="https://www.googletagmanager.com/gtag/js?id=G-1"></script></head>'.
			'<body><iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe></body></html>';

		$serviceMap = [
			'www.googletagmanager.com' => ['serviceKey' => 'ga4', 'name' => 'GA4', 'category' => ConsentCategory::ANALYTICS, 'blockingMode' => 'all', 'privacyPolicyUrl' => null],
			'www.youtube.com' => ['serviceKey' => 'youtube', 'name' => 'YouTube', 'category' => ConsentCategory::EMBEDDED_MEDIA, 'blockingMode' => 'iframe', 'privacyPolicyUrl' => null],
		];

		$rewritten = $filter->rewriteHtml($html, 'example.com', $serviceMap, null);

		self::assertStringContainsString('type="text/plain"', $rewritten);
		self::assertStringContainsString('data-consent-blocked="1"', $rewritten);
		self::assertStringContainsString('data-consent-src="https://www.googletagmanager.com/gtag/js?id=G-1"', $rewritten);
		self::assertStringContainsString('name="iikiti-consent-link"', $rewritten);
		self::assertStringContainsString('class="iikiti-consent-placeholder"', $rewritten);
		self::assertStringContainsString('data-consent-embed-template="1"', $rewritten);
		// Must never emit inline style="..." or on* handlers (CSP hash mode safety)
		self::assertStringNotContainsString('style="', $rewritten);
		self::assertStringNotContainsString('onclick="', $rewritten);

		// When consented, elements remain live
		$consented = new ConsentDecision(
			hasConsented: true,
			stale: false,
			categories: [ConsentCategory::NECESSARY => true, ConsentCategory::ANALYTICS => true, ConsentCategory::EMBEDDED_MEDIA => true],
		);
		$unchanged = $filter->rewriteHtml($html, 'example.com', $serviceMap, $consented);
		self::assertSame($html, $unchanged);
	}
}
