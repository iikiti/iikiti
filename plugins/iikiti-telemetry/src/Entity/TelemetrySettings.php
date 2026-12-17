<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Plugin\PluginManifest;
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

	#[ORM\Column(name: 'telemetry_query_enabled', type: Types::BOOLEAN, nullable: true)]
	private ?bool $queryTelemetryEnabled = false;

	#[ORM\Column(name: 'telemetry_plugin_sharing_enabled', type: Types::BOOLEAN, nullable: true)]
	private ?bool $pluginTelemetrySharingEnabled = true;

	/** @var list<string>|null */
	#[ORM\Column(name: 'telemetry_opted_out_plugins', type: Types::JSON, nullable: true)]
	private ?array $optedOutPlugins = [];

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

	public function isQueryTelemetryEnabled(): bool
	{
		return true === $this->queryTelemetryEnabled;
	}

	public function setQueryTelemetryEnabled(bool $enabled): static
	{
		$this->queryTelemetryEnabled = $enabled;

		return $this;
	}

	public function isPluginTelemetrySharingEnabled(): bool
	{
		return false !== $this->pluginTelemetrySharingEnabled;
	}

	public function setPluginTelemetrySharingEnabled(bool $enabled): static
	{
		$this->pluginTelemetrySharingEnabled = $enabled;

		return $this;
	}

	/** @return list<string> */
	public function getOptedOutPlugins(): array
	{
		if (!is_array($this->optedOutPlugins)) {
			return [];
		}

		$clean = [];
		foreach ($this->optedOutPlugins as $slug) {
			if (is_string($slug) && 1 === preg_match(PluginManifest::SLUG_PATTERN, $slug)) {
				$clean[$slug] = true;
			}
		}
		$list = array_keys($clean);
		sort($list);

		return $list;
	}

	/** @param list<string> $slugs */
	public function setOptedOutPlugins(array $slugs): static
	{
		$clean = [];
		foreach ($slugs as $slug) {
			$normalized = strtolower(trim($slug));
			if ('' === $normalized) {
				continue;
			}
			if (1 !== preg_match(PluginManifest::SLUG_PATTERN, $normalized)) {
				throw new \InvalidArgumentException(sprintf('Invalid plugin slug "%s" in opted_out_plugins.', $slug));
			}
			$clean[$normalized] = true;
		}

		$list = array_keys($clean);
		sort($list);
		$this->optedOutPlugins = $list;

		return $this;
	}
}
