<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePromotions\Service;

use iikiti\CMS\Content\Release\Preview\ReleasePreviewContext;
use iikiti\CMS\Entity\Content\ContentReleaseItem;

/**
 * Applies staged promotion operations from {@see ReleasePreviewContext} in memory
 * during a site-wide Release Preview without mutating database rows.
 */
final readonly class ReleasePromotionOverlayService
{
	public function __construct(
		private ?ReleasePreviewContext $releasePreview = null,
	) {
	}

	/**
	 * @param list<array{
	 *     id?: int,
	 *     name: string,
	 *     priority?: int,
	 *     exclusive?: bool,
	 *     rules: list<array{type: string, config: array<string, mixed>}>,
	 *     actions: list<array{type: string, config: array<string, mixed>}>
	 * }> $promotions
	 *
	 * @return list<array{
	 *     id?: int,
	 *     name: string,
	 *     priority?: int,
	 *     exclusive?: bool,
	 *     rules: list<array{type: string, config: array<string, mixed>}>,
	 *     actions: list<array{type: string, config: array<string, mixed>}>
	 * }>
	 */
	public function applyOverlay(array $promotions): array
	{
		if (true !== $this->releasePreview?->isActive()) {
			return $promotions;
		}
		$ops = $this->releasePreview->getOverlay()?->getPromotionOperations() ?? [];
		if ([] === $ops) {
			return $promotions;
		}

		$result = $promotions;
		foreach ($ops as $op) {
			$action = is_string($op['operation'] ?? null) ? $op['operation'] : '';
			$targetId = is_int($op['targetId'] ?? null) ? $op['targetId'] : null;
			$payload = is_array($op['payload'] ?? null) ? $op['payload'] : [];

			if (in_array($action, [ContentReleaseItem::OP_DELETE, ContentReleaseItem::OP_DISABLE], true) && null !== $targetId) {
				$result = array_values(array_filter($result, static fn (array $p): bool => ($p['id'] ?? null) !== $targetId));
				continue;
			}

			if (ContentReleaseItem::OP_CREATE === $action && is_string($payload['name'] ?? null)) {
				/** @var list<array{type: string, config: array<string, mixed>}> $rules */
				$rules = is_array($payload['rules'] ?? null) ? array_values(array_filter($payload['rules'], 'is_array')) : [];
				/** @var list<array{type: string, config: array<string, mixed>}> $actions */
				$actions = is_array($payload['actions'] ?? null) ? array_values(array_filter($payload['actions'], 'is_array')) : [];
				$result[] = [
					'name' => $payload['name'],
					'priority' => is_int($payload['priority'] ?? null) ? $payload['priority'] : 0,
					'exclusive' => true === ($payload['exclusive'] ?? false),
					'rules' => $rules,
					'actions' => $actions,
				];
				continue;
			}

			if (ContentReleaseItem::OP_UPDATE === $action && null !== $targetId) {
				foreach ($result as $idx => $existing) {
					if (($existing['id'] ?? null) === $targetId) {
						if (is_string($payload['name'] ?? null)) {
							$result[$idx]['name'] = $payload['name'];
						}
						if (is_int($payload['priority'] ?? null)) {
							$result[$idx]['priority'] = $payload['priority'];
						}
						if (is_bool($payload['exclusive'] ?? null)) {
							$result[$idx]['exclusive'] = $payload['exclusive'];
						}
						if (is_array($payload['rules'] ?? null)) {
							/** @var list<array{type: string, config: array<string, mixed>}> $rules */
							$rules = array_values(array_filter($payload['rules'], 'is_array'));
							$result[$idx]['rules'] = $rules;
						}
						if (is_array($payload['actions'] ?? null)) {
							/** @var list<array{type: string, config: array<string, mixed>}> $actions */
							$actions = array_values(array_filter($payload['actions'], 'is_array'));
							$result[$idx]['actions'] = $actions;
						}
					}
				}
			}
		}

		return $result;
	}
}
