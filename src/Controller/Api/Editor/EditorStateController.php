<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Editor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Publishing\ContentPublishingManager;
use iikiti\CMS\Content\Publishing\PrePublishCheckBlockedException;
use iikiti\CMS\Content\Publishing\PrePublishCheckRunner;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\BlockEditor\BlockEditorComponent;
use iikiti\CMS\Web\BlockEditor\BlockEditorTargetRegistry;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeOverride;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeResolver;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockKey;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockManager;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use iikiti\CMS\Web\BlockEditor\CustomCssCompilerInterface;
use iikiti\CMS\Web\BlockEditor\EditorSettingsHandlerInterface;
use iikiti\CMS\Web\BlockEditor\EditorSettingsManager;
use iikiti\CMS\Web\BlockEditor\Query\QueryFieldCatalog;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderer;
use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;
use iikiti\CMS\Web\BlockEditor\Workflow\LocaleAwareSaveWorkflowInterface;
use iikiti\CMS\Web\BlockEditor\Workflow\SaveWorkflowRegistry;
use iikiti\CMS\Web\Icon\IconResolver;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Front-end block-editor API. All endpoints require a valid API token (the
 * ephemeral token issued to authorised editors) and the relevant write
 * permission, enforced here with {@see PermissionChecker}.
 */
#[AsController]
class EditorStateController extends AppController
{
	/**
	 * @param iterable<EditorSettingsHandlerInterface> $settingsHandlers
	 */
	public function __construct(
		Security $security,
		ContainerInterface $container,
		#[AutowireIterator('iikiti.cms.editor_settings_handler')]
		private readonly iterable $settingsHandlers = [],
		private readonly ?ContentPublishingManager $publishingManager = null,
		private readonly ?SiteAccessPolicy $siteAccessPolicy = null,
		private readonly ?EditingModeResolver $editingModeResolver = null,
		private readonly ?EditorLockManager $lockManager = null,
		private readonly ?EntityManagerInterface $entityManager = null,
		private readonly ?MfaAuthenticationGate $mfaGate = null,
		private readonly ?BlockEditorTargetRegistry $targetRegistry = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/api/editor/css/validate', name: 'api_editor_css_validate', methods: ['POST'])]
	public function validateCustomCss(Request $request, PermissionChecker $permissionChecker, CustomCssCompilerInterface $cssCompiler): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User || !$this->mfaSatisfied() || !$this->can($user, $permissionChecker, 'template', 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$source = $this->payload($request)['css'] ?? null;
		if (!is_string($source)) {
			return $this->json(['error' => 'CSS source must be a string'], Response::HTTP_BAD_REQUEST);
		}

		try {
			$compiled = $cssCompiler->validate($source);

			return $this->json(['valid' => true, 'compiled' => $compiled]);
		} catch (\InvalidArgumentException $error) {
			return $this->json(['valid' => false, 'error' => $error->getMessage()]);
		}
	}

	#[Route('/api/editor/context', name: 'api_editor_context', methods: ['GET'])]
	public function editorContext(Request $request, PermissionChecker $permissionChecker, BlockEditorComponent $blockEditor, IconResolver $iconResolver): JsonResponse
	{
		$user = $this->getUser();
		$payload = $this->payload($request);
		$type = (string) ($payload['contextType'] ?? $request->query->get('contextType') ?? '');

		$blockTypes = $blockEditor->getBlockTypes();
		$allowedTypes = $this->targetRegistry?->get($type)?->allowedBlockTypes();
		if (null !== $allowedTypes) {
			$allowedLookup = array_flip($allowedTypes);
			$blockTypes = array_values(array_filter(
				$blockTypes,
				static fn (array $bt): bool => isset($allowedLookup[$bt['type']]),
			));
		}

		return $this->json([
			'contextType' => $type,
			'canEdit' => $this->can($user, $permissionChecker, $type, 'write'),
			'canPublish' => $this->can($user, $permissionChecker, $type, 'publish'),
			'blockTypes' => $blockTypes,
			// Server-generated icon markup so the canvas renders exactly what the public site does.
			'iconSvgs' => $this->iconSvgs($iconResolver),
			'iconGlyphs' => $this->iconGlyphs($iconResolver),
		]);
	}

	/**
	 * @return array<string, string> icon name => SVG markup at container size
	 */
	private function iconSvgs(IconResolver $iconResolver): array
	{
		$svgs = [];
		foreach ($iconResolver->allReferences() as $reference) {
			$resolved = $iconResolver->resolve($reference);
			if (null === $resolved) {
				continue;
			}
			$svg = $resolved['set']->svg($resolved['name']);
			if (null !== $svg) {
				$svgs[$reference] = $svg;
			}
		}

		return $svgs;
	}

	/**
	 * Font glyph references (numeric character references) for icons that have one.
	 *
	 * @return array<string, string> icon reference => glyph markup
	 */
	private function iconGlyphs(IconResolver $iconResolver): array
	{
		$glyphs = [];
		foreach ($iconResolver->allReferences() as $reference) {
			$resolved = $iconResolver->resolve($reference);
			if (null === $resolved) {
				continue;
			}
			$glyph = $resolved['set']->glyph($resolved['name']);
			if (null !== $glyph) {
				$glyphs[$reference] = $glyph;
			}
		}

		return $glyphs;
	}

	#[Route('/api/editor/save', name: 'api_editor_save', methods: ['POST'])]
	public function save(
		Request $request,
		SaveWorkflowRegistry $workflows,
		PermissionChecker $permissionChecker,
		?RevisionTargetRegistry $targets = null,
		?PrePublishCheckRunner $prePublishChecks = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->mfaSatisfied()) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		[$type, $id, $forbidden] = $this->resolveContext($user, $request, $permissionChecker, 'write');
		if (null !== $forbidden) {
			return $forbidden;
		}
		$normalizedType = 'page' === $type ? 'object' : $type;
		if (null !== $targets && null !== ($targetDenied = $this->authorizeLoadedTarget($user, $permissionChecker, $targets, $normalizedType, (int) $id, 'write'))) {
			return $targetDenied;
		}
		$payload = $this->payload($request);
		$tree = is_array($payload['tree'] ?? null) ? $this->stripCssPreviewData($payload['tree']) : [];
		$rawLocale = is_string($payload['contentLocale'] ?? null) && '' !== trim($payload['contentLocale']) ?
			trim($payload['contentLocale']) :
			null;
		$contentLocale = null;
		if (null !== $rawLocale) {
			try {
				$parsedLocale = LocaleTag::tryFromString($rawLocale);
			} catch (\InvalidArgumentException) {
				$parsedLocale = null;
			}
			if (null === $parsedLocale) {
				return $this->json(['error' => sprintf('Invalid contentLocale "%s".', $rawLocale)], Response::HTTP_BAD_REQUEST);
			}
			$contentLocale = $parsedLocale->getTag();
		}

		$workflow = $workflows->default();
		$loadedTarget = null !== $targets ? $targets->get($normalizedType)?->load((int) $id) : null;
		if (null !== $targets && null === $loadedTarget) {
			return $this->json(['error' => 'Target not found'], Response::HTTP_NOT_FOUND);
		}
		$effectiveLockLocale = $workflow instanceof LocaleAwareSaveWorkflowInterface ? $contentLocale : null;
		if ($loadedTarget instanceof DbObject && null !== ($lockedResponse = $this->enforceExclusiveLock($request, $payload, $user, $loadedTarget, $normalizedType, (int) $id, $effectiveLockLocale))) {
			return $lockedResponse;
		}

		$result = $workflow instanceof LocaleAwareSaveWorkflowInterface && null !== $contentLocale ?
			$workflow->saveForLocale($normalizedType, (int) $id, $tree, $request->headers->get('If-Match'), $user, $contentLocale) :
			$workflow->save($normalizedType, (int) $id, $tree, $request->headers->get('If-Match'), $user);
		if (true === $result['ok']) {
			$publishingType = $this->resolvePublishingType($type, (int) $id, $targets);
			$this->publishingManager?->onDraftSaved($publishingType, (int) $id, $user);

			return $this->json($result, Response::HTTP_OK);
		}

		$statusCode = $result['conflict'] ?
			Response::HTTP_CONFLICT :
			(is_int($result['status'] ?? null) ? $result['status'] : (isset($result['violations']) ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_BAD_REQUEST));

		if ($result['conflict'] && $loadedTarget instanceof DbObject) {
			$rawEpoch = $loadedTarget->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue();
			$result['epoch'] = is_numeric($rawEpoch) ? (int) $rawEpoch : 0;
		}

		return $this->json(['ok' => false] + $result, $statusCode);
	}

	#[Route('/api/editor/publish', name: 'api_editor_publish', methods: ['POST'])]
	public function publish(
		Request $request,
		SaveWorkflowRegistry $workflows,
		PermissionChecker $permissionChecker,
		?RevisionTargetRegistry $targets = null,
		?PrePublishCheckRunner $prePublishChecks = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->mfaSatisfied()) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		[$type, $id, $forbidden] = $this->resolveContext($user, $request, $permissionChecker, 'publish');
		if (null !== $forbidden) {
			return $forbidden;
		}
		$normalizedType = 'page' === $type ? 'object' : $type;
		if (null !== $targets && null !== ($targetDenied = $this->authorizeLoadedTarget($user, $permissionChecker, $targets, $normalizedType, (int) $id, 'publish'))) {
			return $targetDenied;
		}

		$payload = $this->payload($request);
		$rawLocale = is_string($payload['contentLocale'] ?? null) && '' !== trim($payload['contentLocale']) ?
			trim($payload['contentLocale']) :
			null;
		$contentLocale = null;
		if (null !== $rawLocale) {
			try {
				$parsedLocale = LocaleTag::tryFromString($rawLocale);
			} catch (\InvalidArgumentException) {
				$parsedLocale = null;
			}
			if (null === $parsedLocale) {
				return $this->json(['error' => sprintf('Invalid contentLocale "%s".', $rawLocale)], Response::HTTP_BAD_REQUEST);
			}
			$contentLocale = $parsedLocale->getTag();
		}
		$workflow = $workflows->default();
		$loadedTarget = null !== $targets ? $targets->get($normalizedType)?->load((int) $id) : null;
		if (null !== $targets && null === $loadedTarget) {
			return $this->json(['error' => 'Target not found'], Response::HTTP_NOT_FOUND);
		}
		$effectiveLockLocale = $workflow instanceof LocaleAwareSaveWorkflowInterface ? $contentLocale : null;
		if ($loadedTarget instanceof DbObject && null !== ($lockedResponse = $this->enforceExclusiveLock($request, $payload, $user, $loadedTarget, $normalizedType, (int) $id, $effectiveLockLocale))) {
			return $lockedResponse;
		}

		if (null !== $this->publishingManager) {
			$publishingType = $this->resolvePublishingType($type, (int) $id, $targets);
			try {
				$outcome = $this->publishingManager->requestPublish($publishingType, (int) $id, $user, $contentLocale);
			} catch (PrePublishCheckBlockedException $e) {
				return $this->json([
					'ok' => false,
					'error' => $e->getMessage(),
					'violations' => $e->getViolationsAsArray(),
				], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
			if (!$outcome['ok']) {
				return $this->json($outcome, Response::HTTP_CONFLICT);
			}

			return $this->json($outcome);
		}

		if ($loadedTarget instanceof DbObject && null !== $prePublishChecks) {
			try {
				$currentSite = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ?
					SiteRegistry::getCurrent() :
					null;
				$prePublishChecks->assertPasses($loadedTarget, $currentSite, $user, 'publish_now', [
					'content_locale' => $contentLocale,
				]);
			} catch (PrePublishCheckBlockedException $e) {
				return $this->json([
					'ok' => false,
					'error' => $e->getMessage(),
					'violations' => $e->getViolationsAsArray(),
				], Response::HTTP_UNPROCESSABLE_ENTITY);
			}
		}

		$result = $workflow instanceof LocaleAwareSaveWorkflowInterface && null !== $contentLocale ?
			$workflow->publishForLocale($type, (int) $id, $user, $contentLocale) :
			$workflow->publish($type, (int) $id, $user);

		return $this->json($result);
	}

	#[Route('/api/editor/settings/save', name: 'api_editor_settings_save', methods: ['POST'])]
	public function saveSettings(
		Request $request,
		PermissionChecker $permissionChecker,
		EditorSettingsManager $settingsManager,
		WorkflowAccessPolicy $workflowAccessPolicy,
		?AuditRecorder $auditRecorder = null,
		?CustomCssCompilerInterface $cssCompiler = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->mfaSatisfied()) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$payload = $this->payload($request);
		[$targetType, $targetId, $badRequest] = $this->resolveSettingsTarget($payload);
		if (null !== $badRequest) {
			return $badRequest;
		}
		$customHandler = $this->findHandlerForTarget($targetType);
		if (!in_array($targetType, ['page', 'template', 'reusable_block'], true) && null === $customHandler) {
			return $this->json(['error' => 'Settings target provider is unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
		}
		[$target, $targetError] = $this->authorizeAndLoadSettingsTarget(
			$user,
			$permissionChecker,
			$settingsManager,
			$targetType,
			$targetId,
			'write',
		);
		if (null !== $targetError || null === $target) {
			return $targetError ?? $this->json(['error' => 'Settings target not found'], Response::HTTP_NOT_FOUND);
		}
		if (null !== ($lockedResponse = $this->enforceSettingsExclusiveLock($request, $payload, $user, $target, $targetType, $targetId))) {
			return $lockedResponse;
		}
		$values = $payload['settings'] ?? null;
		if (!is_array($values)) {
			return $this->json(['error' => 'Settings must be an object'], Response::HTTP_BAD_REQUEST);
		}
		if (null !== $cssCompiler && isset($values['customCss']) && is_string($values['customCss']) && '' !== trim($values['customCss'])) {
			try {
				$cssCompiler->validate($values['customCss']);
			} catch (\InvalidArgumentException $exception) {
				return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
			}
		}
		$currentState = $settingsManager->state($target);
		foreach ($this->settingsHandlers as $handler) {
			try {
				$values = $handler->prepareSaveValues($targetType, $target, $values, $currentState);
			} catch (\InvalidArgumentException $exception) {
				return $this->json(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
			}
		}
		$currentEditingMode = (EditingModeOverride::tryFromNullable($target->getProperties()->get(EditingModeResolver::TARGET_PROPERTY_KEY)?->getValue()) ?? EditingModeOverride::Inherit)->value;
		$editingModeChanged = array_key_exists('editingMode', $values) && $values['editingMode'] !== $currentEditingMode;
		if ($editingModeChanged) {
			$normalizedSettingsType = 'page' === $targetType ? 'object' : $targetType;
			$lockPolicy = new EditorLockAccessPolicy($permissionChecker, $this->siteAccessPolicy);
			if (!$lockPolicy->canForceTakeover($user, $normalizedSettingsType, $target)) {
				return $this->json(['error' => 'Only publishers or administrators may change the editing mode.'], Response::HTTP_FORBIDDEN);
			}
		}
		$version = $payload['version'] ?? $request->headers->get('If-Match');
		if (null !== $version && (!is_scalar($version) || !ctype_digit((string) $version))) {
			return $this->json(['error' => 'Invalid settings version'], Response::HTTP_BAD_REQUEST);
		}

		$result = $settingsManager->save($target, $values, null === $version ? null : (string) $version, $user);
		if ($result['ok']) {
			if ($editingModeChanged && null !== $this->entityManager) {
				$override = EditingModeOverride::tryFromNullable($values['editingMode']);
				if (null !== $override) {
					$target->setProperty(EditingModeResolver::TARGET_PROPERTY_KEY, $override->value);
					$this->entityManager->persist($target);
					$this->entityManager->flush();
				}
			}
			$this->publishingManager?->onDraftSaved('page' === $targetType ? 'object' : $targetType, $targetId, $user);
			$auditRecorder?->record(
				summary: sprintf('Saved %s settings draft for #%d', $targetType, $targetId),
				action: 'updated',
				objectType: $this->auditObjectType($targetType),
				objectId: $targetId,
				details: ['targetType' => $targetType, 'version' => $result['version'], 'keys' => array_keys($values)],
			);
		}

		return $this->json($result, $result['conflict'] ? Response::HTTP_CONFLICT : Response::HTTP_OK);
	}

	#[Route('/api/editor/settings/publish', name: 'api_editor_settings_publish', methods: ['POST'])]
	public function publishSettings(
		Request $request,
		PermissionChecker $permissionChecker,
		EditorSettingsManager $settingsManager,
		WorkflowAccessPolicy $workflowAccessPolicy,
		?AuditRecorder $auditRecorder = null,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->mfaSatisfied()) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$payload = $this->payload($request);
		[$targetType, $targetId, $badRequest] = $this->resolveSettingsTarget($payload);
		if (null !== $badRequest) {
			return $badRequest;
		}
		$customHandler = $this->findHandlerForTarget($targetType);
		if (!in_array($targetType, ['page', 'template', 'reusable_block'], true) && null === $customHandler) {
			return $this->json(['error' => 'Settings target provider is unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
		}
		[$target, $targetError] = $this->authorizeAndLoadSettingsTarget(
			$user,
			$permissionChecker,
			$settingsManager,
			$targetType,
			$targetId,
			'publish',
		);
		if (null !== $targetError || null === $target) {
			return $targetError ?? $this->json(['error' => 'Settings target not found'], Response::HTTP_NOT_FOUND);
		}
		if (null !== ($lockedResponse = $this->enforceSettingsExclusiveLock($request, $payload, $user, $target, $targetType, $targetId))) {
			return $lockedResponse;
		}
		$version = $payload['version'] ?? $request->headers->get('If-Match');
		if (null !== $version && (!is_scalar($version) || !ctype_digit((string) $version))) {
			return $this->json(['error' => 'Invalid settings version'], Response::HTTP_BAD_REQUEST);
		}
		$ifMatch = null === $version ? null : (string) $version;
		$state = $settingsManager->state($target);
		foreach ($this->settingsHandlers as $handler) {
			$errorResponse = $handler->validateAndPreparePublish($targetType, $target, $state, $ifMatch);
			if (null !== $errorResponse) {
				return $errorResponse;
			}
		}

		if (null !== $this->publishingManager) {
			$outcome = $this->publishingManager->requestPublish('page' === $targetType ? 'object' : $targetType, $targetId, $user);
			if (!$outcome['ok']) {
				return $this->json($outcome, Response::HTTP_CONFLICT);
			}

			return $this->json($outcome);
		}

		$result = $settingsManager->publish($target, $ifMatch, $user);
		if ($result['ok']) {
			$auditRecorder?->record(
				summary: sprintf('Published %s settings for #%d', $targetType, $targetId),
				action: 'updated_configuration',
				objectType: $this->auditObjectType($targetType),
				objectId: $targetId,
				details: ['targetType' => $targetType, 'version' => $result['version']],
			);
		}

		return $this->json($result, $result['conflict'] ? Response::HTTP_CONFLICT : Response::HTTP_OK);
	}

	#[Route('/api/editor/render-block', name: 'api_editor_render_block', methods: ['POST'])]
	public function renderBlockFragment(
		Request $request,
		BlockRenderer $blockRenderer,
		PermissionChecker $permissionChecker,
		MfaAuthenticationGate $mfaGate,
		BlockTreeSanitizer $treeSanitizer,
	): Response {
		$user = $this->getUser();
		if (!$user instanceof User || !$mfaGate->allowsFullyAuthenticatedUser()) {
			return new Response('', Response::HTTP_UNAUTHORIZED);
		}
		if (
			!$this->can($user, $permissionChecker, 'template', 'write') &&
			!$this->can($user, $permissionChecker, 'page', 'write') &&
			!$this->can($user, $permissionChecker, 'reusable_block', 'write')
		) {
			return new Response('', Response::HTTP_FORBIDDEN);
		}
		$payload = $this->payload($request);
		$node = is_array($payload['block'] ?? null) ? $payload['block'] : ['type' => 'unknown'];
		$node = $treeSanitizer->sanitizeNode($node);
		$html = $blockRenderer->renderNode($node, new BlockRenderContext(editorMode: true, canEdit: true));

		return new Response($html, Response::HTTP_OK, ['Content-Type' => 'text/html; charset=utf-8']);
	}

	/**
	 * Mappable query-result fields for the block editor's binding picker:
	 * reflected object fields, whitelisted property columns, related-entity
	 * scalar fields and plugin-registered field functions.
	 */
	#[Route('/api/editor/query-fields', name: 'api_editor_query_fields', methods: ['GET'])]
	public function queryFields(
		Request $request,
		PermissionChecker $permissionChecker,
		QueryFieldCatalog $catalog,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User || (
			!$this->can($user, $permissionChecker, 'template', 'write') &&
			!$this->can($user, $permissionChecker, 'page', 'write')
		)) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		$objectType = trim($request->query->get('objectType', ''));
		$source = trim($request->query->get('source', 'objects'));

		return $this->json(['fields' => $catalog->fieldsForSource('' !== $source ? $source : 'objects', '' !== $objectType ? $objectType : null)]);
	}

	/**
	 * @return array{string, int|string, JsonResponse|null} [contextType, contextId, forbidden|null]
	 */
	private function resolveContext(
		?UserInterface $user,
		Request $request,
		PermissionChecker $pc,
		string $action,
	): array {
		if (null === $user) {
			return ['', $request->query->get('contextId') ?? '', $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN)];
		}
		$payload = $this->payload($request);
		$type = (string) ($payload['contextType'] ?? $request->query->get('contextType') ?? '');
		$id = $payload['contextId'] ?? $request->query->get('contextId');

		if (!$this->can($user, $pc, $type, $action)) {
			return [$type, $id, $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN)];
		}

		return [$type, $id, null];
	}

	private function can(?UserInterface $user, PermissionChecker $pc, string $type, string $action): bool
	{
		if (!$user instanceof User) {
			return false;
		}

		$provider = $this->targetRegistry?->get($type);
		if (null !== $provider && null !== $this->siteAccessPolicy && in_array($action, ['read', 'write', 'publish'], true)) {
			return $provider->canAccessContext($user, $pc, $this->siteAccessPolicy, $action);
		}

		// Mirrors FrontendConfigProvider::canEdit(); see ContentAccessPolicy.
		return new ContentAccessPolicy($pc, $this->siteAccessPolicy)->canAccessContext($user, $type, $action);
	}

	private function resolvePublishingType(string $type, int $id, ?RevisionTargetRegistry $targets): string
	{
		if ('object' !== $type || null === $targets) {
			return $type;
		}
		$target = $targets->get($type)?->load($id);

		return $target instanceof \iikiti\CMS\Entity\Object\CustomContentEntry ? 'customcontententry' : $type;
	}

	private function authorizeLoadedTarget(
		User $user,
		PermissionChecker $pc,
		RevisionTargetRegistry $targets,
		string $type,
		int $id,
		string $action,
	): ?JsonResponse {
		$provider = $targets->get($type);
		$target = $provider?->load($id);
		$blockTargetProvider = $this->targetRegistry?->get($type);
		if (null === $target && null !== $blockTargetProvider && null !== $this->entityManager) {
			$target = $blockTargetProvider->load($this->entityManager, $id);
			if (null === $target) {
				return $this->json(['ok' => false, 'conflict' => false, 'error' => 'Target not found'], Response::HTTP_NOT_FOUND);
			}
		}
		if (null === $target) {
			return null;
		}
		if (null !== $blockTargetProvider && null !== $this->siteAccessPolicy && in_array($action, ['read', 'write', 'publish'], true)) {
			if (!$blockTargetProvider->canAccessTarget($user, $target, $pc, $this->siteAccessPolicy, $action)) {
				return $this->json(['ok' => false, 'conflict' => false, 'error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
			}

			return null;
		}
		if (!new ContentAccessPolicy($pc, $this->siteAccessPolicy)->canAccessTarget($user, $type, $action, $target)) {
			return $this->json(['ok' => false, 'conflict' => false, 'error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		return null;
	}

	/**
	 * @return array{DbObject|null,JsonResponse|null}
	 */
	private function authorizeAndLoadSettingsTarget(
		User $user,
		PermissionChecker $pc,
		EditorSettingsManager $settingsManager,
		string $targetType,
		int $targetId,
		string $action,
	): array {
		$handler = $this->findHandlerForTarget($targetType);
		if (null !== $handler) {
			return $handler->authorizeAndLoadTarget($targetType, $targetId, $user, $action);
		}

		$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$target = $settingsManager->findTarget($targetType, $targetId, $currentSite);
		if (null === $target) {
			return [null, $this->json(['error' => 'Settings target not found'], Response::HTTP_NOT_FOUND)];
		}
		if (!$this->canSettingsTarget($user, $pc, $targetType, $action, $target)) {
			return [null, $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN)];
		}

		return [$target, null];
	}

	private function canSettingsTarget(
		User $user,
		PermissionChecker $pc,
		string $type,
		string $action,
		DbObject $target,
	): bool {
		return new ContentAccessPolicy($pc, $this->siteAccessPolicy)->canAccessTarget($user, $type, $action, $target);
	}

	private function auditObjectType(string $targetType): string
	{
		$handler = $this->findHandlerForTarget($targetType);
		if (null !== $handler) {
			$type = $handler->auditObjectType($targetType);
			if (null !== $type && '' !== $type) {
				return $type;
			}
		}

		$blockTargetProvider = $this->targetRegistry?->get($targetType);
		if (null !== $blockTargetProvider) {
			return $blockTargetProvider->auditObjectType();
		}

		return match ($targetType) {
			'template' => 'Template',
			'reusable_block' => 'ReusableBlock',
			default => 'Page',
		};
	}

	private function findHandlerForTarget(string $targetType): ?EditorSettingsHandlerInterface
	{
		foreach ($this->settingsHandlers as $handler) {
			if ($handler->supportsTarget($targetType)) {
				return $handler;
			}
		}

		return null;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function payload(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * @param array<mixed> $value
	 *
	 * @return array<mixed>
	 */
	private function stripCssPreviewData(array $value): array
	{
		foreach ($value as $key => $item) {
			if ('customCssCompiled' === $key) {
				unset($value[$key]);
			} elseif (is_array($item)) {
				$value[$key] = $this->stripCssPreviewData($item);
			}
		}

		return $value;
	}

	/**
	 * @param array<string,mixed> $payload
	 *
	 * @return array{string,int,JsonResponse|null}
	 */
	private function resolveSettingsTarget(array $payload): array
	{
		$type = $payload['targetType'] ?? null;
		$id = $payload['targetId'] ?? null;
		$validatedId = is_int($id) || is_string($id) ?
			filter_var((string) $id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) :
			false;
		$supportedTypes = ['page', 'template', 'reusable_block'];
		if (is_string($type) && null !== $this->findHandlerForTarget($type)) {
			$supportedTypes[] = $type;
		}
		if (!in_array($type, $supportedTypes, true) || false === $validatedId) {
			return ['', 0, $this->json(['error' => 'Invalid settings target'], Response::HTTP_BAD_REQUEST)];
		}

		return [$type, $validatedId, null];
	}

	/**
	 * Enforces exclusive-lock ownership when the target's effective editing mode
	 * is `exclusive`. Returns a `423 Locked` response on failure, or `null` when
	 * the write may proceed.
	 *
	 * @param array<string, mixed> $payload
	 */
	private function enforceExclusiveLock(
		Request $request,
		array $payload,
		User $user,
		DbObject $target,
		string $contextType,
		int $contextId,
		?string $contentLocale,
	): ?JsonResponse {
		if (null === $this->editingModeResolver || null === $this->lockManager) {
			return null;
		}

		$resolved = $this->editingModeResolver->resolveForTarget($target);
		if (EditingMode::Exclusive !== $resolved->effectiveMode) {
			return null;
		}

		$siteId = max(0, (int) $target->getSiteId());
		$lockKey = EditorLockKey::for($siteId, $contextType, $contextId, $contentLocale);
		$lockToken = $request->headers->get('X-Editor-Lock-Token') ?? (is_scalar($payload['lockToken'] ?? null) ? (string) $payload['lockToken'] : '');
		$tabId = $request->headers->get('X-Editor-Tab-Id') ?? (is_string($payload['tabId'] ?? null) ? $payload['tabId'] : '');

		$validation = $this->lockManager->validateWriteAccess(
			$lockKey,
			(int) ($user->getId() ?? 0),
			trim($tabId),
			trim($lockToken),
		);

		if ($validation->allowed) {
			return null;
		}

		return $this->json([
			'ok' => false,
			'locked' => true,
			'error' => 'This item is currently locked for editing by another user.',
			'lockHolder' => $validation->holder,
		], Response::HTTP_LOCKED);
	}

	/**
	 * Enforces exclusive locking for settings save/publish without trusting
	 * caller-supplied `contentLocale` (preventing fake-locale lock bypasses),
	 * while also allowing non-localized Page settings saves when the caller holds
	 * the active Template room lock on the same site.
	 *
	 * @param array<string, mixed> $payload
	 */
	private function enforceSettingsExclusiveLock(
		Request $request,
		array $payload,
		User $user,
		DbObject $target,
		string $targetType,
		int $targetId,
	): ?JsonResponse {
		if (null === $this->editingModeResolver || null === $this->lockManager) {
			return null;
		}

		$resolved = $this->editingModeResolver->resolveForTarget($target);
		if (EditingMode::Exclusive !== $resolved->effectiveMode) {
			return null;
		}

		$siteId = max(0, (int) $target->getSiteId());
		$userId = (int) ($user->getId() ?? 0);
		$lockToken = trim($request->headers->get('X-Editor-Lock-Token') ?? (is_scalar($payload['lockToken'] ?? null) ? (string) $payload['lockToken'] : ''));
		$tabId = trim($request->headers->get('X-Editor-Tab-Id') ?? (is_string($payload['tabId'] ?? null) ? $payload['tabId'] : ''));

		// Reject if any other user/tab holds an active lock on any locale of this target.
		$otherHolder = $this->lockManager->findActiveLockByOtherForTarget($siteId, $targetType, $targetId, $userId, $tabId);
		if (null !== $otherHolder) {
			return $this->json([
				'ok' => false,
				'locked' => true,
				'error' => 'This item is currently locked for editing by another user.',
				'lockHolder' => $otherHolder,
			], Response::HTTP_LOCKED);
		}

		// Primary check: caller holds the canonical target lock (default locale).
		$canonicalKey = EditorLockKey::for($siteId, $targetType, $targetId, null);
		$validation = $this->lockManager->validateWriteAccess($canonicalKey, $userId, $tabId, $lockToken);
		if ($validation->allowed) {
			return null;
		}

		// Secondary check: non-localized Page edited inside a Template room holds the template lock.
		$roomType = is_string($payload['roomContextType'] ?? null) ? $payload['roomContextType'] : '';
		$roomId = is_numeric($payload['roomContextId'] ?? null) ? (int) $payload['roomContextId'] : 0;
		if ('page' === $targetType && 'template' === $roomType && $roomId > 0) {
			$templateKey = EditorLockKey::for($siteId, 'template', $roomId, null);
			$templateValidation = $this->lockManager->validateWriteAccess($templateKey, $userId, $tabId, $lockToken);
			if ($templateValidation->allowed) {
				return null;
			}
		}

		return $this->json([
			'ok' => false,
			'locked' => true,
			'error' => 'This item is currently locked for editing by another user.',
			'lockHolder' => $validation->holder,
		], Response::HTTP_LOCKED);
	}

	private function mfaSatisfied(): bool
	{
		return null === $this->mfaGate || $this->mfaGate->allowsFullyAuthenticatedUser();
	}
}
