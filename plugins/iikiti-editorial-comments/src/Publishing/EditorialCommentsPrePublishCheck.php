<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Publishing;

use iikiti\CMS\Content\Publishing\PrePublishCheckInterface;
use iikiti\CMS\Content\Publishing\PrePublishCheckViolation;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;
use iikiti\Extension\EditorialComments\Repository\EditorialCommentThreadRepository;
use iikiti\Extension\EditorialComments\Service\EditorialCommentsSettings;

/**
 * Blocks approve/publish_now/schedule/reschedule server-side when a site sets
 * `unresolved_publish_policy = block` and open editorial review threads exist.
 * Intentionally skips cron-time `publish_scheduled` so scheduled releases are
 * not silently broken by late comments.
 */
final readonly class EditorialCommentsPrePublishCheck implements PrePublishCheckInterface
{
	public const array GATED_TRANSITIONS = ['approve', 'publish_now', 'schedule', 'reschedule'];

	public function __construct(
		private PluginActivationChecker $activationChecker,
		private EditorialCommentsSettings $settings,
		private EditorialCommentThreadRepository $threads,
	) {
	}

	#[\Override]
	public function check(
		DbObject $object,
		?Site $site,
		?User $actor,
		string $transition,
		array $context = [],
	): array {
		if (!in_array($transition, self::GATED_TRANSITIONS, true)) {
			return [];
		}

		$resolvedSite = $site;
		if (null === $resolvedSite && SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
			$resolvedSite = SiteRegistry::getCurrent();
		}
		if (!$resolvedSite instanceof Site || null === $resolvedSite->getId()) {
			return [];
		}
		if (!$this->activationChecker->isActiveForSite(EditorialCommentsBundle::PLUGIN_SLUG, $resolvedSite)) {
			return [];
		}

		if ('block' !== $this->settings->forSite($resolvedSite)['unresolved_publish_policy']) {
			return [];
		}

		$objectId = $object->getId();
		if (null === $objectId) {
			return [];
		}

		$contextType = match (true) {
			$object instanceof Template => 'template',
			$object instanceof ReusableBlock => 'reusable_block',
			default => 'object',
		};
		$locale = is_string($context['content_locale'] ?? null) && '' !== trim($context['content_locale']) ?
			trim($context['content_locale']) :
			null;

		$openCount = $this->threads->countOpenForTarget((int) $resolvedSite->getId(), $contextType, (int) $objectId, $locale);
		if ($openCount <= 0) {
			return [];
		}

		return [
			new PrePublishCheckViolation(
				code: 'editorial_comments.unresolved_threads',
				message: sprintf('Resolve %d open editorial review thread(s) before continuing.', $openCount),
				severity: PrePublishCheckViolation::SEVERITY_ERROR,
			),
		];
	}
}
