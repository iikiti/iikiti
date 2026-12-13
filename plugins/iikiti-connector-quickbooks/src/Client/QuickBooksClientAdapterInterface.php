<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorQuickBooks\Client;

interface QuickBooksClientAdapterInterface
{
	/** @return list<array{id: string, name: string}> */
	public function listIncomeAccounts(#[\SensitiveParameter] string $accessToken, string $realmId, bool $sandbox = false): array;

	/** @return array{ok: bool, status: int, id: ?string, error: ?string} */
	public function upsertCustomer(#[\SensitiveParameter] string $accessToken, string $realmId, string $displayName, string $email, ?string $existingId = null, bool $sandbox = false): array;

	/** @return array{ok: bool, status: int, id: ?string, error: ?string} */
	public function createInvoice(#[\SensitiveParameter] string $accessToken, string $realmId, string $customerId, string $docNumber, string $amountDecimal, string $itemRef, string $currencyCode, bool $sandbox = false): array;

	/** @return array{ok: bool, status: int, id: ?string, error: ?string} */
	public function recordPayment(#[\SensitiveParameter] string $accessToken, string $realmId, string $customerId, string $invoiceId, string $amountDecimal, bool $sandbox = false): array;

	/** @return array{ok: bool, status: int, id: ?string, error: ?string} */
	public function createCreditMemo(#[\SensitiveParameter] string $accessToken, string $realmId, string $customerId, string $amountDecimal, string $itemRef, bool $sandbox = false): array;

	/** @return list<array{entityType: string, id: string, status: string, balance: float}> */
	public function pollCdcChanges(#[\SensitiveParameter] string $accessToken, string $realmId, ?\DateTimeImmutable $since, bool $sandbox = false): array;

	/** @return array{ok: bool, status: int, message: string} */
	public function testAuth(#[\SensitiveParameter] string $accessToken, string $realmId, bool $sandbox = false): array;
}
