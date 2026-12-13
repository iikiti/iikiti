<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Connectors;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountProviderRegistry;
use iikiti\CMS\ConnectedAccounts\ConnectedAccountTokenManager;
use iikiti\CMS\Connectors\ConnectorConflictResolver;
use iikiti\CMS\Connectors\ConnectorSyncLoopGuard;
use iikiti\CMS\Entity\ConnectorBinding;
use iikiti\CMS\Repository\ConnectorEntityLinkRepository;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Secrets\SiteMasterKeyManager;
use iikiti\Extension\ConnectorHubSpot\Client\HubSpotClientAdapterInterface;
use iikiti\Extension\ConnectorHubSpot\Connector\HubSpotCrmConnector;
use iikiti\Extension\ConnectorQuickBooks\Client\QuickBooksClientAdapterInterface;
use iikiti\Extension\ConnectorQuickBooks\Connector\QuickBooksAccountingConnector;
use iikiti\Extension\ConnectorSalesforce\Client\SalesforceClientAdapterInterface;
use iikiti\Extension\ConnectorSalesforce\Connector\SalesforceCrmConnector;
use iikiti\Extension\ConnectorXero\Client\XeroClientAdapterInterface;
use iikiti\Extension\ConnectorXero\Connector\XeroAccountingConnector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class ConnectorWebhookSignatureTest extends TestCase
{
	private function createTokenManager(): ConnectedAccountTokenManager
	{
		return (new \ReflectionClass(ConnectedAccountTokenManager::class))->newInstanceWithoutConstructor();
	}

	public function testHubSpotV3SignatureVerification(): void
	{
		$connector = new HubSpotCrmConnector(
			$this->createStub(HubSpotClientAdapterInterface::class),
			$this->createTokenManager(),
			$this->createStub(ConnectorEntityLinkRepository::class),
			new ConnectorSyncLoopGuard(),
			new ConnectorConflictResolver(),
			$this->createStub(EntityManagerInterface::class),
		);
		$binding = new ConnectorBinding(1, 'iikiti-connector-hubspot', 'hubspot', 1, 'crm', 'HS', 'bidirectional');
		$secret = 'hs-secret-123';
		$ts = (string) (time() * 1000);
		$body = '[{"objectId":101,"propertyName":"firstname","propertyValue":"Ada"}]';
		$req = Request::create('https://cms.example.com/api/connectors/webhooks/hubspot/1/1', 'POST', [], [], [], [], $body);
		$sig = base64_encode(hash_hmac('sha256', 'POST'.$req->getUri().$body.$ts, $secret, true));
		$req->headers->set('X-HubSpot-Signature-v3', $sig);
		$req->headers->set('X-HubSpot-Request-Timestamp', $ts);

		self::assertTrue($connector->verifyInboundWebhook($req, $binding, $secret)->valid);
		self::assertFalse($connector->verifyInboundWebhook($req, $binding, 'wrong-secret')->valid);
	}

	public function testSalesforceSignatureVerification(): void
	{
		$connector = new SalesforceCrmConnector(
			$this->createStub(SalesforceClientAdapterInterface::class),
			$this->createTokenManager(),
			$this->createStub(ConnectorEntityLinkRepository::class),
			new ConnectorSyncLoopGuard(),
			new ConnectorConflictResolver(),
			$this->createStub(EntityManagerInterface::class),
		);
		$binding = new ConnectorBinding(1, 'iikiti-connector-salesforce', 'salesforce', 1, 'crm', 'SF', 'bidirectional');
		$secret = 'sf-secret-456';
		$body = '{"Id":"00Q123","FirstName":"Grace"}';
		$req = Request::create('https://cms.example.com/api/connectors/webhooks/salesforce/1/1', 'POST', [], [], [], [], $body);
		$req->headers->set('X-Salesforce-Signature', base64_encode(hash_hmac('sha256', $body, $secret, true)));

		self::assertTrue($connector->verifyInboundWebhook($req, $binding, $secret)->valid);
		self::assertFalse($connector->verifyInboundWebhook($req, $binding, 'wrong')->valid);
	}

	public function testQuickBooksSignatureVerification(): void
	{
		$connector = new QuickBooksAccountingConnector(
			$this->createStub(QuickBooksClientAdapterInterface::class),
			$this->createTokenManager(),
			$this->createStub(ConnectorEntityLinkRepository::class),
			$this->createStub(EntityManagerInterface::class),
		);
		$binding = new ConnectorBinding(1, 'iikiti-connector-quickbooks', 'quickbooks', 1, 'accounting', 'QBO', 'bidirectional');
		$secret = 'qbo-verifier';
		$body = '{"eventNotifications":[]}';
		$req = Request::create('https://cms.example.com/api/connectors/webhooks/quickbooks/1/1', 'POST', [], [], [], [], $body);
		$req->headers->set('intuit-signature', base64_encode(hash_hmac('sha256', $body, $secret, true)));

		self::assertTrue($connector->verifyInboundWebhook($req, $binding, $secret)->valid);
		self::assertFalse($connector->verifyInboundWebhook($req, $binding, 'wrong')->valid);
	}

	public function testXeroIntentToReceiveHandshakeReturns200EmptyBody(): void
	{
		$connector = new XeroAccountingConnector(
			$this->createStub(XeroClientAdapterInterface::class),
			$this->createTokenManager(),
			$this->createStub(ConnectorEntityLinkRepository::class),
			$this->createStub(EntityManagerInterface::class),
		);
		$binding = new ConnectorBinding(1, 'iikiti-connector-xero', 'xero', 1, 'accounting', 'Xero', 'bidirectional');
		$secret = 'xero-webhook-key';
		$body = '{"events":[],"firstEventSequence":0,"lastEventSequence":0,"entropy":"abc"}';
		$req = Request::create('https://cms.example.com/api/connectors/webhooks/xero/1/1', 'POST', [], [], [], [], $body);
		$req->headers->set('x-xero-signature', base64_encode(hash_hmac('sha256', $body, $secret, true)));

		$result = $connector->verifyInboundWebhook($req, $binding, $secret);
		self::assertTrue($result->valid);
		self::assertInstanceOf(Response::class, $result->immediateResponse);
		self::assertSame(Response::HTTP_OK, $result->immediateResponse->getStatusCode());
		self::assertSame('', $result->immediateResponse->getContent());

		self::assertFalse($connector->verifyInboundWebhook($req, $binding, 'wrong')->valid);
	}
}
