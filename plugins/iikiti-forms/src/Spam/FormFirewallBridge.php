<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

use iikiti\CMS\Security\Firewall\Dos\FirewallAutoBanManager;
use iikiti\CMS\Security\Firewall\Dos\FirewallSiteDosConfigResolver;
use iikiti\CMS\Security\Firewall\FirewallAction;
use iikiti\CMS\Security\Firewall\FirewallSecurityEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Feeds form spam/abuse signals (honeypot, rate-limit, CAPTCHA failure, token tamper)
 * into iikiti's Security Firewall auto-ban manager and security event stream.
 */
final readonly class FormFirewallBridge
{
	public function __construct(
		private FirewallAutoBanManager $autoBanManager,
		private FirewallSiteDosConfigResolver $dosConfigResolver,
		private EventDispatcherInterface $eventDispatcher,
		private ?LoggerInterface $logger = null,
	) {
	}

	public function recordSpamStrike(
		int $siteId,
		string $clientIp,
		string $reasonCode,
		string $reasonMessage,
		int $weight,
		Request $request,
		string $formSlug,
	): void {
		if ($weight <= 0 || '' === trim($clientIp)) {
			return;
		}

		try {
			$dosConfig = $this->dosConfigResolver->resolveForSite($siteId);
			$this->autoBanManager->recordStrike(
				clientIp: $clientIp,
				reasonCode: 'forms:'.$reasonCode,
				reasonMessage: $reasonMessage,
				dosConfig: $dosConfig,
				siteId: $siteId,
				weight: $weight,
			);

			$this->eventDispatcher->dispatch(
				new FirewallSecurityEvent(
					findings: [],
					action: FirewallAction::Deny,
					requestSummary: [
						'method' => $request->getMethod(),
						'path' => $request->getPathInfo(),
						'siteId' => $siteId,
						'clientIp' => $clientIp,
					],
					stageMetadata: [
						'source' => 'iikiti-forms',
						'formSlug' => $formSlug,
						'reasonCode' => $reasonCode,
						'strikeWeight' => $weight,
					],
				),
				FirewallSecurityEvent::NAME,
			);
		} catch (\Throwable $exception) {
			$this->logger?->warning('Failed to record form spam strike in Security Firewall.', [
				'siteId' => $siteId,
				'reasonCode' => $reasonCode,
				'error' => $exception->getMessage(),
			]);
		}
	}
}
