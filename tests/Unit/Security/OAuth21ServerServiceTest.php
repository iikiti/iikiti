<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security;

use iikiti\CMS\Entity\Security\OAuthAuthorizationCode;
use iikiti\CMS\Entity\Security\OAuthClient;
use iikiti\CMS\Security\OAuth\OAuth21ServerService;
use PHPUnit\Framework\TestCase;

final class OAuth21ServerServiceTest extends TestCase
{
	public function testVerifyPkceS256(): void
	{
		$verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
		$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

		self::assertTrue(OAuth21ServerService::verifyPkceS256($verifier, $challenge));
		self::assertFalse(OAuth21ServerService::verifyPkceS256('wrong-verifier-value-that-is-long-enough-123456', $challenge));
		self::assertFalse(OAuth21ServerService::verifyPkceS256('too-short', $challenge));
		self::assertFalse(OAuth21ServerService::verifyPkceS256($verifier.' invalid!', $challenge));
	}

	public function testOAuthClientRedirectUriValidationAndExactMatching(): void
	{
		self::assertTrue(OAuthClient::isValidRedirectUri('https://mcp.example.com/callback'));
		self::assertTrue(OAuthClient::isValidRedirectUri('http://127.0.0.1:8787/callback'));
		self::assertTrue(OAuthClient::isValidRedirectUri('http://localhost:3000/callback'));
		self::assertFalse(OAuthClient::isValidRedirectUri('http://mcp.example.com/callback'));
		self::assertFalse(OAuthClient::isValidRedirectUri('https://mcp.example.com/callback#frag'));

		$client = new OAuthClient(
			clientId: 'iik_cli_test',
			name: 'Remote MCP',
			redirectUris: ['https://mcp.example.com/callback'],
			allowedScopes: ['*:read'],
			createdByUserId: 1,
		);

		self::assertTrue($client->isRedirectUriAllowed('https://mcp.example.com/callback'));
		self::assertFalse($client->isRedirectUriAllowed('https://mcp.example.com/callback?extra=1'));
		self::assertFalse($client->isRedirectUriAllowed('https://mcp.example.com/other'));
		self::assertTrue($client->isActive());

		$client->revoke();
		self::assertFalse($client->isActive());
	}

	public function testAuthorizationCodeSingleUseAndExpiry(): void
	{
		$code = new OAuthAuthorizationCode(
			codeHash: hash('sha256', 'code'),
			clientId: 'iik_cli_test',
			userId: 1,
			redirectUri: 'https://mcp.example.com/callback',
			scopes: ['sites:read'],
			sudoScopes: [],
			codeChallenge: 'challenge',
			codeChallengeMethod: 'S256',
			expiresAt: new \DateTimeImmutable('+5 minutes', new \DateTimeZone('UTC')),
		);

		self::assertFalse($code->isConsumed());
		self::assertFalse($code->isExpired());
		self::assertTrue($code->isExpired(new \DateTimeImmutable('+10 minutes', new \DateTimeZone('UTC'))));

		$code->consume();
		self::assertTrue($code->isConsumed());
	}
}
