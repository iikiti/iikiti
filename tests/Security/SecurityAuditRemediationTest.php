<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Security;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use iikiti\CMS\ApiResource\PluginOperation;
use iikiti\CMS\Audit\AuditLogAccessScope;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\AuditLogEntry;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Enum\EnumCase;
use iikiti\CMS\Plugin\Exception\SecurityViolationException;
use iikiti\CMS\Plugin\PluginDownloader;
use iikiti\CMS\Plugin\PluginLoader;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Plugin\PluginValidator;
use iikiti\CMS\Repository\AuditLogEntryRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\ProductionSecretValidator;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\State\Processor\PluginProcessor;
use iikiti\CMS\State\Provider\AuditLogItemProvider;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\Render\WidgetFragmentPlanner;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use iikiti\Extension\EcommerceStripe\Config\StripeCredentialResolver;
use iikiti\Extension\EcommerceStripe\Gateway\StripePaymentGateway;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class SecurityAuditRemediationTest extends TestCase
{
	public function testPluginProcessorRejectsNonGlobalAdmin(): void
	{
		$user = self::createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([]);
		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$policy = new SiteAccessPolicy(
			self::createStub(SiteRepository::class),
			new RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]),
		);

		$processor = new PluginProcessor(
			self::createStub(PluginManager::class),
			self::createStub(PluginDownloader::class),
			self::createStub(PluginValidator::class),
			self::createStub(PluginLoader::class),
			self::createStub(AuditRecorder::class),
			new \iikiti\CMS\Security\SudoModeGuard($security),
			$security,
			$policy,
		);

		$this->expectException(AccessDeniedHttpException::class);
		$processor->process(new PluginOperation(slug: 'example'), new Post(name: 'admin_plugin_install'));
	}

	public function testAuditLogItemProviderAllowsGlobalAdminRead(): void
	{
		$entry = self::createStub(AuditLogEntry::class);
		$entry->method('getSiteId')->willReturn(2);

		$repo = self::createStub(AuditLogEntryRepository::class);
		$repo->method('find')->willReturn($entry);

		$user = self::createStub(User::class);
		$user->method('getGlobalRoles')->willReturn([new EnumCase('SUPER_ADMIN', 'ROLE_SUPER_ADMIN')]);
		$security = self::createStub(Security::class);
		$security->method('getUser')->willReturn($user);

		$policy = new SiteAccessPolicy(
			self::createStub(SiteRepository::class),
			new RoleHierarchy(['ROLE_SUPER_ADMIN' => ['ROLE_ADMIN']]),
		);

		$provider = new AuditLogItemProvider($repo, new AuditLogAccessScope($policy, $security));
		$result = $provider->provide(new Get(name: 'admin_audit_logs_item'), ['id' => 42]);
		self::assertNotNull($result);
	}

	public function testProductionSecretValidatorRejectsAppSecretReuseInProd(): void
	{
		$validator = new ProductionSecretValidator('prod', 'shared-secret', 'shared-secret', 'b', 'c', 'd');
		$this->expectException(\RuntimeException::class);
		$validator->validate();
	}

	public function testProductionSecretValidatorAllowsIndependentSecretsInProd(): void
	{
		$validator = new ProductionSecretValidator(
			'prod',
			'app-secret-0123456789abcdef0123456789abcdef',
			'sched-token-1111111111111111111111111111',
			'batch-token-2222222222222222222222222222',
			'asset-token-3333333333333333333333333333',
			'queue-token-4444444444444444444444444444',
		);
		$validator->validate();
		$this->addToAssertionCount(1);
	}

	public function testProductionSecretValidatorAllowsDevFallback(): void
	{
		$validator = new ProductionSecretValidator('dev', 'app-secret', 'app-secret', '', '', '');
		$validator->validate();
		$this->addToAssertionCount(1);
	}

	public function testPluginDownloaderRejectsUntrustedDownloadHost(): void
	{
		$client = new MockHttpClient([
			new MockResponse(json_encode([
				'download_url' => 'https://169.254.169.254/latest/meta-data',
				'state' => 'published',
			], JSON_THROW_ON_ERROR)),
		]);

		$downloader = new PluginDownloader(
			$client,
			new PluginValidator(),
			sys_get_temp_dir(),
			'prod',
			'https://store.iikiti.com',
			allowPrivateNetwork: true,
		);

		$this->expectException(SecurityViolationException::class);
		$downloader->download('demo', '1.0.0');
	}

	public function testWidgetFragmentPlannerRejectsEmptyKey(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		new WidgetFragmentPlanner(new BlockTypeRegistry([]), '');
	}

	public function testStripeGatewayRealApiCallsAndErrorHandling(): void
	{
		$client = new MockHttpClient(static function (string $method, string $url): MockResponse {
			if (str_ends_with($url, '/payment_intents/pi_123/capture')) {
				return new MockResponse(json_encode(['id' => 'pi_123', 'status' => 'succeeded'], JSON_THROW_ON_ERROR), ['http_code' => 200]);
			}
			if (str_ends_with($url, '/payment_intents/pi_123/cancel')) {
				return new MockResponse(json_encode(['id' => 'pi_123', 'status' => 'canceled'], JSON_THROW_ON_ERROR), ['http_code' => 200]);
			}
			if (str_ends_with($url, '/refunds')) {
				return new MockResponse(json_encode(['id' => 're_456', 'status' => 'succeeded'], JSON_THROW_ON_ERROR), ['http_code' => 200]);
			}
			if (str_ends_with($url, '/payment_intents')) {
				return new MockResponse(json_encode(['id' => 'pi_off_789', 'status' => 'succeeded'], JSON_THROW_ON_ERROR), ['http_code' => 200]);
			}

			return new MockResponse(json_encode(['error' => ['message' => 'Unexpected']], JSON_THROW_ON_ERROR), ['http_code' => 400]);
		});

		$resolver = new StripeCredentialResolver(envSecretKey: 'sk_test_123');
		$gateway = new StripePaymentGateway($client, $resolver);

		$tx = new PaymentTransaction(1, 10, 'stripe', 'idem_1', new Money(2500, 'USD'));
		$tx->setState(PaymentTransaction::STATE_AUTHORIZED);
		$tx->setGatewayReference('pi_123');

		$capture = $gateway->capture($tx);
		self::assertSame('captured', $capture['status']);
		self::assertSame('pi_123', $capture['reference']);

		$void = $gateway->void($tx);
		self::assertSame('voided', $void['status']);

		$refund = $gateway->refund($tx, new Money(1000, 'USD'), 'idem_refund_1', 'requested_by_customer');
		self::assertSame('refunded', $refund['status']);
		self::assertSame('re_456', $refund['reference']);

		$offSession = $gateway->chargeOffSession(1, 'pm_card_visa', new Money(1500, 'USD'), 'idem_off_1');
		self::assertSame('captured', $offSession['status']);
		self::assertSame('pi_off_789', $offSession['reference']);

		$noCredGateway = new StripePaymentGateway($client, new StripeCredentialResolver());
		self::assertSame('failed', $noCredGateway->capture($tx)['status']);
		self::assertSame('failed', $noCredGateway->chargeOffSession(1, 'pm_card_visa', new Money(1500, 'USD'), 'idem_off_2')['status']);
	}
}
