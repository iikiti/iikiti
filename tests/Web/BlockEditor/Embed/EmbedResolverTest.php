<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Web\BlockEditor\Embed;

use iikiti\CMS\Async\FiberTaskRunner;
use iikiti\Extension\Embeds\Embed\EmbedResolver;
use iikiti\Extension\Embeds\Embed\Provider\GenericVideoProvider;
use iikiti\Extension\Embeds\Embed\Provider\VimeoProvider;
use iikiti\Extension\Embeds\Embed\Provider\YouTubeProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class EmbedResolverTest extends TestCase
{
	/**
	 * @param list<array<string,mixed>> $responses
	 */
	private function resolver(array $responses = []): EmbedResolver
	{
		$http = new MockHttpClient(array_map(
			static fn (array $r): MockResponse => new MockResponse(json_encode($r, JSON_THROW_ON_ERROR)),
			$responses
		));

		return new EmbedResolver(
			[new YouTubeProvider(), new VimeoProvider(), new GenericVideoProvider()],
			$http,
			new ArrayAdapter(),
		);
	}

	public function testYouTubeWatchUrlRendersIframe(): void
	{
		$html = $this->resolver()->resolve('https://www.youtube.com/watch?v=dQw4w9WgXcQ');

		self::assertStringContainsString('youtube.com/embed/dQw4w9WgXcQ', $html);
		self::assertStringContainsString('iframe', $html);
	}

	public function testYouTubeShortsUrlRendersIframe(): void
	{
		$html = $this->resolver()->resolve('https://youtu.be/abc123_-9XY');

		self::assertStringContainsString('youtube.com/embed/abc123_-9XY', $html);
	}

	public function testVimeoUrlRendersIframe(): void
	{
		$html = $this->resolver()->resolve('https://vimeo.com/76979871');

		self::assertStringContainsString('player.vimeo.com/video/76979871', $html);
	}

	public function testDirectMediaUrlRendersVideo(): void
	{
		$html = $this->resolver()->resolve('https://example.com/video.mp4');

		self::assertStringContainsString('<video', $html);
		self::assertStringContainsString('https://example.com/video.mp4', $html);
	}

	public function testInvalidUrlFallsBackToLinkCard(): void
	{
		$html = $this->resolver()->resolve('not-a-url');

		self::assertStringContainsString('iikiti-embed--link-card', $html);
		self::assertStringContainsString('Invalid URL', $html);
	}

	public function testSocialUrlUsesOembedCache(): void
	{
		$response = [
			'html' => '<blockquote cite="https://twitter.com/example/status/1" class="twitter-tweet">hi</blockquote>',
			'author_url' => 'https://twitter.com/example',
		];
		$resolver = $this->resolver([$response]);

		$html = $resolver->resolve('https://twitter.com/example/status/1');

		self::assertStringContainsString('<blockquote', $html);
		self::assertStringContainsString('twitter-tweet', $html);
	}

	public function testPrefetchesAllowlistedOembedsThroughFiberTasks(): void
	{
		$requested = [];
		$http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requested): MockResponse {
			$requested[] = [$url, $options['max_redirects'] ?? null];
			$html = str_contains($url, 'publish.twitter.com') ?
				'<blockquote cite="https://twitter.com/example/status/1">tweet</blockquote>' :
				'<blockquote cite="https://bsky.app/profile/example/post/2">post</blockquote>';

			return new MockResponse(json_encode(['html' => $html], JSON_THROW_ON_ERROR));
		});
		$cache = new ArrayAdapter();
		$resolver = new EmbedResolver([], $http, $cache);

		$resolved = $resolver->prefetchOembeds([
			'https://twitter.com/example/status/1',
			'https://bsky.app/profile/example/post/2',
		], new FiberTaskRunner($http));

		self::assertCount(2, $requested);
		self::assertSame([0, 0], array_column($requested, 1));
		self::assertStringContainsString('tweet', $resolved['https://twitter.com/example/status/1']);
		self::assertStringContainsString('post', $resolved['https://bsky.app/profile/example/post/2']);
		self::assertSame($resolved['https://twitter.com/example/status/1'], $resolver->resolve('https://twitter.com/example/status/1'));
	}

	public function testDirectSocialEmbedFallbackAlsoUsesNativeFiberRunner(): void
	{
		$http = new MockHttpClient(static fn (): MockResponse => new MockResponse(json_encode([
			'html' => '<blockquote cite="https://twitter.com/example/status/1">fiber</blockquote>',
		], JSON_THROW_ON_ERROR)));
		$resolver = new EmbedResolver([], $http, new ArrayAdapter(), new FiberTaskRunner($http));

		$html = $resolver->resolve('https://twitter.com/example/status/1');

		self::assertStringContainsString('fiber', $html);
	}

	public function testRejectsDangerousLinkCardSchemesAndLookalikeHosts(): void
	{
		/** @var \ArrayObject<int, array{0: string, 1: mixed}> $requested */
		$requested = new \ArrayObject();
		$http = new MockHttpClient(static function (string $method, string $url, array $options) use ($requested): MockResponse {
			$requested->append([$url, $options['max_redirects'] ?? null]);

			return new MockResponse(json_encode(['html' => '<blockquote cite="https://twitter.com/example/status/9">ok</blockquote>'], JSON_THROW_ON_ERROR));
		});
		$resolver = new EmbedResolver([], $http, new ArrayAdapter());

		$jsCard = $resolver->resolve('javascript:alert(1)');
		self::assertStringStartsWith('<span ', $jsCard);
		self::assertStringNotContainsString('href=', $jsCard);

		$lookalike = $resolver->resolve('https://eviltwitter.com/example/status/1');
		self::assertStringContainsString('<a href="https://eviltwitter.com/example/status/1"', $lookalike);
		self::assertCount(0, $requested);

		$syncOembed = $resolver->resolve('https://twitter.com/example/status/9', ['width' => 500]);
		self::assertStringContainsString('blockquote', $syncOembed);
		self::assertSame([0], array_column($requested->getArrayCopy(), 1));
	}
}
