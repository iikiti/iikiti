<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\External;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Batch\BatchManager;
use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Entity\Plugin\ExternalPluginSource;
use iikiti\CMS\Plugin\Exception\PluginException;
use iikiti\CMS\Plugin\External\Archive\StagedArchiveManager;
use iikiti\CMS\Plugin\External\Batch\ExternalPluginUpdateAvailableEvent;
use iikiti\CMS\Plugin\External\Batch\ExternalPluginUpdateCheckHandler;
use iikiti\CMS\Plugin\External\ExternalPluginCredentialStore;
use iikiti\CMS\Plugin\External\ExternalPluginSourceProviderInterface;
use iikiti\CMS\Plugin\External\ExternalPluginSourceRegistry;
use iikiti\CMS\Plugin\External\ExternalPluginWarning;
use iikiti\CMS\Plugin\External\Model\ExternalAuthType;
use iikiti\CMS\Plugin\External\Model\ExternalSourceConfig;
use iikiti\CMS\Plugin\External\Model\ExternalSourceCredentials;
use iikiti\CMS\Plugin\External\Model\ExternalUpdateInfo;
use iikiti\CMS\Plugin\PluginManager;
use iikiti\CMS\Repository\Plugin\ExternalPluginSourceRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class ExternalPluginUpdateCheckHandlerTest extends TestCase
{
	public function testDeduplicatesEventsAndPreservesPriorUpdateOnScrubbedError(): void
	{
		$source = new ExternalPluginSource('acme-ext', 'fake', 'tag', ExternalPluginWarning::WARNING_VERSION);
		$source->setRepoUrl('https://github.com/acme/ext.git');
		$source->setAuthType('https_token');

		$repo = $this->createStub(ExternalPluginSourceRepository::class);
		$repo->method('findAllWithUpdateChecking')->willReturn([$source]);

		$step = 0;
		$provider = $this->createStub(ExternalPluginSourceProviderInterface::class);
		$provider->method('getKey')->willReturn('fake');
		$provider->method('supportsUpdateChecking')->willReturn(true);
		$provider->method('checkForUpdate')->willReturnCallback(function () use (&$step): ExternalUpdateInfo {
			++$step;
			if (3 === $step) {
				throw new PluginException('Remote failed with tok_secret_abc');
			}

			return new ExternalUpdateInfo(
				updateAvailable: true,
				availableVersion: '1.3.0',
				availableRef: 'v1.3.0',
				availableCommitSha: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
			);
		});

		$creds = new ExternalSourceCredentials(ExternalAuthType::HttpsToken, token: 'tok_secret_abc');
		$credStore = $this->createStub(ExternalPluginCredentialStore::class);
		$credStore->method('get')->willReturn($creds);
		$credStore->method('has')->willReturn(true);

		$pluginManager = $this->createStub(PluginManager::class);
		$pluginManager->method('getInstalled')->willReturn([]);

		$em = $this->createStub(EntityManagerInterface::class);
		$audit = $this->createStub(AuditRecorder::class);
		$dispatcher = new EventDispatcher();
		$events = [];
		$dispatcher->addListener(ExternalPluginUpdateAvailableEvent::class, function (ExternalPluginUpdateAvailableEvent $event) use (&$events): void {
			$events[] = $event;
		});

		$staged = new StagedArchiveManager(sys_get_temp_dir().'/iikiti-nonexistent-'.bin2hex(random_bytes(4)));
		$handler = new ExternalPluginUpdateCheckHandler(
			$repo,
			new ExternalPluginSourceRegistry([$provider]),
			$credStore,
			$pluginManager,
			$staged,
			$em,
			$dispatcher,
			$audit,
			allowExternalSources: true,
		);

		// First check discovers v1.3.0 -> event emitted.
		$handler->checkSingleSource($source, 'system');
		self::assertCount(1, $events);
		self::assertSame('1.3.0', $source->getLatestAvailableVersion());

		// Second check sees same v1.3.0 / SHA -> deduplicated (no second event).
		$handler->checkSingleSource($source, 'system');
		self::assertCount(1, $events);

		// Third check fails with secret -> scrubbed, prior update preserved.
		$handler->checkSingleSource($source, 'system');
		self::assertSame('1.3.0', $source->getLatestAvailableVersion());
		self::assertStringNotContainsString('tok_secret_abc', (string) $source->getLastCheckError());
		self::assertStringContainsString('[REDACTED]', (string) $source->getLastCheckError());
	}

	public function testKillSwitchSkipsRemoteCheck(): void
	{
		$provider = $this->createMock(ExternalPluginSourceProviderInterface::class);
		$provider->expects($this->never())->method('checkForUpdate');
		$provider->method('getKey')->willReturn('fake');

		$source = new ExternalPluginSource('acme-ext', 'fake', 'tag', ExternalPluginWarning::WARNING_VERSION);
		$repo = $this->createStub(ExternalPluginSourceRepository::class);
		$repo->method('findAllWithUpdateChecking')->willReturn([$source]);

		$handler = new ExternalPluginUpdateCheckHandler(
			$repo,
			new ExternalPluginSourceRegistry([$provider]),
			$this->createStub(ExternalPluginCredentialStore::class),
			$this->createStub(PluginManager::class),
			new StagedArchiveManager(sys_get_temp_dir().'/iikiti-nonexistent-'.bin2hex(random_bytes(4))),
			$this->createStub(EntityManagerInterface::class),
			new EventDispatcher(),
			$this->createStub(AuditRecorder::class),
			allowExternalSources: false,
		);

		self::assertSame([], $handler->checkAllSources('system'));
		$manager = new \ReflectionClass(BatchManager::class)->newInstanceWithoutConstructor();
		$handler->handle(
			new BatchMessage('k', ExternalPluginUpdateCheckHandler::TYPE, [], 'test', 'idem-test'),
			new BatchMessageContext('1', '1', 'idem-test', $manager),
		);
	}
}
