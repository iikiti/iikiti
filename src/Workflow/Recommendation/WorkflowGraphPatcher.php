<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Recommendation;

use iikiti\CMS\Authentication\Mfa\MfaProofWorkflowPolicy;
use iikiti\CMS\Workflow\Action\WorkflowTransitionActionRegistry;
use iikiti\CMS\Workflow\Graph\WorkflowGraph;
use iikiti\CMS\Workflow\Graph\WorkflowGraphCompiler;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyRegistry;

/**
 * Applies bounded, declarative, non-executable graph patch operations to a
 * workflow document and validates the resulting graph through {@see WorkflowGraphCompiler}
 * and Symfony's WorkflowValidator.
 */
final readonly class WorkflowGraphPatcher
{
	public function __construct(
		private WorkflowGraphCompiler $compiler,
		private WorkflowPolicyRegistry $policies,
		private WorkflowTransitionActionRegistry $actions,
	) {
	}

	/**
	 * @param array<string,mixed>       $graphDocument
	 * @param list<array<string,mixed>> $operations
	 *
	 * @return array{graph:array<string,mixed>, diff:list<array<string,mixed>>}
	 */
	public function previewPatch(array $graphDocument, array $operations): array
	{
		$policyKey = $graphDocument['metadata']['policyKey'] ?? null;
		if (MfaProofWorkflowPolicy::KEY === $policyKey) {
			throw new \InvalidArgumentException('MFA authentication workflows cannot be modified by plugin recommendations.');
		}
		$isContentPublishing = true === ($graphDocument['metadata']['contentPublishing'] ?? false);

		$doc = $graphDocument;
		$diff = [];

		foreach ($operations as $op) {
			$type = $op['type'] ?? null;
			if (!is_string($type)) {
				throw new \InvalidArgumentException('Recommendation operation type is required.');
			}

			match ($type) {
				'add_place' => $this->applyAddPlace($doc, $op, $diff),
				'add_transition' => $this->applyAddTransition($doc, $op, $isContentPublishing, $diff),
				'update_transition_guards' => $this->applyUpdateGuards($doc, $op, $isContentPublishing, $diff),
				'update_transition_action' => $this->applyUpdateAction($doc, $op, $diff),
				'insert_place_before' => $this->applyInsertPlaceBefore($doc, $op, $isContentPublishing, $diff),
				'insert_place_after' => $this->applyInsertPlaceAfter($doc, $op, $isContentPublishing, $diff),
				'recommend_policy_default' => $diff[] = ['type' => 'recommend_policy_default', 'objectType' => $op['objectType'] ?? '*', 'workflowKey' => $op['workflowKey'] ?? null],
				default => throw new \InvalidArgumentException(sprintf('Unsupported recommendation operation "%s".', $type)),
			};
		}

		// Compile and validate with Symfony WorkflowValidator.
		$compiled = $this->compiler->compile($doc);
		$compiled->toValidatedDefinition('recommendation_preview');

		return [
			'graph' => $compiled->toDocument(),
			'diff' => $diff,
		];
	}

	/**
	 * @param array<string,mixed>       $doc
	 * @param array<string,mixed>       $op
	 * @param list<array<string,mixed>> $diff
	 */
	private function applyAddPlace(array &$doc, array $op, array &$diff): void
	{
		$place = $op['place'] ?? null;
		if (!is_array($place) || !is_string($place['id'] ?? null)) {
			throw new \InvalidArgumentException('add_place requires a place object with an id.');
		}
		foreach ($doc['places'] as $existing) {
			$existingId = is_array($existing) ? ($existing['id'] ?? null) : $existing;
			if ($existingId === $place['id']) {
				throw new \InvalidArgumentException(sprintf('Place "%s" already exists.', $place['id']));
			}
		}
		$doc['places'][] = $place;
		$diff[] = ['type' => 'add_place', 'placeId' => $place['id'], 'metadata' => $place['metadata'] ?? []];
	}

	/**
	 * @param array<string,mixed>       $doc
	 * @param array<string,mixed>       $op
	 * @param list<array<string,mixed>> $diff
	 */
	private function applyAddTransition(array &$doc, array $op, bool $isContentPublishing, array &$diff): void
	{
		$transition = $op['transition'] ?? null;
		if (!is_array($transition) || !is_string($transition['name'] ?? null)) {
			throw new \InvalidArgumentException('add_transition requires a transition object with a name.');
		}
		$meta = is_array($transition['metadata'] ?? null) ? $transition['metadata'] : [];
		if ($isContentPublishing && true === ($meta['automatic'] ?? false)) {
			throw new \InvalidArgumentException('Content publishing recommendations cannot add automatic transitions.');
		}
		$this->assertRegisteredActionAndGuards($meta);

		$doc['transitions'][] = $transition;
		$diff[] = [
			'type' => 'add_transition',
			'name' => $transition['name'],
			'from' => $transition['from'] ?? [],
			'to' => $transition['to'] ?? [],
			'guardKeys' => $meta['guardKeys'] ?? [],
			'actionKey' => $meta['actionKey'] ?? null,
			'automatic' => $meta['automatic'] ?? false,
		];
	}

	/**
	 * @param array<string,mixed>       $doc
	 * @param array<string,mixed>       $op
	 * @param list<array<string,mixed>> $diff
	 */
	private function applyUpdateGuards(array &$doc, array $op, bool $isContentPublishing, array &$diff): void
	{
		$name = $op['transitionName'] ?? null;
		$add = is_array($op['addGuardKeys'] ?? null) ? $op['addGuardKeys'] : [];
		$remove = is_array($op['removeGuardKeys'] ?? null) ? $op['removeGuardKeys'] : [];

		foreach ($remove as $guardKey) {
			if ($isContentPublishing && is_string($guardKey) && str_starts_with($guardKey, 'core.content_publishing.')) {
				throw new \InvalidArgumentException(sprintf('Cannot strip core content publishing guard "%s".', $guardKey));
			}
		}

		foreach ($doc['transitions'] as &$transition) {
			if (($transition['name'] ?? null) !== $name) {
				continue;
			}
			$meta = is_array($transition['metadata'] ?? null) ? $transition['metadata'] : [];
			$guards = is_array($meta['guardKeys'] ?? null) ? $meta['guardKeys'] : [];
			$guards = array_values(array_diff($guards, $remove));
			foreach ($add as $g) {
				if (is_string($g) && !in_array($g, $guards, true)) {
					$guards[] = $g;
				}
			}
			$meta['guardKeys'] = $guards;
			$this->assertRegisteredActionAndGuards($meta);
			$transition['metadata'] = $meta;
			$diff[] = ['type' => 'update_transition_guards', 'transitionName' => $name, 'added' => $add, 'removed' => $remove];

			return;
		}

		throw new \InvalidArgumentException(sprintf('Transition "%s" not found.', is_scalar($name) ? (string) $name : ''));
	}

	/**
	 * @param array<string,mixed>       $doc
	 * @param array<string,mixed>       $op
	 * @param list<array<string,mixed>> $diff
	 */
	private function applyUpdateAction(array &$doc, array $op, array &$diff): void
	{
		$name = $op['transitionName'] ?? null;
		$actionKey = $op['actionKey'] ?? null;
		if (!is_string($actionKey) || null === $this->actions->get($actionKey)) {
			throw new \InvalidArgumentException('update_transition_action requires a registered actionKey.');
		}
		foreach ($doc['transitions'] as &$transition) {
			if (($transition['name'] ?? null) !== $name) {
				continue;
			}
			$transition['metadata'] = array_merge(is_array($transition['metadata'] ?? null) ? $transition['metadata'] : [], ['actionKey' => $actionKey]);
			$diff[] = ['type' => 'update_transition_action', 'transitionName' => $name, 'actionKey' => $actionKey];

			return;
		}
		throw new \InvalidArgumentException(sprintf('Transition "%s" not found.', is_scalar($name) ? (string) $name : ''));
	}

	/**
	 * @param array<string,mixed>       $doc
	 * @param array<string,mixed>       $op
	 * @param list<array<string,mixed>> $diff
	 */
	private function applyInsertPlaceBefore(array &$doc, array $op, bool $isContentPublishing, array &$diff): void
	{
		$this->applyAddPlace($doc, ['place' => $op['place'] ?? null], $diff);
		$newPlaceId = $op['place']['id'];
		$targetPlace = $op['beforePlace'] ?? null;
		$bridgeTransition = $op['bridgeTransition'] ?? null;
		if (!is_string($targetPlace) || !is_array($bridgeTransition)) {
			throw new \InvalidArgumentException('insert_place_before requires beforePlace and bridgeTransition.');
		}
		foreach ($doc['transitions'] as &$transition) {
			if (is_array($transition['to'] ?? null) && in_array($targetPlace, $transition['to'], true)) {
				$transition['to'] = array_map(static fn ($p) => $p === $targetPlace ? $newPlaceId : $p, $transition['to']);
			}
		}
		$bridgeTransition['from'] = [$newPlaceId];
		$bridgeTransition['to'] = [$targetPlace];
		$this->applyAddTransition($doc, ['transition' => $bridgeTransition], $isContentPublishing, $diff);
	}

	/**
	 * @param array<string,mixed>       $doc
	 * @param array<string,mixed>       $op
	 * @param list<array<string,mixed>> $diff
	 */
	private function applyInsertPlaceAfter(array &$doc, array $op, bool $isContentPublishing, array &$diff): void
	{
		$this->applyAddPlace($doc, ['place' => $op['place'] ?? null], $diff);
		$newPlaceId = $op['place']['id'];
		$sourcePlace = $op['afterPlace'] ?? null;
		$bridgeTransition = $op['bridgeTransition'] ?? null;
		if (!is_string($sourcePlace) || !is_array($bridgeTransition)) {
			throw new \InvalidArgumentException('insert_place_after requires afterPlace and bridgeTransition.');
		}
		foreach ($doc['transitions'] as &$transition) {
			if (is_array($transition['from'] ?? null) && in_array($sourcePlace, $transition['from'], true)) {
				$transition['from'] = array_map(static fn ($p) => $p === $sourcePlace ? $newPlaceId : $p, $transition['from']);
			}
		}
		$bridgeTransition['from'] = [$sourcePlace];
		$bridgeTransition['to'] = [$newPlaceId];
		$this->applyAddTransition($doc, ['transition' => $bridgeTransition], $isContentPublishing, $diff);
	}

	/** @param array<string,mixed> $meta */
	private function assertRegisteredActionAndGuards(array $meta): void
	{
		if (isset($meta['actionKey'])) {
			if (!is_string($meta['actionKey']) || null === $this->actions->get($meta['actionKey'])) {
				throw new \InvalidArgumentException(sprintf('Unregistered workflow action "%s".', is_scalar($meta['actionKey']) ? (string) $meta['actionKey'] : ''));
			}
		}
		foreach ($meta['guardKeys'] ?? [] as $guardKey) {
			if (!is_string($guardKey) || null === $this->policies->get($guardKey)) {
				throw new \InvalidArgumentException(sprintf('Unregistered workflow guard "%s".', is_scalar($guardKey) ? (string) $guardKey : ''));
			}
		}
	}
}
