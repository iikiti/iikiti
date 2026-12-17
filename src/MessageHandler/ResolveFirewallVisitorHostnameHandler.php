<?php

declare(strict_types=1);

namespace iikiti\CMS\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\FirewallVisitor;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Message\ResolveFirewallVisitorHostnameMessage;
use iikiti\CMS\Repository\FirewallVisitorRepository;
use iikiti\CMS\Security\Firewall\Bot\DnsLookupInterface;
use iikiti\CMS\Security\Firewall\Dos\FirewallAutoBanManager;
use iikiti\CMS\Security\Firewall\Event\FirewallHostnameResolvedEvent;
use iikiti\CMS\Security\Firewall\Ip\IpCidrNormalizer;
use iikiti\CMS\Security\Firewall\Policy\FirewallProtectionPolicyResolverInterface;
use iikiti\CMS\Security\Firewall\Visitor\FirewallVisitorTracker;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Resolves reverse-DNS (PTR) hostnames for firewall visitors in the background,
 * updates `firewall_visitors` + PTR cache, dispatches `iikiti.firewall.hostname_resolved`,
 * and applies any ban or strike requests emitted by listeners.
 */
#[AsMessageHandler]
final readonly class ResolveFirewallVisitorHostnameHandler
{
	public function __construct(
		private DnsLookupInterface $dns,
		private FirewallVisitorRepository $visitors,
		private FirewallVisitorTracker $tracker,
		private EventDispatcherInterface $eventDispatcher,
		private FirewallAutoBanManager $autoBans,
		private FirewallProtectionPolicyResolverInterface $policyResolver,
		private EntityManagerInterface $entityManager,
		private LoggerInterface $logger,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	public function __invoke(ResolveFirewallVisitorHostnameMessage $message): void
	{
		$ip = IpCidrNormalizer::normalizeIp($message->ipAddress);
		if (null === $ip) {
			return;
		}

		$resolvedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$hostname = null;
		$forwardConfirmed = false;
		$status = FirewallVisitor::STATUS_UNRESOLVED;

		if (FirewallVisitorTracker::isPublicIp($ip)) {
			try {
				$rawHostname = $this->dns->reverseLookup($ip);
				if (null !== $rawHostname && '' !== $rawHostname && strlen($rawHostname) <= 253 && false !== filter_var($rawHostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
					$hostname = strtolower(rtrim($rawHostname, '.'));
					$status = FirewallVisitor::STATUS_RESOLVED;
					$forwardIps = $this->dns->forwardLookup($hostname);
					$forwardConfirmed = in_array($ip, $forwardIps, true);
				}
			} catch (\Throwable $exception) {
				$status = FirewallVisitor::STATUS_FAILED;
				$this->logger->warning('Firewall reverse DNS lookup failed.', [
					'ip' => $ip,
					'exception' => $exception,
				]);
			}
		}

		$this->visitors->updateHostnameResolution($ip, $hostname, $forwardConfirmed, $status, $resolvedAt);
		$this->tracker->cacheHostnameResult($ip, $hostname, $forwardConfirmed, $status);

		$event = new FirewallHostnameResolvedEvent(
			clientIp: $ip,
			siteId: $message->siteId,
			hostname: $hostname,
			forwardConfirmed: $forwardConfirmed,
			status: $status,
			resolvedAt: $resolvedAt,
		);

		try {
			$this->eventDispatcher->dispatch($event, FirewallHostnameResolvedEvent::NAME);
		} catch (\Throwable $exception) {
			$this->logger->warning('A listener for iikiti.firewall.hostname_resolved failed.', [
				'ip' => $ip,
				'site_id' => $message->siteId,
				'exception' => $exception,
			]);
		}

		$this->applyListenerActions($event);
	}

	private function applyListenerActions(FirewallHostnameResolvedEvent $event): void
	{
		foreach ($event->getBanRequests() as $banReq) {
			$targetSiteId = $banReq['siteId'] ?? $event->siteId;
			$ban = $this->autoBans->ban(
				cidr: $event->clientIp,
				reasonCode: $banReq['reasonCode'],
				reasonMessage: $banReq['reasonMessage'],
				ttlSeconds: $banReq['ttlSeconds'],
				siteId: $targetSiteId,
			);
			$this->auditRecorder?->record(
				sprintf('Auto-banned %s (%s)', $ban->getCidr(), $banReq['reasonCode']),
				'firewall_auto_banned',
				'firewall_ip_ban',
				$ban->getId(),
				details: [
					'cidr' => $ban->getCidr(),
					'hostname' => $event->hostname,
					'reason_code' => $banReq['reasonCode'],
					'ttl_seconds' => $banReq['ttlSeconds'],
				],
				siteId: $targetSiteId > 0 ? $targetSiteId : null,
				actorType: 'system',
			);
		}

		$strikeRequests = $event->getStrikeRequests();
		if ([] === $strikeRequests) {
			return;
		}

		foreach ($strikeRequests as $strikeReq) {
			$targetSiteId = $strikeReq['siteId'] ?? $event->siteId;
			$site = $targetSiteId > 0 ? $this->entityManager->find(Site::class, $targetSiteId) : null;
			$policy = $this->policyResolver->resolveFor($site instanceof Site ? $site : null, true);
			$this->autoBans->recordStrike(
				clientIp: $event->clientIp,
				reasonCode: $strikeReq['reasonCode'],
				reasonMessage: $strikeReq['reasonMessage'],
				dosConfig: $policy->dos,
				siteId: $targetSiteId > 0 ? $targetSiteId : null,
				weight: $strikeReq['weight'],
			);
		}
	}
}
