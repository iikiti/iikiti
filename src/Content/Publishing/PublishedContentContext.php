<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Holds the active published-visibility query scope (`live`, `unfiltered`, or `as_of`)
 * and user-scope flag for the current request/worker execution.
 *
 * Intentionally decoupled from EntityManagerInterface to prevent DI cycles with
 * {@see \iikiti\CMS\Service\DatabaseCacheManager}; a sync callback keeps Doctrine's
 * {@see \iikiti\CMS\Doctrine\Filter\PublishedObjectFilter} synchronized whenever scope changes.
 */
final class PublishedContentContext implements ResetInterface
{
	public const MODE_LIVE = 'live';
	public const MODE_UNFILTERED = 'unfiltered';
	public const MODE_AS_OF = 'as_of';

	private string $mode = self::MODE_UNFILTERED;
	private ?\DateTimeImmutable $asOf = null;
	private bool $userScoped = false;
	private string $accessScope = 'public';

	/** @var (\Closure(self): void)|null */
	private ?\Closure $syncCallback = null;

	public function setSyncCallback(?\Closure $callback): void
	{
		$this->syncCallback = $callback;
		if (null !== $callback) {
			$callback($this);
		}
	}

	public function getMode(): string
	{
		return $this->mode;
	}

	public function getAsOf(): ?\DateTimeImmutable
	{
		return $this->asOf;
	}

	public function isLive(): bool
	{
		return self::MODE_LIVE === $this->mode;
	}

	public function isUnfiltered(): bool
	{
		return self::MODE_UNFILTERED === $this->mode;
	}

	public function isAsOf(): bool
	{
		return self::MODE_AS_OF === $this->mode && null !== $this->asOf;
	}

	public function isUserScoped(): bool
	{
		return $this->userScoped;
	}

	public function setUserScoped(bool $userScoped, string $accessScope = 'user'): void
	{
		$this->userScoped = $userScoped;
		$this->accessScope = $userScoped ? $accessScope : 'public';
	}

	public function getAccessScope(): string
	{
		return $this->accessScope;
	}

	public function setLive(): void
	{
		$this->mode = self::MODE_LIVE;
		$this->asOf = null;
		$this->notifySync();
	}

	public function setUnfiltered(): void
	{
		$this->mode = self::MODE_UNFILTERED;
		$this->asOf = null;
		$this->notifySync();
	}

	public function setAsOf(\DateTimeImmutable $at): void
	{
		$this->mode = self::MODE_AS_OF;
		$this->asOf = $at->setTimezone(new \DateTimeZone('UTC'));
		$this->notifySync();
	}

	/**
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	public function runUnfiltered(callable $callback): mixed
	{
		return $this->runWithScope(self::MODE_UNFILTERED, null, $callback);
	}

	/**
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	public function runLiveOnly(callable $callback): mixed
	{
		return $this->runWithScope(self::MODE_LIVE, null, $callback);
	}

	/**
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	public function runAsOf(\DateTimeImmutable $at, callable $callback): mixed
	{
		return $this->runWithScope(self::MODE_AS_OF, $at->setTimezone(new \DateTimeZone('UTC')), $callback);
	}

	public function cacheDiscriminator(): string
	{
		if (self::MODE_AS_OF === $this->mode && null !== $this->asOf) {
			return 'as_of:'.$this->asOf->format(\DateTimeInterface::ATOM);
		}

		return $this->mode;
	}

	#[\Override]
	public function reset(): void
	{
		$this->mode = self::MODE_UNFILTERED;
		$this->asOf = null;
		$this->userScoped = false;
		$this->accessScope = 'public';
		$this->syncCallback = null;
	}

	/**
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	private function runWithScope(string $mode, ?\DateTimeImmutable $asOf, callable $callback): mixed
	{
		$prevMode = $this->mode;
		$prevAsOf = $this->asOf;
		$this->mode = $mode;
		$this->asOf = $asOf;
		$this->notifySync();

		try {
			return $callback();
		} finally {
			$this->mode = $prevMode;
			$this->asOf = $prevAsOf;
			$this->notifySync();
		}
	}

	private function notifySync(): void
	{
		if (null !== $this->syncCallback) {
			($this->syncCallback)($this);
		}
	}
}
