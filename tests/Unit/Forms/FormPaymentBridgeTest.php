<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Forms;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use iikiti\Extension\EcommercePayments\Gateway\SandboxDirectPaymentSession;
use iikiti\Extension\Forms\Payment\FormPaymentBridge;
use PHPUnit\Framework\TestCase;

final class FormPaymentBridgeTest extends TestCase
{
	public function testResolvesAuthoritativeFixedPresetAndUserAmounts(): void
	{
		$bridge = new FormPaymentBridge(
			$this->createStub(EntityManagerInterface::class),
			new \ReflectionClass(PluginActivationChecker::class)->newInstanceWithoutConstructor(),
			$this->createStub(AuditRecorder::class),
		);

		$fixed = ['paymentMode' => 'fixed', 'currency' => 'usd', 'amountMinor' => 5000];
		$fixedMoney = $bridge->resolveAuthoritativeAmount($fixed, ['amountMinor' => 1]);
		self::assertSame(5000, $fixedMoney->amountMinor);
		self::assertSame('USD', $fixedMoney->currencyCode);

		$presets = [
			'paymentMode' => 'preset_options',
			'currency' => 'EUR',
			'presets' => [
				['id' => 'tier_basic', 'amountMinor' => 1500],
				['id' => 'tier_pro', 'amountMinor' => 4500],
			],
		];
		$presetMoney = $bridge->resolveAuthoritativeAmount($presets, ['presetId' => 'tier_pro', 'amountMinor' => 1]);
		self::assertSame(4500, $presetMoney->amountMinor);
		self::assertSame('EUR', $presetMoney->currencyCode);

		$custom = ['paymentMode' => 'user_amount', 'currency' => 'USD', 'minAmountMinor' => 500, 'maxAmountMinor' => 10000];
		$customMoney = $bridge->resolveAuthoritativeAmount($custom, ['amountMinor' => 2500]);
		self::assertSame(2500, $customMoney->amountMinor);
	}

	public function testRejectsOutOfRangeUserAmountAndUnknownPreset(): void
	{
		$bridge = new FormPaymentBridge(
			$this->createStub(EntityManagerInterface::class),
			new \ReflectionClass(PluginActivationChecker::class)->newInstanceWithoutConstructor(),
			$this->createStub(AuditRecorder::class),
		);

		try {
			$bridge->resolveAuthoritativeAmount(
				['paymentMode' => 'preset_options', 'currency' => 'USD', 'presets' => [['id' => 'a', 'amountMinor' => 100]]],
				['presetId' => 'spoofed'],
			);
			self::fail('Expected InvalidArgumentException for unknown preset.');
		} catch (\InvalidArgumentException) {
			self::addToAssertionCount(1);
		}

		try {
			$bridge->resolveAuthoritativeAmount(
				['paymentMode' => 'user_amount', 'currency' => 'USD', 'minAmountMinor' => 500, 'maxAmountMinor' => 1000],
				['amountMinor' => 100],
			);
			self::fail('Expected InvalidArgumentException for below-min user_amount.');
		} catch (\InvalidArgumentException) {
			self::addToAssertionCount(1);
		}

		$this->expectException(\InvalidArgumentException::class);
		$bridge->resolveAuthoritativeAmount(
			['paymentMode' => 'user_amount', 'currency' => 'USD', 'minAmountMinor' => 500, 'maxAmountMinor' => 1000],
			['amountMinor' => 5000],
		);
	}

	public function testSandboxDriverFailsClosedInProduction(): void
	{
		$tx = PaymentTransaction::forSource(1, PaymentTransaction::SOURCE_FORM_SUBMISSION, 'form:1:pending:k1', 'sandbox', 'idem-1', new Money(1000, 'USD'));
		$prodSandbox = new SandboxDirectPaymentSession('prod');

		$session = $prodSandbox->createSession($tx);
		self::assertSame('failed', $session->status);
		$confirm = $prodSandbox->confirmSession($tx);
		self::assertSame('failed', $confirm['status']);
	}
}
