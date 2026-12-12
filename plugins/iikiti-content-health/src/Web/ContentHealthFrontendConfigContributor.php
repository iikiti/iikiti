<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Web;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\BlockEditor\FrontendConfigContributorInterface;
use iikiti\Extension\ContentHealth\Entity\ContentHealthReviewState;
use iikiti\Extension\ContentHealth\Service\ContentHealthSettings;

final readonly class ContentHealthFrontendConfigContributor implements FrontendConfigContributorInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private ContentHealthSettings $settings,
		private EntityManagerInterface $entityManager,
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
		if (!$this->activationChecker->isActiveForSite(ContentHealthSettings::PLUGIN_SLUG, $site)) {
			return [];
		}

		$siteSettings = $this->settings->forSite($site);
		$reviewState = null;
		if ($contextId > 0) {
			try {
				$state = $this->entityManager->getRepository(ContentHealthReviewState::class)->findOneBy([
					'siteId' => (int) $site->getId(),
					'objectType' => strtolower($contextType),
					'objectId' => $contextId,
				]);
				if ($state instanceof ContentHealthReviewState) {
					$reviewState = $state->toArray();
				}
			} catch (TableNotFoundException) {
				$reviewState = null;
			}
		}

		return [
			'contentHealth' => [
				'wcagMode' => $siteSettings['wcag_mode'],
				'defaultReviewCadenceDays' => $siteSettings['default_review_cadence_days'],
				'reviewState' => $reviewState,
			],
		];
	}
}
