<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class PersonStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'person';
	}

	public function label(): string
	{
		return 'Person';
	}

	public function description(): string
	{
		return 'Person or author profile with role, organization, and social links.';
	}

	public function schemaTypes(): array
	{
		return ['Person'];
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$name = $this->str($data, 'name', $context->pageTitle);
		if ('' === $name) {
			return [];
		}

		$node = [
			'@type' => 'Person',
			'@id' => $context->canonicalUrl.'#person',
			'name' => $name,
			'url' => $this->resolveUrl($this->str($data, 'url', $context->canonicalUrl), $context),
		];
		$jobTitle = $this->str($data, 'jobTitle');
		if ('' !== $jobTitle) {
			$node['jobTitle'] = $jobTitle;
		}
		$description = $this->str($data, 'description', $context->description);
		if ('' !== $description) {
			$node['description'] = $description;
		}
		if ('' !== $context->openGraphImage()) {
			$node['image'] = $context->openGraphImage();
		}
		$worksFor = $this->str($data, 'worksFor');
		if ('' !== $worksFor) {
			$node['worksFor'] = ['@type' => 'Organization', 'name' => $worksFor];
		}
		$sameAs = $this->strList($data, 'sameAs');
		if ([] !== $sameAs) {
			$node['sameAs'] = array_map(fn (string $u): string => $this->resolveUrl($u, $context), $sameAs);
		}

		return [$node];
	}
}
