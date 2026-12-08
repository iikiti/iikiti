<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Entity\FormSubmission;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Service\FormConditionEvaluator;
use iikiti\Extension\Forms\Service\FormConfirmationResolver;
use iikiti\Extension\Forms\Service\FormPayloadValidator;
use iikiti\Extension\Forms\Service\FormRevisionService;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Dedicated Admin API for importing/exporting forms (with fields, confirmations,
 * notifications, webhooks), submission entries, and secret-safe integration settings.
 */
#[AsController]
#[RequiresPlugin('iikiti-forms')]
#[Route('/api/admin/plugins/iikiti-forms/transfer')]
#[IsGranted('ROLE_SITE_MANAGER')]
final class FormTransferAdminController extends AppController
{
	private const MAX_IMPORT_BYTES = 5_242_880; // 5 MiB
	private const MAX_SUBMISSION_IMPORT_ROWS = 5000;

	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly Connection $connection,
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly FormDefinitionRepository $forms,
		private readonly FormPayloadValidator $validator,
		private readonly FormConfirmationResolver $confirmationResolver,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly AuditRecorder $audit,
		private readonly ?FormConditionEvaluator $conditionEvaluator = null,
		private readonly ?FormRevisionService $revisionService = null,
		private readonly ?PresenceStore $presenceStore = null,
		private readonly ?MfaAuthenticationGate $mfaGate = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/export-forms', name: 'api_admin_forms_transfer_export', methods: ['POST'])]
	public function exportForms(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$body = json_decode($request->getContent(), true);
		$formIds = is_array($body['formIds'] ?? null) ? array_values(array_filter(array_map('intval', $body['formIds']), static fn (int $id): bool => $id > 0)) : [];

		$allForms = $this->forms->findBy(['siteId' => $siteId], ['id' => 'ASC']);
		$selected = [] === $formIds ? $allForms : array_values(array_filter($allForms, static fn (FormDefinition $f): bool => in_array((int) $f->getId(), $formIds, true)));

		$exported = [];
		foreach ($selected as $form) {
			$fid = (int) $form->getId();
			$confirmations = $this->connection->fetchAllAssociative(
				sprintf('SELECT name, is_default, enabled, priority, mode, message, redirect_url, pass_query_params, conditions FROM %s WHERE form_id = :fid ORDER BY priority ASC', $this->tableNames->resolve('form_confirmations')),
				['fid' => $fid],
			);
			$notifications = $this->connection->fetchAllAssociative(
				sprintf("SELECT name, kind, enabled, trigger_events, recipients, recipient_field, reply_to_field, subject, format, template_key, html_body, text_body, blocked_fields, additional_fields, conditions FROM %s WHERE owner_form_id = :fid AND scope = 'local'", $this->tableNames->resolve('form_notification_rules')),
				['fid' => $fid],
			);
			$exported[] = [
				'form' => $form->toArray(),
				'confirmations' => $confirmations,
				'notifications' => $notifications,
			];
		}

		$this->audit->record(sprintf('Exported %d form(s) package', count($exported)), 'form_package_exported', 'form_definitions', null, siteId: $siteId);

		return $this->json([
			'schemaVersion' => 1,
			'exportedAt' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
			'forms' => $exported,
		]);
	}

	#[Route('/import-forms', name: 'api_admin_forms_transfer_import', methods: ['POST'])]
	public function importForms(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		if (strlen($request->getContent()) > self::MAX_IMPORT_BYTES) {
			return $this->json(['error' => 'Import package exceeds 5 MiB limit.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$pkg = json_decode($request->getContent(), true);
		if (!is_array($pkg) || !is_array($pkg['forms'] ?? null)) {
			return $this->json(['error' => 'Invalid forms package JSON.'], Response::HTTP_BAD_REQUEST);
		}

		$conflictMode = is_string($pkg['conflictMode'] ?? null) ? $pkg['conflictMode'] : 'skip';
		$imported = 0;
		$skipped = 0;

		foreach ($pkg['forms'] as $item) {
			if (!is_array($item) || !is_array($item['form'] ?? null)) {
				continue;
			}
			$fData = $item['form'];
			$slug = is_string($fData['slug'] ?? null) ? strtolower(trim($fData['slug'])) : '';
			$title = is_string($fData['title'] ?? null) ? trim($fData['title']) : '';
			if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]{0,119}$/', $slug) || '' === $title) {
				continue;
			}
			$existing = $this->forms->findOneBy(['siteId' => $siteId, 'slug' => $slug]);
			if ($existing instanceof FormDefinition) {
				if ('skip' === $conflictMode) {
					++$skipped;
					continue;
				}
				if ('rename' === $conflictMode) {
					$slug .= '-'.substr(bin2hex(random_bytes(3)), 0, 6);
					$existing = null;
				}
			}

			$form = $existing ?? new FormDefinition($siteId, $slug, $title);
			$form->setTitle($title);
			if (array_key_exists('description', $fData)) {
				$form->setDescription(is_string($fData['description']) ? $fData['description'] : null);
			}
			if (is_string($fData['formType'] ?? null)) {
				$form->setFormType($fData['formType']);
			}
			if (is_array($fData['fieldsSchema'] ?? null)) {
				/** @var list<array<string,mixed>> $schema */
				$schema = array_values(array_filter($fData['fieldsSchema'], 'is_array'));
				$form->setFieldsSchema($schema);
			}
			if (is_array($fData['typeConfig'] ?? null)) {
				$form->setTypeConfig($fData['typeConfig']);
			}
			if (is_array($fData['a11yConfig'] ?? null)) {
				$form->setA11yConfig($fData['a11yConfig']);
			}
			if (is_array($fData['spamConfig'] ?? null)) {
				$form->setSpamConfig($fData['spamConfig']);
			}
			if (is_array($fData['retentionConfig'] ?? null)) {
				$form->setRetentionConfig($fData['retentionConfig']);
			}
			if (is_array($fData['objectMappings'] ?? null)) {
				/** @var list<array<string,mixed>> $mappings */
				$mappings = array_values(array_filter($fData['objectMappings'], 'is_array'));
				$form->setObjectMappings($mappings);
			}
			if (is_bool($fData['ajaxEnabled'] ?? null)) {
				$form->setAjaxEnabled($fData['ajaxEnabled']);
			}
			$wasOverwrite = null !== $existing;
			if (!$wasOverwrite) {
				$this->entityManager->persist($form);
			} else {
				$form->incrementVersion();
				$form->incrementContentEpoch();
			}
			$this->entityManager->flush();

			$fid = (int) $form->getId();
			$user = $this->getUser();
			if (null !== $this->revisionService) {
				$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
				$rev = $this->revisionService->record($form, 'import', $user instanceof User ? $user : null, $now, force: true);
				$this->entityManager->flush();
				if ($wasOverwrite && null !== $this->presenceStore) {
					$this->presenceStore->setContentReplaced(
						'form',
						$fid,
						$form->getContentEpoch(),
						$rev?->getRevisionNumber() ?? 0,
						$user instanceof User ? ($user->getUsername() ?? $user->getUserIdentifier()) : null,
					);
				}
			}

			if (is_array($item['confirmations'] ?? null)) {
				$confTable = $this->tableNames->resolve('form_confirmations');
				if ($wasOverwrite) {
					$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE form_id = :fid AND site_id = :siteId', $confTable), ['fid' => $fid, 'siteId' => $siteId]);
				}
				foreach ($item['confirmations'] as $conf) {
					if (!is_array($conf)) {
						continue;
					}
					$condRaw = is_string($conf['conditions'] ?? null) ? json_decode($conf['conditions'], true) : ($conf['conditions'] ?? []);
					$condArr = is_array($condRaw) ? $condRaw : [];
					if (null !== $this->conditionEvaluator && [] !== $this->conditionEvaluator->validateConditions($condArr)) {
						continue;
					}
					$mode = 'redirect' === ($conf['mode'] ?? null) ? 'redirect' : 'message';
					$redirectUrl = 'redirect' === $mode ?
						$this->confirmationResolver->sanitizeRedirectUrl(is_string($conf['redirect_url'] ?? null) ? $conf['redirect_url'] : null) :
						null;
					$this->connection->executeStatement(
						sprintf(
							'INSERT INTO %s (site_id, form_id, name, is_default, enabled, priority, mode, message, redirect_url, conditions, created_at, updated_at)
							 VALUES (:siteId, :formId, :name, :isDef, :enabled, :prio, :mode, :msg, :url, :cond, NOW(), NOW())',
							$confTable,
						),
						[
							'siteId' => $siteId,
							'formId' => $fid,
							'name' => is_string($conf['name'] ?? null) ? mb_substr($conf['name'], 0, 160) : 'Confirmation',
							'isDef' => filter_var($conf['is_default'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
							'enabled' => filter_var($conf['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
							'prio' => is_numeric($conf['priority'] ?? null) ? (int) $conf['priority'] : 100,
							'mode' => $mode,
							'msg' => is_string($conf['message'] ?? null) ? $conf['message'] : FormConfirmationResolver::DEFAULT_MESSAGE,
							'url' => $redirectUrl,
							'cond' => is_string($conf['conditions'] ?? null) ? $conf['conditions'] : (string) json_encode($conf['conditions'] ?? []),
						],
					);
				}
			}
			if (is_array($item['notifications'] ?? null)) {
				$notifTable = $this->tableNames->resolve('form_notification_rules');
				if ($wasOverwrite) {
					$this->connection->executeStatement(sprintf("DELETE FROM %s WHERE owner_form_id = :fid AND site_id = :siteId AND scope = 'local'", $notifTable), ['fid' => $fid, 'siteId' => $siteId]);
				}
				foreach ($item['notifications'] as $notif) {
					if (!is_array($notif)) {
						continue;
					}
					$nCondRaw = is_string($notif['conditions'] ?? null) ? json_decode($notif['conditions'], true) : ($notif['conditions'] ?? []);
					$nCondArr = is_array($nCondRaw) ? $nCondRaw : [];
					if (null !== $this->conditionEvaluator && [] !== $this->conditionEvaluator->validateConditions($nCondArr)) {
						continue;
					}
					$this->connection->executeStatement(
						sprintf(
							"INSERT INTO %s (site_id, scope, owner_form_id, name, kind, enabled, trigger_events, recipients, recipient_field, reply_to_field, subject, format, template_key, html_body, text_body, blocked_fields, additional_fields, conditions, created_at, updated_at)
							 VALUES (:siteId, 'local', :formId, :name, :kind, :enabled, :triggers, :recipients, :recipientField, :replyToField, :subject, :format, :templateKey, :htmlBody, :textBody, :blocked, :additional, :cond, NOW(), NOW())",
							$notifTable,
						),
						[
							'siteId' => $siteId,
							'formId' => $fid,
							'name' => is_string($notif['name'] ?? null) ? mb_substr($notif['name'], 0, 160) : 'Notification',
							'kind' => is_string($notif['kind'] ?? null) ? $notif['kind'] : 'admin',
							'enabled' => filter_var($notif['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false',
							'triggers' => is_string($notif['trigger_events'] ?? null) ? $notif['trigger_events'] : (string) json_encode($notif['trigger_events'] ?? ['submission_succeeded']),
							'recipients' => is_string($notif['recipients'] ?? null) ? $notif['recipients'] : (string) json_encode($notif['recipients'] ?? []),
							'recipientField' => is_string($notif['recipient_field'] ?? null) ? $notif['recipient_field'] : null,
							'replyToField' => is_string($notif['reply_to_field'] ?? null) ? $notif['reply_to_field'] : null,
							'subject' => is_string($notif['subject'] ?? null) ? $notif['subject'] : 'New Form Submission',
							'format' => is_string($notif['format'] ?? null) ? $notif['format'] : 'both',
							'templateKey' => is_string($notif['template_key'] ?? null) ? $notif['template_key'] : 'default',
							'htmlBody' => is_string($notif['html_body'] ?? null) ? $notif['html_body'] : null,
							'textBody' => is_string($notif['text_body'] ?? null) ? $notif['text_body'] : null,
							'blocked' => is_string($notif['blocked_fields'] ?? null) ? $notif['blocked_fields'] : (string) json_encode($notif['blocked_fields'] ?? []),
							'additional' => is_string($notif['additional_fields'] ?? null) ? $notif['additional_fields'] : (string) json_encode($notif['additional_fields'] ?? []),
							'cond' => is_string($notif['conditions'] ?? null) ? $notif['conditions'] : (string) json_encode($notif['conditions'] ?? []),
						],
					);
				}
			}
			++$imported;
		}

		$this->audit->record(sprintf('Imported %d form(s) (%d skipped)', $imported, $skipped), 'form_package_imported', 'form_definitions', null, siteId: $siteId);

		return $this->json(['imported' => $imported, 'skipped' => $skipped]);
	}

	#[Route('/import-submissions/{formId}', name: 'api_admin_forms_transfer_import_submissions', methods: ['POST'], requirements: ['formId' => '\d+'])]
	public function importSubmissions(int $formId, Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		if (strlen($request->getContent()) > self::MAX_IMPORT_BYTES) {
			return $this->json(['error' => 'Import payload exceeds 5 MiB limit.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$form = $this->forms->findOneBy(['id' => $formId, 'siteId' => $siteId]);
		if (!$form instanceof FormDefinition) {
			return $this->json(['error' => 'Target form not found.'], Response::HTTP_NOT_FOUND);
		}

		$body = json_decode($request->getContent(), true);
		$rows = is_array($body['submissions'] ?? null) ? $body['submissions'] : [];
		if (count($rows) > self::MAX_SUBMISSION_IMPORT_ROWS) {
			return $this->json(['error' => sprintf('Maximum %d rows per import.', self::MAX_SUBMISSION_IMPORT_ROWS)], Response::HTTP_BAD_REQUEST);
		}

		$imported = 0;
		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}
			$val = $this->validator->validate($form->getFieldsSchema(), $row, allowUnknownFields: true);
			$sub = new FormSubmission($siteId, $formId, $form->getSlug(), $val['normalized'], 'import')->
				setStatus(FormSubmission::STATUS_READ)->
				setSearchText($val['searchText']);
			$this->entityManager->persist($sub);
			++$imported;
		}
		$this->entityManager->flush();

		$this->audit->record(sprintf('Imported %d submission(s) into form #%d', $imported, $formId), 'form_submission_imported', 'form_submissions', $formId, siteId: $siteId);

		return $this->json(['imported' => $imported]);
	}

	private function requireCurrentSiteAccess(): ?JsonResponse
	{
		if (null !== $this->mfaGate && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->json(['error' => 'MFA verification required.'], Response::HTTP_FORBIDDEN);
		}
		if (!SiteRegistry::hasCurrent() || (int) (SiteRegistry::getCurrent()->getId() ?? 0) <= 0) {
			return $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$user = $this->getUser();
		$site = SiteRegistry::getCurrent();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}
}
