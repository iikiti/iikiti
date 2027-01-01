<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Service;

use iikiti\CMS\Service\CspNonceProvider;
use iikiti\CMS\Service\ResponseHeaderApplicator;
use iikiti\CMS\Service\SecurityHeaderPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\ErrorRenderer\HtmlErrorRenderer;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ResponseHeaderApplicatorTest extends TestCase
{
	public function testDefaultCspDoesNotBlindlyStampUntrustedScripts(): void
	{
		$applicator = new ResponseHeaderApplicator(new SecurityHeaderPolicy('prod'), 'default');
		$response = new Response('<script>run()</script>', 200, ['Content-Type' => 'text/html']);
		$applicator->apply(Request::create('https://example.test/'), $response, [], 'default');
		$csp = (string) $response->headers->get('Content-Security-Policy');
		self::assertStringNotContainsString('__IIKITI_CSP_NONCE__', $csp);
		self::assertMatchesRegularExpression("/'nonce-([A-Za-z0-9+\\/=]+)'/", $csp);
		self::assertStringNotContainsString('nonce=', (string) $response->getContent());
	}

	public function testDefaultModeOmitsHstsOnHttpAndEmitsOtherHeadersOnErrorsAndRedirects(): void
	{
		$applicator = new ResponseHeaderApplicator(new SecurityHeaderPolicy('prod'), 'default');
		$response = new Response('', 302, ['Location' => '/next']);
		$applicator->apply(Request::create('http://example.test/'), $response, [
			'strict-transport-security' => ['name' => 'Strict-Transport-Security', 'action' => 'set', 'value' => 'max-age=31536000'],
		], 'forced_on');
		self::assertFalse($response->headers->has('Strict-Transport-Security'));
		self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
		self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
	}

	public function testStreamedResponsesAreNotReplaced(): void
	{
		$applicator = new ResponseHeaderApplicator(new SecurityHeaderPolicy('prod'), 'default');
		$response = new StreamedResponse(static function (): void {}, 200, ['Content-Type' => 'text/html']);
		$applicator->apply(Request::create('https://example.test/'), $response, [], 'default');
		self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
	}

	public function testMergesSecurityDefaultsAndCustomRulesAndSubstitutesNonce(): void
	{
		$applicator = new ResponseHeaderApplicator(new SecurityHeaderPolicy('prod'), 'default');
		$request = Request::create('https://example.test/');
		$response = new Response('<script>run()</script>', 200, ['Content-Type' => 'text/html']);
		$applicator->apply($request, $response, [
			'content-security-policy' => ['name' => 'Content-Security-Policy', 'action' => 'set', 'value' => 'script-src __IIKITI_CSP_NONCE__'],
			'x-frame-options' => ['name' => 'X-Frame-Options', 'action' => 'remove'],
			'x-robots-tag' => ['name' => 'X-Robots-Tag', 'action' => 'set', 'value' => 'noindex'],
		], 'default');
		self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
		self::assertFalse($response->headers->has('X-Frame-Options'));
		self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
		self::assertMatchesRegularExpression("/script-src 'nonce-([A-Za-z0-9+\\/=]+)'/", (string) $response->headers->get('Content-Security-Policy'));
		self::assertStringNotContainsString('nonce=', (string) $response->getContent());
	}

	public function testSecurityModeOffDoesNotSuppressGeneralHeaders(): void
	{
		$applicator = new ResponseHeaderApplicator(new SecurityHeaderPolicy('prod'), 'off');
		$response = new Response('', 500, ['X-Frame-Options' => 'existing']);
		$applicator->apply(Request::create('http://example.test/'), $response, [
			'x-frame-options' => ['name' => 'X-Frame-Options', 'action' => 'remove'],
			'x-robots-tag' => ['name' => 'X-Robots-Tag', 'action' => 'set', 'value' => 'noindex'],
		], 'default');
		self::assertSame('existing', $response->headers->get('X-Frame-Options'));
		self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
	}

	public function testHtmlErrorRendererAndApplicatorShareRequestCspNonce(): void
	{
		$request = Request::create('https://example.test/boom');
		$requestStack = new RequestStack();
		$requestStack->push($request);

		$nonceProvider = new CspNonceProvider($requestStack);
		$renderer = new HtmlErrorRenderer(debug: true);
		$renderer->setNonce(CspNonceProvider::createResolver($nonceProvider));

		$rendered = $renderer->render(new \RuntimeException('Boom'));
		$html = $rendered->getAsString();

		$response = new Response($html, 500, ['Content-Type' => 'text/html']);
		$applicator = new ResponseHeaderApplicator(new SecurityHeaderPolicy('prod'), 'default', $nonceProvider);
		$applicator->apply($request, $response, [
			'content-security-policy' => ['name' => 'Content-Security-Policy', 'action' => 'set', 'value' => 'script-src __IIKITI_CSP_NONCE__'],
		], 'forced_on');

		$csp = (string) $response->headers->get('Content-Security-Policy');
		self::assertMatchesRegularExpression("/script-src 'nonce-([A-Za-z0-9+\\/=]+)'/", $csp);
		$matched = preg_match("/script-src 'nonce-([A-Za-z0-9+\\/=]+)'/", $csp, $matches);
		self::assertSame(1, $matched);
		self::assertStringContainsString('nonce="'.$matches[1].'"', (string) $response->getContent());
	}
}
