<?php

declare(strict_types=1);

namespace iikiti\CMS\Exception;

/**
 * Thrown when a {@see \iikiti\CMS\DigitalAsset\Publish\DigitalAssetPublishGuardInterface}
 * blocks an asset from transitioning to `public` visibility.
 */
final class DigitalAssetPublishBlockedException extends \RuntimeException
{
	/**
	 * @param array<string,mixed> $details
	 */
	public function __construct(
		private readonly int|string|null $assetId,
		private readonly string $reason,
		private readonly array $details = [],
		?\Throwable $previous = null,
	) {
		parent::__construct($reason, 0, $previous);
	}

	public function getAssetId(): int|string|null
	{
		return $this->assetId;
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	/**
	 * @return array<string,mixed>
	 */
	public function getDetails(): array
	{
		return $this->details;
	}
}
