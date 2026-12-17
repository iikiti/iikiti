<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Listener;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Doctrine\QueryTelemetryRuntimeState;
use iikiti\Extension\Telemetry\Rollup\TelemetrySettingsManager;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;

/**
 * Activates QueryTelemetryRuntimeState per request/command/message when opted in.
 *
 * Uses lazy #[AutowireServiceClosure] for EntityManagerInterface so disabled or
 * consumer requests never instantiate Doctrine ORM eagerly.
 */
final class QueryTelemetryActivationListener
{
	private const string PLUGIN_SLUG = 'iikiti-telemetry';

	/** @var list<string>|null */
	private ?array $cachedDiscriminators = null;

	/**
	 * @param (\Closure(): EntityManagerInterface)|null $entityManagerProvider
	 */
	public function __construct(
		#[Autowire('%application_role%')]
		private readonly string $applicationRole,
		private readonly QueryTelemetryRuntimeState $state,
		private readonly TelemetryConfig $config,
		private readonly TelemetrySettingsManager $settingsManager,
		private readonly ?PluginActivationChecker $activationChecker = null,
		#[AutowireServiceClosure(EntityManagerInterface::class)]
		private readonly ?\Closure $entityManagerProvider = null,
	) {
	}

	#[AsEventListener(event: KernelEvents::REQUEST, priority: 4096)]
	public function onRequest(RequestEvent $event): void
	{
		if ($event->isMainRequest()) {
			$this->maybeActivate();
		}
	}

	#[AsEventListener(event: ConsoleEvents::COMMAND, priority: 4096)]
	public function onConsoleCommand(ConsoleCommandEvent $event): void
	{
		$this->maybeActivate();
	}

	#[AsEventListener(event: WorkerMessageReceivedEvent::class, priority: 4096)]
	public function onWorkerMessageReceived(WorkerMessageReceivedEvent $event): void
	{
		$this->maybeActivate();
	}

	private function maybeActivate(): void
	{
		if ('consumer' === $this->applicationRole) {
			$this->state->deactivate();

			return;
		}

		try {
			if (null !== $this->activationChecker && !$this->activationChecker->isActiveForApplication(self::PLUGIN_SLUG)) {
				$this->state->deactivate();

				return;
			}

			if (!$this->settingsManager->isQueryTelemetryEnabled()) {
				$this->state->deactivate();

				return;
			}
		} catch (\Throwable) {
			$this->state->deactivate();

			return;
		}

		$this->state->activate(
			$this->config->querySampleRate,
			$this->config->querySlowMs,
			$this->resolveKnownDiscriminators(),
		);
	}

	/** @return list<string> */
	private function resolveKnownDiscriminators(): array
	{
		if (null !== $this->cachedDiscriminators) {
			return $this->cachedDiscriminators;
		}

		if (null === $this->entityManagerProvider) {
			return [];
		}

		try {
			$em = ($this->entityManagerProvider)();
			$meta = $em->getClassMetadata(DbObject::class);
			$keys = array_keys($meta->discriminatorMap);
			$list = array_values(array_map(static fn (int|string $k): string => strtolower((string) $k), $keys));
			sort($list);

			return $this->cachedDiscriminators = $list;
		} catch (\Throwable) {
			// Do not permanently cache [] on transient metadata errors.
			return [];
		}
	}
}
