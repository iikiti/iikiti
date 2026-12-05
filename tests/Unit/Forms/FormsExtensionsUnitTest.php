<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\Forms\Service\DeliveryCooldownPolicy;
use iikiti\Extension\Forms\Service\FormConditionEvaluator;
use iikiti\Extension\Forms\Service\FormConfirmationResolver;
use iikiti\Extension\MarketingAttribution\Service\AttributionSourceClassifier;
use PHPUnit\Framework\TestCase;

final class FormsExtensionsUnitTest extends TestCase
{
	public function testConditionEvaluatorMatchesRulesAndRejectsInvalidRegexOnSave(): void
	{
		$eval = new FormConditionEvaluator();
		self::assertSame([], $eval->validateConditions(['logic' => 'all', 'rules' => [['field' => 'email', 'operator' => 'regex', 'value' => '^.+@example\.com$']]]));
		self::assertNotEmpty($eval->validateConditions(['logic' => 'all', 'rules' => [['field' => 'email', 'operator' => 'regex', 'value' => '[unclosed']]]));

		$payload = [
			'country' => 'US',
			'address' => ['state' => 'TX'],
			'_attribution' => ['source' => 'Google Ads', 'utm_campaign' => 'spring'],
		];
		self::assertTrue($eval->matches([
			'logic' => 'all',
			'rules' => [
				['field' => 'address.state', 'operator' => 'equals', 'value' => 'tx'],
				['field' => '_attribution.source', 'operator' => 'contains', 'value' => 'Google'],
			],
		], $payload));
		self::assertFalse($eval->matches([
			'logic' => 'all',
			'rules' => [
				['field' => 'country', 'operator' => 'equals', 'value' => 'CA'],
			],
		], $payload));
	}

	public function testDeliveryCooldownPolicyFollowsExactFiveStepSchedule(): void
	{
		$policy = new DeliveryCooldownPolicy();
		self::assertSame(60, $policy->nextDelaySeconds(1));
		self::assertSame(300, $policy->nextDelaySeconds(2));
		self::assertSame(600, $policy->nextDelaySeconds(3));
		self::assertSame(3600, $policy->nextDelaySeconds(4));
		self::assertSame(86400, $policy->nextDelaySeconds(5));
		self::assertNull($policy->nextDelaySeconds(6));
		self::assertTrue($policy->isPermanentFailure(6));
	}

	public function testAttributionSourceClassifierIdentifiesSources(): void
	{
		$classifier = new AttributionSourceClassifier();
		self::assertSame('Google Ads', $classifier->classify(['gclid' => 'abc123']));
		self::assertSame('Meta Ads', $classifier->classify(['fbclid' => 'xyz']));
		self::assertSame('Email', $classifier->classify(['utm_medium' => 'email']));
		self::assertSame('Organic Search (Google)', $classifier->classify([], 'https://www.google.com/search?q=iikiti'));
		self::assertSame('Organic Social (LinkedIn)', $classifier->classify([], 'https://www.linkedin.com/feed/'));
		self::assertSame('Referral (partner.example.org)', $classifier->classify([], 'https://partner.example.org/blog'));
		self::assertSame('Direct', $classifier->classify([]));
		self::assertSame('Unknown', $classifier->classify(['custom_code' => '123']));
	}

	public function testConfirmationResolverBlocksUnsafeRedirectUrls(): void
	{
		$conn = self::createStub(Connection::class);
		$resolver = new FormConfirmationResolver(
			$conn,
			new DatabaseTableNameResolver($conn),
			new FormConditionEvaluator(),
		);
		self::assertSame('/thank-you', $resolver->sanitizeRedirectUrl('/thank-you'));
		self::assertSame('https://example.com/thanks', $resolver->sanitizeRedirectUrl('https://example.com/thanks'));
		self::assertNull($resolver->sanitizeRedirectUrl('javascript:alert(1)'));
		self::assertNull($resolver->sanitizeRedirectUrl('data:text/html,hi'));
		self::assertNull($resolver->sanitizeRedirectUrl('//evil.example.com'));
		self::assertNull($resolver->sanitizeRedirectUrl('/\\evil.example.com'));
	}

	public function testAttributionClassifierDoesNotMisclassifySubstringHostsAsX(): void
	{
		$classifier = new AttributionSourceClassifier();
		self::assertSame('Referral (microsoft.com)', $classifier->classify([], 'https://microsoft.com/docs', 'example.com'));
		self::assertSame('Referral (dropbox.com)', $classifier->classify([], 'https://dropbox.com/s/abc', 'example.com'));
		self::assertSame('Referral (www.netflix.com)', $classifier->classify([], 'https://www.netflix.com/', 'example.com'));
		self::assertSame('Organic Social (X)', $classifier->classify([], 'https://t.co/xyz', 'example.com'));
		self::assertSame('Organic Social (X)', $classifier->classify([], 'https://x.com/iikiti', 'example.com'));
	}

	public function testConditionEvaluatorBlocksDelimiterBreakoutAndRedos(): void
	{
		$evaluator = new FormConditionEvaluator();
		self::assertFalse($evaluator->matches(['logic' => 'all', 'rules' => [['field' => 'name', 'operator' => 'regex', 'value' => '(a+)+$']]], ['name' => 'aaaaaaaaaaaaaaaaaaaaaaaa!']));
		self::assertTrue($evaluator->matches(['logic' => 'all', 'rules' => [['field' => 'path', 'operator' => 'regex', 'value' => '^/docs/forms$']]], ['path' => '/docs/forms']));
	}
}
