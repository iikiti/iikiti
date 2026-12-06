<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\EcommerceCoreBundle;
use iikiti\Extension\EcommerceCore\Entity\Currency;
use iikiti\Extension\EcommerceCore\Entity\ExchangeRate;
use iikiti\Extension\EcommerceCore\Repository\CurrencyRepository;
use iikiti\Extension\EcommerceCore\Repository\ExchangeRateRepository;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceCoreBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce')]
final class CurrencyController extends AbstractController
{
	public function __construct(
		private readonly CurrencyRepository $currencyRepository,
		private readonly ExchangeRateRepository $exchangeRateRepository,
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('/currencies', name: 'api_admin_ecommerce_currencies_list', methods: ['GET'])]
	public function listCurrencies(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$currencies = array_map(static fn (Currency $c): array => [
			'id' => $c->getId(),
			'code' => $c->getCode(),
			'enabled' => $c->isEnabled(),
			'isDefault' => $c->isDefault(),
		], $this->currencyRepository->findBy(['siteId' => $siteId], ['isDefault' => 'DESC', 'code' => 'ASC']));

		$rates = array_map(static fn (ExchangeRate $r): array => [
			'id' => $r->getId(),
			'baseCurrency' => $r->getBaseCurrency(),
			'targetCurrency' => $r->getTargetCurrency(),
			'rate' => $r->getRate(),
			'source' => $r->getSource(),
			'updatedAt' => $r->getUpdatedAt()->format(\DateTimeInterface::ATOM),
		], $this->exchangeRateRepository->findAllForSite($siteId));

		return $this->json(['currencies' => $currencies, 'exchangeRates' => $rates]);
	}

	#[Route('/currencies', name: 'api_admin_ecommerce_currencies_save', methods: ['POST'])]
	public function saveCurrency(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['code'] ?? null)) {
			return $this->json(['error' => 'Currency code is required.'], 400);
		}

		$code = strtoupper(trim($data['code']));
		if (!Currencies::exists($code)) {
			return $this->json(['error' => 'Invalid ISO-4217 currency code.'], 422);
		}

		$enabled = true;
		if (array_key_exists('enabled', $data)) {
			if (!is_bool($data['enabled'])) {
				return $this->json(['error' => 'enabled must be a boolean.'], 422);
			}
			$enabled = $data['enabled'];
		}

		$isDefault = false;
		if (array_key_exists('isDefault', $data)) {
			if (!is_bool($data['isDefault'])) {
				return $this->json(['error' => 'isDefault must be a boolean.'], 422);
			}
			$isDefault = $data['isDefault'];
		}

		if ($isDefault && !$enabled) {
			return $this->json(['error' => 'Default currency cannot be disabled.'], 422);
		}

		$currency = $this->entityManager->wrapInTransaction(function () use ($siteId, $code, $enabled, $isDefault): Currency {
			if ($isDefault) {
				foreach ($this->currencyRepository->findBy(['siteId' => $siteId, 'isDefault' => true]) as $existingDefault) {
					if ($existingDefault->getCode() !== $code) {
						$existingDefault->setIsDefault(false);
					}
				}
			}

			$entity = $this->currencyRepository->findBySiteAndCode($siteId, $code) ?? new Currency($siteId, $code);
			$entity->setEnabled($enabled);
			$entity->setIsDefault($isDefault);
			$this->entityManager->persist($entity);
			$this->entityManager->flush();

			return $entity;
		});

		$this->auditRecorder->record(
			summary: sprintf('Saved currency %s', $code),
			action: 'ecom_currency_saved',
			objectType: 'ecommerce_currencies',
			objectId: $currency->getId(),
			siteId: $siteId,
		);

		return $this->json(['id' => $currency->getId(), 'code' => $currency->getCode()], 201);
	}

	#[Route('/exchange-rates', name: 'api_admin_ecommerce_exchange_rates_save', methods: ['POST'])]
	public function saveExchangeRate(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (
			!is_array($data) ||
			!is_string($data['baseCurrency'] ?? null) ||
			!is_string($data['targetCurrency'] ?? null) ||
			!is_string($data['rate'] ?? null)
		) {
			return $this->json(['error' => 'baseCurrency, targetCurrency, and rate are required.'], 400);
		}

		$base = strtoupper(trim($data['baseCurrency']));
		$target = strtoupper(trim($data['targetCurrency']));
		if (!Currencies::exists($base) || !Currencies::exists($target) || $base === $target) {
			return $this->json(['error' => 'Invalid currency pair.'], 422);
		}
		if (1 !== preg_match('/^\d{1,10}(?:\.\d{1,8})?$/', $data['rate']) || (float) $data['rate'] <= 0.0) {
			return $this->json(['error' => 'Rate must be a positive decimal (max 10 integer digits, 8 decimal places).'], 422);
		}

		$rate = $this->exchangeRateRepository->findRate($siteId, $base, $target);
		if (null === $rate) {
			$rate = new ExchangeRate($siteId, $base, $target, $data['rate']);
			$this->entityManager->persist($rate);
		} else {
			$rate->setRate($data['rate']);
		}
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Saved exchange rate %s -> %s (%s)', $base, $target, $data['rate']),
			action: 'ecom_exchange_rate_saved',
			objectType: 'ecommerce_exchange_rates',
			objectId: $rate->getId(),
			siteId: $siteId,
		);

		return $this->json(['id' => $rate->getId(), 'baseCurrency' => $base, 'targetCurrency' => $target, 'rate' => $rate->getRate()], 201);
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = SiteRegistry::getCurrent()->getId();
		if (null === $siteId || (int) $siteId <= 0) {
			throw $this->createAccessDeniedException('Site context is required.');
		}

		return (int) $siteId;
	}
}
