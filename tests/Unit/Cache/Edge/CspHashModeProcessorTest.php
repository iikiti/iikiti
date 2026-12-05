<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Cache\Edge;

use iikiti\CMS\Cache\Edge\CspHashModeProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class CspHashModeProcessorTest extends TestCase
{
	public function testReplacesNonceWithInlineScriptAndStyleHashes(): void
	{
		$processor = new CspHashModeProcessor();
		$scriptBody = 'console.log(1);';
		$styleBody = 'body{color:red}';
		$response = new Response(
			"<html><head><style>{$styleBody}</style></head><body><script>{$scriptBody}</script></body></html>",
			Response::HTTP_OK,
			[
				'Content-Type' => 'text/html; charset=UTF-8',
				'Content-Security-Policy' => "default-src 'self'; script-src 'self' 'nonce-abc123'; style-src 'self' 'nonce-abc123'",
			],
		);

		self::assertTrue($processor->apply($response, 'abc123'));
		$csp = (string) $response->headers->get('Content-Security-Policy');
		self::assertStringNotContainsString('nonce-abc123', $csp);
		self::assertStringContainsString("'sha256-".base64_encode(hash('sha256', $scriptBody, true))."'", $csp);
		self::assertStringContainsString("'sha256-".base64_encode(hash('sha256', $styleBody, true))."'", $csp);
	}

	public function testFailsClosedOnInlineEventHandler(): void
	{
		$processor = new CspHashModeProcessor();
		$response = new Response(
			'<html><body><button onclick="alert(1)">Hi</button></body></html>',
			Response::HTTP_OK,
			['Content-Security-Policy' => "script-src 'self' 'nonce-abc123'"],
		);

		self::assertFalse($processor->apply($response, 'abc123'));
	}

	public function testFailsClosedOnUnlistedCrossOriginScript(): void
	{
		$processor = new CspHashModeProcessor();
		$response = new Response(
			'<html><body><script src="https://cdn.example.com/app.js"></script></body></html>',
			Response::HTTP_OK,
			['Content-Security-Policy' => "script-src 'self' 'nonce-abc123'"],
		);

		self::assertFalse($processor->apply($response, 'abc123'));
	}

	public function testFailsClosedOnInlineStyleAttribute(): void
	{
		$processor = new CspHashModeProcessor();
		$response = new Response(
			'<html><body><div style="color:red">Hi</div></body></html>',
			Response::HTTP_OK,
			['Content-Security-Policy' => "style-src 'self' 'nonce-abc123'"],
		);

		self::assertFalse($processor->apply($response, 'abc123'));
	}

	public function testIgnoresNonJsScriptsAndCommentsAndRejectsSubstringOriginMatch(): void
	{
		$processor = new CspHashModeProcessor();
		$response = new Response(
			'<html><body><!-- <script>evil()</script> --><script type="application/ld+json">{"@type":"WebPage"}</script></body></html>',
			Response::HTTP_OK,
			['Content-Security-Policy' => "script-src 'self' 'nonce-abc123'"],
		);

		self::assertTrue($processor->apply($response, 'abc123'));
		self::assertSame("script-src 'self'", $response->headers->get('Content-Security-Policy'));

		// Substring origin bypass: https://cdn.co must NOT match https://cdn.com
		$substringBypass = new Response(
			'<html><body><script src="https://cdn.co/app.js"></script></body></html>',
			Response::HTTP_OK,
			['Content-Security-Policy' => "script-src 'self' https://cdn.com 'nonce-abc123'"],
		);
		self::assertFalse($processor->apply($substringBypass, 'abc123'));
	}
}
