<?php

declare(strict_types=1);

namespace iikiti\CMS\Command\Content;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;

/** Shared user/duration parsing for `iikiti:content:*` commands. */
final class ContentRevisionCommandSupport
{
	public static function requireUser(EntityManagerInterface $entityManager, mixed $rawUserId): User
	{
		if (!is_scalar($rawUserId) || !ctype_digit((string) $rawUserId) || (int) $rawUserId <= 0) {
			throw new \InvalidArgumentException('--as-user must be a positive integer user ID.');
		}
		$user = $entityManager->find(User::class, (int) $rawUserId);
		if (!$user instanceof User) {
			throw new \InvalidArgumentException(sprintf('User #%s not found.', (string) $rawUserId));
		}

		return $user;
	}

	public static function parseOlderThan(string $spec): \DateTimeImmutable
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		if (1 === preg_match('/^(\d+)([dh])$/i', trim($spec), $m)) {
			$amount = (int) $m[1];
			$unit = strtolower($m[2]);

			return 'h' === $unit ? $now->modify(sprintf('-%d hours', $amount)) : $now->modify(sprintf('-%d days', $amount));
		}
		if (ctype_digit(trim($spec))) {
			return $now->modify(sprintf('-%d days', (int) trim($spec)));
		}

		throw new \InvalidArgumentException('Duration must look like "90d", "24h", or an integer number of days.');
	}
}
