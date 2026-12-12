<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Notification;

final readonly class WorkflowAlertRecipientTarget
{
	public const string TYPE_USER = 'user';
	public const string TYPE_ROLE = 'role';
	public const string TYPE_GROUP = 'group';

	public function __construct(
		public string $type,
		public int|string $value,
	) {
		if (!in_array($type, [self::TYPE_USER, self::TYPE_ROLE, self::TYPE_GROUP], true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported workflow alert recipient target type "%s".', $type));
		}
		if (self::TYPE_USER === $type || self::TYPE_GROUP === $type) {
			if (!is_int($value) && !ctype_digit($value)) {
				throw new \InvalidArgumentException(sprintf('Workflow alert target "%s" requires a positive integer ID.', $type));
			}
		} elseif ('' === trim((string) $value)) {
			throw new \InvalidArgumentException('Workflow alert role target requires a non-empty role key.');
		}
	}

	public static function user(int $userId): self
	{
		return new self(self::TYPE_USER, $userId);
	}

	public static function role(string $roleKey): self
	{
		return new self(self::TYPE_ROLE, $roleKey);
	}

	public static function group(int|string $groupId): self
	{
		return new self(self::TYPE_GROUP, (string) $groupId);
	}
}
