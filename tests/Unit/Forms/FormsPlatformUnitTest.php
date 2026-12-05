<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use iikiti\CMS\Web\BlockEditor\HeadTagRegistry;
use iikiti\Extension\Forms\Field\InternationalAddressFormatProvider;
use iikiti\Extension\Forms\Field\InternationalPhoneFormatProvider;
use iikiti\Extension\Forms\Field\UsAddressFormatProvider;
use iikiti\Extension\Forms\Field\UsPhoneFormatProvider;
use iikiti\Extension\Forms\Service\FormInstanceCounter;
use iikiti\Extension\Forms\Service\FormPayloadValidator;
use iikiti\Extension\Forms\Service\FormQuizGrader;
use PHPUnit\Framework\TestCase;

final class FormsPlatformUnitTest extends TestCase
{
	public function testHeadTagRegistryDeduplicatesPerRequestAndResets(): void
	{
		$registry = new HeadTagRegistry();
		self::assertTrue($registry->claim('ga4', 'G-TEST1234'));
		self::assertFalse($registry->claim('ga4', 'G-TEST1234'));
		self::assertTrue($registry->claim('gtm', 'GTM-ABCD12'));

		$registry->reset();
		self::assertTrue($registry->claim('ga4', 'G-TEST1234'));
	}

	public function testFormInstanceCounterGeneratesDeterministicPerPageIds(): void
	{
		$counter = new FormInstanceCounter();
		self::assertSame('contact--1', $counter->nextInstanceId('contact'));
		self::assertSame('contact--2', $counter->nextInstanceId('contact'));
		self::assertSame('newsletter--1', $counter->nextInstanceId('newsletter'));

		$counter->reset();
		self::assertSame('contact--1', $counter->nextInstanceId('contact'));
	}

	public function testPayloadValidatorHandlesCompositeAddressPhoneRepeaterAndRedactsPassword(): void
	{
		$validator = new FormPayloadValidator(
			[new UsAddressFormatProvider(), new InternationalAddressFormatProvider()],
			[new UsPhoneFormatProvider(), new InternationalPhoneFormatProvider()],
		);

		$schema = [
			['name' => 'full_name', 'type' => 'name', 'required' => true],
			['name' => 'home_address', 'type' => 'address', 'country' => 'US', 'required' => true],
			['name' => 'mobile', 'type' => 'phone', 'country' => 'US', 'required' => true],
			['name' => 'secret_pass', 'type' => 'password', 'required' => true],
			['name' => 'items', 'type' => 'repeater', 'minItems' => 1, 'fields' => [
				['name' => 'title', 'type' => 'text', 'required' => true],
			]],
		];

		$result = $validator->validate($schema, [
			'full_name' => ['first' => 'Jane', 'last' => 'Doe'],
			'home_address' => ['street1' => '123 Main St', 'city' => 'Austin', 'state' => 'TX', 'zip' => '78701'],
			'mobile' => '(512) 555-1234',
			'secret_pass' => 'SuperSecret123!',
			'items' => [['title' => 'Widget A']],
		]);

		self::assertSame([], $result['errors']);
		self::assertSame('+15125551234', $result['normalized']['mobile']);
		self::assertStringContainsString('Jane Doe', $result['searchText']);
		self::assertStringNotContainsString('SuperSecret123!', $result['searchText']);
	}

	public function testQuizGraderStripsAnswerKeysAndGradesServerSide(): void
	{
		$grader = new FormQuizGrader();
		$schema = [
			['name' => 'q1', 'type' => 'radio_group', 'correctAnswer' => 'paris', 'points' => 2, 'options' => [
				['value' => 'paris', 'label' => 'Paris', 'correct' => true],
				['value' => 'london', 'label' => 'London', 'correct' => false],
			]],
			['name' => 'q2', 'type' => 'radio_group', 'correctAnswer' => '4', 'points' => 2],
		];

		$public = $grader->stripAnswerKeys($schema);
		self::assertArrayNotHasKey('correctAnswer', $public[0]);
		self::assertArrayNotHasKey('points', $public[0]);
		self::assertArrayNotHasKey('correct', $public[0]['options'][0]);

		$grade = $grader->grade($schema, ['q1' => 'Paris', 'q2' => '5'], ['passThreshold' => 50]);
		self::assertSame(2.0, $grade['score']);
		self::assertSame(4.0, $grade['maxScore']);
		self::assertSame(50.0, $grade['percentage']);
		self::assertTrue($grade['passed']);
	}
}
