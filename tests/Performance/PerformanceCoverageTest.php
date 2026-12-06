<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Performance;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Command\CacheWarmCommand;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Event\Subscriber\SecurityHeadersSubscriber;
use iikiti\CMS\Filters\InlineAssetMinificationOptionsResolver;
use iikiti\CMS\Filters\InlineCssFilter;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Repository\Object\ShellRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\TemplateRepository;
use iikiti\CMS\Service\RemoteResponseHeaderResolver;
use iikiti\CMS\Service\ResponseHeaderApplicator;
use iikiti\CMS\Service\ResponseHeaderPolicy;
use iikiti\CMS\Service\ResponseHeaderResolver;
use iikiti\CMS\Service\ResponseHeaderStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class PerformanceCoverageTest extends TestCase
{
	public function testInlineCssFilterMinifiesWhereSelectorBlocksLfiAndGuardsStyleClose(): void
	{
		$resolver = new InlineAssetMinificationOptionsResolver(
			self::createStub(EventDispatcherInterface::class),
			true,
			false,
			false,
		);

		$cache = new ArrayAdapter();
		$filter = new InlineCssFilter($resolver, $cache);
		$kernel = self::createStub(HttpKernelInterface::class);

		// 1. Modern :where() selector triggers safe fallback minifier and preserves rule.
		$htmlWhere = '<!doctype html><html><head><style>:where(.card) { color: red; /* comment */ }</style></head><body></body></html>';
		$responseWhere = new Response($htmlWhere, 200, ['Content-Type' => 'text/html']);
		$filter->filter(new ResponseEvent($kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST, $responseWhere));
		$contentWhere = (string) $responseWhere->getContent();
		self::assertStringContainsString(':where(.card)', $contentWhere);
		self::assertStringContainsString('color:red', $contentWhere);
		self::assertStringNotContainsString('/* comment */', $contentWhere);

		// 2. Local file @import must never inline /etc/passwd contents.
		$htmlLfi = '<!doctype html><html><head><style>@import "/etc/passwd"; :where(.x) { color: blue; }</style></head><body></body></html>';
		$responseLfi = new Response($htmlLfi, 200, ['Content-Type' => 'text/html']);
		$filter->filter(new ResponseEvent($kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST, $responseLfi));
		$contentLfi = (string) $responseLfi->getContent();
		self::assertStringNotContainsString('root:x:0:0', $contentLfi);

		// 3. Output containing </style must not break out of the <style> element.
		$htmlEscape = '<!doctype html><html><head><style>:where(.x) { content: "</style><script>alert(1)</script>"; }</style></head><body></body></html>';
		$responseEscape = new Response($htmlEscape, 200, ['Content-Type' => 'text/html']);
		$filter->filter(new ResponseEvent($kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST, $responseEscape));
		$contentEscape = (string) $responseEscape->getContent();
		self::assertSame(1, substr_count(strtolower($contentEscape), '</style>'));
	}

	public function testSecurityHeadersSubscriberSkipsProfilerOnlyInDev(): void
	{
		$kernel = self::createStub(HttpKernelInterface::class);
		$remote = new \ReflectionClass(RemoteResponseHeaderResolver::class)->newInstanceWithoutConstructor();
		$applicator = new \ReflectionClass(ResponseHeaderApplicator::class)->newInstanceWithoutConstructor();
		$policy = new ResponseHeaderPolicy();
		$store = new ResponseHeaderStore($policy);

		$profilerRequest = Request::create('/_profiler/abc123');
		$profilerRequest->attributes->set('_route', '_profiler');

		// In dev, _profiler skips header resolution (never touches EntityManager).
		$devEm = $this->createMock(EntityManagerInterface::class);
		$devEm->expects(self::never())->method('getRepository');
		$devResolver = new ResponseHeaderResolver($devEm, $store, $policy, 1);
		$devSubscriber = new SecurityHeadersSubscriber($devResolver, $remote, $applicator, new NullLogger(), 'api', 'dev');
		$devSubscriber->onKernelResponse(new ResponseEvent($kernel, $profilerRequest, HttpKernelInterface::MAIN_REQUEST, new Response()));

		// In prod, _profiler MUST NOT skip header resolution.
		$prodEm = $this->createMock(EntityManagerInterface::class);
		$prodEm->expects(self::atLeastOnce())->method('getRepository')->willThrowException(new \RuntimeException('reached'));
		$prodResolver = new ResponseHeaderResolver($prodEm, $store, $policy, 1);
		$prodSubscriber = new SecurityHeadersSubscriber($prodResolver, $remote, $applicator, new NullLogger(), 'api', 'prod');
		$prodSubscriber->onKernelResponse(new ResponseEvent($kernel, $profilerRequest, HttpKernelInterface::MAIN_REQUEST, new Response()));

		// In test, _profiler MUST NOT skip header resolution.
		$testEm = $this->createMock(EntityManagerInterface::class);
		$testEm->expects(self::atLeastOnce())->method('getRepository')->willThrowException(new \RuntimeException('reached'));
		$testResolver = new ResponseHeaderResolver($testEm, $store, $policy, 1);
		$testSubscriber = new SecurityHeadersSubscriber($testResolver, $remote, $applicator, new NullLogger(), 'api', 'test');
		$testSubscriber->onKernelResponse(new ResponseEvent($kernel, $profilerRequest, HttpKernelInterface::MAIN_REQUEST, new Response()));
	}

	public function testCacheWarmCommandRejectsConsumerRoleAndInsecureProdHttpOrigin(): void
	{
		$em = self::createStub(EntityManagerInterface::class);
		$siteRegistry = self::createStub(SiteRegistry::class);
		$sites = self::createStub(SiteRepository::class);
		$apps = self::createStub(ApplicationRepository::class);
		$templates = self::createStub(TemplateRepository::class);
		$shells = self::createStub(ShellRepository::class);
		$policy = new ResponseHeaderPolicy();
		$headers = new ResponseHeaderResolver($em, new ResponseHeaderStore($policy), $policy, 1);
		$published = new PublishedContentContext();

		$consumerCmd = new CacheWarmCommand($em, $siteRegistry, $sites, $apps, $templates, $shells, $headers, $published, null, null, 'consumer', 'prod');
		$consumerTester = new CommandTester($consumerCmd);
		self::assertSame(Command::FAILURE, $consumerTester->execute([]));
		self::assertStringContainsString('application_role=api', strtolower($consumerTester->getDisplay()));

		$prodCmd = new CacheWarmCommand($em, $siteRegistry, $sites, $apps, $templates, $shells, $headers, $published, null, null, 'api', 'prod');
		$prodTester = new CommandTester($prodCmd);
		self::assertSame(Command::INVALID, $prodTester->execute(['--http-origin' => 'http://example.com']));
		self::assertStringContainsString('Invalid --http-origin', $prodTester->getDisplay());
	}
}
