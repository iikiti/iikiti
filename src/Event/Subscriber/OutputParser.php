<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use iikiti\CMS\Filters\AbstractFilter;
use iikiti\CMS\Filters\HtmlFilter;
use iikiti\CMS\Filters\InlineCssFilter;
use iikiti\CMS\Filters\InlineJavaScriptFilter;
use iikiti\CMS\Filters\ResponseFilterInterface;
use iikiti\CMS\Profiler\ProfilerTimer;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Stopwatch\Stopwatch;

/**
 * Handles core DOM output filters (single-pass serialization) and custom
 * plugin output filters registered via {@see appendFilter()}.
 */
class OutputParser implements EventSubscriberInterface
{
	/** @var array<int,mixed> */
	protected static array $filters = [];

	/** @var list<ResponseFilterInterface> */
	private readonly array $responseFilters;

	/**
	 * @param iterable<ResponseFilterInterface> $responseFilters
	 */
	public function __construct(
		private readonly ?Stopwatch $stopwatch = null,
		private readonly ?InlineCssFilter $inlineCssFilter = null,
		private readonly ?InlineJavaScriptFilter $inlineJavaScriptFilter = null,
		#[AutowireIterator('iikiti.cms.response_filter')]
		iterable $responseFilters = [],
		private readonly ?ProfilerTimer $timer = null,
	) {
		$filters = [];
		foreach ($responseFilters as $filter) {
			$filters[] = $filter;
		}
		usort($filters, static fn (ResponseFilterInterface $left, ResponseFilterInterface $right): int => $right->getPriority() <=> $left->getPriority());
		$this->responseFilters = $filters;
	}

	/**
	 * Identifies subscribed events.
	 */
	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			'kernel.response' => 'onKernelResponse',
		];
	}

	/**
	 * Appends a custom output filter closure.
	 */
	public static function appendFilter(\Closure $filter): void
	{
		self::$filters[] = $filter;
	}

	/**
	 * Fired on kernel response. Runs the core DOM filters in a single deferred
	 * serialization pass, flushes once, then executes any custom filters.
	 */
	public function onKernelResponse(ResponseEvent $event): void
	{
		$request = $event->getRequest();
		$response = $event->getResponse();
		if (
			self::isProfilerRequest($request) ||
			$response->headers->has('X-Debug-Exception') ||
			$response->headers->has('X-Debug-Exception-File')
		) {
			return;
		}

		$request->attributes->set(AbstractFilter::DEFER_HTML_SAVE_ATTRIBUTE, true);
		try {
			HtmlFilter::filterHtml($event, $this->stopwatch);
			if (null !== $this->inlineCssFilter) {
				if (null !== $this->timer) {
					$this->timer->measure('iikiti.filter.inline_css', fn () => $this->inlineCssFilter->filter($event), 'iikiti.filter');
				} else {
					$this->inlineCssFilter->filter($event);
				}
			}
			if (null !== $this->inlineJavaScriptFilter) {
				if (null !== $this->timer) {
					$this->timer->measure('iikiti.filter.inline_js', fn () => $this->inlineJavaScriptFilter->filter($event), 'iikiti.filter');
				} else {
					$this->inlineJavaScriptFilter->filter($event);
				}
			}
			if ([] !== $this->responseFilters) {
				$runCustom = function () use ($event): void {
					foreach ($this->responseFilters as $responseFilter) {
						$responseFilter->filter($event);
					}
				};
				if (null !== $this->timer) {
					$this->timer->measure('iikiti.filter.custom_responses', $runCustom, 'iikiti.filter');
				} else {
					$runCustom();
				}
			}
		} finally {
			$request->attributes->remove(AbstractFilter::DEFER_HTML_SAVE_ATTRIBUTE);
			if (null !== $this->timer) {
				$this->timer->measure('iikiti.filter.flush_dom', static fn () => AbstractFilter::flushHtmlDocument($event), 'iikiti.filter');
			} else {
				AbstractFilter::flushHtmlDocument($event);
			}
		}

		foreach (static::$filters as $filter) {
			if (!$filter instanceof \Closure) {
				continue;
			}

			$filter($event);
		}
	}

	/**
	 * Skips Symfony Web Profiler and Web Debug Toolbar responses so CMS DOM
	 * and asset filters never mutate or parse diagnostic pages.
	 */
	private static function isProfilerRequest(Request $request): bool
	{
		$route = $request->attributes->get('_route');
		if (is_string($route) && (
			'_profiler' === $route ||
			str_starts_with($route, '_profiler_') ||
			'_wdt' === $route ||
			str_starts_with($route, '_wdt_')
		)) {
			return true;
		}

		$path = $request->getPathInfo();

		return '/_profiler' === $path ||
			str_starts_with($path, '/_profiler/') ||
			'/_wdt' === $path ||
			str_starts_with($path, '/_wdt/');
	}
}
