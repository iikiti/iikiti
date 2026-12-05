<?php

declare(strict_types=1);

namespace iikiti\CMS\Audit;

/**
 * Immutable filter DTO shared by {@see \iikiti\CMS\State\Provider\AuditLogProvider}
 * and {@see AuditLogExporter}.
 */
final readonly class AuditLogFilter
{
	public function __construct(
		public ?\DateTimeImmutable $from = null,
		public ?\DateTimeImmutable $to = null,
		public ?string $actorType = null,
		public ?string $action = null,
		public ?string $objectType = null,
		public ?int $objectId = null,
		public ?int $actorId = null,
		public ?string $ipAddress = null,
		public ?string $search = null,
		public ?int $siteId = null,
		public bool $includeSubEvents = true,
	) {
	}

	/**
	 * @param array<string, mixed> $params
	 */
	public static function fromArray(array $params, ?int $enforcedSiteId = null): self
	{
		$from = self::parseDate($params['from'] ?? null);
		$to = self::parseDate($params['to'] ?? null);

		$siteId = null !== $enforcedSiteId ?
			$enforcedSiteId :
			(isset($params['siteId']) && is_numeric($params['siteId']) ? (int) $params['siteId'] : null);

		return new self(
			from: $from,
			to: $to,
			actorType: self::cleanString($params['actorType'] ?? null),
			action: self::cleanString($params['action'] ?? null),
			objectType: self::cleanString($params['objectType'] ?? null),
			objectId: isset($params['objectId']) && is_numeric($params['objectId']) ? (int) $params['objectId'] : null,
			actorId: isset($params['actorId']) && is_numeric($params['actorId']) ? (int) $params['actorId'] : null,
			ipAddress: self::cleanString($params['ipAddress'] ?? null),
			search: self::cleanString($params['search'] ?? null),
			siteId: $siteId,
			includeSubEvents: !isset($params['includeSubEvents']) || false !== filter_var($params['includeSubEvents'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return array_filter([
			'from' => $this->from?->format(\DateTimeInterface::ATOM),
			'to' => $this->to?->format(\DateTimeInterface::ATOM),
			'actorType' => $this->actorType,
			'action' => $this->action,
			'objectType' => $this->objectType,
			'objectId' => $this->objectId,
			'actorId' => $this->actorId,
			'ipAddress' => $this->ipAddress,
			'search' => $this->search,
			'siteId' => $this->siteId,
			'includeSubEvents' => $this->includeSubEvents,
		], static fn (mixed $v): bool => null !== $v);
	}

	private static function parseDate(mixed $value): ?\DateTimeImmutable
	{
		if (!\is_string($value) || '' === trim($value)) {
			return null;
		}
		try {
			return new \DateTimeImmutable(trim($value));
		} catch (\Throwable) {
			throw new \InvalidArgumentException(sprintf('Invalid ISO-8601 datetime "%s".', $value));
		}
	}

	private static function cleanString(mixed $value): ?string
	{
		if (!\is_string($value)) {
			return null;
		}
		$trimmed = trim($value);

		return '' !== $trimmed ? $trimmed : null;
	}
}
