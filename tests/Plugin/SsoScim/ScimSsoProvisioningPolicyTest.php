<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\SsoScim;

use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\Extension\SsoOidc\Dto\SsoAssertion;
use iikiti\Extension\SsoOidc\Entity\SsoProvider;
use iikiti\Extension\SsoScim\Entity\ScimClient;
use iikiti\Extension\SsoScim\Repository\ScimClientRepository;
use iikiti\Extension\SsoScim\Repository\ScimResourceRepository;
use iikiti\Extension\SsoScim\Sso\ScimSsoProvisioningPolicy;
use PHPUnit\Framework\TestCase;

final class ScimSsoProvisioningPolicyTest extends TestCase
{
	public function testRefusesJitWhenProviderIsBoundToEnabledScimClient(): void
	{
		$client = new ScimClient(0, 'Okta', str_repeat('a', 64), 'scim1_okta');
		$clientRepo = self::createStub(ScimClientRepository::class);
		$clientRepo->method('findEnabledBySsoProviderId')->willReturn([$client]);

		$policy = new ScimSsoProvisioningPolicy(
			$clientRepo,
			self::createStub(ScimResourceRepository::class),
			self::createStub(UserRepository::class),
		);

		$provider = self::createStub(SsoProvider::class);
		$provider->method('getId')->willReturn(7);
		$assertion = new SsoAssertion('sub-1', 'alice@example.com', true, 'alice', [], false);

		self::assertFalse($policy->allowJitProvisioning($provider, $assertion));
	}

	public function testIgnoresCrossSiteBoundScimClient(): void
	{
		$site5Client = new ScimClient(5, 'Site 5 SCIM', str_repeat('b', 64), 'scim1_s5');
		$clientRepo = self::createStub(ScimClientRepository::class);
		$clientRepo->method('findEnabledBySsoProviderId')->willReturn([$site5Client]);

		$policy = new ScimSsoProvisioningPolicy(
			$clientRepo,
			self::createStub(ScimResourceRepository::class),
			self::createStub(UserRepository::class),
		);

		$globalProvider = self::createStub(SsoProvider::class);
		$globalProvider->method('getId')->willReturn(7);
		$globalProvider->method('getSiteId')->willReturn(0);
		$assertion = new SsoAssertion('sub-1', 'alice@example.com', true, 'alice', [], false);

		self::assertTrue($policy->allowJitProvisioning($globalProvider, $assertion));
		self::assertNull($policy->resolveUser($globalProvider, $assertion));
	}
}
