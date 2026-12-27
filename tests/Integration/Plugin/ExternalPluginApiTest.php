<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Plugin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Plugin\ExternalPluginSource;
use iikiti\CMS\Pipeline\Core\CorePipelineTriggerProvider;
use iikiti\CMS\Plugin\External\Batch\ExternalPluginUpdateCheckTaskProvider;
use iikiti\CMS\Plugin\External\ExternalPluginCredentialStore;
use iikiti\CMS\Plugin\External\ExternalPluginWarning;
use iikiti\CMS\Plugin\External\Model\ExternalAuthType;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use iikiti\CMS\Repository\Plugin\ExternalPluginSourceRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ExternalPluginApiTest extends KernelTestCase
{
	private string $testSlug = 'ext-int-test-plugin';
	private mixed $prevKeyring = null;
	private mixed $prevActiveKeyId = null;

	protected function setUp(): void
	{
		parent::setUp();
		$this->prevKeyring = $_ENV['SECRETS_KEYRING'] ?? null;
		$this->prevActiveKeyId = $_ENV['SECRETS_ACTIVE_KEY_ID'] ?? null;
		$key = base64_encode(hash('sha256', 'iikiti-external-plugin-api-test-key', true));
		$_ENV['SECRETS_ACTIVE_KEY_ID'] = $_SERVER['SECRETS_ACTIVE_KEY_ID'] = 'test-ext-k1';
		$_ENV['SECRETS_KEYRING'] = $_SERVER['SECRETS_KEYRING'] = json_encode(['test-ext-k1' => $key], JSON_THROW_ON_ERROR);
		$this->testSlug = 'ext-int-test-'.bin2hex(random_bytes(4));
	}

	protected function tearDown(): void
	{
		if (static::$booted) {
			$container = static::getContainer();
			/** @var EntityManagerInterface $em */
			$em = $container->get(EntityManagerInterface::class);
			/** @var ExternalPluginSourceRepository $repo */
			$repo = $container->get(ExternalPluginSourceRepository::class);
			$existing = $repo->findBySlug($this->testSlug);
			if ($existing instanceof ExternalPluginSource) {
				$em->remove($existing);
				$em->flush();
			}
			/** @var ExternalPluginCredentialStore $store */
			$store = $container->get(ExternalPluginCredentialStore::class);
			$store->delete($this->testSlug);
			$globalKey = $em->find(\iikiti\CMS\Entity\SecretSiteKey::class, 'global');
			if ($globalKey instanceof \iikiti\CMS\Entity\SecretSiteKey && 'test-ext-k1' === $globalKey->getWrappingKeyId()) {
				$em->remove($globalKey);
				$em->flush();
			}
		}

		if (null === $this->prevKeyring) {
			unset($_ENV['SECRETS_KEYRING'], $_SERVER['SECRETS_KEYRING']);
		} else {
			$_ENV['SECRETS_KEYRING'] = $_SERVER['SECRETS_KEYRING'] = $this->prevKeyring;
		}
		if (null === $this->prevActiveKeyId) {
			unset($_ENV['SECRETS_ACTIVE_KEY_ID'], $_SERVER['SECRETS_ACTIVE_KEY_ID']);
		} else {
			$_ENV['SECRETS_ACTIVE_KEY_ID'] = $_SERVER['SECRETS_ACTIVE_KEY_ID'] = $this->prevActiveKeyId;
		}

		parent::tearDown();
	}

	public function testExternalPluginSourcePersistenceAndQuery(): void
	{
		self::bootKernel();
		$container = static::getContainer();

		/** @var EntityManagerInterface $em */
		$em = $container->get(EntityManagerInterface::class);
		/** @var ExternalPluginSourceRepository $repo */
		$repo = $container->get(ExternalPluginSourceRepository::class);

		$source = new ExternalPluginSource(
			pluginSlug: $this->testSlug,
			provider: 'git',
			trackingMode: 'tag',
			warningVersion: ExternalPluginWarning::WARNING_VERSION,
			warningAcknowledgedBy: 1,
		);
		$source->setRepoUrl('https://github.com/acme/ext-int-test-plugin.git');
		$source->setGitHostType('github');
		$source->setVersionPolicy('exclude_major');
		$source->setInstalledRef('v1.2.0');
		$source->setInstalledCommitSha('1111111111111111111111111111111111111111');
		$em->persist($source);
		$em->flush();
		$em->clear();

		$reloaded = $repo->findBySlug($this->testSlug);
		self::assertInstanceOf(ExternalPluginSource::class, $reloaded);
		self::assertSame('git', $reloaded->getProvider());
		self::assertSame('tag', $reloaded->getTrackingMode());
		self::assertSame('exclude_major', $reloaded->getVersionPolicy());
		self::assertSame(ExternalPluginWarning::WARNING_VERSION, $reloaded->getWarningVersion());

		$slugs = array_map(
			static fn (ExternalPluginSource $row): string => $row->getPluginSlug(),
			$repo->findAllWithUpdateChecking(),
		);
		self::assertContains($this->testSlug, $slugs);
	}

	public function testCredentialStoreEncryptedRoundTrip(): void
	{
		self::bootKernel();
		/** @var ExternalPluginCredentialStore $store */
		$store = static::getContainer()->get(ExternalPluginCredentialStore::class);

		self::assertFalse($store->has($this->testSlug));
		$store->save($this->testSlug, new ExternalSourceCredentials(
			authType: ExternalAuthType::HttpsToken,
			token: 'ghp_super_secret_token_value',
			username: 'x-access-token',
		));
		self::assertTrue($store->has($this->testSlug));

		$loaded = $store->get($this->testSlug);
		self::assertNotNull($loaded);
		self::assertSame(ExternalAuthType::HttpsToken, $loaded->authType);
		self::assertSame('ghp_super_secret_token_value', $loaded->token);

		$store->delete($this->testSlug);
		self::assertFalse($store->has($this->testSlug));
		self::assertNull($store->get($this->testSlug));
	}

	public function testScheduledTaskProviderAndPipelineTriggerAreRegistered(): void
	{
		self::bootKernel();
		$container = static::getContainer();

		/** @var ExternalPluginUpdateCheckTaskProvider $task */
		$task = $container->get(ExternalPluginUpdateCheckTaskProvider::class);
		self::assertSame('external_plugin_update_check', $task->getKey());
		self::assertSame('global', $task->getScope());
		self::assertFalse($task->allowsOverlap());
		self::assertSame([], $task->validateOptions([]));
		$messages = iterator_to_array($task->createMessages([], null));
		self::assertCount(1, $messages);

		$warning = ExternalPluginWarning::toArray();
		self::assertSame(ExternalPluginWarning::WARNING_VERSION, $warning['version']);
		self::assertTrue($warning['requiresAcknowledgement']);

		/** @var CorePipelineTriggerProvider $triggerProvider */
		$triggerProvider = $container->get(CorePipelineTriggerProvider::class);
		$keys = array_map(static fn ($t): string => $t->key, $triggerProvider->getTriggers());
		self::assertContains('core.plugin.external_update_available', $keys);
	}
}
