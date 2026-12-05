<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Generates deterministic per-page form instance IDs (`{slug}--{n}`) so the same
 * form or ReusableBlock can be embedded multiple times on one page without DOM ID
 * or script collisions while keeping HTML ETag hashes deterministic for edge caching.
 */
final class FormInstanceCounter implements ResetInterface
{
	/** @var array<string,int> */
	private array $counts = [];

	public function nextInstanceId(string $formSlug): string
	{
		$replaced = preg_replace('/[^a-z0-9_-]/i', '-', strtolower(trim($formSlug)));
		$safeSlug = (is_string($replaced) && '' !== $replaced) ? $replaced : 'form';
		$n = ($this->counts[$safeSlug] ?? 0) + 1;
		$this->counts[$safeSlug] = $n;

		return sprintf('%s--%d', $safeSlug, $n);
	}

	#[\Override]
	public function reset(): void
	{
		$this->counts = [];
	}
}
