<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommercePayments\Service\PaymentGatewayRegistry;
use iikiti\Extension\EcommerceSubscriptions\EcommerceSubscriptionsBundle;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionDunningAttempt;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionPlan;
use iikiti\Extension\EcommerceSubscriptions\Service\DunningScheduleResolver;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionCardUpdateService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionCardUpdateTokenService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionDunningService;
use iikiti\Extension\EcommerceSubscriptions\Service\SubscriptionManagementService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceSubscriptionsBundle::PLUGIN_SLUG)]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/api/ecommerce/v1/account/subscriptions')]
final class StorefrontSubscriptionController extends AbstractController
{
	public function __construct(
		private readonly SubscriptionManagementService $managementService,
		#[Autowire(service: 'limiter.ecommerce_subscription_manage')]
		private readonly RateLimiterFactory $subscriptionManageLimiter,
		#[Autowire(service: 'limiter.ecommerce_subscription_card_update')]
		private readonly RateLimiterFactory $cardUpdateLimiter,
		private readonly EntityManagerInterface $entityManager,
		private readonly SubscriptionCardUpdateTokenService $tokenService,
		private readonly SubscriptionCardUpdateService $cardUpdateService,
		private readonly SubscriptionDunningService $dunningService,
		private readonly DunningScheduleResolver $scheduleResolver,
		private readonly PaymentGatewayRegistry $gatewayRegistry,
	) {
	}

	#[Route('', name: 'api_ecommerce_v1_account_subscriptions_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->subscriptionManageLimiter->create('sub_read_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		return $this->privateJson([
			'items' => $this->managementService->listForUser($siteId, $userId),
			'availablePlans' => $this->managementService->listAvailablePlans($siteId),
		]);
	}

	#[Route('/{id}', name: 'api_ecommerce_v1_account_subscriptions_detail', requirements: ['id' => '\d+'], methods: ['GET'])]
	public function detail(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->subscriptionManageLimiter->create('sub_read_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$detail = $this->managementService->getDetailForUser($siteId, $userId, $id);
		if (null === $detail) {
			return $this->privateJson(['error' => 'Subscription not found.'], 404);
		}

		return $this->privateJson($detail);
	}

	#[Route('/{id}/pause', name: 'api_ecommerce_v1_account_subscriptions_pause', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function pause(int $id, Request $request): JsonResponse
	{
		return $this->mutate($request, fn (int $siteId, int $userId) => $this->managementService->pause($siteId, $userId, $id));
	}

	#[Route('/{id}/resume', name: 'api_ecommerce_v1_account_subscriptions_resume', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function resume(int $id, Request $request): JsonResponse
	{
		return $this->mutate($request, fn (int $siteId, int $userId) => $this->managementService->resume($siteId, $userId, $id));
	}

	#[Route('/{id}/cancel', name: 'api_ecommerce_v1_account_subscriptions_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function cancel(int $id, Request $request): JsonResponse
	{
		$payload = json_decode($request->getContent(), true);
		$immediate = is_array($payload) && (bool) ($payload['immediate'] ?? false);

		return $this->mutate($request, fn (int $siteId, int $userId) => $this->managementService->cancel($siteId, $userId, $id, $immediate));
	}

	#[Route('/{id}/change-plan/preview', name: 'api_ecommerce_v1_account_subscriptions_plan_preview', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function previewPlanChange(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->subscriptionManageLimiter->create('sub_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$payload = json_decode($request->getContent(), true);
		$planId = is_array($payload) ? (int) ($payload['planId'] ?? 0) : 0;
		if ($planId <= 0) {
			return $this->privateJson(['error' => 'planId is required.'], 422);
		}

		try {
			return $this->privateJson($this->managementService->previewPlanChange($siteId, $userId, $id, $planId));
		} catch (\OutOfBoundsException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}
	}

	#[Route('/{id}/change-plan', name: 'api_ecommerce_v1_account_subscriptions_change_plan', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function changePlan(int $id, Request $request): JsonResponse
	{
		$payload = json_decode($request->getContent(), true);
		$planId = is_array($payload) ? (int) ($payload['planId'] ?? 0) : 0;
		if ($planId <= 0) {
			return $this->privateJson(['error' => 'planId is required.'], 422);
		}

		return $this->mutate($request, fn (int $siteId, int $userId) => $this->managementService->changePlan($siteId, $userId, $id, $planId));
	}

	#[Route('/{id}/payment-method/verify-token', name: 'api_ecommerce_v1_account_subscriptions_verify_card_token', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function verifyCardUpdateToken(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->consumeCardUpdateLimit($userId, $request)) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$payload = json_decode($request->getContent(), true);
		$rawToken = is_array($payload) && is_string($payload['token'] ?? null) ? trim($payload['token']) : '';
		if ('' === $rawToken) {
			return $this->privateJson(['error' => 'Link is invalid or expired.'], 404);
		}

		$token = $this->tokenService->verify($rawToken, $siteId, $userId, $id);
		if (null === $token) {
			return $this->privateJson(['error' => 'Link is invalid or expired.'], 404);
		}

		$sub = $this->findOwned($siteId, $userId, $id);
		if (null === $sub) {
			return $this->privateJson(['error' => 'Link is invalid or expired.'], 404);
		}

		$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
		$plan = $plan instanceof SubscriptionPlan ? $plan : null;
		$schedule = $this->scheduleResolver->resolveForSubscription($sub, $plan);
		$updater = $this->gatewayRegistry->getUpdater($sub->getGatewayCode());

		return $this->privateJson([
			'id' => $sub->getId(),
			'state' => $sub->getState(),
			'planName' => null !== $plan ? sprintf('Plan #%d', (int) $plan->getId()) : 'Subscription',
			'amountMinor' => $plan?->getPriceMinor() ?? 0,
			'currencyCode' => $plan?->getCurrencyCode() ?? 'USD',
			'gracePeriodEndsAt' => $sub->getGracePeriodEndsAt()?->format(\DateTimeInterface::ATOM),
			'nextRetryAt' => $sub->getNextRetryAt()?->format(\DateTimeInterface::ATOM),
			'attemptCount' => $sub->getDunningAttemptCount(),
			'maxAttempts' => $schedule->getMaxAttempts(),
			'supportsHostedUpdate' => null !== $updater && $updater->supportsHostedUpdateSession(),
		]);
	}

	#[Route('/{id}/payment-method/update-session', name: 'api_ecommerce_v1_account_subscriptions_update_session', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function createCardUpdateSession(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->consumeCardUpdateLimit($userId, $request)) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$sub = $this->findOwned($siteId, $userId, $id);
		if (null === $sub) {
			return $this->privateJson(['error' => 'Subscription not found.'], 404);
		}

		$isExhaustedPaused = Subscription::STATE_PAUSED === $sub->getState() && Subscription::DUNNING_EXHAUSTED === $sub->getDunningStatus();
		if (!in_array($sub->getState(), [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING, Subscription::STATE_PAST_DUE], true) && !$isExhaustedPaused) {
			return $this->privateJson(['error' => 'Payment method cannot be updated in this subscription state.'], 409);
		}

		$payload = json_decode($request->getContent(), true);
		$rawToken = is_array($payload) && is_string($payload['token'] ?? null) ? trim($payload['token']) : '';
		$boundToken = null;
		if ('' !== $rawToken) {
			$boundToken = $this->tokenService->verify($rawToken, $siteId, $userId, $id);
			if (null === $boundToken) {
				return $this->privateJson(['error' => 'Link is invalid or expired.'], 404);
			}
		}

		$updater = $this->gatewayRegistry->getUpdater($sub->getGatewayCode());
		if (null === $updater || !$updater->supportsHostedUpdateSession()) {
			$nonceUpdater = $this->gatewayRegistry->getNonceUpdater($sub->getGatewayCode());
			if (null !== $nonceUpdater) {
				$clientConfig = $nonceUpdater->getClientConfig($siteId);
				if (null !== $clientConfig) {
					return $this->privateJson([
						'mode' => 'nonce',
						'gatewayCode' => $nonceUpdater->getCode(),
						'clientConfig' => $clientConfig,
					]);
				}
			}

			return $this->privateJson([
				'mode' => 'unavailable',
				'message' => 'Self-service card update is not available for this payment gateway. Please contact support.',
			]);
		}

		$baseUrl = $this->resolveCanonicalSiteBaseUrl();
		if ('' === $baseUrl) {
			return $this->privateJson([
				'mode' => 'unavailable',
				'message' => 'Canonical HTTPS site domain is not configured for payment updates.',
			], 502);
		}
		$returnUrl = sprintf('%s/account/subscriptions?card_update_sub=%d', $baseUrl, $id);
		$cancelUrl = $baseUrl.'/account/subscriptions';

		$plan = $this->entityManager->getRepository(SubscriptionPlan::class)->find($sub->getPlanId());
		$currencyCode = $plan instanceof SubscriptionPlan ? $plan->getCurrencyCode() : 'USD';

		$session = $updater->createUpdateSession(
			$siteId,
			$userId,
			$sub->getExternalSubscriptionId(),
			$returnUrl,
			$cancelUrl,
			$sub->getExternalCustomerId(),
			$currencyCode,
		);

		// Persist lazily created externalCustomerId immediately even if session creation failed.
		$returnedCustomerId = is_string($session['externalCustomerId'] ?? null) ? trim($session['externalCustomerId']) : '';
		if ('' !== $returnedCustomerId && $sub->getExternalCustomerId() !== $returnedCustomerId) {
			$sub->setExternalCustomerId($returnedCustomerId);
			$this->entityManager->flush();
		}

		$redirectUrl = is_string($session['redirectUrl'] ?? null) ? trim($session['redirectUrl']) : '';
		$sessionId = is_string($session['sessionId'] ?? null) ? trim($session['sessionId']) : '';

		if ('' === $redirectUrl || '' === $sessionId || null === UriHelper::parseAbsoluteAuthorityUrl($redirectUrl, ['https'], allowCredentials: false)) {
			return $this->privateJson([
				'mode' => 'unavailable',
				'message' => 'Unable to initialize payment method update session.',
			], 502);
		}

		$merchantReference = is_string($session['merchantReference'] ?? null) && '' !== trim($session['merchantReference']) ?
			trim($session['merchantReference']) :
			null;

		if (null !== $boundToken) {
			$boundToken->setHostedSessionId($sessionId);
			$boundToken->setMerchantReference($merchantReference);
			$this->entityManager->flush();
		} else {
			$this->tokenService->bindHostedSessionForPortal($sub, $sessionId, $merchantReference);
		}

		return $this->privateJson([
			'mode' => 'hosted',
			'redirectUrl' => $redirectUrl,
		]);
	}

	/**
	 * Completes a hosted payment-method update session using server-side verification only.
	 * Explicitly never accepts or trusts a raw client-supplied paymentMethodTokenRef.
	 */
	#[Route('/{id}/payment-method/complete', name: 'api_ecommerce_v1_account_subscriptions_complete_card_update', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function completeCardUpdate(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->consumeCardUpdateLimit($userId, $request)) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$sub = $this->findOwned($siteId, $userId, $id);
		if (null === $sub) {
			return $this->privateJson(['error' => 'Subscription not found.'], 404);
		}

		$payload = json_decode($request->getContent(), true);
		$sessionId = is_array($payload) && is_string($payload['sessionId'] ?? null) ? trim($payload['sessionId']) : '';
		$sessionResult = is_array($payload) && is_string($payload['sessionResult'] ?? null) && '' !== trim($payload['sessionResult']) ?
			trim($payload['sessionResult']) :
			null;
		if ('' === $sessionId) {
			return $this->privateJson(['error' => 'sessionId is required.'], 422);
		}

		// Handle webhook-won race idempotently when the owned binding was already consumed.
		$existingToken = $this->tokenService->findByHostedSession($siteId, $userId, $id, $sessionId);
		if (null !== $existingToken && null !== $existingToken->getUsedAt()) {
			return $this->privateJson([
				'id' => $sub->getId(),
				'state' => $sub->getState(),
				'dunningStatus' => $sub->getDunningStatus(),
				'dunningAttemptCount' => $sub->getDunningAttemptCount(),
				'gracePeriodEndsAt' => $sub->getGracePeriodEndsAt()?->format(\DateTimeInterface::ATOM),
				'nextRetryAt' => $sub->getNextRetryAt()?->format(\DateTimeInterface::ATOM),
				'lastFailureCode' => $sub->getLastFailureCode(),
				'retryAction' => null,
				'alreadyProcessed' => true,
			]);
		}

		$boundToken = $this->tokenService->findUsableByHostedSession($siteId, $userId, $id, $sessionId);
		if (null === $boundToken) {
			return $this->privateJson(['error' => 'Payment update session is invalid or expired.'], 404);
		}

		$updater = $this->gatewayRegistry->getUpdater($sub->getGatewayCode());
		if (null === $updater || !$updater->supportsHostedUpdateSession()) {
			return $this->privateJson(['error' => 'Gateway does not support hosted session confirmation.'], 409);
		}

		$confirm = $updater->confirmUpdateSession($siteId, $userId, $sessionId, $sub->getExternalCustomerId(), $sessionResult);
		if ('updated' !== $confirm['status'] || !is_string($confirm['paymentMethodTokenRef']) || '' === trim($confirm['paymentMethodTokenRef'])) {
			return $this->privateJson([
				'error' => 'Payment method update could not be verified.',
			], 409);
		}

		$result = $this->cardUpdateService->applyVerifiedCardUpdate(
			$siteId,
			$id,
			$boundToken->getId(),
			trim($confirm['paymentMethodTokenRef']),
			$confirm['externalCustomerId'] ?? $sub->getExternalCustomerId(),
			'user',
		);
		$updatedSub = $result['subscription'] ?? $sub;
		$retryOutcome = $result['retryOutcome'];

		return $this->privateJson([
			'id' => $updatedSub->getId(),
			'state' => $updatedSub->getState(),
			'dunningStatus' => $updatedSub->getDunningStatus(),
			'dunningAttemptCount' => $updatedSub->getDunningAttemptCount(),
			'gracePeriodEndsAt' => $updatedSub->getGracePeriodEndsAt()?->format(\DateTimeInterface::ATOM),
			'nextRetryAt' => $updatedSub->getNextRetryAt()?->format(\DateTimeInterface::ATOM),
			'lastFailureCode' => $updatedSub->getLastFailureCode(),
			'retryAction' => $retryOutcome?->action,
			'alreadyProcessed' => !$result['applied'],
		]);
	}

	/**
	 * Exchanges a single-use gateway tokenization nonce (e.g., Square Web Payments SDK)
	 * into a server-verified saved card reference. Never accepts raw PAN/CVV/tokenRef.
	 */
	#[Route('/{id}/payment-method/nonce', name: 'api_ecommerce_v1_account_subscriptions_nonce_card_update', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function saveCardFromNonce(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->consumeCardUpdateLimit($userId, $request)) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$sub = $this->findOwned($siteId, $userId, $id);
		if (null === $sub) {
			return $this->privateJson(['error' => 'Subscription not found.'], 404);
		}

		$isExhaustedPaused = Subscription::STATE_PAUSED === $sub->getState() && Subscription::DUNNING_EXHAUSTED === $sub->getDunningStatus();
		if (!in_array($sub->getState(), [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING, Subscription::STATE_PAST_DUE], true) && !$isExhaustedPaused) {
			return $this->privateJson(['error' => 'Payment method cannot be updated in this subscription state.'], 409);
		}

		$nonceUpdater = $this->gatewayRegistry->getNonceUpdater($sub->getGatewayCode());
		if (null === $nonceUpdater) {
			return $this->privateJson(['error' => 'Direct tokenization updates are not supported for this gateway.'], 409);
		}

		$payload = json_decode($request->getContent(), true);
		$nonce = is_array($payload) && is_string($payload['nonce'] ?? null) ? trim($payload['nonce']) : '';
		if ('' === $nonce || strlen($nonce) > 255) {
			return $this->privateJson(['error' => 'Valid nonce is required.'], 422);
		}

		$idempotencyKey = sprintf('nonce:%d:%d:%s', $siteId, $id, substr(hash('sha256', $nonce), 0, 16));
		$saveRes = $nonceUpdater->saveCardFromNonce($siteId, $userId, $nonce, $sub->getExternalCustomerId(), $idempotencyKey);

		// Persist lazily created externalCustomerId immediately even if card creation failed.
		$returnedCustomerId = is_string($saveRes['externalCustomerId'] ?? null) ? trim($saveRes['externalCustomerId']) : '';
		if ('' !== $returnedCustomerId && $sub->getExternalCustomerId() !== $returnedCustomerId) {
			$sub->setExternalCustomerId($returnedCustomerId);
			$this->entityManager->flush();
		}

		if ('updated' !== $saveRes['status'] || !is_string($saveRes['paymentMethodTokenRef']) || '' === trim($saveRes['paymentMethodTokenRef'])) {
			return $this->privateJson([
				'error' => 'Unable to save card. Please check your card details and try again.',
			], 409);
		}

		$result = $this->cardUpdateService->applyVerifiedCardUpdate(
			$siteId,
			$id,
			null,
			trim($saveRes['paymentMethodTokenRef']),
			$saveRes['externalCustomerId'] ?? $sub->getExternalCustomerId(),
			'user',
		);
		$updatedSub = $result['subscription'] ?? $sub;
		$retryOutcome = $result['retryOutcome'];

		return $this->privateJson([
			'id' => $updatedSub->getId(),
			'state' => $updatedSub->getState(),
			'dunningStatus' => $updatedSub->getDunningStatus(),
			'dunningAttemptCount' => $updatedSub->getDunningAttemptCount(),
			'gracePeriodEndsAt' => $updatedSub->getGracePeriodEndsAt()?->format(\DateTimeInterface::ATOM),
			'nextRetryAt' => $updatedSub->getNextRetryAt()?->format(\DateTimeInterface::ATOM),
			'lastFailureCode' => $updatedSub->getLastFailureCode(),
			'retryAction' => $retryOutcome?->action,
		]);
	}

	#[Route('/{id}/retry-payment', name: 'api_ecommerce_v1_account_subscriptions_retry_payment', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function retryPayment(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->consumeCardUpdateLimit($userId, $request)) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		$sub = $this->findOwned($siteId, $userId, $id);
		if (null === $sub) {
			return $this->privateJson(['error' => 'Subscription not found.'], 404);
		}

		$outcome = $this->dunningService->attemptRetry($siteId, $id, SubscriptionDunningAttempt::SOURCE_CARD_UPDATE);

		return $this->privateJson([
			'id' => $id,
			'action' => $outcome->action,
			'state' => $outcome->state,
			'dunningStatus' => $outcome->dunningStatus,
			'dunningAttemptCount' => $outcome->attemptCount,
			'gracePeriodEndsAt' => $outcome->gracePeriodEndsAt?->format(\DateTimeInterface::ATOM),
			'nextRetryAt' => $outcome->nextRetryAt?->format(\DateTimeInterface::ATOM),
			'message' => $outcome->message,
		]);
	}

	/**
	 * @param callable(int, int): Subscription $action
	 */
	private function mutate(Request $request, callable $action): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		if (null === $userId) {
			return $this->privateJson(['error' => 'Authentication required.'], 403);
		}
		if (!$this->subscriptionManageLimiter->create('sub_'.$userId)->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'Rate limit exceeded.'], 429);
		}

		try {
			$sub = $action($siteId, $userId);
		} catch (\OutOfBoundsException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 404);
		} catch (\DomainException $e) {
			return $this->privateJson(['error' => $e->getMessage()], 409);
		}

		return $this->privateJson([
			'id' => $sub->getId(),
			'planId' => $sub->getPlanId(),
			'state' => $sub->getState(),
			'cancelAtPeriodEnd' => $sub->isCancelAtPeriodEnd(),
			'dunningStatus' => $sub->getDunningStatus(),
			'dunningAttemptCount' => $sub->getDunningAttemptCount(),
			'gracePeriodEndsAt' => $sub->getGracePeriodEndsAt()?->format(\DateTimeInterface::ATOM),
			'nextRetryAt' => $sub->getNextRetryAt()?->format(\DateTimeInterface::ATOM),
			'lastFailureCode' => $sub->getLastFailureCode(),
		]);
	}

	private function findOwned(int $siteId, int $userId, int $subscriptionId): ?Subscription
	{
		$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy([
			'id' => $subscriptionId,
			'siteId' => $siteId,
			'userId' => $userId,
		]);

		return $sub instanceof Subscription ? $sub : null;
	}

	private function consumeCardUpdateLimit(int $userId, Request $request): bool
	{
		$userAccepted = $this->cardUpdateLimiter->create('card_user_'.$userId)->consume(1)->isAccepted();
		$ipAccepted = $this->cardUpdateLimiter->create('card_'.$userId.':'.($request->getClientIp() ?? 'ip'))->consume(1)->isAccepted();

		return $userAccepted && $ipAccepted;
	}

	private function resolveCanonicalSiteBaseUrl(): string
	{
		$site = SiteRegistry::getCurrent();
		$domain = $site->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
		if (!is_string($domain) || '' === trim($domain)) {
			return '';
		}
		$candidate = str_starts_with(trim($domain), 'https://') ? trim($domain) : 'https://'.trim($domain);
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($candidate, ['https'], allowCredentials: false, allowQuery: false, allowFragment: false);
		if (null === $parsed) {
			return '';
		}
		$host = $parsed->getAsciiHost();
		if (null === $host || '' === $host) {
			return '';
		}
		$port = $parsed->getPort();

		return null !== $port ? sprintf('https://%s:%d', $host, $port) : sprintf('https://%s', $host);
	}

	private function requireUserId(): ?int
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return null;
		}

		return (int) $user->getId();
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			throw $this->createAccessDeniedException('Site context is required.');
		}

		return $siteId;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('X-Content-Type-Options', 'nosniff');

		return $response;
	}
}
