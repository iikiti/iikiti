<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Controller\Api\Admin;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\Directory\Entity\DirectoryDefinition;
use iikiti\Extension\Directory\Entity\DirectoryOwnerEditToken;
use iikiti\Extension\Directory\Entity\DirectorySubmissionLink;
use iikiti\Extension\Directory\Entity\DirectorySubmissionProfile;
use iikiti\Extension\Directory\Repository\DirectoryDefinitionRepository;
use iikiti\Extension\Directory\Repository\DirectoryOwnerEditTokenRepository;
use iikiti\Extension\Directory\Repository\DirectorySubmissionLinkRepository;
use iikiti\Extension\Directory\Repository\DirectorySubmissionProfileRepository;
use iikiti\Extension\Directory\Service\DirectoryOwnerEditService;
use iikiti\Extension\Directory\Service\DirectoryOwnerEditTokenManager;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('iikiti-directory')]
#[Route('/api/admin/directory')]
#[IsGranted('ROLE_EDITOR')]
final class DirectoryAdminController extends AppController
{
	private const SLUG_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,119}$/';

	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly EntityManagerInterface $entityManager,
		private readonly DirectoryDefinitionRepository $directories,
		private readonly DirectorySubmissionProfileRepository $profiles,
		private readonly DirectorySubmissionLinkRepository $links,
		private readonly DirectoryOwnerEditTokenRepository $tokens,
		private readonly DirectoryOwnerEditTokenManager $tokenManager,
		private readonly DirectoryOwnerEditService $editService,
		private readonly FormDefinitionRepository $forms,
		private readonly ContentTypeDefinitionRepository $contentTypes,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly DatabaseCacheManager $cacheManager,
		private readonly AuditRecorder $audit,
		private readonly ?MfaAuthenticationGate $mfaGate = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/directories', name: 'api_admin_directory_list', methods: ['GET'])]
	public function listDirectories(): JsonResponse
	{
		if (null !== ($denied = $this->requireManagedSite())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$rows = $this->directories->findBy(['siteId' => $siteId], ['updatedAt' => 'DESC']);

		return $this->privateJson(['directories' => array_map(static fn (DirectoryDefinition $d): array => $d->toArray(), $rows)]);
	}

	#[Route('/directories', name: 'api_admin_directory_save', methods: ['POST'])]
	public function saveDirectory(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireManagedSite())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$data = $this->decodeJson($request);
		$slug = is_string($data['slug'] ?? null) ? strtolower(trim($data['slug'])) : '';
		$title = is_string($data['title'] ?? null) ? trim($data['title']) : '';
		$ctSlug = is_string($data['contentTypeSlug'] ?? null) ? strtolower(trim($data['contentTypeSlug'])) : '';
		if (1 !== preg_match(self::SLUG_PATTERN, $slug) || '' === $title || '' === $ctSlug) {
			return $this->privateJson(['error' => 'Valid slug, title, and contentTypeSlug are required.'], Response::HTTP_BAD_REQUEST);
		}
		if (null === $this->contentTypes->findBySlugForSite($ctSlug, $siteId)) {
			return $this->privateJson(['error' => sprintf('Content type "%s" not found for this site.', $ctSlug)], Response::HTTP_BAD_REQUEST);
		}

		$dir = $this->directories->findOneBy(['siteId' => $siteId, 'slug' => $slug]) ?? new DirectoryDefinition($siteId, $slug, $title, $ctSlug);
		$dir->setTitle($title)->setContentTypeSlug($ctSlug);
		if (is_array($data['facetsConfig'] ?? null)) {
			$dir->setFacetsConfig($data['facetsConfig']);
		}
		if (is_array($data['sortConfig'] ?? null)) {
			$dir->setSortConfig($data['sortConfig']);
		}
		if (is_array($data['displayConfig'] ?? null)) {
			$dir->setDisplayConfig($data['displayConfig']);
		}
		if (is_array($data['mapConfig'] ?? null)) {
			$dir->setMapConfig($data['mapConfig']);
		}
		if (is_bool($data['enabled'] ?? null)) {
			$dir->setEnabled($data['enabled']);
		}

		try {
			$this->entityManager->persist($dir);
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->privateJson(['error' => 'A directory with this slug already exists on this site.'], Response::HTTP_CONFLICT);
		}

		$this->cacheManager->bumpGeneration(DirectoryDefinition::class);

		$this->audit->record(
			sprintf('Saved directory definition "%s"', $dir->getSlug()),
			'directory_profile_saved',
			'directory_definitions',
			(int) $dir->getId(),
			siteId: $siteId,
		);

		return $this->privateJson(['directory' => $dir->toArray()]);
	}

	#[Route('/profiles', name: 'api_admin_directory_profiles_list', methods: ['GET'])]
	public function listProfiles(): JsonResponse
	{
		if (null !== ($denied = $this->requireManagedSite())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$rows = $this->profiles->findBy(['siteId' => $siteId], ['updatedAt' => 'DESC']);

		return $this->privateJson(['profiles' => array_map(static fn (DirectorySubmissionProfile $p): array => $p->toArray(), $rows)]);
	}

	#[Route('/profiles', name: 'api_admin_directory_profiles_save', methods: ['POST'])]
	public function saveProfile(Request $request): JsonResponse
	{
		if (null !== ($denied = $this->requireManagedSite())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$data = $this->decodeJson($request);
		$slug = is_string($data['slug'] ?? null) ? strtolower(trim($data['slug'])) : '';
		$title = is_string($data['title'] ?? null) ? trim($data['title']) : '';
		$formId = is_numeric($data['formId'] ?? null) ? (int) $data['formId'] : 0;
		$ctSlug = is_string($data['contentTypeSlug'] ?? null) ? strtolower(trim($data['contentTypeSlug'])) : '';
		if (1 !== preg_match(self::SLUG_PATTERN, $slug) || '' === $title || $formId <= 0 || '' === $ctSlug) {
			return $this->privateJson(['error' => 'Valid slug, title, formId, and contentTypeSlug are required.'], Response::HTTP_BAD_REQUEST);
		}

		$form = $this->forms->findOneBy(['id' => $formId, 'siteId' => $siteId]);
		if (!$form instanceof FormDefinition) {
			return $this->privateJson(['error' => 'Form not found for this site.'], Response::HTTP_NOT_FOUND);
		}
		if (!$form->isContentIntake()) {
			return $this->privateJson(['error' => 'Bound form must be configured in Content Intake submission mode.'], Response::HTTP_CONFLICT);
		}
		if (null === $this->contentTypes->findBySlugForSite($ctSlug, $siteId)) {
			return $this->privateJson(['error' => sprintf('Content type "%s" not found for this site.', $ctSlug)], Response::HTTP_BAD_REQUEST);
		}

		$directoryId = null;
		if (array_key_exists('directoryId', $data) && is_numeric($data['directoryId']) && (int) $data['directoryId'] > 0) {
			$directoryId = (int) $data['directoryId'];
			if (null === $this->directories->findOneBy(['id' => $directoryId, 'siteId' => $siteId])) {
				return $this->privateJson(['error' => 'Referenced directory not found for this site.'], Response::HTTP_NOT_FOUND);
			}
		}

		$profile = $this->profiles->findOneBy(['siteId' => $siteId, 'slug' => $slug]) ?? new DirectorySubmissionProfile($siteId, $slug, $title, $formId, $ctSlug);
		$profile->setTitle($title)->setFormId($formId)->setContentTypeSlug($ctSlug);
		if (array_key_exists('directoryId', $data)) {
			$profile->setDirectoryId($directoryId);
		}
		if (is_string($data['titleFieldPath'] ?? null)) {
			$profile->setTitleFieldPath($data['titleFieldPath']);
		}
		if (is_array($data['fieldMap'] ?? null)) {
			/** @var array<string,string> $fieldMap */
			$fieldMap = array_filter($data['fieldMap'], 'is_string');
			$profile->setFieldMap($fieldMap);
		}
		if (is_array($data['taxonomyMap'] ?? null)) {
			$profile->setTaxonomyMap($data['taxonomyMap']);
		}
		if (is_array($data['mediaMap'] ?? null)) {
			/** @var array<string,string> $mediaMap */
			$mediaMap = array_filter($data['mediaMap'], 'is_string');
			$profile->setMediaMap($mediaMap);
		}
		if (is_array($data['geoMap'] ?? null)) {
			/** @var array<string,string> $geoMap */
			$geoMap = array_filter($data['geoMap'], 'is_string');
			$profile->setGeoMap($geoMap);
		}
		if (is_string($data['initialWorkflowTransition'] ?? null)) {
			$profile->setInitialWorkflowTransition($data['initialWorkflowTransition']);
		}
		if (is_string($data['editPolicy'] ?? null)) {
			$profile->setEditPolicy($data['editPolicy']);
		}
		if (is_bool($data['ownerEditEnabled'] ?? null)) {
			$profile->setOwnerEditEnabled($data['ownerEditEnabled']);
		}
		if (is_numeric($data['ownerEditTtlSeconds'] ?? null)) {
			$profile->setOwnerEditTtlSeconds((int) $data['ownerEditTtlSeconds']);
		}
		if (array_key_exists('ownerEditMaxUses', $data)) {
			$profile->setOwnerEditMaxUses(is_numeric($data['ownerEditMaxUses']) ? (int) $data['ownerEditMaxUses'] : null);
		}
		if (array_key_exists('submitterEmailFieldPath', $data)) {
			$profile->setSubmitterEmailFieldPath(is_string($data['submitterEmailFieldPath']) ? $data['submitterEmailFieldPath'] : null);
		}
		if (is_bool($data['anonymousUploadsEnabled'] ?? null)) {
			$profile->setAnonymousUploadsEnabled($data['anonymousUploadsEnabled']);
		}
		if (is_bool($data['enabled'] ?? null)) {
			$profile->setEnabled($data['enabled']);
		}

		try {
			$this->entityManager->persist($profile);
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->privateJson(['error' => 'A submission profile with this slug already exists on this site.'], Response::HTTP_CONFLICT);
		}

		$this->audit->record(
			sprintf('Saved directory submission profile "%s"', $profile->getSlug()),
			'directory_profile_saved',
			'directory_submission_profiles',
			(int) $profile->getId(),
			siteId: $siteId,
		);

		return $this->privateJson(['profile' => $profile->toArray()]);
	}

	#[Route('/moderation', name: 'api_admin_directory_moderation', methods: ['GET'])]
	public function moderationQueue(): JsonResponse
	{
		if (null !== ($denied = $this->requireManagedSite())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$rows = $this->links->findBy(['siteId' => $siteId], ['updatedAt' => 'DESC'], 100);

		return $this->privateJson(['items' => array_map(static fn (DirectorySubmissionLink $l): array => $l->toArray(), $rows)]);
	}

	#[Route('/moderation/{linkId}/approve-edit', name: 'api_admin_directory_approve_edit', methods: ['POST'], requirements: ['linkId' => '\d+'])]
	public function approvePendingEdit(int $linkId): JsonResponse
	{
		if (null !== ($denied = $this->requireManagedSite())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$entry = $this->editService->approvePendingEdit($siteId, $linkId);

		return $this->privateJson(['entryId' => (int) $entry->getId(), 'status' => 'approved']);
	}

	#[Route('/moderation/{linkId}/reject-edit', name: 'api_admin_directory_reject_edit', methods: ['POST'], requirements: ['linkId' => '\d+'])]
	public function rejectPendingEdit(int $linkId): JsonResponse
	{
		if (null !== ($denied = $this->requireManagedSite())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$this->editService->rejectPendingEdit($siteId, $linkId);

		return $this->privateJson(['status' => 'rejected']);
	}

	#[Route('/tokens', name: 'api_admin_directory_tokens_list', methods: ['GET'])]
	public function listTokens(): JsonResponse
	{
		if (null !== ($denied = $this->requireManagedSite())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$rows = $this->tokens->findBy(['siteId' => $siteId], ['createdAt' => 'DESC'], 100);

		return $this->privateJson(['tokens' => array_map(static fn (DirectoryOwnerEditToken $t): array => $t->toArray(), $rows)]);
	}

	#[Route('/tokens/{id}/revoke', name: 'api_admin_directory_tokens_revoke', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function revokeToken(int $id): JsonResponse
	{
		if (null !== ($denied = $this->requireManagedSite())) {
			return $denied;
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$tok = $this->tokens->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$tok instanceof DirectoryOwnerEditToken) {
			return $this->privateJson(['error' => 'Token not found.'], Response::HTTP_NOT_FOUND);
		}
		$this->tokenManager->revoke($tok, actorType: 'user');

		return $this->privateJson(['token' => $tok->toArray()]);
	}

	private function requireManagedSite(): ?JsonResponse
	{
		if (null !== $this->mfaGate && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->privateJson(['error' => 'MFA verification required.'], Response::HTTP_FORBIDDEN);
		}
		if (!SiteRegistry::hasCurrent()) {
			return $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$site = SiteRegistry::getCurrent();
		if ((int) ($site->getId() ?? 0) <= 0) {
			return $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_EDITOR', 'ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return $this->privateJson(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}

	/** @param array<string,mixed> $data */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');

		return $response;
	}

	/** @return array<string,mixed> */
	private function decodeJson(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
