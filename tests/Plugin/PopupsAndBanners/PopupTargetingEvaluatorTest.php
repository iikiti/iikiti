<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\PopupsAndBanners;

use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;
use iikiti\Extension\PopupsAndBanners\Service\PopupTargetingEvaluator;
use PHPUnit\Framework\TestCase;

final class PopupTargetingEvaluatorTest extends TestCase
{
	private PopupTargetingEvaluator $evaluator;

	protected function setUp(): void
	{
		$this->evaluator = new PopupTargetingEvaluator();
	}

	public function testEmptyRulesMatchEverything(): void
	{
		self::assertTrue($this->evaluator->matches([], []));
		self::assertFalse($this->evaluator->requiresServerEvaluation([]));
	}

	public function testClientRuleCombinations(): void
	{
		$rules = [
			'all' => [
				['field' => 'url.path', 'op' => 'starts_with', 'value' => '/pricing'],
				[
					'any' => [
						['field' => 'utm.source', 'op' => 'eq', 'value' => 'newsletter'],
						['field' => 'device.type', 'op' => 'eq', 'value' => 'desktop'],
					],
				],
			],
		];

		self::assertFalse($this->evaluator->requiresServerEvaluation($rules));
		self::assertTrue($this->evaluator->matches($rules, [
			'url' => ['path' => '/pricing/enterprise'],
			'utm' => ['source' => 'google'],
			'device' => ['type' => 'desktop'],
		]));
		self::assertFalse($this->evaluator->matches($rules, [
			'url' => ['path' => '/blog'],
			'utm' => ['source' => 'newsletter'],
			'device' => ['type' => 'desktop'],
		]));
	}

	public function testDetectsServerOnlySignals(): void
	{
		self::assertTrue($this->evaluator->requiresServerEvaluation([
			'all' => [['field' => 'user_group', 'op' => 'eq', 'value' => 3]],
		]));
		self::assertTrue($this->evaluator->requiresServerEvaluation([
			'any' => [['field' => 'ecommerce.has_cart_items', 'op' => 'eq', 'value' => true]],
		]));
	}

	public function testEntityPurposeAndConsentDefaults(): void
	{
		$campaign = new PopupCampaign();
		self::assertSame(PopupCampaign::PURPOSE_PROMOTIONAL, $campaign->getPurpose());
		self::assertTrue($campaign->requiresMarketingConsent());

		$campaign->setPurpose(PopupCampaign::PURPOSE_NECESSARY);
		self::assertFalse($campaign->requiresMarketingConsent());
	}

	public function testScheduleWindowCheck(): void
	{
		$campaign = new PopupCampaign();
		$campaign->setStartAt(new \DateTimeImmutable('2026-12-01T00:00:00Z'));
		$campaign->setEndAt(new \DateTimeImmutable('2026-12-31T23:59:59Z'));

		self::assertFalse($campaign->isWithinSchedule(new \DateTimeImmutable('2026-11-30T23:59:59Z')));
		self::assertTrue($campaign->isWithinSchedule(new \DateTimeImmutable('2026-12-15T12:00:00Z')));
		self::assertFalse($campaign->isWithinSchedule(new \DateTimeImmutable('2027-01-01T00:00:00Z')));
	}
}
