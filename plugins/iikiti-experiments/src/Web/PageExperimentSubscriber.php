<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\Web;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Geo\GeoResolverInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\Experiments\Entity\Experiment;
use iikiti\Extension\Experiments\ExperimentsBundle;
use iikiti\Extension\Experiments\Repository\ExperimentRepository;
use iikiti\Extension\Experiments\Service\DeterministicBucketer;
use iikiti\Extension\Experiments\Service\EcommerceSegmentResolver;
use iikiti\Extension\Experiments\Service\ExperimentConsentResolver;
use iikiti\Extension\Experiments\Service\PersonalizationRuleEvaluator;
use iikiti\Extension\Experiments\Service\VisitorContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Handles server-side page-level experiment redirects for authenticated / non-edge-cached
 * requests, enforcing ContentObjectAccessGuard and private no-store cache headers.
 */
final readonly class PageExperimentSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private ExperimentRepository $repository,
		private DeterministicBucketer $bucketer,
		private ExperimentConsentResolver $consentResolver,
		private PersonalizationRuleEvaluator $ruleEvaluator,
		private EcommerceSegmentResolver $ecommerceResolver,
		private UserGroupMembershipService $groupMembershipService,
		private EntityManagerInterface $entityManager,
		private ContentObjectAccessGuard $accessGuard,
		private ?Security $security = null,
		private ?PluginActivationChecker $activationChecker = null,
		private ?GeoResolverInterface $geoResolver = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			KernelEvents::RESPONSE => ['onKernelResponse', -30],
		];
	}

	public function onKernelResponse(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}
		$request = $event->getRequest();
		if ('GET' !== $request->getMethod() || true === $request->attributes->get('_iikiti_edge_candidate')) {
			return;
		}
		if (Response::HTTP_OK !== $event->getResponse()->getStatusCode()) {
			return;
		}

		$user = $this->security?->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return;
		}
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || null === $site->getId()) {
			return;
		}
		$active = null !== $this->activationChecker ?
			$this->activationChecker->isActiveForSite(ExperimentsBundle::PLUGIN_SLUG, $site) :
			in_array(ExperimentsBundle::PLUGIN_SLUG, $site->getEnabledPlugins(), true);
		if (!$active) {
			return;
		}

		$siteId = (int) $site->getId();
		$running = $this->repository->findRunningForSite($siteId);
		$pageExperiments = array_values(array_filter(
			$running,
			static fn (Experiment $e): bool => Experiment::SCOPE_PAGE === $e->getScope() && Experiment::DELIVERY_REDIRECT === $e->getDeliveryMode(),
		));
		if ([] === $pageExperiments) {
			return;
		}

		$userId = (int) $user->getId();
		$consentState = $this->consentResolver->resolve($request, $site);
		$subjectKey = $consentState->getSubjectKey($userId);
		$context = new VisitorContext(
			userId: $userId,
			userGroupIds: $this->groupMembershipService->getEffectiveGroupIdsForUser($userId),
			locale: $request->getLocale(),
			ecommerce: $this->ecommerceResolver->resolve($site, $userId, $request),
			geo: $this->geoResolver?->resolve($request),
		);

		foreach ($pageExperiments as $experiment) {
			$variant = null;
			if (Experiment::KIND_PERSONALIZATION === $experiment->getKind()) {
				foreach ($experiment->getVariants() as $v) {
					if (!$v->isControl() && $this->ruleEvaluator->matches($v->getRulesJson(), $context)) {
						$variant = $v;
						break;
					}
				}
			} elseif ($this->bucketer->isInTrafficAllocation($experiment->getBucketingSalt(), $subjectKey, $experiment->getTrafficAllocationBps())) {
				$inputs = [];
				foreach ($experiment->getVariants() as $v) {
					$inputs[] = ['key' => $v->getVariantKey(), 'weightBps' => $v->getWeightBps()];
				}
				$key = $this->bucketer->selectVariant($experiment->getBucketingSalt(), $subjectKey, $inputs);
				$variant = null !== $key ? $experiment->findVariantByKey($key) : null;
			}

			if (null === $variant || $variant->isControl()) {
				continue;
			}
			$payload = $variant->getPayloadJson();
			$redirectUrl = is_string($payload['redirectPath'] ?? null) ? trim($payload['redirectPath']) : '';
			$targetPageId = is_numeric($payload['pageId'] ?? null) ? (int) $payload['pageId'] : null;
			if (null !== $targetPageId && $targetPageId > 0) {
				$page = $this->entityManager->find(Page::class, $targetPageId);
				if (!$page instanceof Page || (int) $page->getSiteId() !== $siteId || !$this->accessGuard->canView($user, $page, $site)) {
					continue;
				}
			}
			if ('' !== $redirectUrl && str_starts_with($redirectUrl, '/') && !str_starts_with($redirectUrl, '//') && $redirectUrl !== $request->getPathInfo()) {
				$event->setResponse(new RedirectResponse($redirectUrl, Response::HTTP_FOUND, [
					'Cache-Control' => 'private, no-store',
					'Vary' => 'Cookie, Authorization, X-AUTH-TOKEN',
				]));

				return;
			}
		}
	}
}
