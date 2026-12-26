<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\CspReporting;

use iikiti\Extension\CspReporting\EventSubscriber\CspReportingEndpointsSubscriber;
use iikiti\Extension\CspReporting\Security\CspReportingDirectiveContributor;
use iikiti\Extension\CspReporting\Service\CspOriginNormalizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class CspOriginNormalizerAndSubscriberTest extends TestCase
{
	public function testNormalizesBlockedOriginsAndSpecialTokens(): void
	{
		self::assertSame('https://cdn.example.com', CspOriginNormalizer::normalizeBlockedOrigin('https://cdn.example.com:443/app.js?v=1'));
		self::assertSame('https://cdn.example.com:8443', CspOriginNormalizer::normalizeBlockedOrigin('https://cdn.example.com:8443/app.js'));
		self::assertSame('http://tracker.test', CspOriginNormalizer::normalizeBlockedOrigin('http://tracker.test:80/px.gif'));
		self::assertSame('inline', CspOriginNormalizer::normalizeBlockedOrigin('inline'));
		self::assertSame('eval', CspOriginNormalizer::normalizeBlockedOrigin('eval'));
		self::assertSame('data', CspOriginNormalizer::normalizeBlockedOrigin('data:image/png;base64,abc'));
		self::assertNull(CspOriginNormalizer::normalizeBlockedOrigin('   '));
	}

	public function testFiltersBrowserExtensionNoiseSchemes(): void
	{
		self::assertTrue(CspOriginNormalizer::isNoiseBlockedUri('chrome-extension://abcdef/script.js'));
		self::assertTrue(CspOriginNormalizer::isNoiseBlockedUri('moz-extension://123/inject.js'));
		self::assertTrue(CspOriginNormalizer::isNoiseBlockedUri('safari-web-extension://xyz'));
		self::assertTrue(CspOriginNormalizer::isNoiseBlockedUri('about'));
		self::assertTrue(CspOriginNormalizer::isNoiseBlockedUri('blob:https://example.com/123'));
		self::assertFalse(CspOriginNormalizer::isNoiseBlockedUri('https://www.googletagmanager.com/gtm.js'));
	}

	public function testExtractsDocumentPathAndComputesDeterministicFingerprint(): void
	{
		self::assertSame('/pricing', CspOriginNormalizer::extractDocumentPath('https://example.com/pricing?utm=1'));
		self::assertSame('/', CspOriginNormalizer::extractDocumentPath('https://example.com'));

		$fp1 = CspOriginNormalizer::computeFingerprint(1, 'script-src', 'https://cdn.evil.test', '/pricing');
		$fp2 = CspOriginNormalizer::computeFingerprint(1, 'SCRIPT-SRC', 'HTTPS://CDN.EVIL.TEST', '/pricing');
		$fp3 = CspOriginNormalizer::computeFingerprint(2, 'script-src', 'https://cdn.evil.test', '/pricing');
		self::assertSame($fp1, $fp2);
		self::assertNotSame($fp1, $fp3);
	}

	public function testDirectiveContributorIncludesReportToAndReportUri(): void
	{
		$contributor = new CspReportingDirectiveContributor();
		$directives = $contributor->getDirectives('prod');

		self::assertSame(['/api/internal/csp-reports'], $directives['report-uri']);
		self::assertSame(['csp-endpoint'], $directives['report-to']);
	}

	public function testReportingEndpointsSubscriberEmitsOnlyOnSecureNonProfilerResponses(): void
	{
		$subscriber = new CspReportingEndpointsSubscriber();
		$kernel = $this->createStub(HttpKernelInterface::class);

		// Secure 200 response emits header
		$secureReq = Request::create('https://example.com/about');
		$secureResp = new Response('ok', 200);
		$subscriber->onKernelResponse(new ResponseEvent($kernel, $secureReq, HttpKernelInterface::MAIN_REQUEST, $secureResp));
		self::assertSame(
			'csp-endpoint="https://example.com/api/internal/csp-reports"',
			$secureResp->headers->get('Reporting-Endpoints'),
		);

		// Insecure HTTP skips header
		$httpReq = Request::create('http://example.com/about');
		$httpResp = new Response('ok', 200);
		$subscriber->onKernelResponse(new ResponseEvent($kernel, $httpReq, HttpKernelInterface::MAIN_REQUEST, $httpResp));
		self::assertNull($httpResp->headers->get('Reporting-Endpoints'));

		// Dev profiler route skips header
		$profReq = Request::create('https://example.com/_profiler/abc');
		$profReq->attributes->set('_route', '_profiler');
		$profResp = new Response('ok', 200);
		$subscriber->onKernelResponse(new ResponseEvent($kernel, $profReq, HttpKernelInterface::MAIN_REQUEST, $profResp));
		self::assertNull($profResp->headers->get('Reporting-Endpoints'));
	}
}
