<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Forms\Message\DispatchFormIntegration;
use iikiti\Extension\Forms\Message\SendFormNotification;
use iikiti\Extension\Forms\Service\DeliveryCooldownPolicy;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('iikiti-forms')]
#[Route('/api/admin/plugins/iikiti-forms/submissions/{submissionId}/deliveries', requirements: ['submissionId' => '\d+'])]
#[IsGranted('ROLE_EDITOR')]
final class FormDeliveryAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly DeliveryCooldownPolicy $cooldownPolicy,
		private readonly MessageBusInterface $messageBus,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly AuditRecorder $audit,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_admin_forms_deliveries_list', methods: ['GET'])]
	public function list(int $submissionId): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess(['ROLE_EDITOR', 'ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$notifications = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, rule_id, kind, recipient_email, subject, status, attempts, last_error, cooldown_until, sent_at, permanently_failed_at, created_at FROM %s WHERE site_id = :siteId AND submission_id = :subId ORDER BY id DESC', $this->tableNames->resolve('form_notification_deliveries')),
			['siteId' => $siteId, 'subId' => $submissionId],
		);
		$integrations = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, rule_id, provider_key, status, status_code, attempts, last_error, cooldown_until, delivered_at, permanently_failed_at, created_at FROM %s WHERE site_id = :siteId AND submission_id = :subId ORDER BY id DESC', $this->tableNames->resolve('form_integration_deliveries')),
			['siteId' => $siteId, 'subId' => $submissionId],
		);

		return $this->json(['notifications' => $notifications, 'integrations' => $integrations]);
	}

	#[Route('/{channel}/{deliveryId}/resend', name: 'api_admin_forms_deliveries_resend', methods: ['POST'], requirements: ['channel' => 'notifications|integrations', 'deliveryId' => '\d+'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function resend(int $submissionId, string $channel, int $deliveryId): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess(['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$table = $this->tableNames->resolve('notifications' === $channel ? 'form_notification_deliveries' : 'form_integration_deliveries');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT id, status, attempts, cooldown_until, payload_snapshot FROM %s WHERE id = :id AND site_id = :siteId AND submission_id = :subId LIMIT 1', $table),
			['id' => $deliveryId, 'siteId' => $siteId, 'subId' => $submissionId],
		);
		if (false === $row) {
			return $this->json(['error' => 'Delivery record not found.'], Response::HTTP_NOT_FOUND);
		}

		$cooldownUntil = is_string($row['cooldown_until'] ?? null) ? new \DateTimeImmutable($row['cooldown_until']) : null;
		$remaining = $this->cooldownPolicy->remainingCooldownSeconds($cooldownUntil);
		if ($remaining > 0) {
			$res = $this->json(['error' => sprintf('Delivery is in cooldown. Try again in %d second(s).', $remaining), 'retryAfter' => $remaining], Response::HTTP_TOO_MANY_REQUESTS);
			$res->headers->set('Retry-After', (string) $remaining);

			return $res;
		}

		$snapshot = is_string($row['payload_snapshot'] ?? null) ? json_decode($row['payload_snapshot'], true) : $row['payload_snapshot'];
		if (!is_array($snapshot) || [] === $snapshot) {
			return $this->json(['error' => 'Delivery payload snapshot is unavailable for resend.'], Response::HTTP_CONFLICT);
		}

		$wasPermanentlyFailed = 'permanently_failed' === ($row['status'] ?? null);
		$nextDelay = $this->cooldownPolicy->nextDelaySeconds($wasPermanentlyFailed ? 1 : max(1, (int) $row['attempts'])) ?? DeliveryCooldownPolicy::SCHEDULE_SECONDS[0];
		$nextCooldown = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d seconds', $nextDelay));

		$this->connection->executeStatement(
			sprintf(
				"UPDATE %s SET status = 'queued', cooldown_until = :cd, last_manual_resend_at = NOW(), permanently_failed_at = NULL, attempts = CASE WHEN :resetAttempts THEN 0 ELSE attempts END WHERE id = :id",
				$table,
			),
			[
				'cd' => $nextCooldown->format('Y-m-d H:i:sP'),
				'resetAttempts' => $wasPermanentlyFailed ? 'true' : 'false',
				'id' => $deliveryId,
			],
		);

		if ('notifications' === $channel) {
			$this->messageBus->dispatch(new SendFormNotification(
				deliveryId: $deliveryId,
				siteId: $siteId,
				formId: (int) ($snapshot['formId'] ?? 0),
				formSlug: (string) ($snapshot['formSlug'] ?? ''),
				formTitle: (string) ($snapshot['formTitle'] ?? ''),
				submissionId: $submissionId,
				recipientEmail: (string) ($snapshot['recipientEmail'] ?? ''),
				subject: (string) ($snapshot['subject'] ?? 'Form Submission'),
				format: (string) ($snapshot['format'] ?? 'both'),
				htmlBody: is_string($snapshot['htmlBody'] ?? null) ? $snapshot['htmlBody'] : null,
				textBody: is_string($snapshot['textBody'] ?? null) ? $snapshot['textBody'] : null,
				replyTo: is_string($snapshot['replyTo'] ?? null) ? $snapshot['replyTo'] : null,
				payload: is_array($snapshot['payload'] ?? null) ? $snapshot['payload'] : [],
			));
		} else {
			$this->messageBus->dispatch(new DispatchFormIntegration(
				deliveryId: $deliveryId,
				siteId: $siteId,
				formId: (int) ($snapshot['formId'] ?? 0),
				formSlug: (string) ($snapshot['formSlug'] ?? ''),
				submissionId: $submissionId,
				providerKey: (string) ($snapshot['providerKey'] ?? ''),
				triggerEvent: (string) ($snapshot['triggerEvent'] ?? 'submitted'),
				payload: is_array($snapshot['payload'] ?? null) ? $snapshot['payload'] : [],
				config: is_array($snapshot['config'] ?? null) ? $snapshot['config'] : [],
				fieldMapping: is_array($snapshot['fieldMapping'] ?? null) ? $snapshot['fieldMapping'] : [],
				connectedAccountId: is_numeric($snapshot['connectedAccountId'] ?? null) ? (int) $snapshot['connectedAccountId'] : null,
			));
		}

		$action = 'notifications' === $channel ? 'form_notification_resent' : 'form_integration_resent';
		$this->audit->record(sprintf('Manually resent %s delivery #%d for submission #%d', $channel, $deliveryId, $submissionId), $action, $table, $deliveryId, siteId: $siteId);

		return $this->json(['queued' => true, 'deliveryId' => $deliveryId, 'cooldownUntil' => $nextCooldown->format(\DateTimeInterface::ATOM)]);
	}

	/**
	 * @param list<string> $allowedRoles
	 */
	private function requireCurrentSiteAccess(array $allowedRoles): ?JsonResponse
	{
		$user = $this->getUser();
		$site = SiteRegistry::getCurrent();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, $allowedRoles)) {
			return $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}
}
