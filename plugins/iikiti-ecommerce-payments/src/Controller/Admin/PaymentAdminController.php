<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommercePayments\EcommercePaymentsBundle;
use iikiti\Extension\EcommercePayments\Entity\PaymentMethodConfig;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommercePaymentsBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/payments')]
final class PaymentAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly SecretsApi $secretsApi,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/gateways', name: 'api_admin_ecommerce_payment_gateways_list', methods: ['GET'])]
	public function listGateways(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<PaymentMethodConfig> $configs */
		$configs = $this->entityManager->getRepository(PaymentMethodConfig::class)->findBy(['siteId' => $siteId]);

		return $this->json(array_map(static fn (PaymentMethodConfig $c): array => [
			'id' => $c->getId(),
			'gatewayCode' => $c->getGatewayCode(),
			'displayName' => $c->getDisplayName(),
			'enabled' => $c->isEnabled(),
			'captureMode' => $c->getCaptureMode(),
		], $configs));
	}

	#[IsGranted('ROLE_ADMIN')]
	#[Route('/gateways/{code}/secret', name: 'api_admin_ecommerce_payment_gateway_secret_save', methods: ['POST'])]
	public function saveSecret(string $code, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		$secret = is_array($data) && is_string($data['secret'] ?? null) ? trim($data['secret']) : '';
		$secretType = is_array($data) && is_string($data['secretType'] ?? null) ? trim($data['secretType']) : 'api_secret';
		if ('' === $secret || 1 !== preg_match('/^[a-z0-9_-]{1,32}$/i', $code) || !in_array($secretType, ['api_secret', 'webhook_secret'], true)) {
			return $this->json(['error' => 'Valid gateway code, secretType (api_secret|webhook_secret), and non-empty secret are required.'], 422);
		}

		$site = SiteRegistry::getCurrent();
		$this->secretsApi->set($site, sprintf('ecommerce_%s_%s', $secretType, strtolower($code)), $secret);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Updated write-only %s for payment gateway "%s"', $secretType, strtolower($code)),
			action: 'ecom_payment_config_saved',
			objectType: 'ecommerce_payment_method_configs',
			siteId: $siteId,
		);

		$response = $this->json(['status' => 'saved', 'secretType' => $secretType]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/transactions', name: 'api_admin_ecommerce_payment_transactions_list', methods: ['GET'])]
	public function listTransactions(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<PaymentTransaction> $txs */
		$txs = $this->entityManager->getRepository(PaymentTransaction::class)->findBy(['siteId' => $siteId], ['id' => 'DESC'], 100);

		return $this->json(array_map(static fn (PaymentTransaction $t): array => [
			'id' => $t->getId(),
			'orderId' => $t->getOrderId(),
			'gatewayCode' => $t->getGatewayCode(),
			'amountMinor' => $t->getAmount()->amountMinor,
			'currencyCode' => $t->getAmount()->currencyCode,
			'state' => $t->getState(),
		], $txs));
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
