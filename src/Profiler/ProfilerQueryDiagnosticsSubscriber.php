<?php

declare(strict_types=1);

namespace iikiti\CMS\Profiler;

use iikiti\CMS\Kernel;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\ProfilerListener;
use Symfony\Component\HttpKernel\EventListener\SessionListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpKernel\Profiler\Profiler;
use Symfony\Component\Stopwatch\Stopwatch;

/** Adds query and timing snapshots only to authenticated development proxy responses. */
final readonly class ProfilerQueryDiagnosticsSubscriber
{
	public function __construct(
		private DebugDataHolder $debugDataHolder,
		private ProfilerQueryDiagnostics $diagnostics,
		private Profiler $profiler,
		private ?ProfilerTimer $timer = null,
		private ?Stopwatch $stopwatch = null,
		private ?KernelInterface $kernel = null,
	) {
	}

	#[AsEventListener(event: KernelEvents::RESPONSE, after: SessionListener::class, before: ProfilerListener::class)]
	public function onKernelResponse(ResponseEvent $event): void
	{
		$request = $event->getRequest();
		$response = $event->getResponse();
		if (!$response instanceof JsonResponse ||
			!$this->profiler->isEnabled() ||
			!$this->diagnostics->isTrustedRequest($request)) {
			return;
		}

		try {
			$data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
			if (!is_array($data)) {
				return;
			}
			$context = $request->attributes->get(ProfilerQueryDiagnostics::RENDER_CONTEXT_ATTRIBUTE);
			$timings = $this->collectTimings();
			$data[ProfilerQueryDiagnostics::QUERY_DATA_KEY] = $this->diagnostics->snapshot(
				$this->debugDataHolder->getData(),
				is_string($context) ? $context : null,
				$timings,
			);
			$response->setData($data);
		} catch (\Throwable) {
			// Profiling must never change the API response or page-render result.
		}
	}

	/**
	 * @return list<array{name:string,category:string,duration_ms:float}>
	 */
	private function collectTimings(): array
	{
		$timings = [];
		if ($this->kernel instanceof Kernel) {
			$boot = $this->kernel->getPluginBootMetrics();
			$timings[] = [
				'name' => 'iikiti.kernel.plugin_boot',
				'category' => 'iikiti.boot',
				'duration_ms' => $boot['duration_ms'],
			];
		}
		if (null !== $this->stopwatch) {
			try {
				$controllerEvent = $this->stopwatch->getEvent('controller');
				$timings[] = [
					'name' => 'controller',
					'category' => 'section',
					'duration_ms' => round((float) $controllerEvent->getDuration(), 3),
				];
			} catch (\LogicException) {
				// Controller event may not have been recorded on this request.
			}
		}
		if (null !== $this->timer) {
			foreach ($this->timer->getRecordedTimings() as $entry) {
				$timings[] = $entry;
			}
		}

		return $timings;
	}
}
