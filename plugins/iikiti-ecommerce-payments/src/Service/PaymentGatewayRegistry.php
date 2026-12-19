<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments\Service;

use iikiti\Extension\EcommercePayments\Contract\DirectPaymentSessionInterface;
use iikiti\Extension\EcommercePayments\Contract\NonceCardUpdaterInterface;
use iikiti\Extension\EcommercePayments\Contract\PaymentGatewayInterface;
use iikiti\Extension\EcommercePayments\Contract\PaymentMethodUpdaterInterface;
use iikiti\Extension\EcommercePayments\Contract\RecurringBillingGatewayInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class PaymentGatewayRegistry
{
	/** @var array<string, PaymentGatewayInterface> */
	private array $gateways = [];

	/** @var array<string, RecurringBillingGatewayInterface> */
	private array $recurringGateways = [];

	/** @var array<string, PaymentMethodUpdaterInterface> */
	private array $updaters = [];

	/** @var array<string, NonceCardUpdaterInterface> */
	private array $nonceUpdaters = [];

	/** @var array<string, DirectPaymentSessionInterface> */
	private array $directSessions = [];

	/**
	 * @param iterable<PaymentGatewayInterface>          $gateways
	 * @param iterable<RecurringBillingGatewayInterface> $recurringGateways
	 * @param iterable<PaymentMethodUpdaterInterface>    $updaters
	 * @param iterable<NonceCardUpdaterInterface>        $nonceUpdaters
	 * @param iterable<DirectPaymentSessionInterface>    $directSessions
	 */
	public function __construct(
		#[AutowireIterator('iikiti.ecommerce.payment_gateway')]
		iterable $gateways = [],
		#[AutowireIterator('iikiti.ecommerce.recurring_gateway')]
		iterable $recurringGateways = [],
		#[AutowireIterator('iikiti.ecommerce.payment_method_updater')]
		iterable $updaters = [],
		#[AutowireIterator('iikiti.ecommerce.nonce_card_updater')]
		iterable $nonceUpdaters = [],
		#[AutowireIterator('iikiti.ecommerce.direct_payment_session')]
		iterable $directSessions = [],
	) {
		foreach ($gateways as $gateway) {
			$this->gateways[$gateway->getCode()] = $gateway;
		}
		foreach ($recurringGateways as $recurring) {
			$this->recurringGateways[$recurring->getCode()] = $recurring;
		}
		foreach ($updaters as $updater) {
			$this->updaters[$updater->getCode()] = $updater;
		}
		foreach ($nonceUpdaters as $nonceUpdater) {
			$this->nonceUpdaters[$nonceUpdater->getCode()] = $nonceUpdater;
		}
		foreach ($directSessions as $session) {
			$this->directSessions[$session->getCode()] = $session;
		}
	}

	public function get(string $code): PaymentGatewayInterface
	{
		$gateway = $this->gateways[$code] ?? null;
		if (null === $gateway) {
			throw new \InvalidArgumentException(sprintf('Unknown payment gateway "%s".', $code));
		}

		return $gateway;
	}

	public function has(string $code): bool
	{
		return isset($this->gateways[$code]);
	}

	public function getRecurring(string $code): ?RecurringBillingGatewayInterface
	{
		return $this->recurringGateways[$code] ?? null;
	}

	public function getUpdater(string $code): ?PaymentMethodUpdaterInterface
	{
		return $this->updaters[$code] ?? null;
	}

	public function getNonceUpdater(string $code): ?NonceCardUpdaterInterface
	{
		return $this->nonceUpdaters[$code] ?? null;
	}

	public function getDirectSession(string $code): ?DirectPaymentSessionInterface
	{
		return $this->directSessions[$code] ?? null;
	}

	/** @return list<string> */
	public function listDirectSessionCodes(): array
	{
		return array_keys($this->directSessions);
	}

	/** @return list<string> */
	public function listCodes(): array
	{
		return array_keys($this->gateways);
	}
}
