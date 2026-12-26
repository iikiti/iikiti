<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\ServiceWorker;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\ServiceWorker\ServiceWorkerComposer;
use iikiti\CMS\ServiceWorker\ServiceWorkerCompositionResult;
use iikiti\CMS\ServiceWorker\ServiceWorkerFragment;
use iikiti\CMS\ServiceWorker\ServiceWorkerScriptContributorInterface;
use PHPUnit\Framework\TestCase;

final class ServiceWorkerComposerTest extends TestCase
{
	public function testReturnsTombstoneThatChecksPushSubscriptionBeforeUnregistering(): void
	{
		$composer = new ServiceWorkerComposer([]);
		$result = $composer->compose($this->createSite(1));

		self::assertSame(ServiceWorkerCompositionResult::STATE_TOMBSTONE, $result->state);
		self::assertStringContainsString('iikiti-', $result->script);
		self::assertStringContainsString('pushManager.getSubscription()', $result->script);
		self::assertStringContainsString('self.registration.unregister()', $result->script);
		self::assertNotEmpty($result->etag);
	}

	public function testComposesOrderedFragmentsWithTryCatchIsolationAndVersionHash(): void
	{
		$high = $this->contributor('second', 20, true, new ServiceWorkerFragment(script: 'self.__SECOND__ = true;', versionInputs: ['v' => 2]));
		$low = $this->contributor('first', 10, true, new ServiceWorkerFragment(script: 'self.__FIRST__ = true;', versionInputs: ['v' => 1]));
		$skipped = $this->contributor('off', 5, false, new ServiceWorkerFragment(script: 'self.__OFF__ = true;'));

		$composer = new ServiceWorkerComposer([$high, $low, $skipped]);
		$result = $composer->compose($this->createSite(1));

		self::assertSame(ServiceWorkerCompositionResult::STATE_ACTIVE, $result->state);
		self::assertStringContainsString('const IIKITI_SW_VERSION = "', $result->script);
		self::assertStringContainsString('skipWaiting()', $result->script);
		self::assertStringContainsString('clients.claim()', $result->script);
		self::assertStringContainsString('try {', $result->script);
		self::assertStringNotContainsString('self.__OFF__', $result->script);
		self::assertStringNotContainsString('navigationPreload', $result->script);

		$posFirst = strpos($result->script, 'self.__FIRST__ = true;');
		$posSecond = strpos($result->script, 'self.__SECOND__ = true;');
		self::assertNotFalse($posFirst);
		self::assertNotFalse($posSecond);
		self::assertLessThan($posSecond, $posFirst);
	}

	public function testEnablesNavigationPreloadOnlyWhenFragmentNeedsFetchHandler(): void
	{
		$pwa = $this->contributor('pwa', 50, true, new ServiceWorkerFragment(
			script: 'self.__PWA__ = true;',
			versionInputs: ['cacheVersion' => 3],
			needsFetchHandler: true,
			activeCachePrefixes: ['iikiti-pwa-1-v3'],
		));

		$composer = new ServiceWorkerComposer([$pwa]);
		$result = $composer->compose($this->createSite(1));

		self::assertSame(ServiceWorkerCompositionResult::STATE_ACTIVE, $result->state);
		self::assertStringContainsString('navigationPreload', $result->script);
		self::assertStringContainsString('iikiti-pwa-1-v3', $result->script);
	}

	public function testReturnsErrorStateWhenContributorThrows(): void
	{
		$broken = new class implements ServiceWorkerScriptContributorInterface {
			public function getKey(): string
			{
				return 'broken';
			}

			public function getPriority(): int
			{
				return 10;
			}

			public function supports(Site $site): bool
			{
				throw new \RuntimeException('DB exploded');
			}

			public function contribute(Site $site): ServiceWorkerFragment
			{
				return new ServiceWorkerFragment('');
			}
		};

		$composer = new ServiceWorkerComposer([$broken]);
		$result = $composer->compose($this->createSite(1));

		self::assertSame(ServiceWorkerCompositionResult::STATE_ERROR, $result->state);
	}

	public function testVersionChangesWhenVersionInputsChange(): void
	{
		$s1 = new ServiceWorkerComposer([$this->contributor('a', 10, true, new ServiceWorkerFragment('x();', ['v' => 1]))]);
		$s2 = new ServiceWorkerComposer([$this->contributor('a', 10, true, new ServiceWorkerFragment('x();', ['v' => 2]))]);

		$r1 = $s1->compose($this->createSite(1));
		$r2 = $s2->compose($this->createSite(1));

		self::assertNotSame($r1->etag, $r2->etag);
	}

	private function contributor(
		string $key,
		int $priority,
		bool $supports,
		ServiceWorkerFragment $fragment,
	): ServiceWorkerScriptContributorInterface {
		return new readonly class($key, $priority, $supports, $fragment) implements ServiceWorkerScriptContributorInterface {
			public function __construct(
				private string $key,
				private int $priority,
				private bool $supports,
				private ServiceWorkerFragment $fragment,
			) {
			}

			public function getKey(): string
			{
				return $this->key;
			}

			public function getPriority(): int
			{
				return $this->priority;
			}

			public function supports(Site $site): bool
			{
				return $this->supports;
			}

			public function contribute(Site $site): ServiceWorkerFragment
			{
				return $this->fragment;
			}
		};
	}

	private function createSite(int $id): Site
	{
		$site = new Site();
		new \ReflectionProperty(DbObject::class, 'id')->setValue($site, (string) $id);

		return $site;
	}
}
