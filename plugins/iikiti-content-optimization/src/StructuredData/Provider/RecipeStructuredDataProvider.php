<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class RecipeStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'recipe';
	}

	public function label(): string
	{
		return 'Recipe';
	}

	public function description(): string
	{
		return 'Recipe with ingredients, step-by-step instructions, cooking times, and nutrition.';
	}

	public function schemaTypes(): array
	{
		return ['Recipe'];
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$name = $this->str($data, 'name', $context->pageTitle);
		if ('' === $name) {
			return [];
		}

		$node = [
			'@type' => 'Recipe',
			'@id' => $context->canonicalUrl.'#recipe',
			'name' => $name,
		];
		$description = $this->str($data, 'description', $context->description);
		if ('' !== $description) {
			$node['description'] = $description;
		}
		if ('' !== $context->openGraphImage()) {
			$node['image'] = $context->openGraphImage();
		}
		$author = $this->str($data, 'authorName');
		if ('' !== $author) {
			$node['author'] = ['@type' => 'Person', 'name' => $author];
		}
		foreach (['prepTime', 'cookTime', 'totalTime', 'recipeYield', 'recipeCategory', 'recipeCuisine'] as $field) {
			$val = $this->str($data, $field);
			if ('' !== $val) {
				$node[$field] = $val;
			}
		}
		$calories = $this->str($data, 'calories');
		if ('' !== $calories) {
			$node['nutrition'] = ['@type' => 'NutritionInformation', 'calories' => $calories];
		}
		$ingredients = $this->strList($data, 'ingredients');
		if ([] !== $ingredients) {
			$node['recipeIngredient'] = $ingredients;
		}
		$rawInstructions = is_array($data['instructions'] ?? null) ? $data['instructions'] : [];
		$steps = [];
		foreach ($rawInstructions as $row) {
			if (is_array($row) && '' !== ($text = $this->str($row, 'text'))) {
				$steps[] = ['@type' => 'HowToStep', 'text' => $text];
			}
		}
		if ([] !== $steps) {
			$node['recipeInstructions'] = $steps;
		}

		return [$node];
	}
}
