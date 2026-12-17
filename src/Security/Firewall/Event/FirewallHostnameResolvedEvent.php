<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Firewall\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched asynchronously after background reverse-DNS resolution completes for a visitor IP.
 *
 * Listeners can inspect the resolved PTR hostname (and forward-confirmed flag) and request
 * immediate bans or weighted strikes that take effect for subsequent visits.
 */
final class FirewallHostnameResolvedEvent extends Event
{
	public const string NAME = 'iikiti.firewall.hostname_resolved';

	/** @var list<array{reasonCode: string, reasonMessage: string, ttlSeconds: ?int, siteId: ?int}> */
	private array $banRequests = [];

	/** @var list<array{reasonCode: string, reasonMessage: string, weight: int, siteId: ?int}> */
	private array $strikeRequests = [];

	public function __construct(
		public readonly string $clientIp,
		public readonly int $siteId,
		public readonly ?string $hostname,
		public readonly bool $forwardConfirmed,
		public readonly string $status,
		public readonly ?\DateTimeImmutable $resolvedAt = null,
	) {
	}

	public function requestBan(
		string $reasonCode,
		string $reasonMessage,
		?int $ttlSeconds = 3600,
		?int $siteId = null,
	): void {
		$this->banRequests[] = [
			'reasonCode' => $reasonCode,
			'reasonMessage' => $reasonMessage,
			'ttlSeconds' => $ttlSeconds,
			'siteId' => $siteId,
		];
	}

	public function requestStrike(
		string $reasonCode,
		string $reasonMessage,
		int $weight = 1,
		?int $siteId = null,
	): void {
		$this->strikeRequests[] = [
			'reasonCode' => $reasonCode,
			'reasonMessage' => $reasonMessage,
			'weight' => max(1, $weight),
			'siteId' => $siteId,
		];
	}

	/** @return list<array{reasonCode: string, reasonMessage: string, ttlSeconds: ?int, siteId: ?int}> */
	public function getBanRequests(): array
	{
		return $this->banRequests;
	}

	/** @return list<array{reasonCode: string, reasonMessage: string, weight: int, siteId: ?int}> */
	public function getStrikeRequests(): array
	{
		return $this->strikeRequests;
	}
}
