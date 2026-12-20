<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Reference\EntityReferenceIndexer;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Service\FormConditionEvaluator;
use iikiti\Extension\Forms\Service\FormConfirmationResolver;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('iikiti-forms')]
#[Route('/api/admin/plugins/iikiti-forms/forms/{formId}/confirmations', requirements: ['formId' => '\d+'])]
#[IsGranted('ROLE_SITE_MANAGER')]
final class FormConfirmationAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly FormConditionEvaluator $conditions,
		private readonly FormConfirmationResolver $resolver,
		private readonly FormDefinitionRepository $forms,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly AuditRecorder $audit,
		private readonly EntityReferenceIndexer $referenceIndexer,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_admin_forms_confirmations_list', methods: ['GET'])]
	public function list(int $formId): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if (!$this->forms->findOneBy(['id' => $formId, 'siteId' => $siteId]) instanceof FormDefinition) {
			return $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT * FROM %s WHERE site_id = :siteId AND form_id = :formId ORDER BY is_default DESC, priority ASC, id ASC', $this->tableNames->resolve('form_confirmations')),
			['siteId' => $siteId, 'formId' => $formId],
		);

		return $this->json(['confirmations' => $rows]);
	}

	#[Route('', name: 'api_admin_forms_confirmations_create', methods: ['POST'])]
	public function create(int $formId, Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if (!$this->forms->findOneBy(['id' => $formId, 'siteId' => $siteId]) instanceof FormDefinition) {
			return $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}
		$payload = json_decode($request->getContent(), true);
		$payload = is_array($payload) ? $payload : [];

		$cond = is_array($payload['conditions'] ?? null) ? $payload['conditions'] : [];
		if ([] !== ($condErrors = $this->conditions->validateConditions($cond))) {
			return $this->json(['error' => 'Invalid condition rules.', 'details' => $condErrors], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$mode = 'redirect' === ($payload['mode'] ?? null) ? 'redirect' : 'message';
		$redirectUrl = null;
		if ('redirect' === $mode) {
			$redirectUrl = $this->resolver->sanitizeRedirectUrl(is_string($payload['redirectUrl'] ?? null) ? $payload['redirectUrl'] : null);
			if (null === $redirectUrl) {
				return $this->json(['error' => 'Redirect URL must be a valid http(s) URL or relative path.'], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
		}

		$name = is_string($payload['name'] ?? null) && '' !== trim($payload['name']) ? mb_substr(trim($payload['name']), 0, 160) : 'Confirmation';
		$id = (int) $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (site_id, form_id, name, is_default, enabled, priority, mode, message, redirect_url, conditions, created_at, updated_at)
				 VALUES (:siteId, :formId, :name, :isDef, :enabled, :prio, :mode, :msg, :url, :cond, NOW(), NOW()) RETURNING id',
				$this->tableNames->resolve('form_confirmations'),
			),
			[
				'siteId' => $siteId,
				'formId' => $formId,
				'name' => $name,
				'isDef' => (bool) ($payload['isDefault'] ?? false) ? 'true' : 'false',
				'enabled' => false !== ($payload['enabled'] ?? true) ? 'true' : 'false',
				'prio' => is_numeric($payload['priority'] ?? null) ? (int) $payload['priority'] : 100,
				'mode' => $mode,
				'msg' => is_string($payload['message'] ?? null) ? $payload['message'] : FormConfirmationResolver::DEFAULT_MESSAGE,
				'url' => $redirectUrl,
				'cond' => json_encode($cond, JSON_THROW_ON_ERROR),
			],
		);

		$this->referenceIndexer->reindexSource('form', (string) $formId, $siteId);
		$this->audit->record(sprintf('Created confirmation "%s" on form #%d', $name, $formId), 'form_confirmation_created', 'form_confirmations', $id, details: ['form_id' => $formId], siteId: $siteId);

		return $this->json(['id' => $id, 'name' => $name, 'mode' => $mode], Response::HTTP_CREATED);
	}

	#[Route('/{id}', name: 'api_admin_forms_confirmations_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function delete(int $formId, int $id): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if (!$this->forms->findOneBy(['id' => $formId, 'siteId' => $siteId]) instanceof FormDefinition) {
			return $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}
		$deleted = $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE id = :id AND form_id = :formId AND site_id = :siteId', $this->tableNames->resolve('form_confirmations')),
			['id' => $id, 'formId' => $formId, 'siteId' => $siteId],
		);
		if (0 === $deleted) {
			return $this->json(['error' => 'Confirmation not found.'], Response::HTTP_NOT_FOUND);
		}
		$this->referenceIndexer->reindexSource('form', (string) $formId, $siteId);
		$this->audit->record(sprintf('Deleted confirmation #%d on form #%d', $id, $formId), 'form_confirmation_deleted', 'form_confirmations', $id, details: ['form_id' => $formId], siteId: $siteId);

		return $this->json(['deleted' => true]);
	}

	private function requireCurrentSiteAccess(): ?JsonResponse
	{
		$user = $this->getUser();
		$site = SiteRegistry::getCurrent();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}
}
