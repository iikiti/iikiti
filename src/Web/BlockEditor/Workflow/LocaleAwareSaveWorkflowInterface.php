<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Workflow;

use iikiti\CMS\Entity\Object\User;

/**
 * Extension of {@see SaveWorkflowInterface} for workflows that persist and
 * publish per-locale block-tree variants (e.g. `dynamic_blocks_draft_locales`).
 */
interface LocaleAwareSaveWorkflowInterface extends SaveWorkflowInterface
{
	/**
	 * @param array<string,list<array<string,mixed>>> $tree
	 *
	 * @return array{ok:bool, version:int, conflict:bool}|array{ok:false, status?:int, conflict:false, error:string, violations:non-empty-list<array{region:string, index:int, type:string}>}
	 */
	public function saveForLocale(
		string $contextType,
		int $contextId,
		array $tree,
		?string $ifMatchVersion,
		User $user,
		?string $contentLocale = null,
	): array;

	/**
	 * @return array{ok:bool, version?:int}
	 */
	public function publishForLocale(
		string $contextType,
		int $contextId,
		User $user,
		?string $contentLocale = null,
	): array;
}
