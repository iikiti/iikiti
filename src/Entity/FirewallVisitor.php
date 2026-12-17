<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\FirewallVisitorRepository;

/**
 * Aggregated operational record of a visitor IP address observed by the request firewall.
 *
 * Standalone by design (see docs/database-objects.md): high-volume operational telemetry
 * keyed by (site_id, ip_address) with its own retention pruning lifecycle, not editable CMS content.
 * Site 0 denotes global / site-less traffic.
 */
#[ORM\Entity(repositoryClass: FirewallVisitorRepository::class)]
#[ORM\Table(name: 'firewall_visitors')]
#[ORM\UniqueConstraint(name: 'uniq_firewall_visitors_site_ip', columns: ['site_id', 'ip_address'])]
#[ORM\Index(name: 'idx_firewall_visitors_site_last_seen', columns: ['site_id', 'last_seen_at'])]
#[ORM\Index(name: 'idx_firewall_visitors_hostname', columns: ['hostname'])]
#[ORM\Index(name: 'idx_firewall_visitors_status_resolved', columns: ['hostname_status', 'hostname_resolved_at'])]
class FirewallVisitor
{
	public const string STATUS_PENDING = 'pending';
	public const string STATUS_RESOLVED = 'resolved';
	public const string STATUS_UNRESOLVED = 'unresolved';
	public const string STATUS_FAILED = 'failed';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT, options: ['unsigned' => true, 'default' => 0])]
	private int|string $siteId = 0;

	#[ORM\Column(name: 'ip_address', type: Types::STRING, length: 45)]
	private string $ipAddress;

	/** @var list<string>|null */
	#[ORM\Column(name: 'ip_chain', type: Types::JSON, nullable: true)]
	private ?array $ipChain = null;

	#[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
	private ?string $hostname = null;

	#[ORM\Column(name: 'hostname_status', type: Types::STRING, length: 16, options: ['default' => self::STATUS_PENDING])]
	private string $hostnameStatus = self::STATUS_PENDING;

	#[ORM\Column(name: 'hostname_verified', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $hostnameVerified = false;

	#[ORM\Column(name: 'hostname_resolved_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $hostnameResolvedAt = null;

	#[ORM\Column(name: 'first_seen_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $firstSeenAt;

	#[ORM\Column(name: 'last_seen_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $lastSeenAt;

	#[ORM\Column(name: 'hit_count', type: Types::BIGINT, options: ['unsigned' => true, 'default' => 1])]
	private int|string $hitCount = 1;

	#[ORM\Column(name: 'last_path', type: Types::STRING, length: 512, nullable: true)]
	private ?string $lastPath = null;

	#[ORM\Column(name: 'last_method', type: Types::STRING, length: 16, nullable: true)]
	private ?string $lastMethod = null;

	#[ORM\Column(name: 'last_action', type: Types::STRING, length: 16, options: ['default' => 'allow'])]
	private string $lastAction = 'allow';

	public function __construct()
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->firstSeenAt = $now;
		$this->lastSeenAt = $now;
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getSiteId(): int|string
	{
		return $this->siteId;
	}

	public function setSiteId(int|string $siteId): void
	{
		$this->siteId = $siteId;
	}

	public function getIpAddress(): string
	{
		return $this->ipAddress;
	}

	public function setIpAddress(string $ipAddress): void
	{
		$this->ipAddress = $ipAddress;
	}

	/** @return list<string>|null */
	public function getIpChain(): ?array
	{
		return $this->ipChain;
	}

	/** @param list<string>|null $ipChain */
	public function setIpChain(?array $ipChain): void
	{
		$this->ipChain = $ipChain;
	}

	public function getHostname(): ?string
	{
		return $this->hostname;
	}

	public function setHostname(?string $hostname): void
	{
		$this->hostname = $hostname;
	}

	public function getHostnameStatus(): string
	{
		return $this->hostnameStatus;
	}

	public function setHostnameStatus(string $hostnameStatus): void
	{
		$this->hostnameStatus = $hostnameStatus;
	}

	public function isHostnameVerified(): bool
	{
		return $this->hostnameVerified;
	}

	public function setHostnameVerified(bool $hostnameVerified): void
	{
		$this->hostnameVerified = $hostnameVerified;
	}

	public function getHostnameResolvedAt(): ?\DateTimeImmutable
	{
		return $this->hostnameResolvedAt;
	}

	public function setHostnameResolvedAt(?\DateTimeImmutable $hostnameResolvedAt): void
	{
		$this->hostnameResolvedAt = $hostnameResolvedAt;
	}

	public function getFirstSeenAt(): \DateTimeImmutable
	{
		return $this->firstSeenAt;
	}

	public function setFirstSeenAt(\DateTimeImmutable $firstSeenAt): void
	{
		$this->firstSeenAt = $firstSeenAt;
	}

	public function getLastSeenAt(): \DateTimeImmutable
	{
		return $this->lastSeenAt;
	}

	public function setLastSeenAt(\DateTimeImmutable $lastSeenAt): void
	{
		$this->lastSeenAt = $lastSeenAt;
	}

	public function getHitCount(): int
	{
		return (int) $this->hitCount;
	}

	public function setHitCount(int $hitCount): void
	{
		$this->hitCount = max(1, $hitCount);
	}

	public function getLastPath(): ?string
	{
		return $this->lastPath;
	}

	public function setLastPath(?string $lastPath): void
	{
		$this->lastPath = $lastPath;
	}

	public function getLastMethod(): ?string
	{
		return $this->lastMethod;
	}

	public function setLastMethod(?string $lastMethod): void
	{
		$this->lastMethod = $lastMethod;
	}

	public function getLastAction(): string
	{
		return $this->lastAction;
	}

	public function setLastAction(string $lastAction): void
	{
		$this->lastAction = $lastAction;
	}
}
