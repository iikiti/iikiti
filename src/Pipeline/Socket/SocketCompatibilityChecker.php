<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Socket;

final readonly class SocketCompatibilityChecker
{
	public function __construct(
		private PipelineSocketTypeRegistry $socketTypeRegistry,
	) {
	}

	/**
	 * Returns null if compatible, or a human-readable reason string if incompatible.
	 */
	public function check(PipelineSocketDefinition $source, PipelineSocketDefinition $target): ?string
	{
		if ('output' !== $source->direction || 'input' !== $target->direction) {
			return sprintf('Invalid socket directions: %s -> %s.', $source->direction, $target->direction);
		}

		$sourceType = $source->type;
		$targetType = $target->type;

		if (in_array($sourceType, $target->rejects, true)) {
			return sprintf('Target socket "%s" explicitly rejects type "%s".', $target->name, $sourceType);
		}

		if ($sourceType === $targetType) {
			return null;
		}

		if ('core.any' === $targetType && !in_array($sourceType, $target->rejects, true)) {
			return null;
		}

		if ([] !== $target->accepts && in_array($sourceType, $target->accepts, true)) {
			return null;
		}

		// Check parameterized list compatibility: core.list<X> -> core.list or core.list<core.any>
		if (str_starts_with($sourceType, 'core.list<') && ('core.list' === $targetType || 'core.list<core.any>' === $targetType)) {
			return null;
		}

		$targetDescriptor = $this->socketTypeRegistry->get($targetType);
		if (null !== $targetDescriptor && in_array($sourceType, $targetDescriptor->acceptsFrom, true)) {
			return null;
		}

		return sprintf('Socket type mismatch: target "%s" expects "%s", got "%s".', $target->name, $targetType, $sourceType);
	}
}
