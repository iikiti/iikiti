<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteGroupRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\Extension\Fonts\Controller\FontAssetController;
use iikiti\Extension\Fonts\Entity\FontFamily;
use iikiti\Extension\Fonts\Pipeline\FontsPipelineTriggerProvider;
use iikiti\Extension\Fonts\Repository\FontFamilyRepository;
use iikiti\Extension\Fonts\Service\FontMetadataInspector;
use iikiti\Extension\Fonts\Service\FontUploadValidator;
use iikiti\Extension\Fonts\Service\Woff2Subsetter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(FontAssetController::PLUGIN_SLUG)]
#[IsGranted('ROLE_EDITOR')]
#[Route('/api/admin/fonts')]
final readonly class FontsAdminController
{
	public function __construct(
		private FontFamilyRepository $repository,
		private EntityManagerInterface $em,
		private FontUploadValidator $validator,
		private FontMetadataInspector $inspector,
		private Woff2Subsetter $subsetter,
		private AssetStorageInterface $storage,
		private AuditRecorder $audit,
		private Security $security,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		private ?SiteGroupRepository $siteGroups = null,
	) {
	}

	#[Route('', name: 'api_admin_fonts_index', methods: ['GET'])]
	public function index(): JsonResponse
	{
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		$isAdmin = $this->isGlobalAdmin();

		$allowedGroupIds = [];
		if (!$isAdmin && $siteId > 0 && null !== $this->siteGroups) {
			foreach ($this->siteGroups->findBy([], ['id' => 'ASC'], null, null, ['filterBySite' => false]) as $group) {
				$gid = (int) ($group->getId() ?? 0);
				if ($gid > 0 && in_array($siteId, $group->getSiteIds(), true)) {
					$allowedGroupIds[$gid] = true;
				}
			}
		}

		$items = [];
		foreach ($this->repository->findAllFamilies() as $family) {
			if (!$isAdmin) {
				if (FontFamily::SCOPE_SITE === $family->getScopeType() && $family->getScopeId() !== $siteId) {
					continue;
				}
				if (FontFamily::SCOPE_SITE_GROUP === $family->getScopeType() && !isset($allowedGroupIds[$family->getScopeId()])) {
					continue;
				}
			}
			$items[] = $family->toApiArray();
		}

		return $this->jsonNoStore([
			'siteId' => $siteId,
			'isAdmin' => $isAdmin,
			'pyftsubsetAvailable' => $this->subsetter->isAvailable(),
			'families' => $items,
		]);
	}

	#[Route('/upload', name: 'api_admin_fonts_upload', methods: ['POST'])]
	public function upload(Request $request): JsonResponse
	{
		$scopeType = (string) $request->request->get('scopeType', FontFamily::SCOPE_SITE);
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$scopeId = (int) $request->request->get('scopeId', (string) ($site?->getId() ?? 0));
		$this->assertScopeWriteAccess($scopeType, $scopeId);

		$rawFiles = $request->files->all();
		$uploads = [];
		array_walk_recursive($rawFiles, static function (mixed $item) use (&$uploads): void {
			if ($item instanceof UploadedFile) {
				$uploads[] = $item;
			}
		});

		try {
			$validatedFiles = $this->validator->validateUploads($uploads);
		} catch (\InvalidArgumentException $e) {
			return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$fontDisplay = (string) $request->request->get('fontDisplay', 'swap');
		$subsetMode = (string) $request->request->get('subsetMode', FontFamily::SUBSET_UNICODE_RANGE);
		if (!in_array($fontDisplay, FontFamily::ALLOWED_DISPLAY_MODES, true)) {
			$fontDisplay = 'swap';
		}
		if (!in_array($subsetMode, FontFamily::ALLOWED_SUBSET_MODES, true)) {
			$subsetMode = FontFamily::SUBSET_UNICODE_RANGE;
		}

		$overrideFamilyName = trim((string) $request->request->get('familyName', ''));
		$grouped = [];
		$detectedCount = 0;

		try {
			foreach ($validatedFiles as $file) {
				$meta = $this->inspector->inspect($file->bytes, $file->format, $file->originalFilename);
				$stored = $this->subsetter->storeNormalizedWoff2($file->bytes, $file->format);

				$woff2Bytes = $file->bytes;
				if ('woff2' !== $file->format && $this->storage->exists($stored['storageKey'])) {
					$stream = $this->storage->readStream($stored['storageKey']);
					$read = stream_get_contents($stream);
					fclose($stream);
					if (is_string($read)) {
						$woff2Bytes = $read;
					}
				}

				$subsets = FontFamily::SUBSET_FULL !== $subsetMode ?
					$this->subsetter->generateUnicodeRangeSubsets($woff2Bytes, $stored['sha256']) :
					[];

				$familyName = '' !== $overrideFamilyName ? $this->sanitizeFamilyName($overrideFamilyName) : $meta->familyName;
				$slug = FontFamily::slugify($familyName);

				$grouped[$slug] ??= [
					'familyName' => $familyName,
					'category' => $meta->categoryGuess,
					'variants' => [],
				];
				$grouped[$slug]['variants'][] = [
					'id' => bin2hex(random_bytes(8)),
					'originalFilename' => $file->originalFilename,
					'sourceFormat' => $file->format,
					'postscriptName' => $meta->postscriptName,
					'subfamilyName' => $meta->subfamilyName,
					'weight' => $meta->weight,
					'style' => $meta->style,
					'stretch' => $meta->stretch,
					'isVariable' => $meta->isVariable,
					'axes' => $meta->axes,
					'sha256' => $stored['sha256'],
					'fullToken' => $stored['token'],
					'fullStorageKey' => $stored['storageKey'],
					'fullBytes' => $stored['bytes'],
					'preload' => 'normal' === $meta->style && ($meta->isVariable || '400' === $meta->weight),
					'subsets' => $subsets,
					'pageSubsets' => [],
				];
				++$detectedCount;
			}
		} catch (\InvalidArgumentException $e) {
			return $this->jsonNoStore(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$persistedFamilies = [];
		$user = $this->security->getUser();
		$creatorId = $user instanceof User ? (int) ($user->getId() ?? 0) : 0;

		foreach ($grouped as $slug => $group) {
			$family = $this->repository->findByScopeAndSlug($scopeType, $scopeId, $slug);
			if (!$family instanceof FontFamily) {
				$family = new FontFamily();
				$family->setSiteId(0);
				$family->setCreatorId($creatorId);
				$family->setScopeType($scopeType);
				$family->setScopeId($scopeId);
				$family->setSlug($slug);
				$family->setFamilyName($group['familyName']);
				$family->setCategory($group['category']);
				$family->setFallbackStack(FontFamily::defaultFallbackForCategory($group['category']));
				$family->setFontDisplay($fontDisplay);
				$family->setSubsetMode($subsetMode);
				$family->setActive(true);
				$this->em->persist($family);
			}

			$existingVariants = $family->getVariants();
			$bySha = [];
			foreach ($existingVariants as $idx => $v) {
				$bySha[(string) ($v['sha256'] ?? '')] = $idx;
			}
			foreach ($group['variants'] as $newVariant) {
				$sha = $newVariant['sha256'];
				if (isset($bySha[$sha])) {
					$existingVariants[$bySha[$sha]] = $newVariant;
				} else {
					$existingVariants[] = $newVariant;
				}
			}

			$family->setVariants($existingVariants);
			$family->touchUpdatedAt();
			$persistedFamilies[] = $family;
		}

		$this->em->flush();
		$this->repository->invalidateCaches();

		$responseItems = [];
		foreach ($persistedFamilies as $family) {
			$familyId = (int) ($family->getId() ?? 0);
			$siteIdForAudit = FontFamily::SCOPE_SITE === $family->getScopeType() ? $family->getScopeId() : 0;
			$this->audit->record(
				summary: sprintf('Uploaded web font family "%s" (%d variant(s))', $family->getFamilyName(), count($family->getVariants())),
				action: 'font_uploaded',
				objectType: 'font_family',
				objectId: $familyId > 0 ? $familyId : null,
				details: [
					'slug' => $family->getSlug(),
					'scopeType' => $family->getScopeType(),
					'scopeId' => $family->getScopeId(),
					'variantCount' => count($family->getVariants()),
				],
				siteId: $siteIdForAudit,
			);
			$this->pipelineDispatcher?->dispatch(
				$siteIdForAudit,
				FontsPipelineTriggerProvider::TRIGGER_UPLOADED,
				[
					'family_id' => $familyId,
					'slug' => $family->getSlug(),
					'family_name' => $family->getFamilyName(),
					'scope_type' => $family->getScopeType(),
					'scope_id' => $family->getScopeId(),
					'variant_count' => count($family->getVariants()),
				],
			);
			$responseItems[] = $family->toApiArray();
		}

		return $this->jsonNoStore([
			'detectedVariants' => $detectedCount,
			'families' => $responseItems,
		], Response::HTTP_CREATED);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_fonts_update', methods: ['PATCH'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$family = $this->requireFamily($id);
		$this->assertScopeWriteAccess($family->getScopeType(), $family->getScopeId());

		$data = $this->decodeJson($request);
		if (isset($data['fontDisplay']) && is_string($data['fontDisplay']) && in_array($data['fontDisplay'], FontFamily::ALLOWED_DISPLAY_MODES, true)) {
			$family->setFontDisplay($data['fontDisplay']);
		}
		if (isset($data['subsetMode']) && is_string($data['subsetMode']) && in_array($data['subsetMode'], FontFamily::ALLOWED_SUBSET_MODES, true)) {
			$family->setSubsetMode($data['subsetMode']);
		}
		if (isset($data['category']) && is_string($data['category']) && in_array($data['category'], FontFamily::ALLOWED_CATEGORIES, true)) {
			$family->setCategory($data['category']);
		}
		if (isset($data['active']) && is_bool($data['active'])) {
			$family->setActive($data['active']);
		}
		if (isset($data['fallbackStack']) && is_array($data['fallbackStack'])) {
			$clean = [];
			foreach ($data['fallbackStack'] as $item) {
				if (is_string($item) && '' !== trim($item)) {
					$clean[] = $this->sanitizeFamilyName($item);
				}
			}
			if ([] !== $clean) {
				$family->setFallbackStack($clean);
			}
		}

		if (isset($data['variants']) && is_array($data['variants'])) {
			$updatesById = [];
			foreach ($data['variants'] as $vUpdate) {
				if (is_array($vUpdate) && is_string($vUpdate['id'] ?? null)) {
					$updatesById[$vUpdate['id']] = $vUpdate;
				}
			}
			$variants = $family->getVariants();
			foreach ($variants as $idx => $variant) {
				$vid = (string) ($variant['id'] ?? '');
				if (!isset($updatesById[$vid])) {
					continue;
				}
				$patch = $updatesById[$vid];
				if (isset($patch['preload']) && is_bool($patch['preload'])) {
					$variants[$idx]['preload'] = $patch['preload'];
				}
				if (isset($patch['weight']) && is_string($patch['weight']) && 1 === preg_match('/^(?:[1-9]\d{0,2}|1000)(?: (?:[1-9]\d{0,2}|1000))?$/D', $patch['weight'])) {
					$variants[$idx]['weight'] = $patch['weight'];
				}
				if (isset($patch['style']) && is_string($patch['style']) && in_array($patch['style'], FontFamily::ALLOWED_STYLES, true)) {
					$variants[$idx]['style'] = $patch['style'];
				}
			}
			$family->setVariants($variants);
		}

		$family->touchUpdatedAt();
		$this->em->flush();
		$this->repository->invalidateCaches();

		$this->audit->record(
			summary: sprintf('Updated web font family "%s"', $family->getFamilyName()),
			action: 'font_updated',
			objectType: 'font_family',
			objectId: $id,
			details: ['slug' => $family->getSlug()],
			siteId: FontFamily::SCOPE_SITE === $family->getScopeType() ? $family->getScopeId() : 0,
		);

		return $this->jsonNoStore($family->toApiArray());
	}

	#[Route('/{id<\d+>}/reprocess', name: 'api_admin_fonts_reprocess', methods: ['POST'])]
	public function reprocess(int $id): JsonResponse
	{
		$family = $this->requireFamily($id);
		$this->assertScopeWriteAccess($family->getScopeType(), $family->getScopeId());

		$referenced = $this->repository->collectReferencedStorageKeys(excludeFamilyId: $id);
		$variants = $family->getVariants();
		foreach ($variants as $idx => $variant) {
			$fullKey = (string) ($variant['fullStorageKey'] ?? '');
			$sha256 = (string) ($variant['sha256'] ?? '');
			if ('' === $fullKey || '' === $sha256 || !$this->storage->exists($fullKey)) {
				continue;
			}
			$stream = $this->storage->readStream($fullKey);
			$bytes = stream_get_contents($stream);
			fclose($stream);
			if (false === $bytes || '' === $bytes) {
				continue;
			}

			$oldPageSubsets = is_array($variant['pageSubsets'] ?? null) ? $variant['pageSubsets'] : [];
			foreach ($oldPageSubsets as $ps) {
				if (is_array($ps) && is_string($ps['storageKey'] ?? null) && !isset($referenced[$ps['storageKey']])) {
					try {
						$this->storage->delete($ps['storageKey']);
					} catch (\Throwable) {
						// Best-effort cleanup.
					}
				}
			}

			$variants[$idx]['subsets'] = FontFamily::SUBSET_FULL !== $family->getSubsetMode() ?
				$this->subsetter->generateUnicodeRangeSubsets($bytes, $sha256) :
				[];
			$variants[$idx]['pageSubsets'] = [];
		}

		$family->setVariants($variants);
		$family->touchUpdatedAt();
		$this->em->flush();
		$this->repository->invalidateCaches();

		$this->audit->record(
			summary: sprintf('Reprocessed WOFF2 subsets for font family "%s"', $family->getFamilyName()),
			action: 'font_reprocessed',
			objectType: 'font_family',
			objectId: $id,
			details: ['slug' => $family->getSlug()],
			siteId: FontFamily::SCOPE_SITE === $family->getScopeType() ? $family->getScopeId() : 0,
		);

		return $this->jsonNoStore($family->toApiArray());
	}

	#[Route('/{id<\d+>}/variants/{variantId}', name: 'api_admin_fonts_delete_variant', methods: ['DELETE'])]
	public function deleteVariant(int $id, string $variantId): JsonResponse
	{
		$family = $this->requireFamily($id);
		$this->assertScopeWriteAccess($family->getScopeType(), $family->getScopeId());

		$remaining = [];
		$removed = null;
		foreach ($family->getVariants() as $variant) {
			if (($variant['id'] ?? '') === $variantId) {
				$removed = $variant;
				continue;
			}
			$remaining[] = $variant;
		}
		if (null === $removed) {
			throw new NotFoundHttpException('Font variant not found.');
		}

		$referenced = $this->repository->collectReferencedStorageKeys(excludeFamilyId: $id, excludeVariantId: $variantId);
		$this->deleteVariantBlobs($removed, $referenced);
		$family->setVariants($remaining);
		$family->touchUpdatedAt();
		$this->em->flush();
		$this->repository->invalidateCaches();

		$this->audit->record(
			summary: sprintf('Deleted variant from font family "%s"', $family->getFamilyName()),
			action: 'font_deleted',
			objectType: 'font_family',
			objectId: $id,
			details: ['variantId' => $variantId],
			siteId: FontFamily::SCOPE_SITE === $family->getScopeType() ? $family->getScopeId() : 0,
		);

		return $this->jsonNoStore($family->toApiArray());
	}

	#[Route('/{id<\d+>}', name: 'api_admin_fonts_delete', methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		$family = $this->requireFamily($id);
		$this->assertScopeWriteAccess($family->getScopeType(), $family->getScopeId());

		$payload = [
			'family_id' => $id,
			'slug' => $family->getSlug(),
			'family_name' => $family->getFamilyName(),
			'scope_type' => $family->getScopeType(),
			'scope_id' => $family->getScopeId(),
			'variant_count' => count($family->getVariants()),
		];
		$siteIdForAudit = FontFamily::SCOPE_SITE === $family->getScopeType() ? $family->getScopeId() : 0;

		$referenced = $this->repository->collectReferencedStorageKeys(excludeFamilyId: $id);
		foreach ($family->getVariants() as $variant) {
			$this->deleteVariantBlobs($variant, $referenced);
		}

		$this->em->remove($family);
		$this->em->flush();
		$this->repository->invalidateCaches();

		$this->audit->record(
			summary: sprintf('Deleted web font family "%s"', $payload['family_name']),
			action: 'font_deleted',
			objectType: 'font_family',
			objectId: $id,
			details: ['slug' => $payload['slug']],
			siteId: $siteIdForAudit,
		);
		$this->pipelineDispatcher?->dispatch($siteIdForAudit, FontsPipelineTriggerProvider::TRIGGER_DELETED, $payload);

		return $this->jsonNoStore(['deleted' => true]);
	}

	private function requireFamily(int $id): FontFamily
	{
		$family = $this->repository->find($id);
		if (!$family instanceof FontFamily) {
			throw new NotFoundHttpException('Font family not found.');
		}

		return $family;
	}

	/**
	 * @param array<string, mixed> $variant
	 * @param array<string, true>  $referencedElsewhere
	 */
	private function deleteVariantBlobs(array $variant, array $referencedElsewhere): void
	{
		$keys = [];
		if (is_string($variant['fullStorageKey'] ?? null)) {
			$keys[] = $variant['fullStorageKey'];
		}
		foreach (is_array($variant['subsets'] ?? null) ? $variant['subsets'] : [] as $subset) {
			if (is_array($subset) && is_string($subset['storageKey'] ?? null)) {
				$keys[] = $subset['storageKey'];
			}
		}
		foreach (is_array($variant['pageSubsets'] ?? null) ? $variant['pageSubsets'] : [] as $ps) {
			if (is_array($ps) && is_string($ps['storageKey'] ?? null)) {
				$keys[] = $ps['storageKey'];
			}
		}

		foreach ($keys as $key) {
			if (isset($referencedElsewhere[$key])) {
				continue;
			}
			try {
				if ($this->storage->exists($key)) {
					$this->storage->delete($key);
				}
			} catch (\Throwable) {
				// Best-effort cleanup.
			}
		}
	}

	private function assertScopeWriteAccess(string $scopeType, int $scopeId): void
	{
		if (!in_array($scopeType, [FontFamily::SCOPE_GLOBAL, FontFamily::SCOPE_SITE_GROUP, FontFamily::SCOPE_SITE], true)) {
			throw new BadRequestHttpException('Invalid font scopeType.');
		}
		if (in_array($scopeType, [FontFamily::SCOPE_GLOBAL, FontFamily::SCOPE_SITE_GROUP], true)) {
			if (!$this->isGlobalAdmin()) {
				throw new AccessDeniedHttpException('Only global administrators can manage global or site-group fonts.');
			}

			return;
		}
		if ($scopeId <= 0) {
			throw new BadRequestHttpException('A valid site scopeId is required.');
		}
		if ($this->isGlobalAdmin()) {
			return;
		}

		$currentSite = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$currentSite instanceof Site || (int) ($currentSite->getId() ?? 0) !== $scopeId) {
			throw new AccessDeniedHttpException('Cannot manage fonts belonging to a different site.');
		}
		$user = $this->security->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->canManageSite($user, $currentSite, ['ROLE_EDITOR', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			throw new AccessDeniedHttpException('Insufficient permissions to manage fonts for this site.');
		}
	}

	private function isGlobalAdmin(): bool
	{
		$user = $this->security->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy) {
			return false;
		}

		return $this->siteAccessPolicy->isGlobalAdmin($user);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function jsonNoStore(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = new JsonResponse($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodeJson(Request $request): array
	{
		$content = $request->getContent();
		if ('' === trim($content)) {
			return [];
		}
		$decoded = json_decode($content, true);
		if (!is_array($decoded)) {
			throw new BadRequestHttpException('Invalid JSON request body.');
		}

		return $decoded;
	}

	private function sanitizeFamilyName(string $name): string
	{
		$clean = (string) preg_replace('/[^A-Za-z0-9 _-]/', '', $name);
		$clean = trim((string) preg_replace('/\s+/', ' ', $clean));

		return '' !== $clean ? substr($clean, 0, 64) : 'Custom Font';
	}
}
