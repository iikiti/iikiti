<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Profiler;

use iikiti\CMS\Profiler\AsyncResponseDataCollector;
use iikiti\CMS\Profiler\ProfilerQueryDiagnostics;
use iikiti\CMS\Profiler\ProfilerTimer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Stopwatch\Stopwatch;

final class ProfilerTimerTest extends TestCase
{
	public function testNullStopwatchExecutesDirectlyWithoutOverhead(): void
	{
		$timer = new ProfilerTimer(null);
		self::assertFalse($timer->isEnabled());

		$expected = uniqid('ok_', true);
		$result = $timer->measure('iikiti.test.noop', static fn (): string => $expected, 'test');
		self::assertSame($expected, $result);
		self::assertSame([], $timer->getRecordedTimings());
	}

	public function testRecordsSpanAndHandlesReentrantCallsSafely(): void
	{
		$stopwatch = new Stopwatch();
		$timer = new ProfilerTimer($stopwatch);
		self::assertTrue($timer->isEnabled());

		$expected = uniqid('nested_', true);
		$result = $timer->measure('iikiti.test.outer', static function () use ($timer, $expected): string {
			return $timer->measure('iikiti.test.outer', static fn (): string => $expected, 'iikiti.render');
		}, 'iikiti.render');

		self::assertSame($expected, $result);
		self::assertFalse($stopwatch->isStarted('iikiti.test.outer'));
		$timings = $timer->getRecordedTimings();
		self::assertCount(1, $timings);
		self::assertSame('iikiti.test.outer', $timings[0]['name']);
		self::assertSame('iikiti.render', $timings[0]['category']);
		self::assertGreaterThanOrEqual(0.0, $timings[0]['duration_ms']);

		$timer->reset();
		self::assertSame([], $timer->getRecordedTimings());
	}

	public function testStopsSpanCleanlyWhenCallbackThrows(): void
	{
		$stopwatch = new Stopwatch();
		$timer = new ProfilerTimer($stopwatch);

		$caughtMessage = null;
		try {
			$timer->measure('iikiti.test.throw', static function (): void {
				throw new \RuntimeException('boom');
			}, 'iikiti.render');
		} catch (\RuntimeException $e) {
			$caughtMessage = $e->getMessage();
		}

		self::assertSame('boom', $caughtMessage);

		self::assertFalse($stopwatch->isStarted('iikiti.test.throw'));
		self::assertCount(1, $timer->getRecordedTimings());
	}

	public function testProfilerQueryDiagnosticsAndAsyncCollectorBoundRemoteTimings(): void
	{
		$diagnostics = new ProfilerQueryDiagnostics('secret');
		$snapshot = $diagnostics->snapshot([], 'Page "/"', [
			['name' => 'iikiti.render.prepare_state', 'category' => 'iikiti.render', 'duration_ms' => 2.5],
			['name' => 'bad', 'category' => 'x', 'duration_ms' => -5.0],
		]);

		self::assertCount(1, $snapshot['timings']);
		self::assertSame('iikiti.render.prepare_state', $snapshot['timings'][0]['name']);

		$collector = new AsyncResponseDataCollector();
		$collector->recordRemoteTimings('/api/public/render/home/manifest', 'Page "/"', $snapshot['timings']);
		$remote = $collector->getRemoteTimings();
		self::assertCount(1, $remote);
		self::assertSame('/api/public/render/home/manifest', $remote[0]['path']);
		self::assertCount(1, $remote[0]['timings']);
	}
}
