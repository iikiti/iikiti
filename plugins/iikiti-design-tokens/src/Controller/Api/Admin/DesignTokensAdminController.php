<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Controller\Api\Admin;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\SiteGroup;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\Object\SiteGroupRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\Font\SelfHostedFontCatalogInterface;
use iikiti\Extension\DesignTokens\Admin\DesignTokensAdminExtension;
use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;
use iikiti\Extension\DesignTokens\Model\DesignTokenDefaults;
use iikiti\Extension\DesignTokens\Repository\DesignTokenSetRepository;
use iikiti\Extension\DesignTokens\Service\DesignTokenAssetCompiler;
use iikiti\Extension\DesignTokens\Service\DesignTokenManager;
use iikiti\Extension\DesignTokens\Service\DesignTokenPresets;
use iikiti\Extension\DesignTokens\Service\DesignTokenResolver;
use iikiti\Extension\DesignTokens\Service\DesignTokenValidator;
use iikiti\Extension\DesignTokens\Service\DtcgConverter;
use iikiti\Extension\DesignTokens\Service\WcagContrastChecker;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin(DesignTokensAdminExtension::PLUGIN_SLUG)]
#[IsGranted('ROLE_EDITOR')]
#[Route('/api/admin/design-tokens')]
final readonly class DesignTokensAdminController
{
	public function __construct(
		private DesignTokenSetRepository $tokenSets,
		private SiteGroupRepository $siteGroups,
		private DigitalAssetRepository $assets,
		private DesignTokenResolver $resolver,
		private DesignTokenValidator $validator,
		private WcagContrastChecker $contrastChecker,
		private DesignTokenAssetCompiler $compiler,
		private DesignTokenManager $manager,
		private DtcgConverter $dtcg,
		private DesignTokenPresets $presets,
		private AuditRecorder $audit,
		private Security $security,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?SelfHostedFontCatalogInterface $fontCatalog = null,
	) {
	}

	#[Route('', name: 'api_admin_design_tokens_index', methods: ['GET'])]
	public function index(): JsonResponse
	{
		$site = $this->requireCurrentSite();
		$siteId = (int) ($site->getId() ?? 0);
		$isAdmin = $this->isGlobalAdmin();

		$siteSet = $this->tokenSets->findByScope(DesignTokenSet::SCOPE_SITE, $siteId);

		$groups = $isAdmin ?
			array_values($this->siteGroups->findBy([], ['id' => 'ASC'], null, null, ['filterBySite' => false])) :
			$this->resolver->findGroupsContainingSite($siteId);

		$groupItems = [];
		foreach ($groups as $group) {
			$gid = (int) ($group->getId() ?? 0);
			if ($gid <= 0) {
				continue;
			}
			$groupSet = $this->tokenSets->findByScope(DesignTokenSet::SCOPE_SITE_GROUP, $gid);
			$groupItems[] = [
				'id' => $gid,
				'name' => $group->getName() ?? '',
				'label' => $group->getLabel() ?? $group->getName() ?? ('Group #'.$gid),
				'siteIds' => $isAdmin ? array_map('intval', $group->getSiteIds()) : [$siteId],
				'canEdit' => $isAdmin,
				'tokenSet' => $groupSet?->toArray(),
			];
		}

		$resolved = $this->resolver->resolveForSite($site, strictPaletteRefs: false);
		$contrast = $this->contrastChecker->evaluate($resolved->tokens);
		$href = $this->compiler->getExistingHrefForSite($site);

		return new JsonResponse([
			'site' => [
				'id' => $siteId,
				'domain' => (string) ($site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue() ?? ''),
			],
			'isAdmin' => $isAdmin,
			'defaults' => DesignTokenDefaults::defaults(),
			'fontStackPresets' => DesignTokenDefaults::FONT_STACK_PRESETS,
			'presets' => $this->presets->all(),
			'siteTokenSet' => $siteSet?->toArray(),
			'siteGroups' => $groupItems,
			'resolved' => $resolved->toArray(),
			'contrast' => $contrast->toArray(),
			'stylesheetHref' => $href,
			'fontAssets' => $this->listAccessibleWoff2Assets($site),
			'managedFonts' => null !== $this->fontCatalog ?
				array_map(static fn ($f): array => $f->toArray(), $this->fontCatalog->listFamiliesForSite($site)) :
				[],
		]);
	}

	#[Route('/scope/{scopeType}/{scopeId<\d+>}', name: 'api_admin_design_tokens_upsert', methods: ['PUT'])]
	public function upsert(string $scopeType, int $scopeId, Request $request): JsonResponse
	{
		$this->assertScopeAccess($scopeType, $scopeId, requireWrite: true);
		$data = $this->decodeJson($request);

		try {
			$result = $this->manager->upsertScope($scopeType, $scopeId, $data);
		} catch (\InvalidArgumentException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (\DomainException $e) {
			$decoded = json_decode($e->getMessage(), true);

			return new JsonResponse(
				is_array($decoded) ? $decoded : ['error' => $e->getMessage()],
				Response::HTTP_UNPROCESSABLE_ENTITY,
			);
		}

		$set = $result['tokenSet'];
		$this->audit->record(
			action: 'design_tokens_updated',
			summary: sprintf('Updated design tokens for %s #%d.', $scopeType, $scopeId),
			objectType: 'design_token_set',
			objectId: (int) ($set->getId() ?? 0),
			siteId: DesignTokenSet::SCOPE_SITE === $scopeType ? $scopeId : 0,
		);

		return new JsonResponse([
			'tokenSet' => $set->toArray(),
			'compiledSites' => $result['compiledSites'],
		]);
	}

	#[Route('/scope/{scopeType}/{scopeId<\d+>}', name: 'api_admin_design_tokens_delete', methods: ['DELETE'])]
	public function delete(string $scopeType, int $scopeId): JsonResponse
	{
		$this->assertScopeAccess($scopeType, $scopeId, requireWrite: true);

		try {
			$result = $this->manager->deleteScope($scopeType, $scopeId);
		} catch (\InvalidArgumentException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		}

		if (null !== $result['deletedId']) {
			$this->audit->record(
				action: 'design_tokens_deleted',
				summary: sprintf('Reset/deleted design tokens for %s #%d.', $scopeType, $scopeId),
				objectType: 'design_token_set',
				objectId: $result['deletedId'],
				siteId: DesignTokenSet::SCOPE_SITE === $scopeType ? $scopeId : 0,
			);
		}

		return new JsonResponse(['deleted' => null !== $result['deletedId'], 'compiledSites' => $result['compiledSites']]);
	}

	#[Route('/preview', name: 'api_admin_design_tokens_preview', methods: ['POST'])]
	public function preview(Request $request): JsonResponse
	{
		$site = $this->requireCurrentSite();
		$siteId = (int) ($site->getId() ?? 0);
		$data = $this->decodeJson($request);

		$scopeType = (string) ($data['scopeType'] ?? DesignTokenSet::SCOPE_SITE);
		$scopeId = (int) ($data['scopeId'] ?? $siteId);
		$this->assertScopeAccess($scopeType, $scopeId, requireWrite: false);

		$targetSite = $site;
		$targetGroup = null;
		if (DesignTokenSet::SCOPE_SITE_GROUP === $scopeType) {
			$foundGroup = $this->siteGroups->find($scopeId);
			if (!$foundGroup instanceof SiteGroup) {
				return new JsonResponse(['error' => sprintf('SiteGroup #%d not found.', $scopeId)], Response::HTTP_NOT_FOUND);
			}
			$targetGroup = $foundGroup;
		}

		$isAdmin = $this->isGlobalAdmin();

		try {
			$validated = $this->validator->validatePayload($data, $scopeType, $targetSite, $targetGroup, allowCrossSiteLookup: $isAdmin);
			$resolved = $this->resolver->resolveForSite($site, [
				'scopeType' => $scopeType,
				'scopeId' => $scopeId,
				'name' => $validated['name'],
				'priority' => $validated['priority'],
				'active' => $validated['active'],
				'enforceWcagAa' => $validated['enforceWcagAa'],
				'tokens' => $validated['tokens'],
				'fontFaces' => $validated['fontFaces'],
			]);
			$contrast = $this->contrastChecker->evaluate($resolved->tokens);
			$rendered = $this->compiler->renderCss($site, $resolved);
		} catch (\InvalidArgumentException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		return new JsonResponse([
			'resolved' => $resolved->toArray(),
			'contrast' => $contrast->toArray(),
			'css' => $rendered['css'],
			'hash' => $rendered['hash'],
		]);
	}

	#[Route('/import', name: 'api_admin_design_tokens_import', methods: ['POST'])]
	public function import(Request $request): JsonResponse
	{
		$data = $this->decodeJson($request);
		$scopeType = (string) ($data['scopeType'] ?? DesignTokenSet::SCOPE_SITE);
		$site = $this->requireCurrentSite();
		$scopeId = (int) ($data['scopeId'] ?? (int) ($site->getId() ?? 0));

		$this->assertScopeAccess($scopeType, $scopeId, requireWrite: true);

		$dtcgPayload = $data['dtcg'] ?? $data;
		if (!is_array($dtcgPayload)) {
			return new JsonResponse(['error' => 'Invalid DTCG JSON payload.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		try {
			$tokens = $this->dtcg->import($dtcgPayload);
			$validated = $this->validator->validateTokens($tokens);
		} catch (\InvalidArgumentException $e) {
			return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$this->audit->record(
			action: 'design_tokens_imported',
			summary: sprintf('Imported W3C DTCG tokens for %s #%d.', $scopeType, $scopeId),
			objectType: 'design_token_set',
			objectId: 0,
			siteId: DesignTokenSet::SCOPE_SITE === $scopeType ? $scopeId : 0,
		);

		return new JsonResponse(['tokens' => $validated]);
	}

	#[Route('/export/{scopeType}/{scopeId<\d+>}', name: 'api_admin_design_tokens_export', methods: ['GET'])]
	public function export(string $scopeType, int $scopeId): JsonResponse
	{
		$this->assertScopeAccess($scopeType, $scopeId, requireWrite: DesignTokenSet::SCOPE_SITE_GROUP === $scopeType);

		$set = $this->tokenSets->findByScope($scopeType, $scopeId);
		$tokens = $set instanceof DesignTokenSet ? $set->getTokens() : DesignTokenDefaults::defaults();

		$this->audit->record(
			action: 'design_tokens_exported',
			summary: sprintf('Exported W3C DTCG tokens for %s #%d.', $scopeType, $scopeId),
			objectType: 'design_token_set',
			objectId: (int) ($set?->getId() ?? 0),
			siteId: DesignTokenSet::SCOPE_SITE === $scopeType ? $scopeId : 0,
		);

		return new JsonResponse($this->dtcg->export($tokens));
	}

	#[Route('/recompile', name: 'api_admin_design_tokens_recompile', methods: ['POST'])]
	#[IsGranted('ROLE_ADMIN')]
	public function recompile(): JsonResponse
	{
		if (!$this->isGlobalAdmin()) {
			throw new AccessDeniedHttpException('Only global administrators can recompile design tokens across all sites.');
		}

		$compiledIds = $this->manager->recompileAll();

		$this->audit->record(
			action: 'design_tokens_recompiled',
			summary: sprintf('Admin triggered design token recompilation for %d site(s).', count($compiledIds)),
			objectType: 'design_token_set',
			objectId: 0,
			siteId: 0,
		);

		return new JsonResponse(['compiledSites' => $compiledIds]);
	}

	private function assertScopeAccess(string $scopeType, int $scopeId, bool $requireWrite): void
	{
		if (!in_array($scopeType, [DesignTokenSet::SCOPE_SITE, DesignTokenSet::SCOPE_SITE_GROUP], true)) {
			throw new BadRequestHttpException(sprintf('Invalid scope type "%s".', $scopeType));
		}
		if ($scopeId <= 0) {
			throw new BadRequestHttpException('Scope ID must be positive.');
		}

		$isAdmin = $this->isGlobalAdmin();

		if (DesignTokenSet::SCOPE_SITE_GROUP === $scopeType) {
			if ($requireWrite && !$isAdmin) {
				throw new AccessDeniedHttpException('Global administrator privileges are required to manage SiteGroup design tokens.');
			}
			if (!$isAdmin) {
				$current = SiteRegistry::getCurrent();
				$currentSiteId = $current instanceof Site ? (int) ($current->getId() ?? 0) : 0;
				$group = $this->siteGroups->find($scopeId);
				if (!$group instanceof SiteGroup || $currentSiteId <= 0 || !in_array((string) $currentSiteId, array_map('strval', $group->getSiteIds()), true)) {
					throw new AccessDeniedHttpException('You may only view SiteGroups that include the current site.');
				}
			}

			return;
		}

		// Site scope: non-admins may only access their current Site.
		if (!$isAdmin) {
			$current = SiteRegistry::getCurrent();
			if (!$current instanceof Site || (int) ($current->getId() ?? 0) !== $scopeId) {
				throw new AccessDeniedHttpException('You may only manage design tokens for the current site.');
			}
		}
	}

	private function isGlobalAdmin(): bool
	{
		$user = $this->security->getUser();

		return $user instanceof User && null !== $this->siteAccessPolicy && $this->siteAccessPolicy->isGlobalAdmin($user);
	}

	private function requireCurrentSite(): Site
	{
		$site = SiteRegistry::getCurrent();
		if (!$site instanceof Site || (int) ($site->getId() ?? 0) <= 0) {
			throw new AccessDeniedHttpException('No active site context.');
		}

		return $site;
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

		try {
			$decoded = json_decode($content, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new BadRequestHttpException('Invalid JSON request body.');
		}

		if (!is_array($decoded)) {
			throw new BadRequestHttpException('JSON request body must be an object.');
		}

		return $decoded;
	}

	/**
	 * @return list<array{id: int, title: string, publicToken: string, mimeType: string}>
	 */
	private function listAccessibleWoff2Assets(Site $site): array
	{
		$all = $this->assets->findAccessibleToSiteFiltered($site, mimeType: 'font/woff2', limit: 200);
		$fonts = [];
		foreach ($all as $asset) {
			if (!$asset instanceof AbstractDigitalAsset || $asset->isEffectivelyPrivate()) {
				continue;
			}
			$fonts[] = [
				'id' => (int) ($asset->getId() ?? 0),
				'title' => (string) ($asset->getTitle() ?: $asset->getOriginalName() ?: ('Font #'.$asset->getId())),
				'publicToken' => $asset->getPublicToken(),
				'mimeType' => (string) $asset->getMimeType(),
			];
		}

		return $fonts;
	}
}
