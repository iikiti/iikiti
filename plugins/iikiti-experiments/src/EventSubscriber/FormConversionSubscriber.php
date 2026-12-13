<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\EventSubscriber;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Forms\Event\FormSubmissionEvent;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\UserGroupMembershipService;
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
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class FormConversionSubscriber implements EventSubscriberInterface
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
		private ?Security $security = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			FormSubmissionEvent::SUBMISSION_SUCCEEDED_AFTER => 'onFormSubmissionSucceeded',
		];
	}

	public function onFormSubmissionSucceeded(FormSubmissionEvent $event): void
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

		$request = $this->requestStack->getCurrentRequest();
		if (null === $request) {
			return;
		}

		$running = $this->repository->findRunningForSite($event->siteId);
		if ([] === $running) {
			return;
		}

		$consentState = $this->consentResolver->resolve($request, $site);
		$user = $this->security?->getUser();
		$userId = $user instanceof \iikiti\CMS\Entity\Object\User ? $user->getId() : null;
		$subjectKey = $consentState->getSubjectKey($userId);
		$utcDate = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d');
		$dailySecret = $this->consentResolver->dailySiteSecret($event->siteId, $utcDate);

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
				if (ExperimentGoal::TYPE_FORM_SUBMIT !== $goal->getGoalType() || null === $goal->getId()) {
					continue;
				}
				$cfg = $goal->getConfigJson();
				$targetSlug = is_string($cfg['formSlug'] ?? null) ? $cfg['formSlug'] : null;
				$targetFormId = is_numeric($cfg['formId'] ?? null) ? (int) $cfg['formId'] : null;
				if (null !== $targetSlug && '' !== $targetSlug && $targetSlug !== $event->formSlug) {
					continue;
				}
				if (null !== $targetFormId && $targetFormId > 0 && $targetFormId !== $event->formId) {
					continue;
				}

				if (Experiment::KIND_PERSONALIZATION === $experiment->getKind()) {
					$visitorContext ??= new VisitorContext(
						userId: $userId,
						userGroupIds: null !== $userId ? $this->groupMembershipService->getEffectiveGroupIdsForUser($userId) : [],
						locale: $request->getLocale(),
						ecommerce: $this->ecommerceResolver->resolve($site, $userId, $request),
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

				$dedupKey = hash_hmac('sha256', sprintf('form:%d:%d:%d:%s:%s', $event->siteId, $experimentId, $goal->getId(), $subjectKey, (string) ($event->submissionId ?? $utcDate)), $dailySecret);
				$this->messageBus->dispatch(new RecordExperimentEventMessage(
					siteId: $event->siteId,
					experimentId: $experimentId,
					variantId: $variant->getId(),
					goalId: $goal->getId(),
					bucketDate: $utcDate,
					consentState: $consentState->getConsentStateLabel(),
					dedupKey: $dedupKey,
				));
			}
		}
	}
}
