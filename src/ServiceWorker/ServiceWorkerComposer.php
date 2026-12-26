<?php

declare(strict_types=1);

namespace iikiti\CMS\ServiceWorker;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Profiler\ProfilerTimer;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Composes the single root-scoped `/sw.js` from active plugin contributors.
 *
 * Returns a tri-state result:
 * - STATE_ACTIVE: one or more contributors supported the site.
 * - STATE_TOMBSTONE: positively determined that zero contributors supported the site.
 *   The tombstone deletes `iikiti-*` caches and only calls unregister() if no push
 *   subscription is present on the registration.
 * - STATE_ERROR: an exception occurred; controller responds 503 no-store so browsers
 *   retain their existing worker.
 */
final readonly class ServiceWorkerComposer
{
	/**
	 * @param iterable<ServiceWorkerScriptContributorInterface> $contributors
	 */
	public function __construct(
		#[AutowireIterator('iikiti.cms.service_worker_contributor')]
		private iterable $contributors = [],
		private ?LoggerInterface $logger = null,
		private ?ProfilerTimer $timer = null,
	) {
	}

	public function compose(Site $site): ServiceWorkerCompositionResult
	{
		$runner = function () use ($site): ServiceWorkerCompositionResult {
			try {
				$ordered = [];
				foreach ($this->contributors as $contributor) {
					if (!$contributor->supports($site)) {
						continue;
					}
					$ordered[] = $contributor;
				}

				if ([] === $ordered) {
					$tombstone = $this->tombstoneScript();

					return new ServiceWorkerCompositionResult(
						state: ServiceWorkerCompositionResult::STATE_TOMBSTONE,
						script: $tombstone,
						etag: '"'.hash('sha256', $tombstone).'"',
					);
				}

				usort($ordered, static function (ServiceWorkerScriptContributorInterface $a, ServiceWorkerScriptContributorInterface $b): int {
					$cmp = $a->getPriority() <=> $b->getPriority();

					return 0 !== $cmp ? $cmp : strcmp($a->getKey(), $b->getKey());
				});

				$fragments = [];
				$versionInputs = [];
				$needsFetchHandler = false;
				$activeCachePrefixes = [];

				foreach ($ordered as $contributor) {
					$fragment = $contributor->contribute($site);
					$key = $contributor->getKey();
					$fragments[] = ['key' => $key, 'script' => $fragment->script];
					$versionInputs[$key] = $fragment->versionInputs;
					if ($fragment->needsFetchHandler) {
						$needsFetchHandler = true;
					}
					foreach ($fragment->activeCachePrefixes as $prefix) {
						if (str_starts_with($prefix, 'iikiti-')) {
							$activeCachePrefixes[] = $prefix;
						}
					}
				}

				$activeCachePrefixes = array_values(array_unique($activeCachePrefixes));
				$script = $this->assembleScript($fragments, $versionInputs, $needsFetchHandler, $activeCachePrefixes);

				return new ServiceWorkerCompositionResult(
					state: ServiceWorkerCompositionResult::STATE_ACTIVE,
					script: $script,
					etag: '"'.hash('sha256', $script).'"',
				);
			} catch (\Throwable $e) {
				$this->logger?->error('Service worker composition failed.', [
					'siteId' => $site->getId(),
					'exception' => $e,
				]);

				return new ServiceWorkerCompositionResult(
					state: ServiceWorkerCompositionResult::STATE_ERROR,
					script: '',
					etag: '',
				);
			}
		};

		if (null !== $this->timer) {
			return $this->timer->measure('iikiti.service_worker.compose', $runner, 'service_worker');
		}

		return $runner();
	}

	/**
	 * @param list<array{key: string, script: string}> $fragments
	 * @param array<string, array<string, mixed>>      $versionInputs
	 * @param list<string>                             $activeCachePrefixes
	 */
	private function assembleScript(
		array $fragments,
		array $versionInputs,
		bool $needsFetchHandler,
		array $activeCachePrefixes,
	): string {
		$rawParts = [];
		foreach ($fragments as $entry) {
			$rawParts[] = $entry['key'].':'.$entry['script'];
		}
		$versionHash = hash('sha256', json_encode($versionInputs, JSON_THROW_ON_ERROR).'|'.implode("\n", $rawParts));
		$prefixesJson = json_encode($activeCachePrefixes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
		$versionJson = json_encode($versionHash, JSON_THROW_ON_ERROR);

		$chunks = [
			"'use strict';",
			'const IIKITI_SW_VERSION = '.$versionJson.';',
			'const IIKITI_ACTIVE_CACHE_PREFIXES = '.$prefixesJson.';',
			'',
			"self.addEventListener('install', function () {",
			"\tif (typeof self.skipWaiting === 'function') {",
			"\t\tself.skipWaiting();",
			"\t}",
			'});',
			'',
			"self.addEventListener('activate', function (event) {",
			"\tvar tasks = [];",
			"\tif (self.caches && typeof self.caches.keys === 'function') {",
			"\t\ttasks.push(self.caches.keys().then(function (names) {",
			"\t\t\treturn Promise.all(names.map(function (name) {",
			"\t\t\t\tif (!name.startsWith('iikiti-')) {",
			"\t\t\t\t\treturn Promise.resolve(false);",
			"\t\t\t\t}",
			"\t\t\t\tfor (var i = 0; i < IIKITI_ACTIVE_CACHE_PREFIXES.length; i++) {",
			"\t\t\t\t\tif (name.startsWith(IIKITI_ACTIVE_CACHE_PREFIXES[i])) {",
			"\t\t\t\t\t\treturn Promise.resolve(false);",
			"\t\t\t\t\t}",
			"\t\t\t\t}",
			"\t\t\t\treturn self.caches.delete(name);",
			"\t\t\t}));",
			"\t\t}));",
			"\t}",
		];

		if ($needsFetchHandler) {
			$chunks[] = "\tif (self.registration && self.registration.navigationPreload && typeof self.registration.navigationPreload.enable === 'function') {";
			$chunks[] = "\t\ttasks.push(self.registration.navigationPreload.enable().catch(function () {}));";
			$chunks[] = "\t}";
		}

		$chunks[] = "\tif (self.clients && typeof self.clients.claim === 'function') {";
		$chunks[] = "\t\ttasks.push(self.clients.claim());";
		$chunks[] = "\t}";
		$chunks[] = "\tevent.waitUntil(Promise.all(tasks));";
		$chunks[] = '});';
		$chunks[] = '';

		foreach ($fragments as $entry) {
			$safeKey = json_encode($entry['key'], JSON_THROW_ON_ERROR);
			$chunks[] = '// --- contributor: '.$entry['key'].' ---';
			$chunks[] = 'try {';
			$chunks[] = '(function () {';
			$chunks[] = $entry['script'];
			$chunks[] = '})();';
			$chunks[] = '} catch (err) {';
			$chunks[] = "\tif (typeof console !== 'undefined' && console.error) {";
			$chunks[] = "\t\tconsole.error('iikiti SW fragment init failed:', ".$safeKey.', err);';
			$chunks[] = "\t}";
			$chunks[] = '}';
			$chunks[] = '';
		}

		return implode("\n", $chunks);
	}

	private function tombstoneScript(): string
	{
		return <<<'JS'
			'use strict';

			self.addEventListener('install', function () {
				if (typeof self.skipWaiting === 'function') {
					self.skipWaiting();
				}
			});

			self.addEventListener('activate', function (event) {
				var tasks = [];
				if (self.caches && typeof self.caches.keys === 'function') {
					tasks.push(
						self.caches.keys().then(function (names) {
							return Promise.all(names.map(function (name) {
								if (name.startsWith('iikiti-')) {
									return self.caches.delete(name);
								}
								return Promise.resolve(false);
							}));
						})
					);
				}
				tasks.push(
					(function () {
						if (!self.registration || !self.registration.pushManager || typeof self.registration.pushManager.getSubscription !== 'function') {
							return self.registration && typeof self.registration.unregister === 'function' ? self.registration.unregister() : Promise.resolve(false);
						}
						return self.registration.pushManager.getSubscription().then(function (subscription) {
							if (subscription === null) {
								return self.registration.unregister();
							}
							return false;
						});
					})().catch(function () {})
				);
				if (self.clients && typeof self.clients.claim === 'function') {
					tasks.push(self.clients.claim());
				}
				event.waitUntil(Promise.all(tasks));
			});
			JS;
	}
}
