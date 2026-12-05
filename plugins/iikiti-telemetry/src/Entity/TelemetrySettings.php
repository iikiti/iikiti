<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\Telemetry\Repository\TelemetrySettingsRepository;

/**
 * Global (site_id = 0) settings for opt-in anonymous iikiti telemetry.
 */
#[ORM\Entity(repositoryClass: TelemetrySettingsRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('telemetrysettings')]
class TelemetrySettings extends DbObject
{
	public const SITE_SPECIFIC = false;

	public const string CADENCE_DAILY = 'daily';
	public const string CADENCE_WEEKLY = 'weekly';

	/** @var list<string> */
	public const array VALID_CADENCES = [
		self::CADENCE_DAILY,
		self::CADENCE_WEEKLY,
	];

	#[ORM\Column(name: 'telemetry_install_id', type: Types::STRING, length: 36, nullable: true)]
	private ?string $installId = null;

	#[ORM\Column(name: 'telemetry_anon_enabled', type: Types::BOOLEAN, nullable: true)]
	private ?bool $anonymousReportEnabled = false;

	#[ORM\Column(name: 'telemetry_report_cadence', type: Types::STRING, length: 16, nullable: true)]
	private ?string $reportCadence = self::CADENCE_DAILY;

	#[ORM\Column(name: 'telemetry_last_attempt_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastReportAttemptAt = null;

	#[ORM\Column(name: 'telemetry_last_succeeded_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastReportSucceededAt = null;

	public function getInstallId(): ?string
	{
		return $this->installId;
	}

	public function setInstallId(?string $installId): static
	{
		$this->installId = $installId;

		return $this;
	}

	public function isAnonymousReportEnabled(): bool
	{
		return true === $this->anonymousReportEnabled;
	}

	public function setAnonymousReportEnabled(bool $enabled): static
	{
		$this->anonymousReportEnabled = $enabled;

		return $this;
	}

	public function getReportCadence(): string
	{
		return in_array($this->reportCadence, self::VALID_CADENCES, true) ?
			$this->reportCadence :
			self::CADENCE_DAILY;
	}

	public function setReportCadence(string $cadence): static
	{
		if (!in_array($cadence, self::VALID_CADENCES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid telemetry report cadence "%s".', $cadence));
		}
		$this->reportCadence = $cadence;

		return $this;
	}

	public function getLastReportAttemptAt(): ?\DateTimeImmutable
	{
		return $this->lastReportAttemptAt;
	}

	public function setLastReportAttemptAt(?\DateTimeImmutable $at): static
	{
		$this->lastReportAttemptAt = $at;

		return $this;
	}

	public function getLastReportSucceededAt(): ?\DateTimeImmutable
	{
		return $this->lastReportSucceededAt;
	}

	public function setLastReportSucceededAt(?\DateTimeImmutable $at): static
	{
		$this->lastReportSucceededAt = $at;

		return $this;
	}
}
