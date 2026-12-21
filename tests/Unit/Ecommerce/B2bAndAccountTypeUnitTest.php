<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Ecommerce;

use iikiti\Extension\EcommerceB2b\Entity\B2bCompany;
use iikiti\Extension\EcommerceB2b\Entity\B2bInvoice;
use iikiti\Extension\EcommerceB2b\Service\B2bInvoiceRenderer;
use iikiti\Extension\EcommerceB2b\Service\B2bQuickOrderCsvParser;
use iikiti\Extension\EcommercePromotions\Entity\AccountType;
use iikiti\Extension\EcommercePromotions\Entity\AccountTypeAssignment;
use iikiti\Extension\EcommercePromotions\Entity\CouponCode;
use iikiti\Extension\EcommercePromotions\Service\CouponEligibilityEvaluator;
use iikiti\Extension\EcommercePromotions\Service\CouponEvaluationContext;
use iikiti\Extension\EcommercePromotions\Service\CouponPatternMatcher;
use iikiti\Extension\EcommercePromotions\Service\CouponRestrictionExpressionValidator;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class B2bAndAccountTypeUnitTest extends TestCase
{
	public function testAccountTypeSegmentsAndB2bEligibility(): void
	{
		$b2c = new AccountType(1, 'premium-member', 'Premium Member', AccountType::SEGMENT_B2C, 1000, AccountType::STACK_BEST_PRICE);
		$this->assertFalse($b2c->isB2bEligible());
		$this->assertSame(1000, $b2c->getDefaultDiscountBps());

		$b2b = new AccountType(1, 'wholesale-t1', 'Wholesale Tier 1', AccountType::SEGMENT_B2B, 2500, AccountType::STACK_ON_PRICE_LIST);
		$this->assertTrue($b2b->isB2bEligible());

		$any = new AccountType(1, 'vip', 'VIP', AccountType::SEGMENT_ANY, 500, AccountType::STACK_FALLBACK_ONLY);
		$this->assertTrue($any->isB2bEligible());
	}

	public function testAccountTypeAssignmentExpiry(): void
	{
		$now = new \DateTimeImmutable('2026-12-20T12:00:00Z');
		$permanent = new AccountTypeAssignment(1, 10, 5, null, null);
		$this->assertTrue($permanent->isActiveAt($now));

		$expired = new AccountTypeAssignment(1, 10, 5, null, new \DateTimeImmutable('2026-12-20T11:59:59Z'));
		$this->assertFalse($expired->isActiveAt($now));

		$future = new AccountTypeAssignment(1, 10, 5, null, new \DateTimeImmutable('2026-12-21T00:00:00Z'));
		$this->assertTrue($future->isActiveAt($now));
	}

	public function testCouponAccountTypeRestrictionRequiresAuthAndMatches(): void
	{
		$validator = new CouponRestrictionExpressionValidator();
		$evaluator = new CouponEligibilityEvaluator($validator, new CouponPatternMatcher());

		$coupon = new CouponCode(1, 1, 'VIPONLY');
		$coupon->setRestrictionExpressionJson([
			'type' => 'condition',
			'field' => 'account_type',
			'operator' => 'in',
			'value' => [7, 8],
		]);

		// Unauthenticated must fail closed (account_type is in IDENTITY_FIELDS).
		$anon = new CouponEvaluationContext(1, false, null, [], null, null, 10000, 1, accountTypeId: 7);
		$this->assertFalse($evaluator->isEligible($coupon, $anon));

		$mismatch = new CouponEvaluationContext(1, true, 42, [], 'a@example.com', null, 10000, 1, accountTypeId: 3);
		$this->assertFalse($evaluator->isEligible($coupon, $mismatch));

		$match = new CouponEvaluationContext(1, true, 42, [], 'a@example.com', null, 10000, 1, accountTypeId: 7);
		$this->assertTrue($evaluator->isEligible($coupon, $match));
	}

	public function testInvoiceRejectsOverpaymentAndSettlesExactly(): void
	{
		$invoice = new B2bInvoice(1, 'B2B-INV-1001', 10, 2, 'PO-123', 'USD', 30, 10000, 0, 800, 200, 11000, new \DateTimeImmutable('2026-12-01T00:00:00Z'));
		$invoice->applyPayment(5000);
		$this->assertSame(5000, $invoice->getPaidMinor());
		$this->assertSame(6000, $invoice->getBalanceMinor());

		$this->expectException(\DomainException::class);
		$invoice->applyPayment(6001);
	}

	public function testQuickOrderCsvParserNeutralizesFormulasAndCapsRows(): void
	{
		$parser = new B2bQuickOrderCsvParser();
		$result = $parser->parse("sku,quantity,note\nABC-1,5,=SUM(A1:A2)\nBAD-QTY,0,oops\n");
		$this->assertCount(1, $result['rows']);
		$this->assertSame('ABC-1', $result['rows'][0]['sku']);
		$this->assertSame(5, $result['rows'][0]['quantity']);
		$this->assertSame("'=SUM(A1:A2)", $result['rows'][0]['note']);
		$this->assertCount(1, $result['errors']);

		$lines = ['sku,quantity'];
		for ($i = 1; $i <= 501; ++$i) {
			$lines[] = sprintf('SKU-%d,1', $i);
		}
		$capped = $parser->parse(implode("\n", $lines));
		$this->assertCount(500, $capped['rows']);
		$this->assertNotEmpty($capped['errors']);
	}

	public function testCompanyValidatesPaymentTerms(): void
	{
		$company = new B2bCompany(1, 'Acme Supply', 'acme-supply', 'USD');
		$company->setPaymentTermsDays(60);
		$this->assertSame(60, $company->getPaymentTermsDays());

		$this->expectException(\InvalidArgumentException::class);
		$company->setPaymentTermsDays(42);
	}

	public function testQuickOrderCsvParserStripsBomNeutralizesLeadingWhitespaceAndTruncatesUtf8(): void
	{
		$parser = new B2bQuickOrderCsvParser();
		$bom = "\xEF\xBB\xBF";
		$longUnicodeNote = str_repeat('é', 300);
		$csv = $bom."sku,quantity,note\nSKU-1,2,\"   =cmd|'/C calc'!A0\"\nSKU-2,1,\t@SUM(1)\nSKU-3,3,".$longUnicodeNote."\n";
		$result = $parser->parse($csv);

		$this->assertCount(3, $result['rows']);
		$this->assertSame([], $result['errors']);
		$this->assertSame('SKU-1', $result['rows'][0]['sku']);
		$this->assertStringStartsWith("'", (string) $result['rows'][0]['note']);
		$this->assertStringStartsWith("'", (string) $result['rows'][1]['note']);
		$this->assertSame(255, mb_strlen((string) $result['rows'][2]['note'], 'UTF-8'));

		$this->expectException(\InvalidArgumentException::class);
		$parser->parse(str_repeat('A', B2bQuickOrderCsvParser::MAX_BYTES + 1));
	}

	public function testInvoiceRendererHasDompdfHelper(): void
	{
		$renderer = new B2bInvoiceRenderer(new Environment(new ArrayLoader([])));
		$expected = class_exists('Dompdf\\Dompdf') && class_exists('Dompdf\\Options');
		$this->assertSame($expected, $renderer->hasDompdf());
		$this->assertSame($expected ? 'application/pdf' : 'text/html; charset=UTF-8', $renderer->getMimeType());
		$this->assertSame($expected ? 'pdf' : 'html', $renderer->getFileExtension());
	}
}
