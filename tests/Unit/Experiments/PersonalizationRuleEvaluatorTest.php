<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Experiments;

use iikiti\Extension\Experiments\Service\PersonalizationRuleEvaluator;
use iikiti\Extension\Experiments\Service\VisitorContext;
use PHPUnit\Framework\TestCase;

final class PersonalizationRuleEvaluatorTest extends TestCase
{
	public function testEvaluatesUserGroupLocaleUtmAndEcommerceRules(): void
	{
		$evaluator = new PersonalizationRuleEvaluator();
		$ctx = new VisitorContext(
			userId: 42,
			userGroupIds: [3, 7],
			locale: 'fr-CA',
			utm: ['utm_source' => 'newsletter', 'utm_campaign' => 'winter'],
			ecommerce: ['has_placed_order' => true, 'order_count' => 3, 'lifetime_spend_minor' => 25000],
		);

		$rules = [
			'all' => [
				['field' => 'user_group', 'op' => 'in', 'value' => [7, 9]],
				['field' => 'locale.language', 'op' => 'eq', 'value' => 'fr'],
				['field' => 'utm.utm_source', 'op' => 'eq', 'value' => 'newsletter'],
				['field' => 'ecommerce.has_placed_order', 'op' => 'eq', 'value' => true],
				['field' => 'ecommerce.order_count', 'op' => 'gte', 'value' => 2],
			],
		];

		self::assertTrue($evaluator->matches($rules, $ctx));
		self::assertTrue($evaluator->rulesReferenceServerFields($rules));
	}

	public function testFailsClosedForAnonymousOnUserGroupAndEcommerce(): void
	{
		$evaluator = new PersonalizationRuleEvaluator();
		$anon = new VisitorContext(locale: 'en-US');

		self::assertFalse($evaluator->matches(['field' => 'user_group', 'op' => 'eq', 'value' => 7], $anon));
		self::assertFalse($evaluator->matches(['field' => 'ecommerce.has_placed_order', 'op' => 'eq', 'value' => true], $anon));
		self::assertFalse($evaluator->rulesReferenceServerFields(['field' => 'locale.language', 'op' => 'eq', 'value' => 'en']));

		// Script-tagged BCP 47 locale region extraction
		$zhCtx = new VisitorContext(locale: 'zh-Hans-CN');
		self::assertTrue($evaluator->matches(['field' => 'locale.region', 'op' => 'eq', 'value' => 'cn'], $zhCtx));

		// Depth cap fails closed
		$deep = ['field' => 'locale.language', 'op' => 'eq', 'value' => 'en'];
		for ($i = 0; $i < 12; ++$i) {
			$deep = ['all' => [$deep]];
		}
		self::assertFalse($evaluator->matches($deep, $anon));
		self::assertTrue($evaluator->rulesReferenceServerFields($deep));
	}
}
