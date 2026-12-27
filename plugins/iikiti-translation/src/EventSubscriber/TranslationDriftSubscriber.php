<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\EventSubscriber;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Translation\Service\TranslatableTargetRegistry;
use iikiti\Extension\Translation\Service\TranslationDriftService;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;

/**
 * Listens for Symfony Workflow `completed` transitions dispatched by
 * `WorkflowInstanceRuntime::applyNamedTransition()` where the subject is a
 * `WorkflowInstance`. Works for interactive publishes, scheduled cron publishes,
 * and `applySystemTransition()` alike (even when `SiteRegistry` has no current site).
 */
final readonly class TranslationDriftSubscriber implements EventSubscriberInterface
{
	private const PLUGIN_SLUG = 'iikiti-translation';
	private const PUBLISH_TRANSITIONS = ['publish_now', 'publish_scheduled', 'publish'];

	public function __construct(
		private PluginActivationChecker $activationChecker,
		private TranslatableTargetRegistry $targetRegistry,
		private TranslationDriftService $driftService,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			'workflow.completed' => 'onWorkflowCompleted',
		];
	}

	public function onWorkflowCompleted(CompletedEvent $event): void
	{
		$transition = $event->getTransition();
		if (null === $transition || !in_array($transition->getName(), self::PUBLISH_TRANSITIONS, true)) {
			return;
		}

		$instance = $event->getSubject();
		$site = null;
		$target = null;

		if ($instance instanceof WorkflowInstance) {
			$site = $instance->getSite();
			$runtime = $instance->getRuntimeSubject();
			if ($runtime instanceof DbObject) {
				$target = $runtime;
			} elseif (null !== $site && null !== $instance->getSubjectType() && null !== $instance->getSubjectId()) {
				$provider = $this->targetRegistry->get(strtolower($instance->getSubjectType()));
				if (null !== $provider && ctype_digit($instance->getSubjectId())) {
					$target = $provider->loadObject((int) $site->getId(), (int) $instance->getSubjectId());
				}
			}
		} elseif ($instance instanceof DbObject) {
			$target = $instance;
		}

		if (!$target instanceof DbObject || null === $target->getId() || !$site instanceof Site) {
			return;
		}
		if ((int) $site->getId() !== (int) $target->getSiteId()) {
			return;
		}
		if (!$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			return;
		}

		$shortName = strtolower(new \ReflectionClass($target)->getShortName());
		if (null === $this->targetRegistry->get($shortName)) {
			return;
		}

		$this->driftService->refreshObject($site, $shortName, $target);
	}
}
