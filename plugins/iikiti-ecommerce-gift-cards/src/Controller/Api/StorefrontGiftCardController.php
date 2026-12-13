<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Controller\Api;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceGiftCards\EcommerceGiftCardsBundle;
use iikiti\Extension\EcommerceGiftCards\Service\GiftCardLedgerService;
use iikiti\Extension\EcommerceGiftCards\Service\StoreCreditLedgerService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EcommerceGiftCardsBundle::PLUGIN_SLUG)]
#[Route('/api/ecommerce/v1')]
final class StorefrontGiftCardController extends AbstractController
{
	public function __construct(
		private readonly GiftCardLedgerService $giftCardLedger,
		private readonly StoreCreditLedgerService $storeCreditLedger,
		#[Autowire(service: 'limiter.ecommerce_gift_card_lookup')]
		private readonly RateLimiterFactory $lookupLimiter,
	) {
	}

	#[Route('/gift-cards/balance', name: 'api_ecommerce_v1_gift_card_balance', methods: ['POST'])]
	public function checkGiftCardBalance(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->lookupLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		$code = is_array($data) && is_string($data['code'] ?? null) ? $data['code'] : '';
		$card = $this->giftCardLedger->findByRawCode($siteId, $code);
		// Uniform 404 for invalid/expired/disabled codes to prevent oracle enumeration.
		if (null === $card || !$card->isRedeemable()) {
			return $this->json(['error' => 'Gift card not found or inactive.'], 404);
		}

		$response = $this->json([
			'codeLast4' => $card->getCodeLast4(),
			'balanceMinor' => $card->getBalanceMinor(),
			'currencyCode' => $card->getCurrencyCode(),
			'expiresAt' => $card->getExpiresAt()?->format(\DateTimeInterface::ATOM),
		]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/store-credit/balance', name: 'api_ecommerce_v1_store_credit_balance', methods: ['GET'])]
	public function getStoreCreditBalance(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			return $this->json(['error' => 'Authentication required.'], 401);
		}

		$currency = strtoupper($request->query->getString('currency', 'USD'));
		$balance = $this->storeCreditLedger->getBalance($siteId, (int) $user->getId(), $currency);

		$response = $this->json([
			'balanceMinor' => $balance->amountMinor,
			'currencyCode' => $balance->currencyCode,
		]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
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
}
