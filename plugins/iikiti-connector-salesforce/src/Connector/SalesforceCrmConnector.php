<?php

declare(strict_types=1);

namespace iikiti\Extension\ConnectorSalesforce\Connector;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\Connectors\ConnectorConflictResolver;
use iikiti\CMS\Connectors\ConnectorDeliveryResult;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Connectors\ConnectorSyncLoopGuard;
use iikiti\CMS\Connectors\ConnectorSyncSummary;
use iikiti\CMS\Connectors\ConnectorTestResult;
use iikiti\CMS\Connectors\CrmSyncConnectorInterface;
use iikiti\CMS\Connectors\Event\ConnectorInboundRecordSyncedEvent;
use iikiti\CMS\Connectors\InboundWebhookVerificationResult;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Entity\ConnectorEntityLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Repository\ConnectorEntityLinkRepository;
use iikiti\Extension\ConnectorSalesforce\Client\SalesforceClientAdapterInterface;
use iikiti\Extension\ConnectorSalesforce\ConnectedAccounts\SalesforceConnectedAccountProvider;
use iikiti\Extension\ConnectorSalesforce\ConnectorSalesforceBundle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class SalesforceCrmConnector implements CrmSyncConnectorInterface
{
	public const KEY = 'salesforce';
	private const ALLOWED_INBOUND_FIELDS = ['FirstName', 'LastName', 'Company', 'Phone', 'Status'];

	public function __construct(
		private SalesforceClientAdapterInterface $client,
		private ConnectedAccountTokenManager $tokenManager,
		private ConnectorEntityLinkRepository $links,
		private ConnectorSyncLoopGuard $loopGuard,
		private ConnectorConflictResolver $conflictResolver,
		private EntityManagerInterface $entityManager,
		private ?EventDispatcherInterface $eventDispatcher = null,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return ConnectorSalesforceBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Salesforce CRM';
	}

	#[\Override]
	public function getCategory(): string
	{
		return ConnectorBinding::CATEGORY_CRM;
	}

	#[\Override]
	public function getConnectedAccountProviderKey(): string
	{
		return SalesforceConnectedAccountProvider::KEY;
	}

	#[\Override]
	public function getSupportedDirections(): array
	{
		return [ConnectorBinding::DIRECTION_OUTBOUND, ConnectorBinding::DIRECTION_INBOUND, ConnectorBinding::DIRECTION_BIDIRECTIONAL];
	}

	#[\Override]
	public function getConfigSchema(): array
	{
		return [
			'sObject' => ['type' => 'string', 'label' => 'Target sObject (Lead|Contact)', 'required' => false],
			'conflictPolicy' => ['type' => 'string', 'label' => 'Conflict Policy (newest_wins|iikiti_wins|remote_wins)', 'required' => false],
		];
	}

	#[\Override]
	public function pushRecord(ConnectorBinding $binding, ConnectedAccount $account, string $eventKey, array $record): ConnectorDeliveryResult
	{
		$instanceUrl = is_string($account->getMetadata()['instance_url'] ?? null) ? $account->getMetadata()['instance_url'] : '';
		if ('' === $instanceUrl) {
			return new ConnectorDeliveryResult(success: false, error: 'Salesforce instance_url is missing on Connected Account.');
		}
		$email = is_string($record['email'] ?? null) ? strtolower(trim($record['email'])) : '';
		if ('' === $email || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return new ConnectorDeliveryResult(success: false, error: 'Valid email is required for Salesforce sync.');
		}
		$sObject = is_string($binding->getConfigJson()['sObject'] ?? null) && in_array($binding->getConfigJson()['sObject'], ['Lead', 'Contact'], true) ?
			$binding->getConfigJson()['sObject'] :
			'Lead';
		$localId = is_scalar($record['localId'] ?? null) ? (string) $record['localId'] : $email;
		if ($this->loopGuard->isOutboundSuppressed($binding->getSiteId(), self::KEY, 'contact', $localId)) {
			return new ConnectorDeliveryResult(success: true, httpStatus: 204);
		}

		$fields = ['Email' => $email, 'LastName' => is_scalar($record['lastname'] ?? null) && '' !== trim((string) $record['lastname']) ? trim((string) $record['lastname']) : $email];
		if (is_scalar($record['firstname'] ?? null) && '' !== trim((string) $record['firstname'])) {
			$fields['FirstName'] = trim((string) $record['firstname']);
		}
		if (is_scalar($record['phone'] ?? null) && '' !== trim((string) $record['phone'])) {
			$fields['Phone'] = trim((string) $record['phone']);
		}
		if ('Lead' === $sObject) {
			$fields['Company'] = is_scalar($record['company'] ?? null) && '' !== trim((string) $record['company']) ? trim((string) $record['company']) : 'Unknown';
		}

		$hash = $this->loopGuard->computeHash($fields);
		$extType = 'salesforce_'.strtolower($sObject);
		$link = $this->links->findByLocal($binding->getSiteId(), self::KEY, 'contact', $localId, $extType);
		if ($link instanceof ConnectorEntityLink && $this->loopGuard->isUnchanged($link->getLastLocalHash(), $hash)) {
			return new ConnectorDeliveryResult(success: true, httpStatus: 204, externalId: $link->getExternalEntityId());
		}

		try {
			$token = $this->tokenManager->getValidAccessToken($account);
			$res = $this->client->upsertSObject($instanceUrl, $token, $sObject, $fields, $link?->getExternalEntityId());
			if ($res['ok'] && is_string($res['id']) && '' !== $res['id']) {
				if (!$link instanceof ConnectorEntityLink) {
					$link = new ConnectorEntityLink($binding->getSiteId(), $this->getPluginSlug(), self::KEY, 'contact', $localId, $extType, $res['id']);
					$this->entityManager->persist($link);
				} else {
					$link->setExternalEntityId($res['id']);
				}
				$link->setLastLocalHash($hash)->setSyncState(ConnectorEntityLink::STATE_SYNCED);
				$this->entityManager->flush();
			}

			return new ConnectorDeliveryResult(
				success: $res['ok'],
				httpStatus: $res['status'],
				externalId: $res['id'],
				error: $res['error'],
				retryable: !$res['ok'] && ($res['status'] >= 500 || 429 === $res['status']),
			);
		} catch (\Throwable $e) {
			return new ConnectorDeliveryResult(success: false, error: $e->getMessage(), retryable: true);
		}
	}

	#[\Override]
	public function verifyInboundWebhook(Request $request, ConnectorBinding $binding, #[\SensitiveParameter] string $signingSecret): InboundWebhookVerificationResult
	{
		$signature = $request->headers->get('X-Salesforce-Signature', '');
		if ('' === $signature) {
			return InboundWebhookVerificationResult::invalid('Missing X-Salesforce-Signature header.');
		}
		$timestamp = $request->headers->get('X-Salesforce-Timestamp', '');
		if ('' !== $timestamp) {
			if (!ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
				return InboundWebhookVerificationResult::invalid('Salesforce webhook timestamp outside 5-minute replay window.');
			}
		}
		$rawContent = $request->getContent();
		$expected = base64_encode(hash_hmac('sha256', $rawContent, $signingSecret, true));
		if (!hash_equals($expected, $signature)) {
			return InboundWebhookVerificationResult::invalid('Invalid Salesforce webhook signature.');
		}

		return InboundWebhookVerificationResult::accepted(hash('sha256', $rawContent), 'salesforce.webhook');
	}

	#[\Override]
	public function processInboundWebhook(ConnectorBinding $binding, ConnectedAccount $account, array $payload): ConnectorSyncSummary
	{
		$records = is_array($payload['records'] ?? null) ? $payload['records'] : [$payload];
		$sObject = is_string($binding->getConfigJson()['sObject'] ?? null) ? strtolower($binding->getConfigJson()['sObject']) : 'lead';
		$policy = is_string($binding->getConfigJson()['conflictPolicy'] ?? null) ?
			$binding->getConfigJson()['conflictPolicy'] :
			ConnectorConflictResolver::POLICY_NEWEST_WINS;

		$extIds = [];
		foreach ($records as $rec) {
			if (is_array($rec) && is_string($rec['Id'] ?? null)) {
				$extIds[] = $rec['Id'];
			}
		}
		$linkMap = $this->links->findMapByExternalIds($binding->getSiteId(), self::KEY, 'salesforce_'.$sObject, $extIds);

		$processed = 0;
		$updated = 0;
		$skipped = 0;
		foreach ($records as $rec) {
			if (!is_array($rec) || !is_string($rec['Id'] ?? null)) {
				continue;
			}
			++$processed;
			$link = $linkMap[$rec['Id']] ?? null;
			if (!$link instanceof ConnectorEntityLink) {
				++$skipped;
				continue;
			}
			$allowed = [];
			foreach (self::ALLOWED_INBOUND_FIELDS as $field) {
				if (is_scalar($rec[$field] ?? null)) {
					$allowed[$field] = (string) $rec[$field];
				}
			}
			$remoteUpdated = null;
			if (is_string($rec['SystemModstamp'] ?? null) && '' !== $rec['SystemModstamp']) {
				try {
					$remoteUpdated = new \DateTimeImmutable($rec['SystemModstamp']);
				} catch (\Throwable) {
					$remoteUpdated = null;
				}
			}
			if (!$this->conflictResolver->shouldApplyRemoteUpdate($policy, $link->getLastSyncedAt(), $remoteUpdated)) {
				++$skipped;
				continue;
			}
			$extHash = $this->loopGuard->computeHash($allowed);
			if ($this->loopGuard->isUnchanged($link->getExternalVersionHash(), $extHash)) {
				++$skipped;
				continue;
			}
			$this->loopGuard->suppressOutbound($binding->getSiteId(), self::KEY, $link->getLocalEntityType(), $link->getLocalEntityId());
			$link->setExternalVersionHash($extHash)->setSyncState(ConnectorEntityLink::STATE_SYNCED);
			if ([] !== $allowed) {
				$this->eventDispatcher?->dispatch(new ConnectorInboundRecordSyncedEvent(
					$binding->getSiteId(),
					self::KEY,
					$link->getLocalEntityType(),
					$link->getLocalEntityId(),
					$rec['Id'],
					$allowed,
				));
			}
			++$updated;
		}
		if ($updated > 0) {
			$this->entityManager->flush();
		}

		return new ConnectorSyncSummary(processed: $processed, updated: $updated, skipped: $skipped);
	}

	#[\Override]
	public function pollInboundChanges(ConnectorBinding $binding, ConnectedAccount $account, ?\DateTimeImmutable $since): ConnectorSyncSummary
	{
		$instanceUrl = is_string($account->getMetadata()['instance_url'] ?? null) ? $account->getMetadata()['instance_url'] : '';
		if ('' === $instanceUrl) {
			return new ConnectorSyncSummary(errors: 1, lastError: 'Salesforce instance_url is missing.');
		}
		$sObject = is_string($binding->getConfigJson()['sObject'] ?? null) && in_array($binding->getConfigJson()['sObject'], ['Lead', 'Contact'], true) ?
			$binding->getConfigJson()['sObject'] :
			'Lead';

		try {
			$token = $this->tokenManager->getValidAccessToken($account);
			$rows = $this->client->queryModifiedSObjects($instanceUrl, $token, $sObject, $since);
			$updated = 0;
			$skipped = 0;
			foreach ($rows as $row) {
				$link = $this->links->findByExternal($binding->getSiteId(), self::KEY, 'salesforce_'.strtolower($sObject), $row['id']);
				if (!$link instanceof ConnectorEntityLink) {
					++$skipped;
					continue;
				}
				$allowed = array_intersect_key($row['fields'], array_flip(self::ALLOWED_INBOUND_FIELDS));
				$extHash = $this->loopGuard->computeHash($allowed);
				if ($this->loopGuard->isUnchanged($link->getExternalVersionHash(), $extHash)) {
					++$skipped;
					continue;
				}
				$this->loopGuard->suppressOutbound($binding->getSiteId(), self::KEY, $link->getLocalEntityType(), $link->getLocalEntityId());
				$link->setExternalVersionHash($extHash)->setSyncState(ConnectorEntityLink::STATE_SYNCED);
				++$updated;
			}
			if ($updated > 0) {
				$this->entityManager->flush();
			}

			return new ConnectorSyncSummary(processed: count($rows), updated: $updated, skipped: $skipped);
		} catch (\Throwable $e) {
			return new ConnectorSyncSummary(errors: 1, lastError: ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Salesforce polling failed.'));
		}
	}

	#[\Override]
	public function testConnection(ConnectorBinding $binding, ConnectedAccount $account): ConnectorTestResult
	{
		$instanceUrl = is_string($account->getMetadata()['instance_url'] ?? null) ? $account->getMetadata()['instance_url'] : '';
		if ('' === $instanceUrl) {
			return new ConnectorTestResult(false, 'Salesforce instance_url is missing on Connected Account.');
		}
		try {
			$token = $this->tokenManager->getValidAccessToken($account);
			$res = $this->client->testAuth($instanceUrl, $token);

			return new ConnectorTestResult($res['ok'], $res['message'], $res['status']);
		} catch (\Throwable $e) {
			return new ConnectorTestResult(false, $e->getMessage());
		}
	}
}
