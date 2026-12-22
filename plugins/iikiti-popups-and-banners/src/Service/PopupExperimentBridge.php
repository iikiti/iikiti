<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Experiments\Entity\Experiment;
use iikiti\Extension\Experiments\ExperimentsBundle;
use iikiti\Extension\Experiments\Repository\ExperimentRepository;
use iikiti\Extension\Experiments\Service\DeterministicBucketer;
use iikiti\Extension\Experiments\Service\ExperimentConsentResolver;
use iikiti\Extension\Experiments\Service\PersonalizationRuleEvaluator;
use iikiti\Extension\Experiments\Service\VisitorContext;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;
use Symfony\Component\HttpFoundation\Request;

/**
 * Optional soft-integration bridge to `iikiti-experiments`.
 * When `iikiti-experiments` is not installed or not active on the site,
 * all methods degrade cleanly without errors.
 */
final readonly class PopupExperimentBridge
{
	public function __construct(
		private ?PluginActivationChecker $activationChecker = null,
		private ?ExperimentRepository $experimentRepository = null,
		private ?DeterministicBucketer $bucketer = null,
		private ?ExperimentConsentResolver $consentResolver = null,
		private ?PersonalizationRuleEvaluator $ruleEvaluator = null,
	) {
	}

	public function isAvailableForSite(Site $site): bool
	{
		if (null === $this->experimentRepository || null === $this->bucketer || null === $this->consentResolver) {
			return false;
		}
		if (null !== $this->activationChecker) {
			return $this->activationChecker->isActiveForSite(ExperimentsBundle::PLUGIN_SLUG, $site);
		}

		return in_array(ExperimentsBundle::PLUGIN_SLUG, $site->getEnabledPlugins(), true);
	}

	public function hasExperimentForSite(int $siteId, int $experimentId): bool
	{
		if (null === $this->experimentRepository) {
			return false;
		}

		return $this->experimentRepository->findForSite($siteId, $experimentId) instanceof Experiment;
	}

	/**
	 * Returns valid variant keys for beacon validation so attackers cannot bloat
	 * `popup_daily_rollups` with arbitrary `variant_key` strings.
	 *
	 * @return list<string>
	 */
	public function getValidVariantKeys(int $siteId, ?int $experimentId): array
	{
		if (null === $experimentId || null === $this->experimentRepository) {
			return ['default'];
		}

		$experiment = $this->experimentRepository->findForSite($siteId, $experimentId);
		if (!$experiment instanceof Experiment) {
			return ['default'];
		}

		$keys = ['default'];
		foreach ($experiment->getVariants() as $variant) {
			$keys[] = $variant->getVariantKey();
		}

		return array_values(array_unique($keys));
	}

	/**
	 * @return array{variantKey: string, payload: array<string, mixed>, experimentId: int}|null
	 */
	public function resolveVariant(PopupCampaign $campaign, Request $request, Site $site, ?VisitorContext $visitorContext = null): ?array
	{
		$experimentId = $campaign->getExperimentId();
		if (null === $experimentId || !$this->isAvailableForSite($site)) {
			return null;
		}

		$experiment = $this->experimentRepository?->findForSite((int) $site->getId(), $experimentId);
		if (!$experiment instanceof Experiment || Experiment::STATUS_RUNNING !== $experiment->getStatus()) {
			return null;
		}

		$consentState = $this->consentResolver?->resolve($request, $site);
		if (null === $consentState) {
			return null;
		}

		$subjectKey = $consentState->consented && null !== $consentState->visitorId ?
			$consentState->visitorId :
			$consentState->ephemeralSeed;

		if (Experiment::KIND_PERSONALIZATION === $experiment->getKind()) {
			if (null === $visitorContext || null === $this->ruleEvaluator) {
				return null;
			}
			foreach ($experiment->getVariants() as $variant) {
				if ($this->ruleEvaluator->matches($variant->getRulesJson(), $visitorContext)) {
					return [
						'variantKey' => $variant->getVariantKey(),
						'payload' => $variant->getPayloadJson(),
						'experimentId' => (int) $experiment->getId(),
					];
				}
			}

			return null;
		}

		if (null === $this->bucketer || !$this->bucketer->isInTrafficAllocation($experiment->getBucketingSalt(), $subjectKey, $experiment->getTrafficAllocationBps())) {
			return null;
		}

		$variantWeights = [];
		$variantByKey = [];
		foreach ($experiment->getVariants() as $v) {
			$variantWeights[] = ['key' => $v->getVariantKey(), 'weightBps' => $v->getWeightBps()];
			$variantByKey[$v->getVariantKey()] = $v;
		}
		$assignedKey = $this->bucketer->selectVariant($experiment->getBucketingSalt(), $subjectKey, $variantWeights);
		if (null === $assignedKey || !isset($variantByKey[$assignedKey])) {
			return null;
		}
		$assigned = $variantByKey[$assignedKey];

		return [
			'variantKey' => $assigned->getVariantKey(),
			'payload' => $assigned->getPayloadJson(),
			'experimentId' => (int) $experiment->getId(),
		];
	}

	/**
	 * @return list<array{id: int, slug: string, name: string, status: string, scope: string}>
	 */
	public function listPopupExperiments(Site $site): array
	{
		if (!$this->isAvailableForSite($site) || null === $this->experimentRepository) {
			return [];
		}

		$siteId = (int) $site->getId();
		$experiments = $this->experimentRepository->findRunningForSite($siteId);
		$items = [];
		foreach ($experiments as $exp) {
			if (in_array($exp->getScope(), [Experiment::SCOPE_POPUP, Experiment::SCOPE_BLOCK], true)) {
				$items[] = [
					'id' => (int) $exp->getId(),
					'slug' => $exp->getSlug(),
					'name' => $exp->getName(),
					'status' => $exp->getStatus(),
					'scope' => $exp->getScope(),
				];
			}
		}

		return $items;
	}
}
