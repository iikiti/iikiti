<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Comments;

use iikiti\Extension\Comments\Service\CommentSettings;
use PHPUnit\Framework\TestCase;

final class CommentSettingsTest extends TestCase
{
	public function testNormalizesDefaultsAndMapsSpamConfigToggles(): void
	{
		$settings = new CommentSettings();
		$normalized = $settings->normalize([
			'allowedObjectTypes' => ['Page', 'ct_blog_post', 'page'],
			'requireLogin' => true,
			'autoCloseAfterDays' => 30,
			'requirePriorApproval' => true,
			'maxThreadDepth' => 99,
			'honeypotEnabled' => false,
			'timeTrapEnabled' => false,
			'duplicateCheckEnabled' => false,
			'contentHeuristicsEnabled' => false,
			'captchaEnabled' => false,
			'rateLimitEnabled' => false,
			'firewallStrikesEnabled' => false,
		]);

		self::assertSame(['page', 'ct_blog_post'], $normalized['allowedObjectTypes']);
		self::assertTrue($normalized['requireLogin']);
		self::assertSame(30, $normalized['autoCloseAfterDays']);
		self::assertSame(CommentSettings::MODERATION_REQUIRE_PRIOR_APPROVAL, $normalized['moderationMode']);
		self::assertSame(6, $normalized['maxThreadDepth']);

		$spamConfig = $settings->toFormSpamConfig($normalized);
		self::assertFalse($spamConfig['honeypotEnabled']);
		self::assertFalse($spamConfig['timeTrapEnabled']);
		self::assertFalse($spamConfig['duplicateCheckEnabled']);
		self::assertFalse($spamConfig['contentHeuristicsEnabled']);
		self::assertTrue($spamConfig['bypassCaptcha']);
		self::assertFalse($spamConfig['rateLimitEnabled']);
		self::assertFalse($spamConfig['firewallStrikesEnabled']);
	}
}
