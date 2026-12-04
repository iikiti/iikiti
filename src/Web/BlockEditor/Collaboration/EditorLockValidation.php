<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

/**
 * Result of validating exclusive-mode write access against `editor_locks`.
 */
final readonly class EditorLockValidation
{
	/**
	 * @param array{userId:int, displayName:string, acquiredAt:string, expiresAt:string}|null $holder
	 */
	public function __construct(
		public bool $allowed,
		public ?array $holder = null,
	) {
	}
}
