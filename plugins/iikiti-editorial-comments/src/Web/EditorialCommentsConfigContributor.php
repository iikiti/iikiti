<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Web;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\BlockEditor\FrontendConfigContributorInterface;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;
use iikiti\Extension\EditorialComments\Repository\EditorialCommentThreadRepository;
use iikiti\Extension\EditorialComments\Service\EditorialCommentsSettings;

final readonly class EditorialCommentsConfigContributor implements FrontendConfigContributorInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private EditorialCommentsSettings $settings,
		private EditorialCommentThreadRepository $threads,
	) {
	}

	#[\Override]
	public function contributeConfig(int $contextId, string $contextType, User $user, array $settingsContext): array
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return [];
		}
		$site = SiteRegistry::getCurrent();
		if (null === $site->getId()) {
			return [];
		}
		if (!$this->activationChecker->isActiveForSite(EditorialCommentsBundle::PLUGIN_SLUG, $site)) {
			return [];
		}

		$locale = is_string($settingsContext['contentLocale'] ?? null) && '' !== trim($settingsContext['contentLocale']) ?
			trim($settingsContext['contentLocale']) :
			null;

		return [
			'editorialComments' => [
				'enabled' => true,
				'policy' => $this->settings->forSite($site)['unresolved_publish_policy'],
				'openThreadCount' => $this->threads->countOpenForTarget((int) $site->getId(), $contextType, $contextId, $locale),
			],
		];
	}
}
