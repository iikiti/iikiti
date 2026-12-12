<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\ContentOptimization;

use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaPropertyValidator;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaVocabularyRegistry;
use PHPUnit\Framework\TestCase;

final class SchemaPropertyValidatorTest extends TestCase
{
	public function testValidatesTypedPropertiesAndDynamicTokens(): void
	{
		$validator = new SchemaPropertyValidator(new SchemaVocabularyRegistry());

		$valid = $validator->validate('LocalBusiness', [
			'name' => 'Acme Dental',
			'telephone' => '+1-555-123-4567',
			'email' => 'care@acme.example',
			'url' => 'https://acme.example',
			'address' => [
				'@type' => 'PostalAddress',
				'streetAddress' => '100 Main St',
				'addressCountry' => 'us',
			],
		]);
		self::assertSame([], $valid['errors']);
		self::assertSame('US', $valid['normalized']['address']['addressCountry']);

		// Dynamic variable token passthrough
		$withToken = $validator->validate('LocalBusiness', [
			'name' => '{{business.primary.name}}',
			'telephone' => '{{business.primary.phone}}',
		]);
		self::assertSame([], $withToken['errors']);
		self::assertSame('{{business.primary.phone}}', $withToken['normalized']['telephone']);

		// Invalid phone, email, date, duration
		$invalid = $validator->validate('Event', [
			'name' => 'Summit',
			'startDate' => 'not-a-date',
			'duration' => '2 hours',
		]);
		self::assertNotEmpty($invalid['errors']);

		$badContact = $validator->validate('Organization', [
			'name' => 'Bad Co',
			'telephone' => 'abc',
			'email' => 'not-an-email',
		]);
		self::assertCount(2, $badContact['errors']);
	}
}
