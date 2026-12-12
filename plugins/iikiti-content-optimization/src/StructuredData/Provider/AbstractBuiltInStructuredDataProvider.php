<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ContentOptimization\StructuredData\BuiltInStructuredDataCatalog;
use iikiti\Extension\ContentOptimization\StructuredData\BuiltInStructuredDataProviderInterface;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

/**
 * Shared DRY helper base for built-in Schema.org JSON-LD providers.
 */
abstract class AbstractBuiltInStructuredDataProvider implements BuiltInStructuredDataProviderInterface
{
	public function key(): string
	{
		return 'iikiti-content-optimization.'.str_replace('_', '-', $this->typeKey());
	}

	public function fieldSchema(): array
	{
		return BuiltInStructuredDataCatalog::fieldSchemaFor($this->typeKey());
	}

	public function supports(StructuredDataContext $context): bool
	{
		return $context->schemaType() === $this->typeKey();
	}

	/** @param array<string, mixed> $data */
	protected function str(array $data, string $key, string $fallback = ''): string
	{
		$val = $data[$key] ?? null;
		if (is_string($val) && '' !== trim($val)) {
			return trim($val);
		}
		if (is_int($val) || is_float($val)) {
			return (string) $val;
		}

		return $fallback;
	}

	/**
	 * @param array<string, mixed> $data
	 *
	 * @return list<string>
	 */
	protected function strList(array $data, string $key): array
	{
		$raw = $data[$key] ?? null;
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach ($raw as $item) {
			if (is_string($item) && '' !== trim($item)) {
				$out[] = trim($item);
			}
		}

		return $out;
	}

	protected function resolveUrl(string $url, StructuredDataContext $context): string
	{
		if ('' === $url) {
			return '';
		}
		if (str_starts_with($url, '/')) {
			return UriHelper::resolveRelativeUrl($url, $context->pageUrl) ?? $url;
		}

		return $url;
	}

	/**
	 * @param array<string, mixed> $data
	 *
	 * @return array<string, mixed>|null
	 */
	protected function buildOffer(array $data, StructuredDataContext $context, string $priceKey = 'price', string $currencyKey = 'priceCurrency'): ?array
	{
		$price = $this->str($data, $priceKey);
		$currency = $this->str($data, $currencyKey);
		if ('' === $price || '' === $currency) {
			return null;
		}
		$offer = [
			'@type' => 'Offer',
			'price' => $price,
			'priceCurrency' => $currency,
			'url' => $this->resolveUrl($this->str($data, 'url', $context->canonicalUrl), $context),
		];
		$availability = $this->str($data, 'availability');
		if ('' !== $availability) {
			$offer['availability'] = 'https://schema.org/'.$availability;
		}

		return $offer;
	}

	/**
	 * @param array<string, mixed> $data
	 *
	 * @return array<string, mixed>|null
	 */
	protected function buildAggregateRating(array $data): ?array
	{
		$ratingValue = $this->str($data, 'ratingValue');
		$reviewCount = $this->str($data, 'reviewCount');
		if ('' === $ratingValue || '' === $reviewCount) {
			return null;
		}

		return [
			'@type' => 'AggregateRating',
			'ratingValue' => $ratingValue,
			'reviewCount' => $reviewCount,
		];
	}
}
