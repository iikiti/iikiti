<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class FaqPageStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'faq_page';
	}

	public function label(): string
	{
		return 'FAQ Page';
	}

	public function description(): string
	{
		return 'Frequently Asked Questions (FAQPage) with Question and Answer items.';
	}

	public function schemaTypes(): array
	{
		return ['FAQPage'];
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$items = is_array($data['items'] ?? null) ? $data['items'] : [];
		$entities = [];
		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}
			$question = $this->str($item, 'question');
			$answer = $this->str($item, 'answer');
			if ('' === $question || '' === $answer) {
				continue;
			}
			$entities[] = [
				'@type' => 'Question',
				'name' => $question,
				'acceptedAnswer' => [
					'@type' => 'Answer',
					'text' => $answer,
				],
			];
		}

		if ([] === $entities) {
			return [];
		}

		return [[
			'@type' => 'FAQPage',
			'@id' => $context->canonicalUrl.'#faq',
			'mainEntity' => $entities,
		]];
	}
}
