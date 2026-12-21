<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceCore\EcommerceCoreBundle;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommerceCore\Schedule\StoreHoursEvaluator;
use iikiti\Extension\EcommerceCore\Schedule\StoreScheduleDefinition;
use iikiti\Extension\EcommerceCore\Schedule\StoreScheduleValidator;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceCoreBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/settings')]
final class StoreSettingsController extends AbstractController
{
	private const PREFIX_PATTERN = '/^[A-Z0-9_-]{1,16}$/i';

	public function __construct(
		private readonly StoreSettingsRepository $settingsRepository,
		private readonly EntityManagerInterface $entityManager,
		private readonly AuditRecorder $auditRecorder,
		private readonly StoreScheduleValidator $scheduleValidator,
		private readonly StoreHoursEvaluator $hoursEvaluator,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_settings_get', methods: ['GET'])]
	public function getSettings(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		// Never mutate DB state on GET; return an unpersisted default when not yet configured.
		$settings = $this->settingsRepository->findForSite($siteId) ?? new StoreSettings($siteId);

		return $this->json($this->serialize($settings));
	}

	#[Route('', name: 'api_admin_ecommerce_settings_update', methods: ['PUT'])]
	public function updateSettings(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$settings = $this->settingsRepository->getOrCreateForSite($siteId);

		if (array_key_exists('baseCurrency', $data)) {
			if (!is_string($data['baseCurrency'])) {
				return $this->json(['error' => 'baseCurrency must be a string.'], 422);
			}
			$code = strtoupper(trim($data['baseCurrency']));
			if (!Currencies::exists($code)) {
				return $this->json(['error' => 'Invalid ISO-4217 currency code.'], 422);
			}
			$settings->setBaseCurrency($code);
		}
		if (array_key_exists('taxInclusive', $data)) {
			if (!is_bool($data['taxInclusive'])) {
				return $this->json(['error' => 'taxInclusive must be a boolean.'], 422);
			}
			$settings->setTaxInclusive($data['taxInclusive']);
		}
		if (array_key_exists('reservationPolicy', $data)) {
			if (!is_string($data['reservationPolicy'])) {
				return $this->json(['error' => 'reservationPolicy must be a string.'], 422);
			}
			try {
				$settings->setReservationPolicy($data['reservationPolicy']);
			} catch (\InvalidArgumentException $e) {
				return $this->json(['error' => $e->getMessage()], 422);
			}
		}
		if (array_key_exists('reservationTtlSeconds', $data)) {
			if (!is_int($data['reservationTtlSeconds'])) {
				return $this->json(['error' => 'reservationTtlSeconds must be an integer.'], 422);
			}
			$settings->setReservationTtlSeconds($data['reservationTtlSeconds']);
		}
		if (array_key_exists('guestCartTtlDays', $data)) {
			if (!is_int($data['guestCartTtlDays'])) {
				return $this->json(['error' => 'guestCartTtlDays must be an integer.'], 422);
			}
			$settings->setGuestCartTtlDays($data['guestCartTtlDays']);
		}
		if (array_key_exists('orderNumberPrefix', $data)) {
			if (!is_string($data['orderNumberPrefix']) || 1 !== preg_match(self::PREFIX_PATTERN, trim($data['orderNumberPrefix']))) {
				return $this->json(['error' => 'orderNumberPrefix must match ^[A-Z0-9_-]{1,16}$.'], 422);
			}
			$settings->setOrderNumberPrefix(trim($data['orderNumberPrefix']));
		}
		if (array_key_exists('invoiceNumberPrefix', $data)) {
			if (!is_string($data['invoiceNumberPrefix']) || 1 !== preg_match(self::PREFIX_PATTERN, trim($data['invoiceNumberPrefix']))) {
				return $this->json(['error' => 'invoiceNumberPrefix must match ^[A-Z0-9_-]{1,16}$.'], 422);
			}
			$settings->setInvoiceNumberPrefix(trim($data['invoiceNumberPrefix']));
		}
		if (array_key_exists('orderModificationWindowMinutes', $data)) {
			if (!is_int($data['orderModificationWindowMinutes'])) {
				return $this->json(['error' => 'orderModificationWindowMinutes must be an integer.'], 422);
			}
			$settings->setOrderModificationWindowMinutes($data['orderModificationWindowMinutes']);
		}
		if (array_key_exists('allowOrderAddressChange', $data)) {
			if (!is_bool($data['allowOrderAddressChange'])) {
				return $this->json(['error' => 'allowOrderAddressChange must be a boolean.'], 422);
			}
			$settings->setAllowOrderAddressChange($data['allowOrderAddressChange']);
		}
		if (array_key_exists('allowOrderPaymentChange', $data)) {
			if (!is_bool($data['allowOrderPaymentChange'])) {
				return $this->json(['error' => 'allowOrderPaymentChange must be a boolean.'], 422);
			}
			$settings->setAllowOrderPaymentChange($data['allowOrderPaymentChange']);
		}
		if (array_key_exists('allowOrderSelfCancel', $data)) {
			if (!is_bool($data['allowOrderSelfCancel'])) {
				return $this->json(['error' => 'allowOrderSelfCancel must be a boolean.'], 422);
			}
			$settings->setAllowOrderSelfCancel($data['allowOrderSelfCancel']);
		}
		if (array_key_exists('allowDigitalOrderSelfCancel', $data)) {
			if (!is_bool($data['allowDigitalOrderSelfCancel'])) {
				return $this->json(['error' => 'allowDigitalOrderSelfCancel must be a boolean.'], 422);
			}
			$settings->setAllowDigitalOrderSelfCancel($data['allowDigitalOrderSelfCancel']);
		}
		if (array_key_exists('priceListResolutionStrategy', $data)) {
			if (!is_string($data['priceListResolutionStrategy'])) {
				return $this->json(['error' => 'priceListResolutionStrategy must be a string.'], 422);
			}
			try {
				$settings->setPriceListResolutionStrategy($data['priceListResolutionStrategy']);
			} catch (\InvalidArgumentException $e) {
				return $this->json(['error' => $e->getMessage()], 422);
			}
		}
		if (array_key_exists('allowCouponStackWithPriceLists', $data)) {
			if (null !== $data['allowCouponStackWithPriceLists'] && !is_bool($data['allowCouponStackWithPriceLists'])) {
				return $this->json(['error' => 'allowCouponStackWithPriceLists must be a boolean or null.'], 422);
			}
			$settings->setAllowCouponStackWithPriceLists($data['allowCouponStackWithPriceLists']);
		}
		if (array_key_exists('hidePricesFromGuests', $data)) {
			if (!is_bool($data['hidePricesFromGuests'])) {
				return $this->json(['error' => 'hidePricesFromGuests must be a boolean.'], 422);
			}
			$settings->setHidePricesFromGuests($data['hidePricesFromGuests']);
		}
		if (array_key_exists('hideAddToCartFromGuests', $data)) {
			if (!is_bool($data['hideAddToCartFromGuests'])) {
				return $this->json(['error' => 'hideAddToCartFromGuests must be a boolean.'], 422);
			}
			$settings->setHideAddToCartFromGuests($data['hideAddToCartFromGuests']);
		}
		if (array_key_exists('guestPriceLabel', $data)) {
			if (null !== $data['guestPriceLabel'] && !is_string($data['guestPriceLabel'])) {
				return $this->json(['error' => 'guestPriceLabel must be a string or null.'], 422);
			}
			$settings->setGuestPriceLabel($data['guestPriceLabel']);
		}

		$hoursChanged = false;
		if (array_key_exists('storeTimezone', $data)) {
			if (!is_string($data['storeTimezone']) || !$this->scheduleValidator->isValidTimezone(trim($data['storeTimezone']))) {
				return $this->json(['error' => 'storeTimezone must be a valid IANA timezone identifier.'], 422);
			}
			$settings->setStoreTimezone(trim($data['storeTimezone']));
			$hoursChanged = true;
		}
		if (array_key_exists('closedBehavior', $data)) {
			if (!is_string($data['closedBehavior'])) {
				return $this->json(['error' => 'closedBehavior must be a string.'], 422);
			}
			try {
				$settings->setClosedBehavior($data['closedBehavior']);
			} catch (\InvalidArgumentException $e) {
				return $this->json(['error' => $e->getMessage()], 422);
			}
			$hoursChanged = true;
		}
		if (array_key_exists('closedMessage', $data)) {
			if (null !== $data['closedMessage'] && !is_string($data['closedMessage'])) {
				return $this->json(['error' => 'closedMessage must be a string or null.'], 422);
			}
			$settings->setClosedMessage($data['closedMessage']);
			$hoursChanged = true;
		}
		if (array_key_exists('storeHours', $data)) {
			if (null === $data['storeHours']) {
				$settings->setStoreHoursJson(null);
			} elseif (is_array($data['storeHours'])) {
				$definition = StoreScheduleDefinition::fromArray($data['storeHours'], $settings->getStoreTimezone());
				$errors = $this->scheduleValidator->validate($definition);
				if ([] !== $errors) {
					return $this->json(['error' => 'Invalid store hours schedule.', 'details' => $errors], 422);
				}
				$settings->setStoreHoursJson($definition->toArray());
			} else {
				return $this->json(['error' => 'storeHours must be an object or null.'], 422);
			}
			$hoursChanged = true;
		}

		$this->entityManager->flush();
		$this->auditRecorder->record(
			summary: $hoursChanged ? 'Updated e-commerce store hours and settings' : 'Updated e-commerce store settings',
			action: $hoursChanged ? 'ecom_store_hours_saved' : 'ecom_settings_updated',
			objectType: 'ecommerce_store_settings',
			objectId: $settings->getId(),
			siteId: $siteId,
		);

		return $this->json($this->serialize($settings));
	}

	#[Route('/hours/preview', name: 'api_admin_ecommerce_settings_hours_preview', methods: ['POST'])]
	public function previewHours(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$settings = $this->settingsRepository->findForSite($siteId) ?? new StoreSettings($siteId);
		$fallbackTz = isset($data['storeTimezone']) && is_string($data['storeTimezone']) && $this->scheduleValidator->isValidTimezone(trim($data['storeTimezone'])) ?
			trim($data['storeTimezone']) :
			$settings->getStoreTimezone();

		$scheduleRaw = $data['storeHours'] ?? $settings->getStoreHoursJson();
		if (null === $scheduleRaw) {
			$definition = StoreScheduleDefinition::alwaysOpen($fallbackTz);
		} elseif (is_array($scheduleRaw)) {
			$definition = StoreScheduleDefinition::fromArray($scheduleRaw, $fallbackTz);
			$errors = $this->scheduleValidator->validate($definition);
			if ([] !== $errors) {
				return $this->json(['error' => 'Invalid store hours schedule.', 'details' => $errors], 422);
			}
		} else {
			return $this->json(['error' => 'storeHours must be an object or null.'], 422);
		}

		$at = new \DateTimeImmutable('now', new \DateTimeZone($definition->timezone));
		if (isset($data['at']) && is_string($data['at']) && '' !== trim($data['at'])) {
			try {
				$at = new \DateTimeImmutable(trim($data['at']));
			} catch (\Throwable) {
				return $this->json(['error' => 'at must be a valid ISO-8601 timestamp.'], 422);
			}
		}

		$days = isset($data['days']) && is_int($data['days']) ? max(1, min(90, $data['days'])) : 7;
		$evaluation = $this->hoursEvaluator->evaluate($definition, $at);
		$windows = $this->hoursEvaluator->listOpenWindows($definition, $at, $at->modify(sprintf('+%d days', $days)));

		return $this->json([
			'evaluation' => $evaluation->toArray(),
			'openWindows' => array_map(static fn ($w): array => $w->toArray(), $windows),
		]);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serialize(StoreSettings $settings): array
	{
		return [
			'siteId' => $settings->getSiteId(),
			'baseCurrency' => $settings->getBaseCurrency(),
			'taxInclusive' => $settings->isTaxInclusive(),
			'reservationPolicy' => $settings->getReservationPolicy(),
			'reservationTtlSeconds' => $settings->getReservationTtlSeconds(),
			'guestCartTtlDays' => $settings->getGuestCartTtlDays(),
			'orderNumberPrefix' => $settings->getOrderNumberPrefix(),
			'invoiceNumberPrefix' => $settings->getInvoiceNumberPrefix(),
			'orderModificationWindowMinutes' => $settings->getOrderModificationWindowMinutes(),
			'allowOrderAddressChange' => $settings->isAllowOrderAddressChange(),
			'allowOrderPaymentChange' => $settings->isAllowOrderPaymentChange(),
			'allowOrderSelfCancel' => $settings->isAllowOrderSelfCancel(),
			'allowDigitalOrderSelfCancel' => $settings->isAllowDigitalOrderSelfCancel(),
			'priceListResolutionStrategy' => $settings->getPriceListResolutionStrategy(),
			'allowCouponStackWithPriceLists' => $settings->getAllowCouponStackWithPriceLists(),
			'hidePricesFromGuests' => $settings->isHidePricesFromGuests(),
			'hideAddToCartFromGuests' => $settings->isHideAddToCartFromGuests(),
			'guestPriceLabel' => $settings->getGuestPriceLabel(),
			'storeTimezone' => $settings->getStoreTimezone(),
			'closedBehavior' => $settings->getClosedBehavior(),
			'closedMessage' => $settings->getClosedMessage(),
			'storeHours' => $settings->getStoreHoursJson(),
		];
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
