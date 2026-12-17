<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceCheckout\Entity\CustomerAddress;

/**
 * Self-service customer saved address book CRUD service.
 */
final readonly class CustomerAddressService
{
	private const MAX_ADDRESSES_PER_USER = 25;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private AuditRecorder $auditRecorder,
	) {
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function list(int $siteId, int $userId): array
	{
		$addresses = $this->entityManager->getRepository(CustomerAddress::class)->findBy(
			['siteId' => $siteId, 'userId' => $userId],
			['isDefaultShipping' => 'DESC', 'isDefaultBilling' => 'DESC', 'id' => 'DESC'],
		);

		return array_map(static fn (CustomerAddress $a): array => $a->toArray(), $addresses);
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public function create(int $siteId, int $userId, array $data): CustomerAddress
	{
		$validated = $this->validateRequired($data);
		$address = new CustomerAddress(
			$siteId,
			$userId,
			$validated['recipientName'],
			$validated['line1'],
			$validated['city'],
			$validated['postalCode'],
			$validated['countryCode'],
		);
		$this->applyOptionalFields($address, $data);

		$this->entityManager->wrapInTransaction(function () use ($siteId, $userId, $address): void {
			$existing = $this->entityManager->getRepository(CustomerAddress::class)->findBy([
				'siteId' => $siteId,
				'userId' => $userId,
			]);
			if (count($existing) >= self::MAX_ADDRESSES_PER_USER) {
				throw new \DomainException(sprintf('Maximum of %d saved addresses reached.', self::MAX_ADDRESSES_PER_USER));
			}
			$this->clearPreviousDefaults($existing, $address->isDefaultShipping(), $address->isDefaultBilling());
			$this->entityManager->persist($address);
			$this->entityManager->flush();
		});

		$this->auditRecorder->record(
			'Customer saved a new address',
			'ecom_address_saved',
			'ecommerce_customer_address',
			$address->getId(),
			siteId: $siteId,
		);

		return $address;
	}

	/**
	 * @param array<string,mixed> $data
	 */
	public function update(int $siteId, int $userId, int $addressId, array $data): ?CustomerAddress
	{
		$address = $this->entityManager->getRepository(CustomerAddress::class)->findOneBy([
			'id' => $addressId,
			'siteId' => $siteId,
			'userId' => $userId,
		]);
		if (!$address instanceof CustomerAddress) {
			return null;
		}

		if (array_key_exists('recipientName', $data)) {
			$address->setRecipientName($this->requireString($data['recipientName'], 'recipientName', 191));
		}
		if (array_key_exists('line1', $data)) {
			$address->setLine1($this->requireString($data['line1'], 'line1', 191));
		}
		if (array_key_exists('city', $data)) {
			$address->setCity($this->requireString($data['city'], 'city', 128));
		}
		if (array_key_exists('postalCode', $data)) {
			$address->setPostalCode($this->requireString($data['postalCode'], 'postalCode', 32));
		}
		if (array_key_exists('countryCode', $data)) {
			$address->setCountryCode($this->validateCountryCode($data['countryCode']));
		}
		$this->applyOptionalFields($address, $data);

		$this->entityManager->wrapInTransaction(function () use ($siteId, $userId, $address): void {
			$existing = $this->entityManager->getRepository(CustomerAddress::class)->findBy([
				'siteId' => $siteId,
				'userId' => $userId,
			]);
			$others = array_filter($existing, static fn (CustomerAddress $a): bool => $a->getId() !== $address->getId());
			$this->clearPreviousDefaults($others, $address->isDefaultShipping(), $address->isDefaultBilling());
			$this->entityManager->flush();
		});

		$this->auditRecorder->record(
			'Customer updated a saved address',
			'ecom_address_saved',
			'ecommerce_customer_address',
			$address->getId(),
			siteId: $siteId,
		);

		return $address;
	}

	public function delete(int $siteId, int $userId, int $addressId): bool
	{
		$address = $this->entityManager->getRepository(CustomerAddress::class)->findOneBy([
			'id' => $addressId,
			'siteId' => $siteId,
			'userId' => $userId,
		]);
		if (!$address instanceof CustomerAddress) {
			return false;
		}

		$id = $address->getId();
		$this->entityManager->remove($address);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			'Customer deleted a saved address',
			'ecom_address_deleted',
			'ecommerce_customer_address',
			$id,
			siteId: $siteId,
		);

		return true;
	}

	/**
	 * @param array<string,mixed> $data
	 *
	 * @return array{recipientName: string, line1: string, city: string, postalCode: string, countryCode: string}
	 */
	private function validateRequired(array $data): array
	{
		return [
			'recipientName' => $this->requireString($data['recipientName'] ?? null, 'recipientName', 191),
			'line1' => $this->requireString($data['line1'] ?? null, 'line1', 191),
			'city' => $this->requireString($data['city'] ?? null, 'city', 128),
			'postalCode' => $this->requireString($data['postalCode'] ?? null, 'postalCode', 32),
			'countryCode' => $this->validateCountryCode($data['countryCode'] ?? null),
		];
	}

	private function requireString(mixed $value, string $field, int $maxLength): string
	{
		if (!is_string($value)) {
			throw new \InvalidArgumentException(sprintf('%s is required.', $field));
		}
		$trimmed = trim($value);
		if ('' === $trimmed || mb_strlen($trimmed, 'UTF-8') > $maxLength) {
			throw new \InvalidArgumentException(sprintf('%s must be between 1 and %d characters.', $field, $maxLength));
		}

		return $trimmed;
	}

	private function validateCountryCode(mixed $value): string
	{
		if (!is_string($value) || 1 !== preg_match('/^[A-Za-z]{2}$/', trim($value))) {
			throw new \InvalidArgumentException('countryCode must be a 2-letter ISO-3166-1 alpha-2 code.');
		}

		return strtoupper(trim($value));
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private function applyOptionalFields(CustomerAddress $address, array $data): void
	{
		if (array_key_exists('label', $data)) {
			$address->setLabel($this->optionalString($data['label'], 64));
		}
		if (array_key_exists('company', $data)) {
			$address->setCompany($this->optionalString($data['company'], 191));
		}
		if (array_key_exists('line2', $data)) {
			$address->setLine2($this->optionalString($data['line2'], 191));
		}
		if (array_key_exists('region', $data)) {
			$address->setRegion($this->optionalString($data['region'], 128));
		}
		if (array_key_exists('phone', $data)) {
			$address->setPhone($this->optionalString($data['phone'], 32));
		}
		if (array_key_exists('isDefaultShipping', $data)) {
			$address->setIsDefaultShipping($this->parseBool($data['isDefaultShipping'], 'isDefaultShipping'));
		}
		if (array_key_exists('isDefaultBilling', $data)) {
			$address->setIsDefaultBilling($this->parseBool($data['isDefaultBilling'], 'isDefaultBilling'));
		}
	}

	private function parseBool(mixed $value, string $field): bool
	{
		if (is_bool($value)) {
			return $value;
		}
		$parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		if (null === $parsed) {
			throw new \InvalidArgumentException(sprintf('%s must be a boolean.', $field));
		}

		return $parsed;
	}

	private function optionalString(mixed $value, int $maxLength): ?string
	{
		if (null === $value || '' === $value) {
			return null;
		}
		if (!is_string($value)) {
			throw new \InvalidArgumentException('Optional field must be a string or null.');
		}
		$trimmed = trim($value);
		if ('' === $trimmed) {
			return null;
		}

		return mb_substr($trimmed, 0, $maxLength, 'UTF-8');
	}

	/**
	 * @param iterable<CustomerAddress> $addresses
	 */
	private function clearPreviousDefaults(iterable $addresses, bool $clearShipping, bool $clearBilling): void
	{
		foreach ($addresses as $other) {
			if ($clearShipping && $other->isDefaultShipping()) {
				$other->setIsDefaultShipping(false);
			}
			if ($clearBilling && $other->isDefaultBilling()) {
				$other->setIsDefaultBilling(false);
			}
		}
	}
}
