<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData;

/**
 * Shared declarative field-schema catalog for all 14 built-in Schema.org
 * JSON-LD providers so validation and UI metadata stay in a single source of truth.
 */
final class BuiltInStructuredDataCatalog
{
	/** @var list<string> */
	public const TYPE_KEYS = [
		'article',
		'faq_page',
		'how_to',
		'product',
		'event',
		'local_business',
		'person',
		'recipe',
		'course',
		'job_posting',
		'software_application',
		'video_object',
		'review',
		'service',
	];

	/**
	 * @return array<string, array<string, mixed>>
	 */
	public static function fieldSchemaFor(string $typeKey): array
	{
		return match ($typeKey) {
			'article' => [
				'articleType' => [
					'type' => 'select',
					'label' => 'Article subtype',
					'options' => [
						'Article' => 'Article',
						'NewsArticle' => 'News Article',
						'BlogPosting' => 'Blog Posting',
						'TechArticle' => 'Technical Article',
					],
				],
				'headline' => ['type' => 'text', 'label' => 'Headline', 'maxLength' => 200, 'placeholder' => 'Defaults to page title'],
				'authorName' => ['type' => 'text', 'label' => 'Author name', 'maxLength' => 120],
				'authorUrl' => ['type' => 'url', 'label' => 'Author URL', 'placeholder' => 'https://example.com/authors/jane'],
				'datePublished' => ['type' => 'datetime', 'label' => 'Date published (ISO-8601)'],
				'dateModified' => ['type' => 'datetime', 'label' => 'Date modified (ISO-8601)'],
				'section' => ['type' => 'text', 'label' => 'Section / category', 'maxLength' => 100],
				'keywords' => ['type' => 'text', 'label' => 'Keywords (comma-separated)', 'maxLength' => 300],
			],
			'faq_page' => [
				'items' => [
					'type' => 'repeater',
					'label' => 'Questions & Answers',
					'itemLabel' => 'Question',
					'fields' => [
						'question' => ['type' => 'text', 'label' => 'Question', 'maxLength' => 300, 'required' => true],
						'answer' => ['type' => 'textarea', 'label' => 'Answer', 'maxLength' => 2000, 'required' => true],
					],
				],
			],
			'how_to' => [
				'name' => ['type' => 'text', 'label' => 'Guide title', 'maxLength' => 200, 'placeholder' => 'Defaults to page title'],
				'description' => ['type' => 'textarea', 'label' => 'Description', 'maxLength' => 1000],
				'totalTime' => ['type' => 'text', 'label' => 'Total time (ISO-8601 duration, e.g. PT30M)', 'maxLength' => 32],
				'supplies' => ['type' => 'string_list', 'label' => 'Supplies', 'maxLength' => 150],
				'tools' => ['type' => 'string_list', 'label' => 'Tools', 'maxLength' => 150],
				'steps' => [
					'type' => 'repeater',
					'label' => 'Steps',
					'itemLabel' => 'Step',
					'fields' => [
						'name' => ['type' => 'text', 'label' => 'Step title', 'maxLength' => 200],
						'text' => ['type' => 'textarea', 'label' => 'Instructions', 'maxLength' => 2000, 'required' => true],
						'url' => ['type' => 'url', 'label' => 'Step URL (optional)'],
					],
				],
			],
			'product' => [
				'name' => ['type' => 'text', 'label' => 'Product name', 'maxLength' => 200, 'placeholder' => 'Defaults to page title'],
				'description' => ['type' => 'textarea', 'label' => 'Description', 'maxLength' => 1000],
				'sku' => ['type' => 'text', 'label' => 'SKU', 'maxLength' => 100],
				'gtin' => ['type' => 'text', 'label' => 'GTIN / UPC / EAN', 'maxLength' => 64],
				'brand' => ['type' => 'text', 'label' => 'Brand', 'maxLength' => 120],
				'price' => ['type' => 'number', 'label' => 'Price'],
				'priceCurrency' => ['type' => 'currency', 'label' => 'Currency (ISO-4217, e.g. USD)'],
				'availability' => [
					'type' => 'select',
					'label' => 'Availability',
					'options' => [
						'InStock' => 'In Stock',
						'OutOfStock' => 'Out of Stock',
						'PreOrder' => 'Pre-Order',
						'BackOrder' => 'Back Order',
						'Discontinued' => 'Discontinued',
					],
				],
				'url' => ['type' => 'url', 'label' => 'Offer URL (optional)'],
				'ratingValue' => ['type' => 'number', 'label' => 'Average rating (optional)'],
				'reviewCount' => ['type' => 'number', 'label' => 'Review count (optional)'],
			],
			'event' => [
				'name' => ['type' => 'text', 'label' => 'Event name', 'maxLength' => 200, 'placeholder' => 'Defaults to page title'],
				'description' => ['type' => 'textarea', 'label' => 'Description', 'maxLength' => 1000],
				'startDate' => ['type' => 'datetime', 'label' => 'Start date/time (ISO-8601)', 'required' => true],
				'endDate' => ['type' => 'datetime', 'label' => 'End date/time (ISO-8601)'],
				'eventStatus' => [
					'type' => 'select',
					'label' => 'Event status',
					'options' => [
						'EventScheduled' => 'Scheduled',
						'EventCancelled' => 'Cancelled',
						'EventPostponed' => 'Postponed',
						'EventRescheduled' => 'Rescheduled',
						'EventMovedOnline' => 'Moved Online',
					],
				],
				'eventAttendanceMode' => [
					'type' => 'select',
					'label' => 'Attendance mode',
					'options' => [
						'OfflineEventAttendanceMode' => 'In-Person',
						'OnlineEventAttendanceMode' => 'Online',
						'MixedEventAttendanceMode' => 'Hybrid',
					],
				],
				'locationName' => ['type' => 'text', 'label' => 'Venue / location name', 'maxLength' => 200],
				'locationAddress' => ['type' => 'text', 'label' => 'Venue address', 'maxLength' => 300],
				'locationUrl' => ['type' => 'url', 'label' => 'Online event URL'],
				'organizerName' => ['type' => 'text', 'label' => 'Organizer name', 'maxLength' => 120],
				'organizerUrl' => ['type' => 'url', 'label' => 'Organizer URL'],
				'price' => ['type' => 'number', 'label' => 'Ticket price (optional)'],
				'priceCurrency' => ['type' => 'currency', 'label' => 'Currency (ISO-4217)'],
			],
			'local_business' => [
				'businessType' => [
					'type' => 'select',
					'label' => 'Business subtype',
					'options' => [
						'LocalBusiness' => 'Local Business',
						'Restaurant' => 'Restaurant',
						'Store' => 'Store',
						'MedicalBusiness' => 'Medical Business',
						'LegalService' => 'Legal Service',
						'ProfessionalService' => 'Professional Service',
					],
				],
				'name' => ['type' => 'text', 'label' => 'Business name', 'maxLength' => 200],
				'description' => ['type' => 'textarea', 'label' => 'Description', 'maxLength' => 1000],
				'telephone' => ['type' => 'text', 'label' => 'Telephone', 'maxLength' => 40],
				'priceRange' => ['type' => 'text', 'label' => 'Price range (e.g. $$)', 'maxLength' => 20],
				'streetAddress' => ['type' => 'text', 'label' => 'Street address', 'maxLength' => 200],
				'addressLocality' => ['type' => 'text', 'label' => 'City / locality', 'maxLength' => 100],
				'addressRegion' => ['type' => 'text', 'label' => 'State / region', 'maxLength' => 100],
				'postalCode' => ['type' => 'text', 'label' => 'Postal code', 'maxLength' => 30],
				'addressCountry' => ['type' => 'text', 'label' => 'Country code (e.g. US)', 'maxLength' => 60],
				'latitude' => ['type' => 'number', 'label' => 'Latitude', 'allowNegative' => true],
				'longitude' => ['type' => 'number', 'label' => 'Longitude', 'allowNegative' => true],
				'openingHours' => [
					'type' => 'repeater',
					'label' => 'Opening hours',
					'itemLabel' => 'Hours',
					'fields' => [
						'dayOfWeek' => ['type' => 'text', 'label' => 'Day(s) (e.g. Monday)', 'maxLength' => 100, 'required' => true],
						'opens' => ['type' => 'text', 'label' => 'Opens (HH:MM)', 'maxLength' => 10, 'required' => true],
						'closes' => ['type' => 'text', 'label' => 'Closes (HH:MM)', 'maxLength' => 10, 'required' => true],
					],
				],
				'sameAs' => ['type' => 'url_list', 'label' => 'Social / profile URLs'],
			],
			'person' => [
				'name' => ['type' => 'text', 'label' => 'Full name', 'maxLength' => 150],
				'jobTitle' => ['type' => 'text', 'label' => 'Job title', 'maxLength' => 150],
				'description' => ['type' => 'textarea', 'label' => 'Bio / description', 'maxLength' => 1000],
				'url' => ['type' => 'url', 'label' => 'Profile URL'],
				'worksFor' => ['type' => 'text', 'label' => 'Organization / employer', 'maxLength' => 150],
				'sameAs' => ['type' => 'url_list', 'label' => 'Social / profile URLs'],
			],
			'recipe' => [
				'name' => ['type' => 'text', 'label' => 'Recipe name', 'maxLength' => 200],
				'description' => ['type' => 'textarea', 'label' => 'Description', 'maxLength' => 1000],
				'authorName' => ['type' => 'text', 'label' => 'Author name', 'maxLength' => 120],
				'prepTime' => ['type' => 'text', 'label' => 'Prep time (ISO-8601, e.g. PT15M)', 'maxLength' => 32],
				'cookTime' => ['type' => 'text', 'label' => 'Cook time (ISO-8601, e.g. PT45M)', 'maxLength' => 32],
				'totalTime' => ['type' => 'text', 'label' => 'Total time (ISO-8601, e.g. PT1H)', 'maxLength' => 32],
				'recipeYield' => ['type' => 'text', 'label' => 'Yield / servings', 'maxLength' => 80],
				'recipeCategory' => ['type' => 'text', 'label' => 'Category (e.g. Dessert)', 'maxLength' => 80],
				'recipeCuisine' => ['type' => 'text', 'label' => 'Cuisine (e.g. Italian)', 'maxLength' => 80],
				'calories' => ['type' => 'text', 'label' => 'Calories (e.g. 320 calories)', 'maxLength' => 60],
				'ingredients' => ['type' => 'string_list', 'label' => 'Ingredients', 'maxLength' => 200],
				'instructions' => [
					'type' => 'repeater',
					'label' => 'Instructions',
					'itemLabel' => 'Step',
					'fields' => [
						'text' => ['type' => 'textarea', 'label' => 'Step text', 'maxLength' => 2000, 'required' => true],
					],
				],
			],
			'course' => [
				'name' => ['type' => 'text', 'label' => 'Course name', 'maxLength' => 200],
				'description' => ['type' => 'textarea', 'label' => 'Description', 'maxLength' => 1000],
				'providerName' => ['type' => 'text', 'label' => 'Provider / institution name', 'maxLength' => 150],
				'providerUrl' => ['type' => 'url', 'label' => 'Provider URL'],
				'courseCode' => ['type' => 'text', 'label' => 'Course code', 'maxLength' => 64],
				'educationalLevel' => ['type' => 'text', 'label' => 'Educational level', 'maxLength' => 100],
				'price' => ['type' => 'number', 'label' => 'Price (optional)'],
				'priceCurrency' => ['type' => 'currency', 'label' => 'Currency (ISO-4217)'],
			],
			'job_posting' => [
				'title' => ['type' => 'text', 'label' => 'Job title', 'maxLength' => 200, 'required' => true],
				'description' => ['type' => 'textarea', 'label' => 'Job description', 'maxLength' => 2000],
				'datePosted' => ['type' => 'date', 'label' => 'Date posted (YYYY-MM-DD)', 'required' => true],
				'validThrough' => ['type' => 'datetime', 'label' => 'Valid through (ISO-8601)'],
				'employmentType' => [
					'type' => 'select',
					'label' => 'Employment type',
					'options' => [
						'FULL_TIME' => 'Full-time',
						'PART_TIME' => 'Part-time',
						'CONTRACTOR' => 'Contractor',
						'TEMPORARY' => 'Temporary',
						'INTERN' => 'Intern',
						'VOLUNTEER' => 'Volunteer',
					],
				],
				'hiringOrganizationName' => ['type' => 'text', 'label' => 'Hiring organization', 'maxLength' => 150],
				'hiringOrganizationUrl' => ['type' => 'url', 'label' => 'Organization URL'],
				'remote' => ['type' => 'boolean', 'label' => 'Remote (TELECOMMUTE)'],
				'jobLocationLocality' => ['type' => 'text', 'label' => 'City / locality', 'maxLength' => 100],
				'jobLocationRegion' => ['type' => 'text', 'label' => 'State / region', 'maxLength' => 100],
				'jobLocationCountry' => ['type' => 'text', 'label' => 'Country code', 'maxLength' => 60],
				'salaryMin' => ['type' => 'number', 'label' => 'Minimum salary'],
				'salaryMax' => ['type' => 'number', 'label' => 'Maximum salary'],
				'salaryCurrency' => ['type' => 'currency', 'label' => 'Salary currency (ISO-4217)'],
				'salaryUnit' => [
					'type' => 'select',
					'label' => 'Salary period',
					'options' => [
						'YEAR' => 'Per Year',
						'MONTH' => 'Per Month',
						'WEEK' => 'Per Week',
						'DAY' => 'Per Day',
						'HOUR' => 'Per Hour',
					],
				],
			],
			'software_application' => [
				'name' => ['type' => 'text', 'label' => 'Application name', 'maxLength' => 200],
				'description' => ['type' => 'textarea', 'label' => 'Description', 'maxLength' => 1000],
				'applicationCategory' => ['type' => 'text', 'label' => 'Application category (e.g. BusinessApplication)', 'maxLength' => 100],
				'operatingSystem' => ['type' => 'text', 'label' => 'Operating system (e.g. Web, macOS, Linux)', 'maxLength' => 120],
				'softwareVersion' => ['type' => 'text', 'label' => 'Version', 'maxLength' => 64],
				'price' => ['type' => 'number', 'label' => 'Price (0 for free)'],
				'priceCurrency' => ['type' => 'currency', 'label' => 'Currency (ISO-4217)'],
				'ratingValue' => ['type' => 'number', 'label' => 'Average rating (optional)'],
				'reviewCount' => ['type' => 'number', 'label' => 'Review count (optional)'],
			],
			'video_object' => [
				'name' => ['type' => 'text', 'label' => 'Video title', 'maxLength' => 200, 'required' => true],
				'description' => ['type' => 'textarea', 'label' => 'Description', 'maxLength' => 1000],
				'thumbnailUrl' => ['type' => 'url', 'label' => 'Thumbnail URL'],
				'uploadDate' => ['type' => 'datetime', 'label' => 'Upload date (ISO-8601)', 'required' => true],
				'duration' => ['type' => 'text', 'label' => 'Duration (ISO-8601, e.g. PT4M30S)', 'maxLength' => 32],
				'contentUrl' => ['type' => 'url', 'label' => 'Content URL'],
				'embedUrl' => ['type' => 'url', 'label' => 'Embed URL'],
			],
			'review' => [
				'itemReviewedType' => [
					'type' => 'select',
					'label' => 'Reviewed item type',
					'options' => [
						'Thing' => 'General / Thing',
						'Product' => 'Product',
						'LocalBusiness' => 'Local Business',
						'SoftwareApplication' => 'Software Application',
						'Book' => 'Book',
						'Movie' => 'Movie',
						'Course' => 'Course',
					],
				],
				'itemReviewedName' => ['type' => 'text', 'label' => 'Reviewed item name', 'maxLength' => 200, 'required' => true],
				'authorName' => ['type' => 'text', 'label' => 'Reviewer name', 'maxLength' => 120],
				'ratingValue' => ['type' => 'number', 'label' => 'Rating value', 'required' => true],
				'bestRating' => ['type' => 'number', 'label' => 'Best rating (default 5)'],
				'worstRating' => ['type' => 'number', 'label' => 'Worst rating (default 1)'],
				'reviewBody' => ['type' => 'textarea', 'label' => 'Review summary', 'maxLength' => 2000],
				'datePublished' => ['type' => 'date', 'label' => 'Date published (YYYY-MM-DD)'],
			],
			'service' => [
				'name' => ['type' => 'text', 'label' => 'Service name', 'maxLength' => 200],
				'serviceType' => ['type' => 'text', 'label' => 'Service type', 'maxLength' => 120],
				'description' => ['type' => 'textarea', 'label' => 'Description', 'maxLength' => 1000],
				'providerName' => ['type' => 'text', 'label' => 'Provider name', 'maxLength' => 150],
				'areaServed' => ['type' => 'text', 'label' => 'Area served', 'maxLength' => 150],
				'price' => ['type' => 'number', 'label' => 'Starting price (optional)'],
				'priceCurrency' => ['type' => 'currency', 'label' => 'Currency (ISO-4217)'],
			],
			default => [],
		};
	}

	/**
	 * Convert an Admin UI custom schema template's `fields` list into the same
	 * keyed `fieldSchema` map used by {@see StructuredDataFieldSchema::normalize()}.
	 *
	 * @param array<string, mixed> $customSchema
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function fieldSchemaFromCustomTemplate(array $customSchema): array
	{
		$result = [];
		$fields = is_array($customSchema['fields'] ?? null) ? $customSchema['fields'] : [];
		foreach ($fields as $field) {
			if (!is_array($field)) {
				continue;
			}
			$property = is_string($field['property'] ?? null) ? trim($field['property']) : '';
			$type = is_string($field['type'] ?? null) ? trim($field['type']) : 'text';
			if ('' === $property || !StructuredDataFieldSchema::isSafePropertyPath($property) || !in_array($type, StructuredDataFieldSchema::ALLOWED_TYPES, true) || 'repeater' === $type) {
				continue;
			}
			$entry = [
				'type' => $type,
				'label' => is_string($field['label'] ?? null) && '' !== trim($field['label']) ? trim($field['label']) : $property,
			];
			if (true === ($field['required'] ?? false)) {
				$entry['required'] = true;
			}
			if (is_string($field['placeholder'] ?? null) && '' !== trim($field['placeholder'])) {
				$entry['placeholder'] = trim($field['placeholder']);
			}
			if ('select' === $type && is_array($field['options'] ?? null)) {
				$entry['options'] = $field['options'];
			}
			$result[$property] = $entry;
		}

		return $result;
	}
}
