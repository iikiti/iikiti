<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Support\PhpUnit;

use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\Test\AfterLastTestMethodCalled;
use PHPUnit\Event\Test\AfterLastTestMethodCalledSubscriber;
use PHPUnit\Event\Test\AfterLastTestMethodFinished;
use PHPUnit\Event\Test\AfterLastTestMethodFinishedSubscriber;
use PHPUnit\Event\Test\BeforeFirstTestMethodCalled;
use PHPUnit\Event\Test\BeforeFirstTestMethodCalledSubscriber;
use PHPUnit\Event\Test\BeforeFirstTestMethodFinished;
use PHPUnit\Event\Test\BeforeFirstTestMethodFinishedSubscriber;
use PHPUnit\Event\Test\Finished as TestFinished;
use PHPUnit\Event\Test\FinishedSubscriber as TestFinishedSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Event\TestRunner\ExecutionFinished;
use PHPUnit\Event\TestRunner\ExecutionFinishedSubscriber;
use PHPUnit\Event\TestRunner\Finished as TestRunnerFinished;
use PHPUnit\Event\TestRunner\FinishedSubscriber as TestRunnerFinishedSubscriber;
use PHPUnit\Metadata\Group;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Reports tests and class-level hooks exceeding the configured duration budget.
 *
 * When SLOW_TEST_GUARD=fail is set (e.g. via `composer test:ci`), emits PHPUnit
 * test-runner warnings before execution finishes so `--fail-on-phpunit-warning`
 * exits non-zero.
 */
final class SlowTestGuardExtension implements Extension
{
	public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
	{
		$envThreshold = $_SERVER['SLOW_TEST_THRESHOLD_MS'] ?? $_ENV['SLOW_TEST_THRESHOLD_MS'] ?? getenv('SLOW_TEST_THRESHOLD_MS');
		$thresholdMs = is_numeric($envThreshold) ?
			(float) $envThreshold :
			($parameters->has('thresholdMs') ? (float) $parameters->get('thresholdMs') : 1000.0);
		$hookThresholdMs = $parameters->has('hookThresholdMs') ? (float) $parameters->get('hookThresholdMs') : $thresholdMs;

		$mode = $_SERVER['SLOW_TEST_GUARD'] ?? $_ENV['SLOW_TEST_GUARD'] ?? getenv('SLOW_TEST_GUARD');
		$failOnSlow = is_string($mode) && 'fail' === strtolower(trim($mode));

		$collector = new SlowTestCollector($thresholdMs, $hookThresholdMs);

		$facade->registerSubscribers(
			new class($collector) implements PreparationStartedSubscriber {
				public function __construct(private readonly SlowTestCollector $collector)
				{
				}

				public function notify(PreparationStarted $event): void
				{
					$this->collector->startTest($event->test()->id());
				}
			},
			new class($collector, $failOnSlow) implements TestFinishedSubscriber {
				public function __construct(
					private readonly SlowTestCollector $collector,
					private readonly bool $failOnSlow,
				) {
				}

				public function notify(TestFinished $event): void
				{
					$test = $event->test();
					$groups = [];
					if ($test instanceof TestMethod) {
						foreach ($test->metadata()->isGroup() as $metadata) {
							if ($metadata instanceof Group) {
								$groups[] = $metadata->groupName();
							}
						}
					}

					$this->collector->finishTest($test->id(), $groups, $this->failOnSlow);
				}
			},
			new class($collector) implements BeforeFirstTestMethodCalledSubscriber {
				public function __construct(private readonly SlowTestCollector $collector)
				{
				}

				public function notify(BeforeFirstTestMethodCalled $event): void
				{
					$this->collector->startBeforeClass($event->testClassName());
				}
			},
			new class($collector, $failOnSlow) implements BeforeFirstTestMethodFinishedSubscriber {
				public function __construct(
					private readonly SlowTestCollector $collector,
					private readonly bool $failOnSlow,
				) {
				}

				public function notify(BeforeFirstTestMethodFinished $event): void
				{
					$this->collector->finishBeforeClass($event->testClassName(), $this->failOnSlow);
				}
			},
			new class($collector) implements AfterLastTestMethodCalledSubscriber {
				public function __construct(private readonly SlowTestCollector $collector)
				{
				}

				public function notify(AfterLastTestMethodCalled $event): void
				{
					$this->collector->startAfterClass($event->testClassName());
				}
			},
			new class($collector, $failOnSlow) implements AfterLastTestMethodFinishedSubscriber {
				public function __construct(
					private readonly SlowTestCollector $collector,
					private readonly bool $failOnSlow,
				) {
				}

				public function notify(AfterLastTestMethodFinished $event): void
				{
					$this->collector->finishAfterClass($event->testClassName(), $this->failOnSlow);
				}
			},
			new class($collector) implements ExecutionFinishedSubscriber {
				public function __construct(private readonly SlowTestCollector $collector)
				{
				}

				public function notify(ExecutionFinished $event): void
				{
					foreach ($this->collector->drainPendingWarnings() as $message) {
						if ('' !== $message) {
							EventFacade::emitter()->testRunnerTriggeredPhpunitWarning($message);
						}
					}
				}
			},
			new class($collector) implements TestRunnerFinishedSubscriber {
				public function __construct(private readonly SlowTestCollector $collector)
				{
				}

				public function notify(TestRunnerFinished $event): void
				{
					$report = $this->collector->formatReport();
					if ('' !== $report) {
						fwrite(STDERR, PHP_EOL.$report);
					}
				}
			},
		);
	}
}
