<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\DynamicVariable;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\BlockEditor\Render\RenderCacheTagCollector;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableContext;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableRegistry;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolver;
use iikiti\CMS\Web\DynamicVariable\Provider\DateDynamicVariableProvider;
use iikiti\CMS\Web\DynamicVariable\Provider\MemberUserDynamicVariableProvider;
use PHPUnit\Framework\TestCase;

final class DynamicVariableContextResolverTest extends TestCase
{
	public function testDateProviderResolvesInSiteTimezoneAndCapsMaxAge(): void
	{
		$now = new \DateTimeImmutable('2026-12-20 15:00:00', new \DateTimeZone('UTC'));
		$provider = new DateDynamicVariableProvider();
		$registry = new DynamicVariableRegistry([$provider]);
		$resolver = new DynamicVariableResolver($registry);

		$renderTags = new RenderCacheTagCollector();
		$requestTags = new RequestCacheTagCollector();
		$context = new DynamicVariableContext(site: null, now: $now);

		$output = $resolver->resolveText(
			'Today is {{date.today|iso}} ({{date.year}})',
			null,
			allowHtml: false,
			editorMode: false,
			context: $context,
			renderCacheTags: $renderTags,
			requestCacheTags: $requestTags,
		);

		self::assertSame('Today is 2026-12-20 (2026)', $output);
		self::assertTrue($renderTags->isCacheable());
		self::assertSame(32400, $renderTags->maxAge()); // 9 hours until midnight UTC
		self::assertSame(32400, $requestTags->snapshot()->maxAge);
	}

	public function testUserTokensAlwaysMarkSsrUncacheableEvenForAnonymous(): void
	{
		$provider = new MemberUserDynamicVariableProvider();
		$registry = new DynamicVariableRegistry([$provider]);
		$resolver = new DynamicVariableResolver($registry);

		$renderTags = new RenderCacheTagCollector();
		$requestTags = new RequestCacheTagCollector();
		$context = new DynamicVariableContext(site: null, user: null, deliveryMode: false);

		$output = $resolver->resolveText(
			'Hello {{user.first_name}}!',
			null,
			allowHtml: false,
			editorMode: false,
			context: $context,
			renderCacheTags: $renderTags,
			requestCacheTags: $requestTags,
		);

		self::assertSame('Hello !', $output);
		self::assertFalse($renderTags->isCacheable());
		self::assertContains('dynamic_var_user', $renderTags->uncacheableReasons());
		self::assertFalse($requestTags->snapshot()->cacheable);
	}

	public function testDeliveryModePreservesUserTokensWhenOptedInWithoutMarkingUncacheable(): void
	{
		$provider = new MemberUserDynamicVariableProvider();
		$registry = new DynamicVariableRegistry([$provider]);
		$resolver = new DynamicVariableResolver($registry);

		$requestTags = new RequestCacheTagCollector();
		$context = new DynamicVariableContext(
			site: new Site(),
			deliveryMode: true,
			preserveUserTokens: true,
		);

		$output = $resolver->resolveText(
			'Hi {{user.display_name}}',
			null,
			allowHtml: false,
			editorMode: false,
			context: $context,
			requestCacheTags: $requestTags,
		);

		self::assertSame('Hi {{user.display_name}}', $output);
		self::assertTrue($requestTags->snapshot()->cacheable);
	}

	public function testIikitiTokenElementAndEscapedFallback(): void
	{
		$sanitizer = new RichTextSanitizer();
		$sanitized = $sanitizer->sanitize('<p><iikiti-token data-token="date.year" data-fallback="<script>x</script>" onclick="alert(1)">evil</iikiti-token></p>');
		self::assertStringContainsString('data-token="date.year"', $sanitized);
		self::assertStringNotContainsString('onclick', $sanitized);
		self::assertStringNotContainsString('>evil<', $sanitized);

		$registry = new DynamicVariableRegistry([]);
		$resolver = new DynamicVariableResolver($registry);
		$context = new DynamicVariableContext();

		$resolved = $resolver->resolveText($sanitized, null, allowHtml: true, editorMode: false, context: $context);
		self::assertStringNotContainsString('<script>', $resolved);
		self::assertStringContainsString('&lt;script&gt;x&lt;/script&gt;', $resolved);
	}

	public function testCachePartitionKeyIsolatesDifferentContexts(): void
	{
		$a = new DynamicVariableContext(item: ['id' => 1], locale: 'en');
		$b = new DynamicVariableContext(item: ['id' => 2], locale: 'en');
		$c = new DynamicVariableContext(item: ['id' => 1], locale: 'fr');

		self::assertNotSame($a->cachePartitionKey(), $b->cachePartitionKey());
		self::assertNotSame($a->cachePartitionKey(), $c->cachePartitionKey());
	}

	public function testResolveDomSubtreeNeverReparsesEscapedEntitiesAsHtml(): void
	{
		$provider = new DateDynamicVariableProvider();
		$registry = new DynamicVariableRegistry([$provider]);
		$resolver = new DynamicVariableResolver($registry);
		$context = new DynamicVariableContext(now: new \DateTimeImmutable('2026-12-20 12:00:00', new \DateTimeZone('UTC')));

		$html = '<p>&lt;img src=x onerror=alert(1)&gt; &amp; {{date.year}}</p>';
		$resolved = $resolver->resolveText($html, null, allowHtml: true, editorMode: false, context: $context);

		self::assertStringNotContainsString('<img src=x', $resolved);
		self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $resolved);
		self::assertStringContainsString('&amp; 2026', $resolved);
	}

	public function testResolveUrlRejectsJavascriptSchemeEvenWithPreserveUserTokens(): void
	{
		$provider = new MemberUserDynamicVariableProvider();
		$registry = new DynamicVariableRegistry([$provider]);
		$resolver = new DynamicVariableResolver($registry);
		$context = new DynamicVariableContext(site: new Site(), deliveryMode: true, preserveUserTokens: true);

		self::assertSame('', $resolver->resolveUrl('javascript:{{user.username}}', null, $context));
		self::assertSame('/members/{{user.username}}', $resolver->resolveUrl('/members/{{user.username}}', null, $context));
	}

	public function testExtractTokensFromTreeScansNestedPropsAndArrays(): void
	{
		$resolver = new DynamicVariableResolver(new DynamicVariableRegistry([]));
		$tokens = $resolver->extractTokensFromTree([
			[
				'type' => 'nav',
				'props' => [
					'items' => [
						['label' => 'Year {{date.year}}'],
					],
				],
			],
		]);

		self::assertCount(1, $tokens);
		self::assertSame('date.year', $tokens[0]['token']);
	}
}
