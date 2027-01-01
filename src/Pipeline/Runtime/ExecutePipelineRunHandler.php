<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Runtime;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Pipeline\PipelineRun;
use iikiti\CMS\Entity\Pipeline\PipelineRunStep;
use iikiti\CMS\Pipeline\Compiler\PipelineGraphCompiler;
use iikiti\CMS\Pipeline\Message\ExecutePipelineRunMessage;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineNode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Registry\PipelineActionRegistry;
use iikiti\CMS\Pipeline\Security\PipelinePayloadRedactor;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[AsMessageHandler]
final readonly class ExecutePipelineRunHandler
{
	private const MAX_NODE_EXECUTIONS_PER_RUN = 1000;

	/** @var list<int> Exponential backoff delays in milliseconds */
	private const RETRY_DELAYS_MS = [60_000, 300_000, 600_000];

	public function __construct(
		private EntityManagerInterface $entityManager,
		private PipelineGraphCompiler $compiler,
		private PipelineActionRegistry $actionRegistry,
		private PipelinePayloadRedactor $redactor,
		private PublishedContentContext $publishedContentContext,
		private ?MessageBusInterface $messageBus = null,
		private ?AsyncPipelineDispatcher $dispatcher = null,
	) {
	}

	public function __invoke(ExecutePipelineRunMessage $message): void
	{
		$run = $this->entityManager->find(PipelineRun::class, $message->runId);
		if (null === $run) {
			return;
		}

		// Guard against duplicate Messenger delivery of already-terminal runs
		if (in_array($run->getStatus(), [PipelineRun::STATUS_COMPLETED, PipelineRun::STATUS_CANCELLED], true)) {
			return;
		}

		$pushedSite = false;
		if ($message->siteId > 0) {
			$site = $this->entityManager->find(Site::class, $message->siteId);
			if (null === $site) {
				// Fail closed if target site no longer exists
				$run->markFailed(sprintf('Site #%d not found; aborting run.', $message->siteId), 0);
				$this->entityManager->flush();

				return;
			}
			SiteRegistry::pushSite($site);
			$pushedSite = true;
		}

		try {
			$this->publishedContentContext->runLiveOnly(function () use ($run, $message): void {
				$this->executeRun($run, $message);
			});
		} finally {
			if ($pushedSite) {
				SiteRegistry::popSite();
			}
		}
	}

	private function executeRun(PipelineRun $run, ExecutePipelineRunMessage $message): void
	{
		$startMs = (int) round(microtime(true) * 1000);
		$run->markRunning();
		$this->entityManager->flush();

		$graph = PipelineGraph::fromArray($run->getPipelineVersion()->getGraphJson());
		$mode = PipelineExecutionMode::from($run->getExecutionMode());
		$compiled = $this->compiler->compile($graph, $mode);

		if (!$compiled->valid) {
			$this->failRun($run, $message, 'Compiled graph is invalid.', $startMs, retryable: false);

			return;
		}

		$nodesById = $graph->nodesById();
		$outputsByNode = $message->seedOutputs;
		$activeNodes = [];
		$executions = 0;

		foreach ($graph->nodes as $node) {
			if (PipelineNodeKind::TRIGGER === $node->kind && $node->key === $run->getTriggerKey()) {
				$outputsByNode[$node->id] = $message->triggerPayload;
				$activeNodes[$node->id] = true;
			}
		}

		$skipUntilCombine = [];
		foreach ($compiled->topologicalOrder as $idx => $nodeId) {
			if (isset($skipUntilCombine[$nodeId])) {
				continue;
			}
			$node = $nodesById[$nodeId];
			if (PipelineNodeKind::TRIGGER === $node->kind) {
				continue;
			}

			[$reachable, $inputs] = $this->collectInputs($graph, $nodeId, $activeNodes, $outputsByNode);
			if (!$reachable) {
				continue;
			}

			if (++$executions > self::MAX_NODE_EXECUTIONS_PER_RUN) {
				$this->failRun($run, $message, 'Exceeded maximum node execution budget per run.', $startMs, retryable: false);

				return;
			}

			$sensitiveInputs = $this->getSensitiveSocketNames($node, 'input');
			$sensitiveOutputs = $this->getSensitiveSocketNames($node, 'output');

			$stepStart = (int) round(microtime(true) * 1000);
			$step = new PipelineRunStep(
				run: $run,
				nodeId: $node->id,
				nodeKey: $node->key,
				nodeKind: $node->kind->value,
				attempt: $run->getRetryCount() + 1,
				inputSummaryJson: $this->redactor->redact($inputs, $sensitiveInputs),
			);
			$this->entityManager->persist($step);

			$handler = $this->actionRegistry->getHandler($node->key);
			if (null === $handler) {
				$step->markFailed(sprintf('No handler for "%s".', $node->key), max(0, (int) round(microtime(true) * 1000) - $stepStart));
				$this->failRun($run, $message, sprintf('No handler registered for "%s".', $node->key), $startMs, retryable: false);

				return;
			}

			try {
				$metadata = [
					'recursionDepth' => $message->recursionDepth,
					'pipeline_run_id' => $run->getId(),
					'triggerKey' => $run->getTriggerKey(),
				];
				$ctx = new PipelineNodeContext($message->siteId, $node->id, $node->key, $mode, $inputs, $node->config, $metadata);
				$result = $handler->execute($ctx);
			} catch (\Throwable $e) {
				$step->markFailed($e->getMessage(), max(0, (int) round(microtime(true) * 1000) - $stepStart));
				if ($this->shouldCatchNodeError($graph, $node)) {
					$outputsByNode[$node->id] = ['on_error' => ['errorCode' => 'exception', 'errorMessage' => $e->getMessage()]];
					$activeNodes[$node->id] = true;
					continue;
				}
				$this->failRun($run, $message, $e->getMessage(), $startMs, retryable: true);

				return;
			}

			$stepDuration = max(0, (int) round(microtime(true) * 1000) - $stepStart);

			if (PipelineNodeResult::STATUS_THROW_ERROR === $result->status) {
				$errMsg = sprintf('[%s] %s', $result->errorCode ?? 'error', $result->errorMessage ?? 'Pipeline node threw an error.');
				$step->markFailed($errMsg, $stepDuration);
				if ($this->shouldCatchNodeError($graph, $node)) {
					$outputsByNode[$node->id] = ['on_error' => ['errorCode' => $result->errorCode ?? 'error', 'errorMessage' => $result->errorMessage ?? $errMsg]];
					$activeNodes[$node->id] = true;
					continue;
				}
				$this->failRun($run, $message, $errMsg, $startMs, retryable: false);

				return;
			}

			if (PipelineNodeResult::STATUS_STOP_SILENTLY === $result->status) {
				$step->markCompleted(['stopped_silently' => true], $stepDuration);
				$run->markCompleted(max(0, (int) round(microtime(true) * 1000) - $startMs));
				$this->entityManager->flush();

				return;
			}

			// Real bounded per-item fan-out for core.flow.split -> downstream -> core.flow.combine
			if ('core.flow.split' === $node->key && is_array($result->outputs['items'] ?? null)) {
				$items = array_values($result->outputs['items']);
				$step->markCompleted($this->redactor->redact($result->outputs, $sensitiveOutputs), $stepDuration);
				$activeNodes[$node->id] = true;

				// Collect downstream nodes between split and combine
				$scopeNodes = [];
				$combineNodeId = null;
				for ($j = $idx + 1, $len = count($compiled->topologicalOrder); $j < $len; ++$j) {
					$candId = $compiled->topologicalOrder[$j];
					$candNode = $nodesById[$candId];
					if ('core.flow.combine' === $candNode->key) {
						$combineNodeId = $candId;
						break;
					}
					$scopeNodes[] = $candId;
					$skipUntilCombine[$candId] = true;
				}

				$collected = [];
				foreach ($items as $itemIdx => $itemVal) {
					$iterOutputs = $outputsByNode;
					$iterActive = $activeNodes;
					$iterOutputs[$node->id] = ['item' => $itemVal, 'index' => $itemIdx, 'total' => count($items), 'items' => $items];
					$lastVal = $itemVal;

					foreach ($scopeNodes as $sId) {
						$sNode = $nodesById[$sId];
						[$sReach, $sInputs] = $this->collectInputs($graph, $sId, $iterActive, $iterOutputs);
						if (!$sReach) {
							continue;
						}
						if (++$executions > self::MAX_NODE_EXECUTIONS_PER_RUN) {
							$this->failRun($run, $message, 'Exceeded maximum node execution budget per run.', $startMs, retryable: false);

							return;
						}
						$sHandler = $this->actionRegistry->getHandler($sNode->key);
						if (null === $sHandler) {
							continue;
						}
						$sRes = $sHandler->execute(new PipelineNodeContext($message->siteId, $sNode->id, $sNode->key, $mode, $sInputs, $sNode->config));
						if (PipelineNodeResult::STATUS_THROW_ERROR === $sRes->status) {
							$this->failRun($run, $message, $sRes->errorMessage ?? 'Split item failed.', $startMs, retryable: false);

							return;
						}
						if (PipelineNodeResult::STATUS_STOP_SILENTLY === $sRes->status) {
							continue 2;
						}
						$iterOutputs[$sId] = $sRes->outputs;
						$iterActive[$sId] = true;
						$lastVal = $sRes->outputs['result'] ?? $sRes->outputs['out'] ?? $sRes->outputs;
					}
					$collected[] = $lastVal;
				}

				$outputsByNode[$node->id] = ['items' => $collected, 'total' => count($collected)];
				if (null !== $combineNodeId) {
					foreach ($scopeNodes as $sId) {
						$outputsByNode[$sId] = ['result' => $collected, 'out' => $collected, 'items' => $collected];
						$activeNodes[$sId] = true;
					}
				}
				continue;
			}

			$outputs = $result->outputs;
			if (null !== $result->activeBranches) {
				$outputs['__active_branches'] = $result->activeBranches;
			}
			$outputsByNode[$node->id] = $outputs;
			$activeNodes[$node->id] = true;
			$step->markCompleted($this->redactor->redact($result->outputs, $sensitiveOutputs), $stepDuration);
		}

		$run->markCompleted(max(0, (int) round(microtime(true) * 1000) - $startMs));
		$this->entityManager->flush();
	}

	/**
	 * @param array<string, bool>                 $activeNodes
	 * @param array<string, array<string, mixed>> $outputsByNode
	 *
	 * @return array{0: bool, 1: array<string, mixed>}
	 */
	private function collectInputs(PipelineGraph $graph, string $nodeId, array $activeNodes, array $outputsByNode): array
	{
		$incoming = $graph->incomingEdges($nodeId);
		if ([] === $incoming) {
			return [false, []];
		}

		$reachable = false;
		$inputs = [];
		$socketCounts = [];

		foreach ($incoming as $edge) {
			if (!isset($activeNodes[$edge->sourceNodeId])) {
				continue;
			}
			$srcOutputs = $outputsByNode[$edge->sourceNodeId] ?? [];
			if (isset($srcOutputs['__active_branches']) && is_array($srcOutputs['__active_branches'])) {
				if (!in_array($edge->sourceSocket, $srcOutputs['__active_branches'], true)) {
					continue;
				}
			}
			$reachable = true;
			if (array_key_exists($edge->sourceSocket, $srcOutputs)) {
				$target = $edge->targetSocket;
				$socketCounts[$target] = ($socketCounts[$target] ?? 0) + 1;
				if (1 === $socketCounts[$target]) {
					$inputs[$target] = $srcOutputs[$edge->sourceSocket];
				} elseif (2 === $socketCounts[$target]) {
					$inputs[$target] = [$inputs[$target], $srcOutputs[$edge->sourceSocket]];
				} else {
					$inputs[$target][] = $srcOutputs[$edge->sourceSocket];
				}
			}
		}

		return [$reachable, $inputs];
	}

	/** @return list<string> */
	private function getSensitiveSocketNames(PipelineNode $node, string $direction): array
	{
		$descriptor = $this->actionRegistry->get($node->key);
		if (null === $descriptor) {
			return [];
		}

		$sockets = 'input' === $direction ? $descriptor->inputSockets : $descriptor->outputSockets;
		$names = [];
		foreach ($sockets as $s) {
			if ($s->sensitive) {
				$names[] = $s->name;
			}
		}

		return $names;
	}

	private function shouldCatchNodeError(PipelineGraph $graph, \iikiti\CMS\Pipeline\Model\PipelineNode $node): bool
	{
		if ((bool) ($node->config['continueOnError'] ?? false)) {
			return true;
		}
		foreach ($graph->edges as $edge) {
			if ($edge->sourceNodeId === $node->id && 'on_error' === $edge->sourceSocket) {
				return true;
			}
		}

		return false;
	}

	private function failRun(PipelineRun $run, ExecutePipelineRunMessage $message, string $error, int $startMs, bool $retryable): void
	{
		$attemptIdx = $run->getRetryCount();
		if ($retryable && null !== $this->messageBus && isset(self::RETRY_DELAYS_MS[$attemptIdx])) {
			$run->incrementRetryCount();
			$this->entityManager->flush();
			$this->messageBus->dispatch($message, [new DelayStamp(self::RETRY_DELAYS_MS[$attemptIdx])]);

			return;
		}

		$run->markFailed($error, max(0, (int) round(microtime(true) * 1000) - $startMs));
		$this->entityManager->flush();

		$this->dispatcher?->dispatch(
			siteId: $message->siteId,
			triggerKey: 'core.pipeline.failed',
			triggerPayload: [
				'error' => [
					'runUuid' => $run->getRunUuid(),
					'pipelineId' => $run->getPipeline()->getId(),
					'message' => $error,
				],
			],
			correlationId: $run->getCorrelationId(),
			recursionDepth: $message->recursionDepth,
		);
	}
}
