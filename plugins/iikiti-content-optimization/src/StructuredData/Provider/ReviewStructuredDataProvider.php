<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class ReviewStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'review';
	}

	public function label(): string
	{
		return 'Review';
	}

	public function description(): string
	{
		return 'Critic or editorial Review with reviewed item, rating, and author.';
	}

	public function schemaTypes(): array
	{
		return ['Review'];
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$itemName = $this->str($data, 'itemReviewedName');
		$ratingValue = $this->str($data, 'ratingValue');
		if ('' === $itemName || '' === $ratingValue) {
			return [];
		}

		$itemType = $this->str($data, 'itemReviewedType', 'Thing');
		$node = [
			'@type' => 'Review',
			'@id' => $context->canonicalUrl.'#review',
			'itemReviewed' => [
				'@type' => $itemType,
				'name' => $itemName,
			],
			'reviewRating' => [
				'@type' => 'Rating',
				'ratingValue' => $ratingValue,
				'bestRating' => $this->str($data, 'bestRating', '5'),
				'worstRating' => $this->str($data, 'worstRating', '1'),
			],
		];

		$authorName = $this->str($data, 'authorName');
		if ('' !== $authorName) {
			$node['author'] = ['@type' => 'Person', 'name' => $authorName];
		}
		$reviewBody = $this->str($data, 'reviewBody', $context->description);
		if ('' !== $reviewBody) {
			$node['reviewBody'] = $reviewBody;
		}
		$datePublished = $this->str($data, 'datePublished');
		if ('' !== $datePublished) {
			$node['datePublished'] = $datePublished;
		}

		return [$node];
	}
}
