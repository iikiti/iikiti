<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorXero\Client;

use GuzzleHttp\Client;
use XeroAPI\XeroPHP\Api\AccountingApi;
use XeroAPI\XeroPHP\Api\IdentityApi;
use XeroAPI\XeroPHP\Configuration;
use XeroAPI\XeroPHP\Models\Accounting\Account;
use XeroAPI\XeroPHP\Models\Accounting\Contact;
use XeroAPI\XeroPHP\Models\Accounting\Contacts;
use XeroAPI\XeroPHP\Models\Accounting\CreditNote;
use XeroAPI\XeroPHP\Models\Accounting\CreditNotes;
use XeroAPI\XeroPHP\Models\Accounting\Invoice;
use XeroAPI\XeroPHP\Models\Accounting\Invoices;
use XeroAPI\XeroPHP\Models\Accounting\LineItem;
use XeroAPI\XeroPHP\Models\Accounting\Payment;

final readonly class XeroSdkAdapter implements XeroClientAdapterInterface
{
	#[\Override]
	public function listTenants(#[\SensitiveParameter] string $accessToken): array
	{
		$config = (new Configuration())->setAccessToken($accessToken);
		$identityApi = new IdentityApi(new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false]), $config);
		$connections = $identityApi->getConnections();
		$out = [];
		foreach ((array) $connections as $conn) {
			$out[] = [
				'tenantId' => (string) $conn->getTenantId(),
				'tenantName' => (string) ($conn->getTenantName() ?? $conn->getTenantId()),
			];
		}

		return $out;
	}

	#[\Override]
	public function upsertContact(#[\SensitiveParameter] string $accessToken, string $tenantId, string $name, string $email, ?string $existingId = null): array
	{
		try {
			$api = $this->buildAccountingApi($accessToken);
			$contact = new Contact();
			$contact->setName(mb_substr($name, 0, 255));
			$contact->setEmailAddress($email);
			if (null !== $existingId && '' !== $existingId) {
				$contact->setContactId($existingId);
			}
			$contacts = new Contacts();
			$contacts->setContacts([$contact]);
			$res = $api->updateOrCreateContacts($tenantId, $contacts);
			$first = $res->getContacts()[0] ?? null;

			return ['ok' => true, 'status' => 200, 'id' => null !== $first ? (string) $first->getContactId() : $existingId, 'error' => null];
		} catch (\Throwable $e) {
			$code = is_int($e->getCode()) && $e->getCode() >= 400 ? $e->getCode() : 500;

			return ['ok' => false, 'status' => $code, 'id' => $existingId, 'error' => sprintf('Xero contact sync failed (HTTP %d).', $code)];
		}
	}

	#[\Override]
	public function createInvoice(#[\SensitiveParameter] string $accessToken, string $tenantId, string $contactId, string $invoiceNumber, string $amountDecimal, string $accountCode, string $currencyCode, string $idempotencyKey): array
	{
		try {
			$api = $this->buildAccountingApi($accessToken);
			$contact = (new Contact())->setContactId($contactId);
			$line = (new LineItem())
				->setDescription('Order #'.$invoiceNumber)
				->setQuantity(1.0)
				->setUnitAmount((float) $amountDecimal)
				->setAccountCode($accountCode);
			$invoice = (new Invoice())
				->setType(Invoice::TYPE_ACCREC)
				->setContact($contact)
				->setInvoiceNumber($invoiceNumber)
				->setCurrencyCode($currencyCode)
				->setLineItems([$line])
				->setStatus(Invoice::STATUS_AUTHORISED);
			$invoices = (new Invoices())->setInvoices([$invoice]);
			$res = $api->createInvoices($tenantId, $invoices, true, null, $idempotencyKey);
			$first = $res->getInvoices()[0] ?? null;

			return ['ok' => true, 'status' => 200, 'id' => null !== $first ? (string) $first->getInvoiceId() : null, 'error' => null];
		} catch (\Throwable $e) {
			$code = is_int($e->getCode()) && $e->getCode() >= 400 ? $e->getCode() : 500;

			return ['ok' => false, 'status' => $code, 'id' => null, 'error' => sprintf('Xero API request failed (HTTP %d).', $code)];
		}
	}

	#[\Override]
	public function recordPayment(#[\SensitiveParameter] string $accessToken, string $tenantId, string $invoiceId, string $accountCode, string $amountDecimal): array
	{
		try {
			$api = $this->buildAccountingApi($accessToken);
			$payment = (new Payment())
				->setInvoice((new Invoice())->setInvoiceId($invoiceId))
				->setAccount((new Account())->setCode($accountCode))
				->setAmount((float) $amountDecimal);
			$res = $api->createPayment($tenantId, $payment);
			$first = $res->getPayments()[0] ?? null;

			return ['ok' => true, 'status' => 200, 'id' => null !== $first ? (string) $first->getPaymentId() : null, 'error' => null];
		} catch (\Throwable $e) {
			$code = is_int($e->getCode()) && $e->getCode() >= 400 ? $e->getCode() : 500;

			return ['ok' => false, 'status' => $code, 'id' => null, 'error' => sprintf('Xero API request failed (HTTP %d).', $code)];
		}
	}

	#[\Override]
	public function createCreditNote(#[\SensitiveParameter] string $accessToken, string $tenantId, string $contactId, string $amountDecimal, string $accountCode, string $currencyCode): array
	{
		try {
			$api = $this->buildAccountingApi($accessToken);
			$line = (new LineItem())
				->setDescription('Order Refund')
				->setQuantity(1.0)
				->setUnitAmount((float) $amountDecimal)
				->setAccountCode($accountCode);
			$cn = (new CreditNote())
				->setType(CreditNote::TYPE_ACCRECCREDIT)
				->setContact((new Contact())->setContactId($contactId))
				->setCurrencyCode($currencyCode)
				->setLineItems([$line]);
			$res = $api->createCreditNotes($tenantId, (new CreditNotes())->setCreditNotes([$cn]));
			$first = $res->getCreditNotes()[0] ?? null;

			return ['ok' => true, 'status' => 200, 'id' => null !== $first ? (string) $first->getCreditNoteId() : null, 'error' => null];
		} catch (\Throwable $e) {
			$code = is_int($e->getCode()) && $e->getCode() >= 400 ? $e->getCode() : 500;

			return ['ok' => false, 'status' => $code, 'id' => null, 'error' => sprintf('Xero API request failed (HTTP %d).', $code)];
		}
	}

	#[\Override]
	public function pollModifiedInvoices(#[\SensitiveParameter] string $accessToken, string $tenantId, ?\DateTimeImmutable $since): array
	{
		$api = $this->buildAccountingApi($accessToken);
		$ifModifiedSince = null !== $since ? \DateTime::createFromImmutable($since) : null;
		$res = $api->getInvoices($tenantId, $ifModifiedSince);
		$out = [];
		foreach ((array) $res->getInvoices() as $inv) {
			$status = strtoupper((string) $inv->getStatus());
			$mapped = match ($status) {
				'PAID' => 'paid_externally',
				'VOIDED', 'DELETED' => 'voided',
				default => 'synced',
			};
			$out[] = ['id' => (string) $inv->getInvoiceId(), 'status' => $mapped];
		}

		return $out;
	}

	#[\Override]
	public function testAuth(#[\SensitiveParameter] string $accessToken, string $tenantId): array
	{
		try {
			$api = $this->buildAccountingApi($accessToken);
			$orgs = $api->getOrganisations($tenantId);
			$first = $orgs->getOrganisations()[0] ?? null;
			$name = null !== $first ? (string) $first->getName() : $tenantId;

			return ['ok' => true, 'status' => 200, 'message' => sprintf('Connected to Xero organisation "%s".', $name)];
		} catch (\Throwable $e) {
			return ['ok' => false, 'status' => 502, 'message' => 'Xero auth check failed: '.$e->getMessage()];
		}
	}

	private function buildAccountingApi(#[\SensitiveParameter] string $accessToken): AccountingApi
	{
		$config = (new Configuration())->setAccessToken($accessToken);

		return new AccountingApi(new Client(['timeout' => 10, 'connect_timeout' => 5, 'allow_redirects' => false]), $config);
	}
}
