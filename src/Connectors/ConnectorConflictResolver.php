<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

/**
 * Deterministic conflict resolution policy for bi-directional connector sync.
 */
final readonly class ConnectorConflictResolver
{
	public const POLICY_IIKITI_WINS = 'iikiti_wins';
	public const POLICY_REMOTE_WINS = 'remote_wins';
	public const POLICY_NEWEST_WINS = 'newest_wins';

	/**
	 * Returns true if the incoming remote update should overwrite the local value.
	 */
	public function shouldApplyRemoteUpdate(
		string $policy,
		?\DateTimeImmutable $localUpdatedAt,
		?\DateTimeImmutable $remoteUpdatedAt,
	): bool {
		return match ($policy) {
			self::POLICY_REMOTE_WINS => true,
			self::POLICY_IIKITI_WINS => false,
			self::POLICY_NEWEST_WINS => null === $localUpdatedAt || (null !== $remoteUpdatedAt && $remoteUpdatedAt > $localUpdatedAt),
			default => false,
		};
	}
}
