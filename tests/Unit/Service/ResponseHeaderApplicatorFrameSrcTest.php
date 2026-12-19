<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Service;

use iikiti\CMS\Service\ResponseHeaderApplicator;
use iikiti\CMS\Service\SecurityHeaderPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ResponseHeaderApplicatorFrameSrcTest extends TestCase
{
	public function testAppendsValidatedOriginsToFrameSrcWhilePreservingFrameAncestors(): void
	{
		$applicator = new ResponseHeaderApplicator(new SecurityHeaderPolicy('prod'), 'on');
		$request = Request::create('/about?edit=1', 'GET', [], [], [], ['HTTPS' => 'on']);
		$request->attributes->set('_iikiti_editor_frame_src', [
			'https://preview.example.com',
			'http://insecure.example.com',
			'https://*.evil.com',
			'javascript:alert(1)',
		]);
		$response = new Response('<html></html>', 200, ['Content-Type' => 'text/html']);

		$applicator->apply($request, $response, [], 'on');
		$csp = (string) $response->headers->get('Content-Security-Policy');

		self::assertStringContainsString("frame-ancestors 'self'", $csp);
		self::assertStringContainsString("frame-src 'self' https://preview.example.com", $csp);
		self::assertStringNotContainsString('insecure.example.com', $csp);
		self::assertStringNotContainsString('evil.com', $csp);
		self::assertStringNotContainsString('javascript:', $csp);
	}

	public function testLeavesPublicPagesWithoutFrameSrcModification(): void
	{
		$applicator = new ResponseHeaderApplicator(new SecurityHeaderPolicy('prod'), 'on');
		$request = Request::create('/about', 'GET', [], [], [], ['HTTPS' => 'on']);
		$response = new Response('<html></html>', 200, ['Content-Type' => 'text/html']);

		$applicator->apply($request, $response, [], 'on');
		$csp = (string) $response->headers->get('Content-Security-Policy');

		self::assertStringNotContainsString('frame-src ', $csp);
	}
}
