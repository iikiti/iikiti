<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Event\Subscriber\RequestLocaleSubscriber;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Response\Composition\JsonObjectComposer;
use iikiti\CMS\Security\ApiTokenManager;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Builds the front-end editor bootstrap config (`window.iikiti.config`) for the
 * page being rendered. Returns `null` when the current user is not authorised to
 * edit, so the live page stays clean (no editor markup/JS for visitors).
 */
final class FrontendConfigProvider
{
	/**
	 * @param array<string,mixed>                          $notificationDefaults
	 * @param iterable<FrontendConfigContributorInterface> $configContributors
	 */
	public function __construct(
		private readonly Security $security,
		private readonly PermissionChecker $permissionChecker,
		private readonly ApiTokenManager $tokenManager,
		private readonly PluginRegistry $plugins,
		/** @var array<string,mixed> */
		private readonly array $notificationDefaults = ['autoDismiss' => true, 'durationSeconds' => 10, 'position' => 'bottom-right'],
		#[Autowire('%env(string:INTERNAL_API_BASE_URL)%')]
		private readonly string $apiBaseUrl = '',
		private readonly ?RequestStack $requestStack = null,
		private readonly ?UserGroupRepository $userGroups = null,
		#[AutowireIterator('iikiti.cms.frontend_config_contributor')]
		private readonly iterable $configContributors = [],
		private readonly ?PluginActivationChecker $activationChecker = null,
		#[Autowire('%env(default::string:COLLAB_WS_URL)%')]
		private readonly ?string $collabWsUrl = null,
		private readonly ?SiteAccessPolicy $siteAccessPolicy = null,
		private readonly ?BlockEditorTargetRegistry $targetRegistry = null,
	) {
	}

	/**
	 * @param 'template'|'object'|'reusable_block'|string $contextType
	 * @param int                                         $version         Current draft version the editor must echo back as
	 *                                                                     `If-Match` on save (omit to keep the legacy 0 default)
	 * @param array<string,mixed>                         $settingsContext
	 *
	 * @return array<string,mixed>|null
	 */
	public function build(
		int $contextId,
		string $contextType,
		?User $user = null,
		int $version = 0,
		array $settingsContext = [],
		int $epoch = 0,
	): ?array {
		$user ??= $this->security->getUser();

		if (!$user instanceof User) {
			return null;
		}

		if (!$this->canEdit($user, $contextType)) {
			return null;
		}

		$customProvider = $this->targetRegistry?->get($contextType);
		$canPublish = match (true) {
			'reusable_block' === $contextType => $this->permissionChecker->canAccess($user, 'ReusableBlock', 'publish') ||
				$this->permissionChecker->canAccess($user, 'Template', 'publish'),
			'object' === $contextType => $this->permissionChecker->canAccess($user, 'Page', 'publish') ||
				$this->permissionChecker->canAccess($user, 'CustomContentEntry', 'publish'),
			null !== $customProvider && null !== $this->siteAccessPolicy && !in_array($contextType, ['template', 'page'], true) => $customProvider->canAccessContext($user, $this->permissionChecker, $this->siteAccessPolicy, 'publish'),
			default => $this->permissionChecker->canAccess($user, 'Page', 'publish') ||
				$this->permissionChecker->canAccess($user, 'Template', 'publish'),
		};
		$isGlobalAdmin = null !== $this->siteAccessPolicy && $this->siteAccessPolicy->isGlobalAdmin($user);
		$username = $user->getUsername() ?? '';
		$displayName = trim((string) ($user->getProperties()->get('displayName')?->getValue() ?? $username));
		if ('' === $displayName) {
			$displayName = $username;
		}

		$composer = new JsonObjectComposer();
		$composer->add([
			'canEdit' => true,
			'canPublish' => $canPublish,
			'isGlobalAdmin' => $isGlobalAdmin,
			'user' => [
				'id' => (int) ($user->getId() ?? 0),
				'username' => $username,
				'name' => $displayName,
				'color' => sprintf('#%06x', (abs(crc32($username)) & 0x7F7F7F) | 0x204060),
			],
			'apiBase' => '' === trim($this->apiBaseUrl) ? '/api' : rtrim($this->apiBaseUrl, '/').'/api',
			'apiSiteHost' => $this->apiSiteHost(),
			'apiSiteScheme' => $this->apiSiteScheme(),
			'apiToken' => $this->tokenManager->getOrCreateToken($user)->getToken(),
		], order: 10);
		$composer->add([
			'contextType' => $contextType,
			'contextId' => $contextId,
			'version' => $version,
			'epoch' => $epoch,
			'room' => $this->roomChannel($contextType, $contextId, $epoch, is_string($settingsContext['contentLocale'] ?? null) ? $settingsContext['contentLocale'] : null),
		], order: 20);
		$composer->add([
			'breakpoints' => ResponsiveBreakpoints::WIDTHS,
			'notifications' => $this->notifications($user),
			'timezone' => $user->getTimeZone()?->getId(),
			'locale' => $this->presentationLocale($user),
			'cacheGroups' => $this->cacheGroups(),
			'collabWsUrl' => is_string($this->collabWsUrl) && '' !== trim($this->collabWsUrl) ? trim($this->collabWsUrl) : null,
			'editingMode' => is_array($settingsContext['editingMode'] ?? null) ? $settingsContext['editingMode'] : [
				'effectiveMode' => 'collaborative',
				'source' => 'default',
				'targetSetting' => 'inherit',
				'siteSetting' => 'inherit',
				'applicationSetting' => 'collaborative',
			],
		], order: 30);
		$composer->add([
			'plugins' => $this->pluginEditorUis(),
		], order: 40);
		$composer->add([
			'settingsContextType' => $settingsContext['type'] ?? $contextType,
			'settingsContextId' => $settingsContext['id'] ?? $contextId,
			'settingsLabel' => $settingsContext['label'] ?? 'Template Settings',
			'settingsValues' => $settingsContext['values'] ?? [],
			'settingsVersion' => $settingsContext['version'] ?? 0,
			'settingsHasDraft' => $settingsContext['hasDraft'] ?? false,
			'settingsContextOptions' => $settingsContext['options'] ?? [],
			'contentLocale' => $settingsContext['contentLocale'] ?? null,
			'supportedLocales' => $settingsContext['supportedLocales'] ?? [],
			'headlessPreviewUrl' => $this->resolveHeadlessPreviewUrl(
				$contextType,
				$contextId,
				is_string($settingsContext['contentLocale'] ?? null) ? $settingsContext['contentLocale'] : null,
			),
		], order: 50);

		$order = 60;
		foreach ($this->configContributors as $contributor) {
			$contributed = $contributor->contributeConfig($contextId, $contextType, $user, $settingsContext);
			if ([] !== $contributed) {
				$composer->add($contributed, order: $order);
				$order += 10;
			}
		}

		return $composer->compose();
	}

	/**
	 * Whether the given (or current) user may author pages/templates. Used both to
	 * decide whether to emit the editor bootstrap config and — separately — to gate
	 * editor-only placeholder content (e.g. the "Edit this page with ?edit" hint)
	 * regardless of whether `?edit` is in the URL.
	 */
	public function canEdit(?UserInterface $user = null, ?string $contextType = null): bool
	{
		$user ??= $this->security->getUser();

		if (!$user instanceof User) {
			return false;
		}

		if ('reusable_block' === $contextType) {
			return $this->permissionChecker->canAccess($user, 'ReusableBlock', 'write') ||
				$this->permissionChecker->canAccess($user, 'Template', 'write');
		}
		if ('object' === $contextType) {
			return $this->permissionChecker->canAccess($user, 'Page', 'write') ||
				$this->permissionChecker->canAccess($user, 'CustomContentEntry', 'write');
		}
		if (null !== $contextType && !in_array($contextType, ['template', 'page'], true)) {
			$customProvider = $this->targetRegistry?->get($contextType);
			if (null !== $customProvider && null !== $this->siteAccessPolicy) {
				return $customProvider->canAccessContext($user, $this->permissionChecker, $this->siteAccessPolicy, 'write');
			}
		}

		return $this->permissionChecker->canAccess($user, 'Page', 'write') ||
			$this->permissionChecker->canAccess($user, 'Template', 'write');
	}

	public function canAccess(?UserInterface $user, string $objectType, string $action, ?DbObject $object = null): bool
	{
		return $user instanceof User && $this->permissionChecker->canAccess($user, $objectType, $action, $object);
	}

	private function roomChannel(string $contextType, int $contextId, int $epoch = 0, ?string $locale = null): string
	{
		$siteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;

		return RoomChannel::for($contextType, $contextId, $epoch, $siteId, $locale);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function notifications(User $user): array
	{
		$settings = $this->notificationDefaults;
		$prefs = $user->getPreferences()->getJson();
		$editor = is_array($prefs) && is_array($prefs['editor'] ?? null) ? $prefs['editor'] : [];
		$notif = is_array($editor['notifications'] ?? null) ? $editor['notifications'] : [];

		if (array_key_exists('autoDismiss', $notif)) {
			$settings['autoDismiss'] = (bool) $notif['autoDismiss'];
		}
		if (array_key_exists('durationSeconds', $notif)) {
			$settings['durationSeconds'] = (int) $notif['durationSeconds'];
		}
		if (array_key_exists('position', $notif) && is_string($notif['position'])) {
			$settings['position'] = $notif['position'];
		}

		return $settings;
	}

	/**
	 * @return list<array{slug:string, name:string, editor_ui:array<string,mixed>}>
	 */
	private function pluginEditorUis(): array
	{
		$uis = [];
		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ?
			SiteRegistry::getCurrent() :
			null;
		if (null === $site) {
			return [];
		}

		$enabledPlugins = null === $this->activationChecker ? $site->getEnabledPlugins() : [];
		foreach ($this->plugins->getManifests() as $manifest) {
			$isActive = null !== $this->activationChecker ?
				$this->activationChecker->isActiveForSite($manifest->slug, $site) :
				in_array($manifest->slug, $enabledPlugins, true);
			if (!$isActive) {
				continue;
			}
			$editorUi = $manifest->getEditorUi();
			if (null === $editorUi) {
				continue;
			}
			$uis[] = [
				'slug' => $manifest->slug,
				'name' => $manifest->name,
				'editor_ui' => $editorUi,
			];
		}

		return $uis;
	}

	private function apiSiteHost(): string
	{
		$request = $this->requestStack?->getCurrentRequest();
		$headerHost = $request?->headers->get('X-SITE-HOST');
		$host = null !== $headerHost && '' !== $headerHost ? $headerHost : ($request?->getHost() ?? '');

		return strtolower($host);
	}

	private function apiSiteScheme(): string
	{
		$request = $this->requestStack?->getCurrentRequest();
		$headerScheme = $request?->headers->get('X-SITE-SCHEME');
		$scheme = null !== $headerScheme && '' !== $headerScheme ? $headerScheme : ($request?->getScheme() ?? 'https');

		return in_array($scheme, ['http', 'https'], true) ? $scheme : 'https';
	}

	private function presentationLocale(User $user): string
	{
		$request = $this->requestStack?->getCurrentRequest();
		$context = $request?->attributes->get(RequestLocaleSubscriber::REQUEST_CONTEXT_ATTRIBUTE);
		$locale = is_array($context) ? ($context['presentation'] ?? null) : null;
		if (is_string($locale) && '' !== $locale) {
			return $locale;
		}

		return $user->getPreferredLocale()?->getTag() ?? str_replace('_', '-', $request?->getLocale() ?? 'en');
	}

	/** @return list<array{id:string,label:string}> */
	private function cacheGroups(): array
	{
		if (null === $this->userGroups || !SiteRegistry::hasCurrent()) {
			return [];
		}

		$siteId = SiteRegistry::getCurrent()->getId();
		if (null === $siteId) {
			return [];
		}

		$groups = [];
		foreach ($this->userGroups->findAvailableForSite((int) $siteId) as $group) {
			$id = $group->getId();
			if (null === $id) {
				continue;
			}
			$label = $group->getLabel();
			$name = $group->getName();
			$groups[] = [
				'id' => (string) $id,
				'label' => null !== $label && '' !== $label ? $label : (null !== $name && '' !== $name ? $name : sprintf('Group %s', $id)),
			];
		}

		return $groups;
	}

	private function resolveHeadlessPreviewUrl(string $contextType, int|string|null $contextId, ?string $contentLocale): ?string
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return null;
		}
		$delivery = SiteRegistry::getCurrent()->getConfiguration()->get('delivery');
		if (!is_array($delivery)) {
			return null;
		}
		$template = $delivery['previewUrlTemplate'] ?? null;
		if (!is_string($template) || '' === trim($template)) {
			return null;
		}
		$path = ltrim($this->requestStack?->getCurrentRequest()?->getPathInfo() ?? '', '/');
		$url = str_replace(
			['{path}', '{slug}', '{locale}', '{id}', '{type}'],
			[
				rawurlencode($path),
				rawurlencode(basename($path)),
				rawurlencode($contentLocale ?? ''),
				rawurlencode((string) ($contextId ?? '')),
				rawurlencode($contextType),
			],
			trim($template),
		);

		return '' !== $url ? $url : null;
	}
}
