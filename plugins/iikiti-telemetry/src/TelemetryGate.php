<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Memoized per-request gate controlling whether Purpose 1 (OTLP) telemetry is active.
 *
 * On the DB-free consumer role, only TELEMETRY_ENABLED is evaluated so
 * PluginActivationChecker / ApplicationRegistry are never called.
 */
final class TelemetryGate implements ResetInterface
{
	private const string PLUGIN_SLUG = 'iikiti-telemetry';

	private ?bool $active = null;

	public function __construct(
		private readonly TelemetryConfig $config,
		#[Autowire('%application_role%')]
		private readonly string $applicationRole,
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function isEnabled(): bool
	{
		if (null !== $this->active) {
			return $this->active;
		}

		if (!$this->config->enabled) {
			return $this->active = false;
		}

		if ('consumer' === $this->applicationRole) {
			return $this->active = true;
		}

		if (null === $this->activationChecker) {
			return $this->active = false;
		}

		try {
			return $this->active = $this->activationChecker->isActiveForApplication(self::PLUGIN_SLUG);
		} catch (\Throwable) {
			return $this->active = false;
		}
	}

	public function reset(): void
	{
		$this->active = null;
	}
}
