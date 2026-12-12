<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\DynamicVariable;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableDefinition;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableProviderInterface;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableRegistry;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolutionResult;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolver;
use PHPUnit\Framework\TestCase;

final class DynamicVariableResolverTest extends TestCase
{
	public function testBatchedResolutionAndHtmlSanitization(): void
	{
		$counter = new \ArrayObject(['calls' => 0]);
		$provider = new class($counter) implements DynamicVariableProviderInterface {
			/** @param \ArrayObject<string, int> $counter */
			public function __construct(private readonly \ArrayObject $counter)
			{
			}

			public function getNamespace(): string
			{
				return 'business';
			}

			public function definitionsForSite(?Site $site): array
			{
				return [
					new DynamicVariableDefinition('business', 'primary.name', 'Company Name', 'Business'),
					new DynamicVariableDefinition('business', 'primary.phone', 'Phone', 'Business', supportedFormats: ['plain', 'tel']),
				];
			}

			public function resolveBatch(array $requests, ?Site $site): DynamicVariableResolutionResult
			{
				$this->counter['calls'] = (int) $this->counter['calls'] + 1;
				$values = [];
				$html = [];
				foreach ($requests as $req) {
					if ('primary.name' === $req['key']) {
						$values[$req['token']] = 'Acme <script>alert(1)</script> Corp';
					} elseif ('primary.phone' === $req['key'] && 'tel' === $req['format']) {
						$values[$req['token']] = '<a href="tel:+15551234567" onclick="evil()">555-123-4567</a><script>x()</script>';
						$html[$req['token']] = true;
					} elseif ('primary.phone' === $req['key']) {
						$values[$req['token']] = '+1-555-123-4567';
					} elseif ('primary.badurl' === $req['key']) {
						$values[$req['token']] = 'javascript:alert(1)';
					} elseif ('primary.goodurl' === $req['key']) {
						$values[$req['token']] = 'https://example.com/contact';
					}
				}

				return new DynamicVariableResolutionResult($values, $html, ['biz:site:1']);
			}
		};

		$resolver = new DynamicVariableResolver(new DynamicVariableRegistry([$provider]));
		$tree = [
			[
				'id' => 'b1',
				'type' => 'text',
				'content' => ['content' => '<p>Call {{business.primary.name}} at {{business.primary.phone|tel}} or {{business.primary.phone}}</p>'],
			],
		];

		$tags = $resolver->warmForTree($tree, null);
		self::assertSame(['biz:site:1'], $tags);
		self::assertSame(1, $counter['calls']);

		// Second call uses in-request memoized values without hitting provider again.
		$rich = $resolver->resolveText(
			'<p>Call {{business.primary.name}} at {{business.primary.phone|tel}} ({{unknown.var}})</p>',
			null,
			allowHtml: true,
		);
		self::assertSame(1, $counter['calls']);
		self::assertStringContainsString('Acme &lt;script&gt;alert(1)&lt;/script&gt; Corp', $rich);
		self::assertStringContainsString('<a href="tel:+15551234567">555-123-4567</a>', $rich);
		self::assertStringNotContainsString('onclick', $rich);
		self::assertStringNotContainsString('<script>', $rich);
		self::assertStringNotContainsString('{{unknown.var}}', $rich);

		// Plain text strips HTML tags from formatted tokens.
		$plain = $resolver->resolveText('Phone: {{business.primary.phone|tel}}', null, allowHtml: false);
		self::assertSame('Phone: 555-123-4567x()', $plain);

		// URL resolution rejects unsafe schemes and allows https.
		self::assertSame('', $resolver->resolveUrl('{{business.primary.badurl}}', null));
		self::assertSame('https://example.com/contact', $resolver->resolveUrl('{{business.primary.goodurl}}', null));

		// Reset clears memoization.
		$resolver->reset();
		$resolver->resolveText('{{business.primary.phone}}', null);
		self::assertSame(4, $counter['calls']);
	}
}
