<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Forms\Integration\FormIntegrationProviderInterface;
use iikiti\CMS\OutboundRegistry\OutboundChannelRegistrar;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Comments\CommentsBundle;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(CommentsBundle::PLUGIN_SLUG)]
#[IsGranted('ROLE_USER')]
#[Route('/api/admin/plugins/iikiti-comments/outbound')]
final class CommentDeliveryAdminController extends AppController
{
	/** @var list<FormIntegrationProviderInterface> */
	private readonly array $integrationProviders;

	/**
	 * @param iterable<FormIntegrationProviderInterface> $integrationProviders
	 */
	public function __construct(
		private readonly SiteRegistry $siteRegistry,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly AuditRecorder $auditRecorder,
		private readonly OutboundChannelRegistrar $outboundRegistrar,
		#[AutowireIterator('iikiti.forms.integration_provider')]
		iterable $integrationProviders,
	) {
		$providers = [];
		foreach ($integrationProviders as $provider) {
			$providers[] = $provider;
		}
		$this->integrationProviders = $providers;
	}

	#[Route('/notifications', name: 'api_admin_comments_notifications_list', methods: ['GET'])]
	public function listNotifications(): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canConfigure($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		$table = $this->tableNames->resolve('comment_notification_rules');
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT * FROM %s WHERE site_id = :siteId ORDER BY id DESC', $table),
			['siteId' => (int) $site->getId()],
		);

		return $this->json(['items' => $rows]);
	}

	#[Route('/notifications', name: 'api_admin_comments_notifications_create', methods: ['POST'])]
	public function createNotification(Request $request): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canConfigure($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$siteId = (int) $site->getId();
		$name = trim((string) ($data['name'] ?? 'Comment Notification'));
		$enabled = (bool) ($data['enabled'] ?? true);
		$recipientMode = in_array($data['recipientMode'] ?? 'custom_emails', ['target_author', 'parent_author', 'custom_emails'], true) ?
			(string) $data['recipientMode'] :
			'custom_emails';
		$defaultTriggers = 'parent_author' === $recipientMode ? ['comment.reply_created'] : ['comment.pending'];
		$triggerEvents = is_array($data['triggerEvents'] ?? null) && [] !== $data['triggerEvents'] ?
			array_values($data['triggerEvents']) :
			$defaultTriggers;
		$recipientEmails = is_array($data['recipientEmails'] ?? null) ? array_values($data['recipientEmails']) : [];
		$subjectTemplate = trim((string) ($data['subjectTemplate'] ?? 'New comment on {{ target_type }} #{{ target_id }}'));
		$bodyTemplate = (string) ($data['bodyTemplate'] ?? "Author: {{ author_name }}\nStatus: {{ status }}\n\n{{ body_text }}");
		$objectTypes = is_array($data['objectTypes'] ?? null) ? array_values($data['objectTypes']) : [];

		$table = $this->tableNames->resolve('comment_notification_rules');
		$id = (int) $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (site_id, name, enabled, trigger_events, recipient_mode, recipient_emails, subject_template, body_template, object_types) VALUES (:siteId, :name, :enabled, :triggerEvents, :recipientMode, :recipientEmails, :subjectTemplate, :bodyTemplate, :objectTypes) RETURNING id',
				$table,
			),
			[
				'siteId' => $siteId,
				'name' => mb_substr($name, 0, 160),
				'enabled' => $enabled,
				'triggerEvents' => json_encode($triggerEvents, JSON_THROW_ON_ERROR),
				'recipientMode' => $recipientMode,
				'recipientEmails' => json_encode($recipientEmails, JSON_THROW_ON_ERROR),
				'subjectTemplate' => mb_substr($subjectTemplate, 0, 255),
				'bodyTemplate' => $bodyTemplate,
				'objectTypes' => json_encode($objectTypes, JSON_THROW_ON_ERROR),
			],
			[
				'enabled' => ParameterType::BOOLEAN,
			],
		);

		$this->auditRecorder->recordTableAction(
			tableName: 'comment_notification_rules',
			action: 'comment_notif_rule_saved',
			summary: sprintf('Created comment notification rule "%s"', $name),
			recordId: $id,
			afterState: ['name' => $name, 'enabled' => $enabled, 'recipient_mode' => $recipientMode],
			siteId: $siteId,
		);
		$this->outboundRegistrar->syncAllProviders($siteId);

		return $this->json(['ok' => true, 'id' => $id], 201);
	}

	#[Route('/notifications/{id<\d+>}', name: 'api_admin_comments_notifications_delete', methods: ['DELETE'])]
	public function deleteNotification(int $id): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canConfigure($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		$siteId = (int) $site->getId();
		$table = $this->tableNames->resolve('comment_notification_rules');
		$deleted = $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE id = :id AND site_id = :siteId', $table),
			['id' => $id, 'siteId' => $siteId],
		);
		if (0 === $deleted) {
			return $this->json(['error' => 'Notification rule not found.'], 404);
		}

		$this->auditRecorder->recordTableAction(
			tableName: 'comment_notification_rules',
			action: 'comment_notif_rule_deleted',
			summary: sprintf('Deleted comment notification rule #%d', $id),
			recordId: $id,
			siteId: $siteId,
		);
		$this->outboundRegistrar->syncAllProviders($siteId);

		return $this->json(['ok' => true]);
	}

	#[Route('/integrations', name: 'api_admin_comments_integrations_list', methods: ['GET'])]
	public function listIntegrations(): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canConfigure($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		$table = $this->tableNames->resolve('comment_integration_rules');
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, name, provider_key, enabled, trigger_events, object_types, field_mapping, created_at, updated_at, (config_json IS NOT NULL AND config_json::text <> \'{}\') AS has_config FROM %s WHERE site_id = :siteId ORDER BY id DESC', $table),
			['siteId' => (int) $site->getId()],
		);

		$providers = array_map(
			static fn (FormIntegrationProviderInterface $p): array => [
				'key' => $p->getKey(),
				'label' => $p->getLabel(),
			],
			$this->integrationProviders,
		);

		return $this->json([
			'items' => $rows,
			'providers' => $providers,
		]);
	}

	#[Route('/integrations', name: 'api_admin_comments_integrations_create', methods: ['POST'])]
	public function createIntegration(Request $request): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canConfigure($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$siteId = (int) $site->getId();
		$name = trim((string) ($data['name'] ?? 'Comment Integration'));
		$providerKey = trim((string) ($data['providerKey'] ?? ''));
		$registeredKeys = array_map(static fn (FormIntegrationProviderInterface $p): string => $p->getKey(), $this->integrationProviders);
		if ('' === $providerKey || !in_array($providerKey, $registeredKeys, true)) {
			return $this->json(['error' => 'Invalid or unregistered integration providerKey.'], 422);
		}

		$enabled = (bool) ($data['enabled'] ?? true);
		$triggerEvents = is_array($data['triggerEvents'] ?? null) ? array_values($data['triggerEvents']) : ['comment.approved'];
		$objectTypes = is_array($data['objectTypes'] ?? null) ? array_values($data['objectTypes']) : [];
		$configJson = is_array($data['config'] ?? null) ? $data['config'] : [];
		$fieldMapping = is_array($data['fieldMapping'] ?? null) ? $data['fieldMapping'] : [];

		$table = $this->tableNames->resolve('comment_integration_rules');
		$id = (int) $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (site_id, name, provider_key, enabled, trigger_events, object_types, config_json, field_mapping) VALUES (:siteId, :name, :providerKey, :enabled, :triggerEvents, :objectTypes, :configJson, :fieldMapping) RETURNING id',
				$table,
			),
			[
				'siteId' => $siteId,
				'name' => mb_substr($name, 0, 160),
				'providerKey' => mb_substr($providerKey, 0, 64),
				'enabled' => $enabled,
				'triggerEvents' => json_encode($triggerEvents, JSON_THROW_ON_ERROR),
				'objectTypes' => json_encode($objectTypes, JSON_THROW_ON_ERROR),
				'configJson' => json_encode($configJson, JSON_THROW_ON_ERROR),
				'fieldMapping' => json_encode($fieldMapping, JSON_THROW_ON_ERROR),
			],
			[
				'enabled' => ParameterType::BOOLEAN,
			],
		);

		$this->auditRecorder->recordTableAction(
			tableName: 'comment_integration_rules',
			action: 'comment_integ_rule_saved',
			summary: sprintf('Created comment integration rule "%s" (%s)', $name, $providerKey),
			recordId: $id,
			afterState: ['name' => $name, 'provider_key' => $providerKey, 'enabled' => $enabled],
			siteId: $siteId,
		);
		$this->outboundRegistrar->syncAllProviders($siteId);

		return $this->json(['ok' => true, 'id' => $id], 201);
	}

	#[Route('/integrations/{id<\d+>}', name: 'api_admin_comments_integrations_delete', methods: ['DELETE'])]
	public function deleteIntegration(int $id): JsonResponse
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site || !$this->canConfigure($site)) {
			return $this->json(['error' => 'Access denied.'], 403);
		}

		$siteId = (int) $site->getId();
		$table = $this->tableNames->resolve('comment_integration_rules');
		$deleted = $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE id = :id AND site_id = :siteId', $table),
			['id' => $id, 'siteId' => $siteId],
		);
		if (0 === $deleted) {
			return $this->json(['error' => 'Integration rule not found.'], 404);
		}

		$this->auditRecorder->recordTableAction(
			tableName: 'comment_integration_rules',
			action: 'comment_integ_rule_deleted',
			summary: sprintf('Deleted comment integration rule #%d', $id),
			recordId: $id,
			siteId: $siteId,
		);
		$this->outboundRegistrar->syncAllProviders($siteId);

		return $this->json(['ok' => true]);
	}

	private function canConfigure(Site $site): bool
	{
		$user = $this->getUser();

		return $user instanceof User && $this->siteAccessPolicy->canManageSite($user, $site, [
			'ROLE_SITE_MANAGER',
			'ROLE_ADMIN',
			'ROLE_SYSTEM',
		]);
	}
}
