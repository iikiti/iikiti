<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorQuickBooks\Client;

use QuickBooksOnline\API\DataService\DataService;
use QuickBooksOnline\API\Facades\CreditMemo;
use QuickBooksOnline\API\Facades\Customer;
use QuickBooksOnline\API\Facades\Invoice;
use QuickBooksOnline\API\Facades\Payment;

final readonly class QuickBooksSdkAdapter implements QuickBooksClientAdapterInterface
{
	#[\Override]
	public function listIncomeAccounts(#[\SensitiveParameter] string $accessToken, string $realmId, bool $sandbox = false): array
	{
		$ds = $this->buildDataService($accessToken, $realmId, $sandbox);
		$accounts = $ds->Query("SELECT Id, Name FROM Account WHERE AccountType = 'Income' MAXRESULTS 100");
		$out = [];
		foreach ((array) $accounts as $acct) {
			if (is_object($acct) && isset($acct->Id)) {
				$out[] = ['id' => (string) $acct->Id, 'name' => (string) ($acct->Name ?? $acct->Id)];
			}
		}

		return $out;
	}

	#[\Override]
	public function upsertCustomer(#[\SensitiveParameter] string $accessToken, string $realmId, string $displayName, string $email, ?string $existingId = null, bool $sandbox = false): array
	{
		try {
			$ds = $this->buildDataService($accessToken, $realmId, $sandbox);
			if (null !== $existingId && '' !== $existingId) {
				return ['ok' => true, 'status' => 200, 'id' => $existingId, 'error' => null];
			}
			$entity = Customer::create([
				'DisplayName' => mb_substr($displayName, 0, 100),
				'PrimaryEmailAddr' => ['Address' => $email],
			]);
			$created = $ds->Add($entity);
			$error = $ds->getLastError();
			if (null !== $error) {
				$code = (int) $error->getHttpStatusCode();

				return ['ok' => false, 'status' => $code > 0 ? $code : 500, 'id' => null, 'error' => sprintf('QuickBooks API returned HTTP %d.', $code)];
			}

			return ['ok' => true, 'status' => 201, 'id' => is_object($created) && isset($created->Id) ? (string) $created->Id : null, 'error' => null];
		} catch (\Throwable $e) {
			return ['ok' => false, 'status' => 500, 'id' => $existingId, 'error' => $e->getMessage()];
		}
	}

	#[\Override]
	public function createInvoice(#[\SensitiveParameter] string $accessToken, string $realmId, string $customerId, string $docNumber, string $amountDecimal, string $itemRef, string $currencyCode, bool $sandbox = false): array
	{
		try {
			$ds = $this->buildDataService($accessToken, $realmId, $sandbox);
			$invoice = Invoice::create([
				'DocNumber' => mb_substr($docNumber, 0, 21),
				'CustomerRef' => ['value' => $customerId],
				'CurrencyRef' => ['value' => $currencyCode],
				'Line' => [[
					'Amount' => (float) $amountDecimal,
					'DetailType' => 'SalesItemLineDetail',
					'Description' => 'Order #'.$docNumber,
					'SalesItemLineDetail' => [
						'ItemRef' => ['value' => $itemRef],
					],
				]],
			]);
			$created = $ds->Add($invoice);
			$error = $ds->getLastError();
			if (null !== $error) {
				$code = (int) $error->getHttpStatusCode();

				return ['ok' => false, 'status' => $code > 0 ? $code : 500, 'id' => null, 'error' => sprintf('QuickBooks API returned HTTP %d.', $code)];
			}

			return ['ok' => true, 'status' => 201, 'id' => is_object($created) && isset($created->Id) ? (string) $created->Id : null, 'error' => null];
		} catch (\Throwable $e) {
			return ['ok' => false, 'status' => 500, 'id' => null, 'error' => $e->getMessage()];
		}
	}

	#[\Override]
	public function recordPayment(#[\SensitiveParameter] string $accessToken, string $realmId, string $customerId, string $invoiceId, string $amountDecimal, bool $sandbox = false): array
	{
		try {
			$ds = $this->buildDataService($accessToken, $realmId, $sandbox);
			$payment = Payment::create([
				'CustomerRef' => ['value' => $customerId],
				'TotalAmt' => (float) $amountDecimal,
				'Line' => [[
					'Amount' => (float) $amountDecimal,
					'LinkedTxn' => [['TxnId' => $invoiceId, 'TxnType' => 'Invoice']],
				]],
			]);
			$created = $ds->Add($payment);
			$error = $ds->getLastError();
			if (null !== $error) {
				$code = (int) $error->getHttpStatusCode();

				return ['ok' => false, 'status' => $code > 0 ? $code : 500, 'id' => null, 'error' => sprintf('QuickBooks API returned HTTP %d.', $code)];
			}

			return ['ok' => true, 'status' => 201, 'id' => is_object($created) && isset($created->Id) ? (string) $created->Id : null, 'error' => null];
		} catch (\Throwable $e) {
			return ['ok' => false, 'status' => 500, 'id' => null, 'error' => $e->getMessage()];
		}
	}

	#[\Override]
	public function createCreditMemo(#[\SensitiveParameter] string $accessToken, string $realmId, string $customerId, string $amountDecimal, string $itemRef, bool $sandbox = false): array
	{
		try {
			$ds = $this->buildDataService($accessToken, $realmId, $sandbox);
			$memo = CreditMemo::create([
				'CustomerRef' => ['value' => $customerId],
				'Line' => [[
					'Amount' => (float) $amountDecimal,
					'DetailType' => 'SalesItemLineDetail',
					'SalesItemLineDetail' => ['ItemRef' => ['value' => $itemRef]],
				]],
			]);
			$created = $ds->Add($memo);
			$error = $ds->getLastError();
			if (null !== $error) {
				$code = (int) $error->getHttpStatusCode();

				return ['ok' => false, 'status' => $code > 0 ? $code : 500, 'id' => null, 'error' => sprintf('QuickBooks API returned HTTP %d.', $code)];
			}

			return ['ok' => true, 'status' => 201, 'id' => is_object($created) && isset($created->Id) ? (string) $created->Id : null, 'error' => null];
		} catch (\Throwable $e) {
			return ['ok' => false, 'status' => 500, 'id' => null, 'error' => $e->getMessage()];
		}
	}

	#[\Override]
	public function pollCdcChanges(#[\SensitiveParameter] string $accessToken, string $realmId, ?\DateTimeImmutable $since, bool $sandbox = false): array
	{
		$ds = $this->buildDataService($accessToken, $realmId, $sandbox);
		$timestamp = ($since ?? new \DateTimeImmutable('-1 day', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
		$cdc = $ds->CDC(['Invoice'], $timestamp);
		$out = [];
		if (is_object($cdc) && isset($cdc->entities['Invoice']) && is_array($cdc->entities['Invoice'])) {
			foreach ($cdc->entities['Invoice'] as $inv) {
				if (!is_object($inv) || !isset($inv->Id)) {
					continue;
				}
				$balance = isset($inv->Balance) ? (float) $inv->Balance : 0.0;
				$out[] = [
					'entityType' => 'Invoice',
					'id' => (string) $inv->Id,
					'status' => 0.0 === $balance ? 'paid_externally' : 'synced',
					'balance' => $balance,
				];
			}
		}

		return $out;
	}

	#[\Override]
	public function testAuth(#[\SensitiveParameter] string $accessToken, string $realmId, bool $sandbox = false): array
	{
		try {
			$ds = $this->buildDataService($accessToken, $realmId, $sandbox);
			$info = $ds->getCompanyInfo();
			$error = $ds->getLastError();
			if (null !== $error || !is_object($info)) {
				$code = null !== $error ? (int) $error->getHttpStatusCode() : 502;

				return ['ok' => false, 'status' => $code > 0 ? $code : 502, 'message' => sprintf('QuickBooks auth check failed (HTTP %d).', $code)];
			}
			$name = isset($info->CompanyName) ? (string) $info->CompanyName : $realmId;

			return ['ok' => true, 'status' => 200, 'message' => sprintf('Connected to QuickBooks company "%s".', $name)];
		} catch (\Throwable) {
			return ['ok' => false, 'status' => 502, 'message' => 'QuickBooks auth check failed.'];
		}
	}

	private function buildDataService(#[\SensitiveParameter] string $accessToken, string $realmId, bool $sandbox): DataService
	{
		return DataService::Configure([
			'auth_mode' => 'oauth2',
			'accessTokenKey' => $accessToken,
			'QBORealmID' => $realmId,
			'baseUrl' => $sandbox ? 'Development' : 'Production',
		]);
	}
}
