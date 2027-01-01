<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Authentication;

use iikiti\CMS\Authentication\Enum\ConfigurationTypeEnum;
use iikiti\CMS\Authentication\MfaConfigurationServiceInterface;
use iikiti\CMS\Authentication\MfaPreferenceResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\UserInterface;

final class MfaPreferenceResolverTest extends TestCase
{
	public function testPolicyCannotBeOverriddenOrDisabledByUserPreferences(): void
	{
		$service = self::createStub(MfaConfigurationServiceInterface::class);
		$service->method('getMultifactorPreferences')->willReturnCallback(
			static fn (ConfigurationTypeEnum $type): array => match ($type) {
				ConfigurationTypeEnum::APPLICATION => ['enabled' => true, 'methods' => ['email']],
				ConfigurationTypeEnum::SITE => ['enabled' => false, 'methods' => ['totp']],
				ConfigurationTypeEnum::USER => ['enabled' => false, 'methods' => ['backup_code']],
			}
		);

		$configuration = new MfaPreferenceResolver($service)->resolve(
			self::createStub(UserInterface::class)
		);

		self::assertTrue($configuration->isRequiredByPolicy());
		self::assertTrue($configuration->isEnabled());
		self::assertSame(['email', 'totp'], $configuration->getPolicyMethods());
		self::assertSame(['backup_code'], $configuration->getEnrolledMethods());
		self::assertSame(['email', 'totp'], $configuration->getEnabledMethods());
	}

	public function testLevelsMergeKeysWhenUserDoesNotOverrideThem(): void
	{
		$service = self::createStub(MfaConfigurationServiceInterface::class);
		$service->method('getMultifactorPreferences')->willReturnCallback(
			static fn (ConfigurationTypeEnum $type): array => match ($type) {
				ConfigurationTypeEnum::APPLICATION => ['enabled' => true, 'methods' => ['email']],
				ConfigurationTypeEnum::SITE => [],
				ConfigurationTypeEnum::USER => [],
			}
		);

		$configuration = new MfaPreferenceResolver($service)->resolve(
			self::createStub(UserInterface::class)
		);

		self::assertTrue($configuration->isRequiredByPolicy());
		self::assertTrue($configuration->isEnabled());
		self::assertSame(['email'], $configuration->getEnabledMethods());
	}

	public function testUserCanOptInWhenNoPolicyRequiresMfa(): void
	{
		$service = self::createStub(MfaConfigurationServiceInterface::class);
		$service->method('getMultifactorPreferences')->willReturnCallback(
			static fn (ConfigurationTypeEnum $type): array => match ($type) {
				ConfigurationTypeEnum::APPLICATION => [],
				ConfigurationTypeEnum::SITE => [],
				ConfigurationTypeEnum::USER => ['enabled' => true, 'methods' => ['totp']],
			}
		);

		$configuration = new MfaPreferenceResolver($service)->resolve(
			self::createStub(UserInterface::class)
		);

		self::assertFalse($configuration->isRequiredByPolicy());
		self::assertTrue($configuration->isEnabled());
		self::assertSame([], $configuration->getPolicyMethods());
		self::assertSame(['totp'], $configuration->getEnrolledMethods());
		self::assertSame(['totp'], $configuration->getEnabledMethods());
	}
}
