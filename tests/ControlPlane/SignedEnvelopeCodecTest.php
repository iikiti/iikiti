<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ControlPlane;

use iikiti\CMS\ControlPlane\Crypto\ControlPlaneSigningKeyring;
use iikiti\CMS\ControlPlane\Transport\SignedEnvelopeCodec;
use PHPUnit\Framework\TestCase;

final class SignedEnvelopeCodecTest extends TestCase
{
	public function testSignAndVerifyValidRequestWithRawQueryCanonicalization(): void
	{
		$kp = ControlPlaneSigningKeyring::generateKeypair('k1');
		$codec = new SignedEnvelopeCodec();
		$now = 1_767_260_000;

		$headers = $codec->signHeaders(
			'GET',
			'/_cp/runtime/health',
			'filter.name=alpha&a=1&a=2',
			'',
			'control_plane',
			'runtime-1',
			'k1',
			$kp['secretKeyBase64'],
			$now,
			'nonce-1234567890abcdef',
		);

		self::assertTrue($codec->verify(
			'GET',
			'/_cp/runtime/health',
			'a=2&a=1&filter.name=alpha',
			'',
			$headers,
			'runtime-1',
			$kp['publicKeyBase64'],
			60,
			$now + 10,
		));

		// Distinct parameter names with dots vs underscores must NOT collide (no parse_str mangling).
		self::assertFalse($codec->verify(
			'GET',
			'/_cp/runtime/health',
			'a=1&a=2&filter_name=alpha',
			'',
			$headers,
			'runtime-1',
			$kp['publicKeyBase64'],
			60,
			$now + 10,
		));
	}

	public function testRejectsTamperedQueryStringExpiredTimestampAndHeaderNewlines(): void
	{
		$kp = ControlPlaneSigningKeyring::generateKeypair('k1');
		$codec = new SignedEnvelopeCodec();
		$now = 1_767_260_000;

		$headers = $codec->signHeaders(
			'GET',
			'/_cp/runtime/health',
			'a=1',
			'',
			'control_plane',
			'runtime-1',
			'k1',
			$kp['secretKeyBase64'],
			$now,
			'nonce-1234567890abcdef',
		);

		self::assertFalse($codec->verify('GET', '/_cp/runtime/health', 'a=2', '', $headers, 'runtime-1', $kp['publicKeyBase64'], 60, $now));
		self::assertFalse($codec->verify('GET', '/_cp/runtime/health', 'a=1', '', $headers, 'runtime-2', $kp['publicKeyBase64'], 60, $now));
		self::assertFalse($codec->verify('GET', '/_cp/runtime/health', 'a=1', '', $headers, 'runtime-1', $kp['publicKeyBase64'], 60, $now + 120));

		$badHeaders = $headers;
		$badHeaders[SignedEnvelopeCodec::HEADER_NONCE] = "nonce-1234567890\nevil";
		self::assertFalse($codec->verify('GET', '/_cp/runtime/health', 'a=1', '', $badHeaders, 'runtime-1', $kp['publicKeyBase64'], 60, $now));
	}
}
