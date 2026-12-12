<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Vocabulary;

/**
 * Curated overlay of Google Search Structured Data extensions, rich result
 * requirements, and Google-specific types/patterns beyond core Schema.org.
 */
final class GoogleSchemaExtensions
{
	/**
	 * @return array<string, array{
	 *     baseType: string,
	 *     label: string,
	 *     description: string,
	 *     required: list<string>,
	 *     recommended: list<string>,
	 *     extraProperties?: array<string, array{ranges:list<string>,label:string,formatHint:?string}>
	 * }>
	 */
	public static function all(): array
	{
		return [
			'Carousel' => [
				'baseType' => 'ItemList',
				'label' => 'Carousel (Google ItemList)',
				'description' => 'Google Rich Result Carousel using ItemList of summary or all-in-one items.',
				'required' => ['itemListElement'],
				'recommended' => ['name', 'numberOfItems'],
			],
			'Dataset' => [
				'baseType' => 'Dataset',
				'label' => 'Dataset (Google Dataset Search)',
				'description' => 'Structured dataset metadata for Google Dataset Search.',
				'required' => ['name', 'description'],
				'recommended' => ['url', 'sameAs', 'identifier', 'keywords', 'license', 'creator', 'distribution', 'temporalCoverage', 'spatialCoverage'],
			],
			'VideoObject' => [
				'baseType' => 'VideoObject',
				'label' => 'Video (Google Video / Key Moments)',
				'description' => 'VideoObject with Google Clip, BroadcastEvent, and SeekToAction support.',
				'required' => ['name', 'thumbnailUrl', 'uploadDate'],
				'recommended' => ['description', 'duration', 'contentUrl', 'embedUrl', 'hasPart', 'potentialAction', 'publication'],
			],
			'Product' => [
				'baseType' => 'Product',
				'label' => 'Product (Google Merchant / Rich Result)',
				'description' => 'Product with Google MerchantReturnPolicy, OfferShippingDetails, and ProductGroup support.',
				'required' => ['name'],
				'recommended' => ['image', 'description', 'sku', 'gtin', 'brand', 'offers', 'review', 'aggregateRating', 'hasMerchantReturnPolicy', 'shippingDetails'],
			],
			'PaywalledContent' => [
				'baseType' => 'WebPageElement',
				'label' => 'Subscription & Paywalled Content (Google)',
				'description' => 'Marks paywalled sections via isAccessibleForFree=false and cssSelector.',
				'required' => ['isAccessibleForFree', 'cssSelector'],
				'recommended' => ['name'],
			],
			'ProfilePage' => [
				'baseType' => 'ProfilePage',
				'label' => 'Profile Page (Google Creator/Author)',
				'description' => 'Google ProfilePage structured data linking to a Person or Organization mainEntity.',
				'required' => ['mainEntity'],
				'recommended' => ['dateCreated', 'dateModified'],
			],
			'DiscussionForumPosting' => [
				'baseType' => 'DiscussionForumPosting',
				'label' => 'Discussion Forum Posting (Google)',
				'description' => 'Forum thread or community post with author, text, and comment replies.',
				'required' => ['author', 'datePublished', 'text'],
				'recommended' => ['headline', 'url', 'comment', 'interactionStatistic'],
			],
			'VacationRental' => [
				'baseType' => 'LodgingBusiness',
				'label' => 'Vacation Rental (Google)',
				'description' => 'Google VacationRental structured data for short-term rental properties.',
				'required' => ['name', 'identifier', 'image', 'latitude', 'longitude', 'containsPlace'],
				'recommended' => ['address', 'aggregateRating', 'review', 'checkinTime', 'checkoutTime', 'description'],
			],
			'VehicleListing' => [
				'baseType' => 'Car',
				'label' => 'Vehicle Listing (Google)',
				'description' => 'Google Vehicle Listing structured data for dealership inventory.',
				'required' => ['name', 'vehicleIdentificationNumber', 'offers'],
				'recommended' => ['brand', 'model', 'vehicleModelDate', 'mileageFromOdometer', 'color', 'fuelType', 'vehicleTransmission', 'image'],
			],
			'Course' => [
				'baseType' => 'Course',
				'label' => 'Course (Google Course Info)',
				'description' => 'Course with provider and hasCourseInstance details.',
				'required' => ['name', 'description', 'provider'],
				'recommended' => ['hasCourseInstance', 'offers', 'inLanguage'],
			],
			'Quiz' => [
				'baseType' => 'Quiz',
				'label' => 'Education Q&A / Quiz (Google)',
				'description' => 'Google Education Quiz / Flashcard structured data.',
				'required' => ['hasPart'],
				'recommended' => ['about', 'educationalAlignment', 'name'],
			],
			'MathSolver' => [
				'baseType' => 'MathSolver',
				'label' => 'Math Solver (Google)',
				'description' => 'Google MathSolver structured data.',
				'required' => ['url', 'usageInfo', 'potentialAction'],
				'recommended' => ['inLanguage', 'assesses'],
			],
			'PracticeProblem' => [
				'baseType' => 'Quiz',
				'label' => 'Practice Problem (Google)',
				'description' => 'Google Practice Problem structured data.',
				'required' => ['hasPart', 'educationalAlignment'],
				'recommended' => ['assesses', 'name'],
			],
			'EmployerAggregateRating' => [
				'baseType' => 'EmployerAggregateRating',
				'label' => 'Employer Aggregate Rating (Google)',
				'description' => 'Aggregated employee rating for an Organization.',
				'required' => ['itemReviewed', 'ratingValue'],
				'recommended' => ['ratingCount', 'reviewCount', 'bestRating', 'worstRating'],
			],
			'HowTo' => [
				'baseType' => 'HowTo',
				'label' => 'HowTo',
				'description' => 'Step-by-step instructions with steps, tools, and supplies.',
				'required' => ['name', 'step'],
				'recommended' => ['description', 'totalTime', 'image', 'supply', 'tool'],
			],
			'FAQPage' => [
				'baseType' => 'FAQPage',
				'label' => 'FAQ Page',
				'description' => 'Frequently asked questions with accepted answers.',
				'required' => ['mainEntity'],
				'recommended' => ['name'],
			],
			'Article' => [
				'baseType' => 'Article',
				'label' => 'Article / NewsArticle / BlogPosting',
				'description' => 'Editorial article structured data.',
				'required' => ['headline'],
				'recommended' => ['image', 'datePublished', 'dateModified', 'author', 'publisher', 'description'],
			],
			'LocalBusiness' => [
				'baseType' => 'LocalBusiness',
				'label' => 'Local Business',
				'description' => 'Physical business location with address, phone, geo, and opening hours.',
				'required' => ['name', 'address'],
				'recommended' => ['telephone', 'url', 'openingHoursSpecification', 'geo', 'priceRange', 'image', 'sameAs'],
			],
			'Event' => [
				'baseType' => 'Event',
				'label' => 'Event',
				'description' => 'Scheduled event with start/end dates, location, and offers.',
				'required' => ['name', 'startDate', 'location'],
				'recommended' => ['endDate', 'description', 'image', 'offers', 'performer', 'organizer', 'eventStatus'],
			],
			'Recipe' => [
				'baseType' => 'Recipe',
				'label' => 'Recipe',
				'description' => 'Recipe with ingredients, instructions, prep/cook times, and nutrition.',
				'required' => ['name', 'image'],
				'recommended' => ['author', 'datePublished', 'description', 'prepTime', 'cookTime', 'totalTime', 'recipeIngredient', 'recipeInstructions', 'recipeYield', 'nutrition'],
			],
			'JobPosting' => [
				'baseType' => 'JobPosting',
				'label' => 'Job Posting',
				'description' => 'Job listing with hiring organization, location, and salary.',
				'required' => ['title', 'description', 'datePosted', 'hiringOrganization', 'jobLocation'],
				'recommended' => ['validThrough', 'employmentType', 'baseSalary', 'applicantLocationRequirements', 'jobLocationType'],
			],
			'SoftwareApplication' => [
				'baseType' => 'SoftwareApplication',
				'label' => 'Software Application',
				'description' => 'Software app with OS, category, offers, and ratings.',
				'required' => ['name'],
				'recommended' => ['operatingSystem', 'applicationCategory', 'offers', 'aggregateRating'],
			],
			'PodcastSeries' => [
				'baseType' => 'PodcastSeries',
				'label' => 'Podcast Series',
				'description' => 'Podcast show metadata.',
				'required' => ['name'],
				'recommended' => ['description', 'url', 'webFeed', 'author', 'image'],
			],
			'PodcastEpisode' => [
				'baseType' => 'PodcastEpisode',
				'label' => 'Podcast Episode',
				'description' => 'Individual podcast episode metadata.',
				'required' => ['name'],
				'recommended' => ['description', 'datePublished', 'timeRequired', 'associatedMedia', 'partOfSeries', 'episodeNumber'],
			],
		];
	}
}
