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
	public function testUserPreferencesOverrideLowerLevels(): void
	{
		$service = self::createStub(MfaConfigurationServiceInterface::class);
		$service->method('getMultifactorPreferences')->willReturnCallback(
			static fn (ConfigurationTypeEnum $type): array => match ($type) {
				ConfigurationTypeEnum::APPLICATION => ['enabled' => true, 'methods' => ['email']],
				ConfigurationTypeEnum::SITE => ['methods' => ['totp']],
				ConfigurationTypeEnum::USER => ['methods' => ['backup_code']],
			}
		);

		$configuration = (new MfaPreferenceResolver($service))->resolve(
			self::createStub(UserInterface::class)
		);

		self::assertTrue($configuration->isEnabled());
		self::assertSame(['backup_code'], $configuration->getEnabledMethods());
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

		$configuration = (new MfaPreferenceResolver($service))->resolve(
			self::createStub(UserInterface::class)
		);

		self::assertTrue($configuration->isEnabled());
		self::assertSame(['email'], $configuration->getEnabledMethods());
	}
}
