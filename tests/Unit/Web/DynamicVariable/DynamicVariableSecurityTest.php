<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\DynamicVariable;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableProviderInterface;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableRegistry;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolutionResult;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolver;
use iikiti\Extension\Feeds\Service\RssFeedGenerator;
use PHPUnit\Framework\TestCase;

final class DynamicVariableSecurityTest extends TestCase
{
	public function testPreventsJavascriptHrefAndAttributeBreakoutInRichHtml(): void
	{
		$provider = new class implements DynamicVariableProviderInterface {
			public function getNamespace(): string
			{
				return 'business';
			}

			public function definitionsForSite(?Site $site): array
			{
				return [];
			}

			public function resolveBatch(array $requests, ?Site $site): DynamicVariableResolutionResult
			{
				$values = [];
				$html = [];
				foreach ($requests as $req) {
					if ('primary.custom.evil' === $req['key']) {
						$values[$req['token']] = 'javascript:alert(1)';
					} elseif ('primary.phone' === $req['key'] && 'tel' === $req['format']) {
						$values[$req['token']] = '<a href="tel:+15551234567">555-123-4567</a>';
						$html[$req['token']] = true;
					}
				}

				return new DynamicVariableResolutionResult($values, $html);
			}
		};

		$resolver = new DynamicVariableResolver(new DynamicVariableRegistry([$provider]));
		$html = '<p><a href="{{business.primary.custom.evil}}" title="{{business.primary.phone|tel}}">Click</a></p>';
		$out = $resolver->resolveText($html, null, allowHtml: true);

		self::assertStringNotContainsString('javascript:', $out);
		self::assertStringNotContainsString('href=', $out);
		self::assertStringContainsString('title="555-123-4567"', $out);
	}

	public function testEscapesCdataBreakoutInRssFeedGenerator(): void
	{
		$xml = (new RssFeedGenerator())->generate(
			'Feed',
			'https://acme.example/',
			'https://acme.example/feed.xml',
			'Desc',
			'en',
			[
				['title' => 'Item', 'link' => 'https://acme.example/1', 'contentHtml' => '<p>Test ]]> <evil/></p>'],
			],
		);

		self::assertStringContainsString(']]]]><![CDATA[>', $xml);
		$dom = new \DOMDocument();
		self::assertTrue($dom->loadXML($xml));
	}
}
