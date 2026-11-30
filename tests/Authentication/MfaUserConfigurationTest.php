<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Authentication;

use iikiti\CMS\Authentication\MfaUserConfiguration;
use PHPUnit\Framework\TestCase;

final class MfaUserConfigurationTest extends TestCase
{
	public function testEmptyConfigurationIsDisabled(): void
	{
		$configuration = new MfaUserConfiguration([]);

		self::assertFalse($configuration->isEnabled());
		self::assertSame([], $configuration->getEnabledMethods());
		self::assertNull($configuration->getTotpSecret());
		self::assertSame([], $configuration->getBackupCodeHashes());
	}

	public function testEnabledConfigurationExposesValues(): void
	{
		$configuration = new MfaUserConfiguration([
			MfaUserConfiguration::KEY_ENABLED => true,
			MfaUserConfiguration::KEY_METHODS => ['email', 'totp'],
			MfaUserConfiguration::KEY_TOTP_SECRET => 'secret-value',
			MfaUserConfiguration::KEY_BACKUP_CODES => ['hash-one', 'hash-two', ''],
		]);

		self::assertTrue($configuration->isEnabled());
		self::assertSame(['email', 'totp'], $configuration->getEnabledMethods());
		self::assertTrue($configuration->hasMethod('email'));
		self::assertFalse($configuration->hasMethod('backup_code'));
		self::assertSame('secret-value', $configuration->getTotpSecret());
		self::assertSame(['hash-one', 'hash-two'], $configuration->getBackupCodeHashes());
	}

	public function testInvalidMethodAndSecretValuesAreIgnored(): void
	{
		$configuration = new MfaUserConfiguration([
			MfaUserConfiguration::KEY_ENABLED => 'yes',
			MfaUserConfiguration::KEY_METHODS => 'not-an-array',
			MfaUserConfiguration::KEY_TOTP_SECRET => '',
			MfaUserConfiguration::KEY_BACKUP_CODES => 'not-an-array',
		]);

		self::assertFalse($configuration->isEnabled());
		self::assertSame([], $configuration->getEnabledMethods());
		self::assertNull($configuration->getTotpSecret());
		self::assertSame([], $configuration->getBackupCodeHashes());
	}
}
