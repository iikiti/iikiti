<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class CourseStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'course';
	}

	public function label(): string
	{
		return 'Course';
	}

	public function description(): string
	{
		return 'Educational Course with provider, course code, level, and pricing.';
	}

	public function schemaTypes(): array
	{
		return ['Course'];
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$name = $this->str($data, 'name', $context->pageTitle);
		if ('' === $name) {
			return [];
		}

		$node = [
			'@type' => 'Course',
			'@id' => $context->canonicalUrl.'#course',
			'name' => $name,
			'url' => $context->canonicalUrl,
		];
		$description = $this->str($data, 'description', $context->description);
		if ('' !== $description) {
			$node['description'] = $description;
		}
		$providerName = $this->str($data, 'providerName', $context->siteName);
		if ('' !== $providerName) {
			$provider = ['@type' => 'Organization', 'name' => $providerName];
			$providerUrl = $this->resolveUrl($this->str($data, 'providerUrl'), $context);
			if ('' !== $providerUrl) {
				$provider['sameAs'] = $providerUrl;
			}
			$node['provider'] = $provider;
		}
		$courseCode = $this->str($data, 'courseCode');
		if ('' !== $courseCode) {
			$node['courseCode'] = $courseCode;
		}
		$level = $this->str($data, 'educationalLevel');
		if ('' !== $level) {
			$node['educationalLevel'] = $level;
		}
		$offer = $this->buildOffer($data, $context);
		if (null !== $offer) {
			$node['offers'] = $offer;
		}

		return [$node];
	}
}
