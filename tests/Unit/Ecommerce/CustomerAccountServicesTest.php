<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Ecommerce;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceCheckout\Entity\CustomerAddress;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Entity\ReturnRequest;
use iikiti\Extension\EcommerceCheckout\Service\CustomerAddressService;
use iikiti\Extension\EcommerceCheckout\Service\CustomerReturnService;
use iikiti\Extension\EcommerceCore\Money\Money;
use PHPUnit\Framework\TestCase;

final class CustomerAccountServicesTest extends TestCase
{
	public function testAddressServiceValidatesCountryAndClearsPreviousDefaults(): void
	{
		$existingDefault = new CustomerAddress(1, 42, 'Old Name', '1 Old St', 'Boston', '02101', 'US');
		$existingDefault->setIsDefaultShipping(true);

		$repo = self::createStub(EntityRepository::class);
		$repo->method('findBy')->willReturn([$existingDefault]);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($repo);
		$em->method('wrapInTransaction')->willReturnCallback(static fn (callable $fn) => $fn($em));
		$em->expects(self::once())->method('persist');
		$em->expects(self::once())->method('flush');

		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::once())->method('record');

		$service = new CustomerAddressService($em, $audit);
		$created = $service->create(1, 42, [
			'recipientName' => 'Alice Smith',
			'line1' => '123 Main St',
			'city' => 'New York',
			'postalCode' => '10001',
			'countryCode' => 'us',
			'isDefaultShipping' => true,
		]);

		self::assertSame('US', $created->getCountryCode());
		self::assertTrue($created->isDefaultShipping());
		self::assertFalse($existingDefault->isDefaultShipping());
	}

	public function testAddressServiceRejectsInvalidCountryCode(): void
	{
		$repo = self::createStub(EntityRepository::class);
		$repo->method('findBy')->willReturn([]);
		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($repo);

		$service = new CustomerAddressService($em, self::createStub(AuditRecorder::class));

		$this->expectException(\InvalidArgumentException::class);
		$service->create(1, 42, [
			'recipientName' => 'Alice',
			'line1' => '123 Main',
			'city' => 'NYC',
			'postalCode' => '10001',
			'countryCode' => 'USA',
		]);
	}

	public function testReturnServiceRejectsIneligibleOrderState(): void
	{
		$order = new Order(1, 'ORD-100', 'alice@example.com', new Money(5000, 'USD'), 42);
		$ref = new \ReflectionProperty(Order::class, 'id');
		$ref->setValue($order, 10);
		$order->setState(Order::STATE_DRAFT);

		$orderRepo = self::createStub(EntityRepository::class);
		$orderRepo->method('findOneBy')->willReturn($order);

		$em = self::createStub(EntityManagerInterface::class);
		$em->method('getRepository')->willReturn($orderRepo);

		$service = new CustomerReturnService($em, self::createStub(AuditRecorder::class));

		$this->expectException(\DomainException::class);
		$service->createReturn(1, 42, 'ORD-100', 'Item arrived damaged in transit.');
	}

	public function testReturnServiceCreatesRmaForPaidOrder(): void
	{
		$order = new Order(1, 'ORD-101', 'alice@example.com', new Money(5000, 'USD'), 42);
		$ref = new \ReflectionProperty(Order::class, 'id');
		$ref->setValue($order, 11);
		$order->setState(Order::STATE_PAID);

		$orderRepo = self::createStub(EntityRepository::class);
		$orderRepo->method('findOneBy')->willReturn($order);
		$rmaRepo = self::createStub(EntityRepository::class);
		$rmaRepo->method('findBy')->willReturn([]);

		$em = $this->createMock(EntityManagerInterface::class);
		$em->method('getRepository')->willReturnMap([
			[Order::class, $orderRepo],
			[ReturnRequest::class, $rmaRepo],
		]);
		$em->method('wrapInTransaction')->willReturnCallback(static fn (callable $fn) => $fn($em));
		$em->expects(self::once())->method('persist');
		$em->expects(self::once())->method('flush');

		$audit = $this->createMock(AuditRecorder::class);
		$audit->expects(self::once())->method('record');

		$service = new CustomerReturnService($em, $audit);
		$rma = $service->createReturn(1, 42, 'ORD-101', 'Wrong size ordered, requesting exchange.');

		self::assertSame(ReturnRequest::STATE_REQUESTED, $rma->getState());
		self::assertSame(11, $rma->getOrderId());
	}
}
