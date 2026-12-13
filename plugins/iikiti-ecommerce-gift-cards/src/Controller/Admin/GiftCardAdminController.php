<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceGiftCards\Controller\Admin;

use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceGiftCards\EcommerceGiftCardsBundle;
use iikiti\Extension\EcommerceGiftCards\Service\GiftCardLedgerService;
use iikiti\Extension\EcommerceGiftCards\Service\StoreCreditLedgerService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceGiftCardsBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce')]
final class GiftCardAdminController extends AbstractController
{
	public function __construct(
		private readonly GiftCardLedgerService $giftCardLedger,
		private readonly StoreCreditLedgerService $storeCreditLedger,
	) {
	}

	#[Route('/gift-cards', name: 'api_admin_ecommerce_gift_cards_issue', methods: ['POST'])]
	public function issueGiftCard(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_int($data['amountMinor'] ?? null) || $data['amountMinor'] <= 0 || !is_string($data['currencyCode'] ?? null)) {
			return $this->json(['error' => 'Positive integer amountMinor and currencyCode are required.'], 422);
		}

		$recipientEmail = is_string($data['recipientEmail'] ?? null) ? $data['recipientEmail'] : null;
		$issued = $this->giftCardLedger->issue(
			siteId: $siteId,
			amount: Money::ofMinor($data['amountMinor'], $data['currencyCode']),
			recipientEmail: $recipientEmail,
		);

		$response = $this->json([
			'id' => $issued['giftCard']->getId(),
			'code' => $issued['code'],
			'codeLast4' => $issued['giftCard']->getCodeLast4(),
			'balanceMinor' => $issued['giftCard']->getBalanceMinor(),
			'currencyCode' => $issued['giftCard']->getCurrencyCode(),
		], 201);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/store-credit/adjust', name: 'api_admin_ecommerce_store_credit_adjust', methods: ['POST'])]
	public function adjustStoreCredit(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_int($data['userId'] ?? null) || !is_int($data['amountMinor'] ?? null) || $data['amountMinor'] <= 0 || !is_string($data['currencyCode'] ?? null)) {
			return $this->json(['error' => 'userId, positive amountMinor, and currencyCode are required.'], 422);
		}

		$idempotencyKey = is_string($data['idempotencyKey'] ?? null) && '' !== trim($data['idempotencyKey'])
			? trim($data['idempotencyKey'])
			: 'admin_sc:'.bin2hex(random_bytes(8));

		$account = $this->storeCreditLedger->credit(
			siteId: $siteId,
			userId: $data['userId'],
			amount: Money::ofMinor($data['amountMinor'], $data['currencyCode']),
			idempotencyKey: $idempotencyKey,
		);

		return $this->json([
			'accountId' => $account->getId(),
			'balanceMinor' => $account->getBalanceMinor(),
			'currencyCode' => $account->getCurrencyCode(),
		]);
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
