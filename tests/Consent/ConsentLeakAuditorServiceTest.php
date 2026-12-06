<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Consent;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentDeclarationRegistry;
use iikiti\Extension\ConsentManagement\Auditor\ConsentLeakAuditorService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class ConsentLeakAuditorServiceTest extends TestCase
{
	public function testDetectsCookieScriptIframeAndPreconnectLeaks(): void
	{
		$auditor = new ConsentLeakAuditorService(
			self::createStub(EntityManagerInterface::class),
			new ConsentDeclarationRegistry(),
			self::createStub(AuditRecorder::class),
		);

		$response = new Response(
			'<html><head><link rel="preconnect" href="https://cdn.tracker.example">'.
			'<script src="https://cdn.tracker.example/pixel.js"></script></head>'.
			'<body><iframe src="https://www.youtube.com/embed/abc"></iframe></body></html>',
			200,
			['Content-Type' => 'text/html'],
		);
		$response->headers->setCookie(Cookie::create('_ga', 'GA1.1.123'));

		$findings = $auditor->analyzeResponse($response, '/', 'example.com');
		$layers = array_column($findings, 'layer');

		self::assertContains('http_cookie', $layers);
		self::assertContains('html_script', $layers);
		self::assertContains('html_iframe', $layers);
		self::assertContains('html_preconnect', $layers);
	}

	public function testDetectsTemplateProtocolRelativeSvgScriptAndSrcdocLeaks(): void
	{
		$auditor = new ConsentLeakAuditorService(
			self::createStub(EntityManagerInterface::class),
			new ConsentDeclarationRegistry(),
			self::createStub(AuditRecorder::class),
		);

		$response = new Response(
			'<!doctype html><html><head><link rel="noopener preconnect" href="//cdn.tracker.example."></head><body>'.
			'<template><script src="//analytics.tracker.example/t.js"></script><template><iframe src="https://ads.tracker.example/f"></iframe></template></template>'.
			'<svg><script href="https://svg.tracker.example/s.js"></script></svg>'.
			'<iframe srcdoc="&lt;script src=&quot;https://srcdoc.tracker.example/x.js&quot;&gt;&lt;/script&gt;"></iframe>'.
			'</body></html>',
			200,
			['Content-Type' => 'text/html'],
		);

		$findings = $auditor->analyzeResponse($response, '/', 'example.com');
		$ids = array_column($findings, 'identifier');

		self::assertContains('//cdn.tracker.example.', $ids);
		self::assertContains('//analytics.tracker.example/t.js', $ids);
		self::assertContains('https://ads.tracker.example/f', $ids);
		self::assertContains('https://svg.tracker.example/s.js', $ids);
		self::assertContains('https://srcdoc.tracker.example/x.js', $ids);
	}
}
