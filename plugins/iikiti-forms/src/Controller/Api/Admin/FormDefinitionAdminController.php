<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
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
#[Route('/api/admin/plugins/iikiti-forms/forms')]
#[IsGranted('ROLE_SITE_MANAGER')]
final class FormDefinitionAdminController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly EntityManagerInterface $entityManager,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly FormDefinitionRepository $forms,
		private readonly FormConfirmationResolver $confirmationResolver,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly AuditRecorder $audit,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_admin_forms_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$rows = $this->forms->findBy(['siteId' => $siteId], ['updatedAt' => 'DESC']);

		return $this->json(['forms' => array_map(static fn (FormDefinition $f): array => $f->toArray(), $rows)]);
	}

	#[Route('', name: 'api_admin_forms_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$payload = $this->decodeJson($request);
		$title = is_string($payload['title'] ?? null) ? trim($payload['title']) : '';
		$slug = is_string($payload['slug'] ?? null) ? strtolower(trim($payload['slug'])) : '';
		if ('' === $title || 1 !== preg_match('/^[a-z0-9][a-z0-9_-]{0,119}$/', $slug)) {
			return $this->json(['error' => 'Valid title and slug are required.'], Response::HTTP_BAD_REQUEST);
		}

		$user = $this->getUser();
		$form = new FormDefinition($siteId, $slug, $title, ($user instanceof User && null !== $user->getId()) ? (int) $user->getId() : null);
		$this->applyPayload($form, $payload);

		try {
			$this->entityManager->persist($form);
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->json(['error' => 'A form with this slug already exists on this site.'], Response::HTTP_CONFLICT);
		}

		// Auto-assign global notification and integration rules marked auto_assign_new_forms.
		$this->autoAssignGlobalRules($siteId, (int) $form->getId());
		$this->audit->record(sprintf('Created form "%s" (%s)', $title, $slug), 'form_created', 'form_definitions', (int) $form->getId());

		return $this->json(['form' => $form->toArray()], Response::HTTP_CREATED);
	}

	#[Route('/{id}', name: 'api_admin_forms_update', methods: ['PUT'], requirements: ['id' => '\d+'])]
	public function update(int $id, Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$form = $this->forms->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$form instanceof FormDefinition) {
			return $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}
		$this->applyPayload($form, $this->decodeJson($request));
		$this->entityManager->flush();
		$this->audit->record(sprintf('Updated form #%d (%s)', $id, $form->getSlug()), 'form_updated', 'form_definitions', $id);

		return $this->json(['form' => $form->toArray()]);
	}

	#[Route('/{id}', name: 'api_admin_forms_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function delete(int $id): JsonResponse
	{
		if (null !== ($denied = $this->requireCurrentSiteAccess())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$form = $this->forms->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$form instanceof FormDefinition) {
			return $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}
		$slug = $form->getSlug();
		$this->entityManager->remove($form);
		$this->entityManager->flush();
		$this->audit->record(sprintf('Deleted form #%d (%s)', $id, $slug), 'form_deleted', 'form_definitions', $id);

		return $this->json(['deleted' => true]);
	}

	/** @param array<string,mixed> $payload */
	private function applyPayload(FormDefinition $form, array $payload): void
	{
		if (is_string($payload['title'] ?? null) && '' !== trim($payload['title'])) {
			$form->setTitle($payload['title']);
		}
		if (array_key_exists('description', $payload)) {
			$form->setDescription(is_string($payload['description']) ? $payload['description'] : null);
		}
		if (is_string($payload['formType'] ?? null)) {
			$form->setFormType($payload['formType']);
		}
		if (is_string($payload['status'] ?? null)) {
			$form->setStatus($payload['status']);
		}
		if (is_array($payload['fieldsSchema'] ?? null)) {
			/** @var list<array<string,mixed>> $schema */
			$schema = array_values(array_filter($payload['fieldsSchema'], 'is_array'));
			$form->setFieldsSchema($schema);
		}
		if (is_array($payload['typeConfig'] ?? null)) {
			$form->setTypeConfig($payload['typeConfig']);
		}
		if (is_array($payload['a11yConfig'] ?? null)) {
			$form->setA11yConfig($payload['a11yConfig']);
		}
		if (is_array($payload['confirmationConfig'] ?? null)) {
			$conf = $payload['confirmationConfig'];
			if (isset($conf['redirectUrl']) && is_string($conf['redirectUrl'])) {
				$conf['redirectUrl'] = $this->confirmationResolver->sanitizeRedirectUrl($conf['redirectUrl']);
			}
			$form->setConfirmationConfig($conf);
		}
		if (is_bool($payload['ajaxEnabled'] ?? null)) {
			$form->setAjaxEnabled($payload['ajaxEnabled']);
		}
		if (is_array($payload['spamConfig'] ?? null)) {
			$form->setSpamConfig($payload['spamConfig']);
		}
		if (is_array($payload['uploadConfig'] ?? null)) {
			$form->setUploadConfig($payload['uploadConfig']);
		}
		if (is_array($payload['retentionConfig'] ?? null)) {
			$form->setRetentionConfig($payload['retentionConfig']);
		}
		if (is_array($payload['objectMappings'] ?? null)) {
			/** @var list<array<string,mixed>> $mappings */
			$mappings = array_values(array_filter($payload['objectMappings'], 'is_array'));
			$form->setObjectMappings($mappings);
		}
		if (array_key_exists('captureWorkflowKey', $payload)) {
			$form->setCaptureWorkflowKey(is_string($payload['captureWorkflowKey']) ? $payload['captureWorkflowKey'] : null);
		}
	}

	private function autoAssignGlobalRules(int $siteId, int $formId): void
	{
		$this->connection->executeStatement(
			sprintf(
				"INSERT INTO %s (site_id, form_id, rule_id, enabled, overrides, created_at, updated_at)
				 SELECT :siteId, :formId, id, TRUE, '{}'::jsonb, NOW(), NOW()
				 FROM %s WHERE site_id = :siteId AND scope = 'global' AND auto_assign_new_forms = TRUE
				 ON CONFLICT (form_id, rule_id) DO NOTHING",
				$this->tableNames->resolve('form_notification_assignments'),
				$this->tableNames->resolve('form_notification_rules'),
			),
			['siteId' => $siteId, 'formId' => $formId],
		);
		$this->connection->executeStatement(
			sprintf(
				"INSERT INTO %s (site_id, form_id, rule_id, enabled, overrides, created_at, updated_at)
				 SELECT :siteId, :formId, id, TRUE, '{}'::jsonb, NOW(), NOW()
				 FROM %s WHERE site_id = :siteId AND scope = 'global' AND auto_assign_new_forms = TRUE
				 ON CONFLICT (form_id, rule_id) DO NOTHING",
				$this->tableNames->resolve('form_integration_assignments'),
				$this->tableNames->resolve('form_integration_rules'),
			),
			['siteId' => $siteId, 'formId' => $formId],
		);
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

	/** @return array<string,mixed> */
	private function decodeJson(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
