<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Consent;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\ConsentManagement\Service\ActiveEmbedConsentGate;
use PHPUnit\Framework\TestCase;

final class ActiveEmbedConsentGateTest extends TestCase
{
	public function testPreventsTemplateBreakoutXssAndGeneratesUniqueIds(): void
	{
		$checker = (new \ReflectionClass(PluginActivationChecker::class))->newInstanceWithoutConstructor();
		$gate = new ActiveEmbedConsentGate($checker);

		$malicious = '</template><script>alert(1)</script><iframe src="https://evil.example"></iframe>';
		$wrapped1 = $gate->buildPlaceholderHtml($malicious, 'youtube', 'https://youtu.be/abc');
		$wrapped2 = $gate->buildPlaceholderHtml($malicious, 'youtube', 'https://youtu.be/abc');

		self::assertStringContainsString('type="application/json"', $wrapped1);
		self::assertStringContainsString('data-consent-embed-template="1"', $wrapped1);
		// JSON_HEX_TAG escapes '<' and '>' as \u003C and \u003E so no breakout is possible
		self::assertStringNotContainsString('</template>', $wrapped1);
		self::assertStringNotContainsString('<script>alert(1)</script>', $wrapped1);
		self::assertNotSame($wrapped1, $wrapped2, 'Duplicate embeds must receive unique template IDs.');
	}
}
