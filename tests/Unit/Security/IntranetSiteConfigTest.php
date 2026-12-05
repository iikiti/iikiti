<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Security;

use iikiti\CMS\Value\IntranetSiteConfig;
use PHPUnit\Framework\TestCase;

final class IntranetSiteConfigTest extends TestCase
{
	public function testDefaultsArePublicAndLocalLoginAllowed(): void
	{
		$config = new IntranetSiteConfig();

		self::assertSame(IntranetSiteConfig::MODE_PUBLIC, $config->defaultAccessMode);
		self::assertFalse($config->isIntranetMode());
		self::assertSame([], $config->defaultAllowedGroupIds);
		self::assertTrue($config->requireLoginRedirect);
		self::assertFalse($config->autoRedirectSso);
		self::assertNull($config->defaultSsoProviderSlug);
		self::assertTrue($config->allowLocalLogin);
	}

	public function testFromArrayNormalizesInvalidModeAndDeduplicatesGroups(): void
	{
		$config = IntranetSiteConfig::fromArray([
			'defaultAccessMode' => 'RESTRICTED',
			'defaultAllowedGroupIds' => ['5', 2, 5, -1, 'invalid', 2],
			'requireLoginRedirect' => true,
			'autoRedirectSso' => true,
			'defaultSsoProviderSlug' => ' Okta-Corp ',
			'allowLocalLogin' => false,
		]);

		self::assertSame(IntranetSiteConfig::MODE_RESTRICTED, $config->defaultAccessMode);
		self::assertTrue($config->isIntranetMode());
		self::assertSame([2, 5], $config->defaultAllowedGroupIds);
		self::assertSame('okta-corp', $config->defaultSsoProviderSlug);
		self::assertFalse($config->allowLocalLogin);

		$fallback = IntranetSiteConfig::fromArray(['defaultAccessMode' => 'unknown_mode']);
		self::assertSame(IntranetSiteConfig::MODE_PUBLIC, $fallback->defaultAccessMode);
	}
}
