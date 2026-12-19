<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Controller\Page;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommercePayments\Service\PaymentGatewayRegistry;
use iikiti\Extension\EcommerceSubscriptions\EcommerceSubscriptionsBundle;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionPlan;
use iikiti\Extension\EcommerceSubscriptions\Service\DunningScheduleResolver;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionCardUpdateTokenService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Authenticated card-update landing pages:
 * - Email link route: GET /account/subscriptions/update-payment/{token}
 * - Tokenless portal route (used by Square nonce flow): GET /account/subscriptions/{id}/update-payment
 *
 * Uses Symfony's IS_AUTHENTICATED_FULLY gate so form_login + MFA TargetPathStorage
 * handle sign-in seamlessly without ever leaking tokens into /login query strings.
 */
#[RequiresPlugin(EcommerceSubscriptionsBundle::PLUGIN_SLUG)]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class SubscriptionCardUpdatePageController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly SubscriptionCardUpdateTokenService $tokenService,
		private readonly DunningScheduleResolver $scheduleResolver,
		private readonly PaymentGatewayRegistry $gatewayRegistry,
	) {
	}

	#[Route('/account/subscriptions/update-payment/{token}', name: 'ecommerce_subscription_card_update_page', methods: ['GET'])]
	public function show(string $token): Response
	{
		$user = $this->getUser();
		$siteId = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ?
			(int) (SiteRegistry::getCurrent()->getId() ?? 0) :
			0;
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : 0;

		$verifiedToken = $this->tokenService->verify($token, $siteId, $userId);
		if (null === $verifiedToken) {
			return $this->harden($this->render('@EcommerceSubscriptions/account/card_update.html.twig', [
				'valid' => false,
			], new Response('', Response::HTTP_NOT_FOUND)));
		}

		$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy([
			'id' => $verifiedToken->getSubscriptionId(),
			'siteId' => $siteId,
			'userId' => $userId,
		]);
		if (!$sub instanceof Subscription || null === $sub->getId()) {
			return $this->harden($this->render('@EcommerceSubscriptions/account/card_update.html.twig', [
				'valid' => false,
			], new Response('', Response::HTTP_NOT_FOUND)));
		}

		// Redirect immediately to the tokenless route so raw tokens never linger in browser history or referrers.
		return $this->harden($this->redirectToRoute(
			'ecommerce_subscription_card_update_direct_page',
			['id' => $sub->getId()],
			Response::HTTP_SEE_OTHER,
		));
	}

	#[Route('/account/subscriptions/{id}/update-payment', name: 'ecommerce_subscription_card_update_direct_page', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function showForSubscription(int $id): Response
	{
		$user = $this->getUser();
		$siteId = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ?
			(int) (SiteRegistry::getCurrent()->getId() ?? 0) :
			0;
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : 0;

		$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy([
			'id' => $id,
			'siteId' => $siteId,
			'userId' => $userId,
		]);
		if (!$sub instanceof Subscription) {
			return $this->harden($this->render('@EcommerceSubscriptions/account/card_update.html.twig', [
				'valid' => false,
			], new Response('', Response::HTTP_NOT_FOUND)));
		}

		// Mirror allowed-state check from StorefrontSubscriptionController.
		$isExhaustedPaused = Subscription::STATE_PAUSED === $sub->getState() && Subscription::DUNNING_EXHAUSTED === $sub->getDunningStatus();
		if (!in_array($sub->getState(), [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING, Subscription::STATE_PAST_DUE], true) && !$isExhaustedPaused) {
			return $this->harden($this->render('@EcommerceSubscriptions/account/card_update.html.twig', [
				'valid' => false,
			], new Response('', Response::HTTP_CONFLICT)));
		}

		return $this->renderForSubscription($sub, $siteId);
	}

	private function renderForSubscription(Subscription $sub, int $siteId): Response
	{
		$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
		$plan = $plan instanceof SubscriptionPlan ? $plan : null;
		$schedule = $this->scheduleResolver->resolveForSubscription($sub, $plan);
		$updater = $this->gatewayRegistry->getUpdater($sub->getGatewayCode());
		$supportsHosted = null !== $updater && $updater->supportsHostedUpdateSession();

		$nonceConfig = null;
		$squareSdkUrl = null;
		if (!$supportsHosted) {
			$nonceUpdater = $this->gatewayRegistry->getNonceUpdater($sub->getGatewayCode());
			if (null !== $nonceUpdater) {
				$cfg = $nonceUpdater->getClientConfig($siteId);
				if (null !== $cfg) {
					$nonceConfig = [
						'gatewayCode' => $nonceUpdater->getCode(),
						'environment' => $cfg['environment'],
						'applicationId' => $cfg['applicationId'],
						'locationId' => $cfg['locationId'],
					];
					if ('square' === $nonceUpdater->getCode()) {
						$squareSdkUrl = 'production' === $cfg['environment'] ?
							'https://web.squarecdn.com/v1/square.js' :
							'https://sandbox.web.squarecdn.com/v1/square.js';
					}
				}
			}
		}

		$response = $this->render('@EcommerceSubscriptions/account/card_update.html.twig', [
			'valid' => true,
			'subscription' => [
				'id' => $sub->getId(),
				'state' => $sub->getState(),
				'gracePeriodEndsAt' => $sub->getGracePeriodEndsAt()?->format('Y-m-d H:i \U\T\C'),
				'nextRetryAt' => $sub->getNextRetryAt()?->format('Y-m-d H:i \U\T\C'),
				'attemptCount' => $sub->getDunningAttemptCount(),
				'maxAttempts' => $schedule->getMaxAttempts(),
			],
			'plan' => null !== $plan ? [
				'id' => $plan->getId(),
				'amountMinor' => $plan->getPriceMinor(),
				'currencyCode' => $plan->getCurrencyCode(),
			] : null,
			'supportsHostedUpdate' => $supportsHosted,
			'nonceConfig' => $nonceConfig,
			'squareSdkUrl' => $squareSdkUrl,
		]);

		return $this->harden($response);
	}

	private function harden(Response $response): Response
	{
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('Referrer-Policy', 'no-referrer');
		$response->headers->set('X-Content-Type-Options', 'nosniff');

		return $response;
	}
}
