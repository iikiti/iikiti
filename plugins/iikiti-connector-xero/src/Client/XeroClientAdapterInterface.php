<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorXero\Client;

interface XeroClientAdapterInterface
{
	/** @return list<array{tenantId: string, tenantName: string}> */
	public function listTenants(#[\SensitiveParameter] string $accessToken): array;

	/** @return array{ok: bool, status: int, id: ?string, error: ?string} */
	public function upsertContact(#[\SensitiveParameter] string $accessToken, string $tenantId, string $name, string $email, ?string $existingId = null): array;

	/** @return array{ok: bool, status: int, id: ?string, error: ?string} */
	public function createInvoice(#[\SensitiveParameter] string $accessToken, string $tenantId, string $contactId, string $invoiceNumber, string $amountDecimal, string $accountCode, string $currencyCode, string $idempotencyKey): array;

	/** @return array{ok: bool, status: int, id: ?string, error: ?string} */
	public function recordPayment(#[\SensitiveParameter] string $accessToken, string $tenantId, string $invoiceId, string $accountCode, string $amountDecimal): array;

	/** @return array{ok: bool, status: int, id: ?string, error: ?string} */
	public function createCreditNote(#[\SensitiveParameter] string $accessToken, string $tenantId, string $contactId, string $amountDecimal, string $accountCode, string $currencyCode): array;

	/** @return list<array{id: string, status: string}> */
	public function pollModifiedInvoices(#[\SensitiveParameter] string $accessToken, string $tenantId, ?\DateTimeImmutable $since): array;

	/** @return array{ok: bool, status: int, message: string} */
	public function testAuth(#[\SensitiveParameter] string $accessToken, string $tenantId): array;
}
