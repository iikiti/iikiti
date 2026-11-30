<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Template;

/**
 * Validates template metadata, layout selection, regions, and assignment rules.
 */
final readonly class TemplateValidator
{
	public function __construct(
		private TemplateLayoutCatalog $catalog,
	) {
	}

	/**
	 * @param array<int|string, mixed> $regions
	 * @param array<int|string, mixed> $assignments
	 *
	 * @return list<string>
	 */
	public function validate(string $title, string $layout, array $regions, array $assignments): array
	{
		$errors = [];
		$trimmedTitle = trim($title);
		if ('' === $trimmedTitle || mb_strlen($trimmedTitle) > 255) {
			$errors[] = 'Template title must be between 1 and 255 characters.';
		}

		if ('' === trim($layout) || !$this->catalog->hasLayout($layout)) {
			$errors[] = sprintf('Unknown layout "%s".', $layout);
		}

		$seenRegions = [];
		$hasMain = false;
		foreach ($regions as $idx => $region) {
			if (!is_array($region)) {
				$errors[] = sprintf('Region #%d must be an object.', (int) $idx);
				continue;
			}
			$id = trim((string) ($region['id'] ?? ''));
			if ('' === $id || 1 !== preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $id)) {
				$errors[] = sprintf('Region #%d requires a valid alphanumeric id.', (int) $idx);
				continue;
			}
			if (isset($seenRegions[$id])) {
				$errors[] = sprintf('Duplicate region id "%s".', $id);
			}
			$seenRegions[$id] = true;
			if ('main' === ($region['role'] ?? null)) {
				$hasMain = true;
			}
		}
		if ([] !== $regions && !$hasMain) {
			$errors[] = 'Template regions must include at least one region with role "main".';
		}

		$knownRules = $this->catalog->ruleNames();
		foreach ($assignments as $idx => $assignment) {
			if (!is_array($assignment)) {
				$errors[] = sprintf('Assignment #%d must be an object.', (int) $idx);
				continue;
			}
			$rule = trim((string) ($assignment['rule'] ?? ''));
			if ('' === $rule || ([] !== $knownRules && !in_array($rule, $knownRules, true))) {
				$errors[] = sprintf('Assignment #%d references unknown rule "%s".', (int) $idx, $rule);
			}
		}

		return $errors;
	}
}
