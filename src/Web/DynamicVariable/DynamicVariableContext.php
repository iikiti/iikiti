<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;

/**
 * Immutable context passed to context-aware dynamic variable providers during
 * SSR block rendering, OutputParser filtering, and Headless Delivery API
 * normalization.
 *
 * `user` must only be populated after confirming a non-null security token AND
 * `MfaAuthenticationGate::allowsFullyAuthenticatedUser()` so anonymous requests
 * never touch the PHP session or break edge caching.
 */
final readonly class DynamicVariableContext
{
	public function __construct(
		public ?Site $site = null,
		public ?DbObject $object = null,
		public mixed $item = null,
		public ?User $user = null,
		public ?\DateTimeImmutable $now = null,
		public ?string $publishScope = null,
		public ?string $locale = null,
		public bool $deliveryMode = false,
		public bool $editorMode = false,
		public bool $preserveUserTokens = false,
	) {
	}

	/**
	 * Returns a copy with the query-loop item replaced while preserving all
	 * other render, auth, and caching context flags.
	 */
	public function withItem(mixed $item): self
	{
		return new self(
			site: $this->site,
			object: $this->object,
			item: $item,
			user: $this->user,
			now: $this->now,
			publishScope: $this->publishScope,
			locale: $this->locale,
			deliveryMode: $this->deliveryMode,
			editorMode: $this->editorMode,
			preserveUserTokens: $this->preserveUserTokens,
		);
	}

	/**
	 * Deterministic in-request memoization key preventing cross-item,
	 * cross-object, cross-user, or cross-scope collisions.
	 */
	public function cachePartitionKey(): string
	{
		$siteId = null !== $this->site && null !== $this->site->getId() ? (int) $this->site->getId() : 0;
		$objectId = null !== $this->object && null !== $this->object->getId() ? (int) $this->object->getId() : 0;
		$userId = null !== $this->user && null !== $this->user->getId() ? (int) $this->user->getId() : 0;
		$itemKey = $this->resolveItemPartitionKey();
		$nowBucket = null !== $this->now ? $this->now->format('Y-m-d\TH:i') : 'live';

		return hash('xxh64', implode('|', [
			's:'.$siteId,
			'o:'.$objectId,
			'i:'.$itemKey,
			'u:'.$userId,
			'n:'.$nowBucket,
			'p:'.($this->publishScope ?? ''),
			'l:'.($this->locale ?? ''),
			'd:'.($this->deliveryMode ? '1' : '0'),
			'e:'.($this->editorMode ? '1' : '0'),
			'pu:'.($this->preserveUserTokens ? '1' : '0'),
		]));
	}

	private function resolveItemPartitionKey(): string
	{
		if (null === $this->item) {
			return '';
		}
		if ($this->item instanceof DbObject) {
			return 'obj:'.($this->item->getId() ?? spl_object_id($this->item));
		}
		if (is_array($this->item)) {
			$id = $this->item['id'] ?? $this->item['slug'] ?? null;
			if (is_int($id) || is_string($id)) {
				return 'arr:'.$id;
			}

			return 'arr:'.hash('xxh64', (string) json_encode($this->item));
		}
		if (is_object($this->item)) {
			return 'spl:'.spl_object_id($this->item);
		}

		return 'scalar:'.(is_scalar($this->item) ? (string) $this->item : '');
	}
}
