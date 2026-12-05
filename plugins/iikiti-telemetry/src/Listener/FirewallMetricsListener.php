<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Listener;

use iikiti\CMS\Security\Firewall\FirewallAction;
use iikiti\CMS\Security\Firewall\FirewallSecurityEvent;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\TelemetryGate;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Records bounded WAF evaluation outcomes (pass, report, deny) and reason enums.
 */
final readonly class FirewallMetricsListener
{
	public function __construct(
		private TelemetryGate $gate,
		private Instruments $instruments,
		private TelemetryConfig $config,
	) {
	}

	#[AsEventListener(event: FirewallSecurityEvent::NAME)]
	public function onFirewallSecurityEvent(FirewallSecurityEvent $event): void
	{
		if (!$this->gate->isEnabled()) {
			return;
		}

		if (FirewallAction::Deny === $event->action) {
			$result = 'deny';
		} elseif ([] === $event->findings) {
			$result = 'pass';
		} else {
			$result = 'report';
		}

		$attrs = [
			'iikiti.firewall.result' => $result,
			'iikiti.firewall.reason' => null !== $event->reason ? $event->reason->value : 'none',
		];

		if ($this->config->siteAttributeEnabled) {
			$siteId = $event->requestSummary['siteId'] ?? null;
			if (null !== $siteId) {
				$attrs['iikiti.site_id'] = (string) $siteId;
			}
		}

		$this->instruments->firewallEvaluations()->add(1, $attrs);
	}
}
