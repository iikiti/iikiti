<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Web;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\Delivery\DeliveryBlockTreeNormalizer;
use iikiti\CMS\Web\DynamicVariable\DynamicTokenResponseFilter;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class DynamicTokenSsrAndDeliveryIntegrationTest extends KernelTestCase
{
	public function testOutputParserFilterResolvesDateIikitiTokenAndMarksUserUncacheable(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var DynamicVariableResolver $resolver */
		$resolver = $container->get(DynamicVariableResolver::class);
		/** @var RequestCacheTagCollector $requestCacheTags */
		$requestCacheTags = $container->get(RequestCacheTagCollector::class);
		$requestCacheTags->reset();

		$filter = new DynamicTokenResponseFilter($resolver, $requestCacheTags);

		$html = '<!DOCTYPE html><html><body>'.
			'<p>Year: {{date.year}}</p>'.
			'<p><iikiti-token data-token="unknown.key" data-fallback="&lt;img src=x onerror=1&gt;"></iikiti-token></p>'.
			'<p>User: {{user.first_name}}</p>'.
			'<script>var keep = "{{date.year}}";</script>'.
			'</body></html>';

		$request = Request::create('/example');
		$response = new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
		$event = new ResponseEvent(
			self::$kernel,
			$request,
			HttpKernelInterface::MAIN_REQUEST,
			$response,
		);

		$filter->filter($event);
		$output = (string) $response->getContent();
		$currentYear = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y');

		self::assertStringContainsString('Year: '.$currentYear, $output);
		self::assertStringContainsString('&lt;img src=x onerror=1&gt;', $output);
		self::assertStringNotContainsString('<img src=x', $output);
		self::assertStringContainsString('var keep = "{{date.year}}";', $output);

		$snapshot = $requestCacheTags->snapshot();
		self::assertFalse($snapshot->cacheable);
		self::assertContains('dynamic_var_user', $snapshot->uncacheableReasons);
		self::assertNotNull($snapshot->maxAge);
	}

	public function testDeliveryNormalizerResolvesDateAndPreservesUserTokensWhenOptedIn(): void
	{
		self::bootKernel();
		$container = self::getContainer();
		/** @var DynamicVariableResolver $resolver */
		$resolver = $container->get(DynamicVariableResolver::class);
		/** @var RequestCacheTagCollector $requestCacheTags */
		$requestCacheTags = $container->get(RequestCacheTagCollector::class);
		$requestCacheTags->reset();

		/** @var DeliveryBlockTreeNormalizer $normalizer */
		$normalizer = $container->get(DeliveryBlockTreeNormalizer::class);

		$site = new Site();
		$nodes = [
			[
				'id' => 'b1',
				'type' => 'text',
				'content' => ['content' => '<p>© {{date.year}} — Hello {{user.first_name}}</p>'],
			],
		];

		$result = $normalizer->normalize($nodes, 'en', 1, false, $site, null, preserveUserTokens: true);
		$currentYear = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y');
		$text = (string) ($result['blocks'][0]['props']['content'] ?? '');

		self::assertStringContainsString('© '.$currentYear, $text);
		self::assertStringContainsString('{{user.first_name}}', $text);
		self::assertTrue($requestCacheTags->snapshot()->cacheable);
		self::assertNotNull($requestCacheTags->snapshot()->maxAge);
	}
}
