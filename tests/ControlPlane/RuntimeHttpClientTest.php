<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\ControlPlane;

use iikiti\CMS\ControlPlane\Crypto\ControlPlaneSigningKeyring;
use iikiti\CMS\ControlPlane\Transport\RuntimeHttpClient;
use iikiti\CMS\Runtime\RuntimeModeContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RuntimeHttpClientTest extends TestCase
{
	public function testFailsClosedOnEmptyAllowListInProd(): void
	{
		$kp = ControlPlaneSigningKeyring::generateKeypair('k1');
		$keyring = new ControlPlaneSigningKeyring(['k1' => $kp['secretKeyBase64']], 'k1');
		$client = new RuntimeHttpClient(
			new MockHttpClient([new MockResponse('{}', ['http_code' => 200])]),
			new RuntimeModeContext('control_plane', '', []),
			environment: 'prod',
		);

		$this->expectException(\InvalidArgumentException::class);
		$client->sendSignedWithKeyring('GET', 'https://site-a.example.com/_cp/runtime/health', 'control_plane', 'rt-1', $keyring);
	}

	public function testBlocksCloudMetadataEvenWhenPrivateNetworkEnabled(): void
	{
		$kp = ControlPlaneSigningKeyring::generateKeypair('k1');
		$keyring = new ControlPlaneSigningKeyring(['k1' => $kp['secretKeyBase64']], 'k1');
		$client = new RuntimeHttpClient(
			new MockHttpClient([new MockResponse('{}', ['http_code' => 200])]),
			new RuntimeModeContext('control_plane', '', ['169.254.169.254'], true),
			environment: 'prod',
		);

		$this->expectException(\InvalidArgumentException::class);
		$client->sendSignedWithKeyring('GET', 'https://169.254.169.254/latest/meta-data/', 'control_plane', 'rt-1', $keyring);
	}

	public function testSendsSignedRequestToAllowedHost(): void
	{
		$kp = ControlPlaneSigningKeyring::generateKeypair('k1');
		$keyring = new ControlPlaneSigningKeyring(['k1' => $kp['secretKeyBase64']], 'k1');
		$client = new RuntimeHttpClient(
			new MockHttpClient([new MockResponse('{"status":"healthy"}', ['http_code' => 200])]),
			new RuntimeModeContext('control_plane', '', ['site-a.example.com']),
			environment: 'prod',
		);

		$res = $client->sendSignedWithKeyring('GET', 'https://site-a.example.com/_cp/runtime/health', 'control_plane', 'rt-1', $keyring);
		self::assertSame(200, $res['status']);
		self::assertSame('healthy', $res['json']['status'] ?? null);
	}
}
