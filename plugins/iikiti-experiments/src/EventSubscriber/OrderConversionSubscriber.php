<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\EventSubscriber;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\EcommerceCore\Event\OrderPlacedEvent;
use iikiti\Extension\Experiments\Entity\Experiment;
use iikiti\Extension\Experiments\Entity\ExperimentGoal;
use iikiti\Extension\Experiments\ExperimentsBundle;
use iikiti\Extension\Experiments\Message\RecordExperimentEventMessage;
use iikiti\Extension\Experiments\Repository\ExperimentRepository;
use iikiti\Extension\Experiments\Service\DeterministicBucketer;
use iikiti\Extension\Experiments\Service\EcommerceSegmentResolver;
use iikiti\Extension\Experiments\Service\ExperimentConsentResolver;
use iikiti\Extension\Experiments\Service\PersonalizationRuleEvaluator;
use iikiti\Extension\Experiments\Service\VisitorContext;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Soft-coupled subscriber attributing checkout orders to active `checkout_order` experiment goals.
 */
final readonly class OrderConversionSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private ExperimentRepository $repository,
		private DeterministicBucketer $bucketer,
		private ExperimentConsentResolver $consentResolver,
		private PersonalizationRuleEvaluator $ruleEvaluator,
		private EcommerceSegmentResolver $ecommerceResolver,
		private UserGroupMembershipService $groupMembershipService,
		private RequestStack $requestStack,
		private MessageBusInterface $messageBus,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		if (!class_exists(OrderPlacedEvent::class)) {
			return [];
		}

		return [
			OrderPlacedEvent::class => 'onOrderPlaced',
		];
	}

	public function onOrderPlaced(OrderPlacedEvent $event): void
	{
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || (int) $site->getId() !== $event->siteId) {
			return;
		}
		$active = null !== $this->activationChecker ?
			$this->activationChecker->isActiveForSite(ExperimentsBundle::PLUGIN_SLUG, $site) :
			in_array(ExperimentsBundle::PLUGIN_SLUG, $site->getEnabledPlugins(), true);
		if (!$active) {
			return;
		}

		$running = $this->repository->findRunningForSite($event->siteId);
		if ([] === $running) {
			return;
		}

		$request = $this->requestStack->getCurrentRequest();
		$consentState = null !== $request ? $this->consentResolver->resolve($request, $site) : null;
		$subjectKey = null !== $consentState ?
			$consentState->getSubjectKey($event->userId) :
			(null !== $event->userId ? 'u:'.$event->userId : 'order:'.$event->orderId);
		$consentLabel = null !== $consentState ? $consentState->getConsentStateLabel() : 'cookieless';
		$utcDate = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d');
		// Non-rotating site secret ensures 30-day order deduplication remains stable across UTC midnight.
		$orderSecret = $this->consentResolver->orderDedupSecret($event->siteId);

		$exclusionGroups = [];
		foreach ($running as $exp) {
			if (null !== $exp->getExclusionGroup()) {
				$exclusionGroups[$exp->getExclusionGroup()][] = $exp->getSlug();
			}
		}

		$visitorContext = null;

		foreach ($running as $experiment) {
			$experimentId = $experiment->getId();
			if (null === $experimentId) {
				continue;
			}
			$exclGroup = $experiment->getExclusionGroup();
			if (null !== $exclGroup && isset($exclusionGroups[$exclGroup])) {
				if ($this->bucketer->selectExclusionGroupExperiment($event->siteId, $exclGroup, $subjectKey, $exclusionGroups[$exclGroup]) !== $experiment->getSlug()) {
					continue;
				}
			}

			foreach ($experiment->getGoals() as $goal) {
				if (ExperimentGoal::TYPE_CHECKOUT_ORDER !== $goal->getGoalType() || null === $goal->getId()) {
					continue;
				}
				$cfg = $goal->getConfigJson();
				$minOrderTotal = is_numeric($cfg['minOrderTotalMinor'] ?? null) ? (int) $cfg['minOrderTotalMinor'] : 0;
				if ($minOrderTotal > 0 && $event->totalMinor < $minOrderTotal) {
					continue;
				}

				if (Experiment::KIND_PERSONALIZATION === $experiment->getKind()) {
					$visitorContext ??= new VisitorContext(
						userId: $event->userId,
						userGroupIds: null !== $event->userId ? $this->groupMembershipService->getEffectiveGroupIdsForUser($event->userId) : [],
						locale: $request?->getLocale() ?? 'en',
						ecommerce: $this->ecommerceResolver->resolve($site, $event->userId, $request),
					);
					$variant = $experiment->getControlVariant();
					foreach ($experiment->getVariants() as $v) {
						if (!$v->isControl() && $this->ruleEvaluator->matches($v->getRulesJson(), $visitorContext)) {
							$variant = $v;
							break;
						}
					}
				} else {
					if (!$this->bucketer->isInTrafficAllocation($experiment->getBucketingSalt(), $subjectKey, $experiment->getTrafficAllocationBps())) {
						continue;
					}
					$variantInputs = [];
					foreach ($experiment->getVariants() as $v) {
						$variantInputs[] = ['key' => $v->getVariantKey(), 'weightBps' => $v->getWeightBps()];
					}
					$variantKey = $this->bucketer->selectVariant($experiment->getBucketingSalt(), $subjectKey, $variantInputs);
					$variant = null !== $variantKey ? $experiment->findVariantByKey($variantKey) : null;
				}

				if (null === $variant || null === $variant->getId()) {
					continue;
				}

				$dedupKey = hash_hmac('sha256', sprintf('order:%d:%d:%d:%d', $event->siteId, $experimentId, $goal->getId(), $event->orderId), $orderSecret);
				$this->messageBus->dispatch(new RecordExperimentEventMessage(
					siteId: $event->siteId,
					experimentId: $experimentId,
					variantId: $variant->getId(),
					goalId: $goal->getId(),
					bucketDate: $utcDate,
					consentState: $consentLabel,
					dedupKey: $dedupKey,
					dedupTtlSeconds: 30 * 86400,
					revenueMinor: $event->totalMinor,
					currencyCode: $event->currencyCode,
				));
			}
		}
	}
}
