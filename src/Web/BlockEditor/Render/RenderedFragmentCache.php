<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Render;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Cache\Tag\EdgeCacheMetadata;
use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Telemetry\RuntimeMetrics;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/** Server-side cache for explicitly shared, independently rendered widgets. */
final class RenderedFragmentCache
{
	public const CMS_DEPENDENCY_TAG = 'iikiti_rendered_fragments_cms';

	public function __construct(
		#[Autowire(service: 'cache.rendered_fragments')]
		private readonly TagAwareCacheInterface $cache,
		private readonly EntityManagerInterface $entityManager,
		private readonly Security $security,
		#[Autowire('%iikiti_cache.rendered_fragment_ttl%')]
		private readonly int $ttl = 300,
		private readonly RuntimeMetrics $metrics = new RuntimeMetrics(),
		private readonly ?LoggerInterface $logger = null,
		private readonly ?PublishedContentContext $publishedContext = null,
		private readonly ?RequestCacheTagCollector $requestCacheTags = null,
		private readonly ?ProfilerTimer $timer = null,
	) {
	}

	/**
	 * @param array<string,mixed>                                                                            $node
	 * @param callable(RenderCacheTagCollector):array{html:string,styles:list<array{id:?string,css:string}>} $render
	 *
	 * @return array{html:string,styles:list<array{id:?string,css:string}>}
	 */
	public function remember(array $node, BlockRenderContext $context, string $revision, string $fragmentId, callable $render): array
	{
		$run = fn (): array => $this->doRemember($node, $context, $revision, $fragmentId, $render);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.render.fragment_cache', $run, 'iikiti.render') :
			$run();
	}

	/**
	 * @param array<string,mixed>                                                                            $node
	 * @param callable(RenderCacheTagCollector):array{html:string,styles:list<array{id:?string,css:string}>} $render
	 *
	 * @return array{html:string,styles:list<array{id:?string,css:string}>}
	 */
	private function doRemember(array $node, BlockRenderContext $context, string $revision, string $fragmentId, callable $render): array
	{
		$scope = $this->scopeFor($node, $context);
		if (null === $scope) {
			$tags = new RenderCacheTagCollector();
			$result = $render($tags);
			$this->requestCacheTags?->merge($tags);

			return $result;
		}

		$siteId = (string) $context->site?->getId();
		$key = 'iikiti_rendered_widget_'.hash('sha256', serialize([
			$siteId,
			$revision,
			$fragmentId,
			$scope,
			$context->request?->getRequestUri(),
			$context->request?->getLocale(),
		]));
		$attempt = new RenderedFragmentCacheAttempt();

		try {
			$value = $this->cache->get($key, function (ItemInterface $item) use ($render, $attempt): array {
				$tags = new RenderCacheTagCollector();
				$attempt->tags = $tags;
				try {
					$result = $render($tags);
					$attempt->result = $result;
				} catch (\Throwable $exception) {
					$attempt->renderFailure = $exception;
					throw $exception;
				}

				$item->expiresAfter($tags->isCacheable() ? max(1, $this->ttl) : 0);
				$item->tag(array_values(array_unique([self::CMS_DEPENDENCY_TAG, ...$tags->all()])));

				return [
					'html' => $result['html'],
					'styles' => $result['styles'],
					'edge' => $tags->toEdgeMetadata()->toArray(),
				];
			});

			if (null !== $attempt->result) {
				if (null !== $attempt->tags && !$attempt->tags->isCacheable()) {
					$this->cache->delete($key);
				}
				$this->metrics->recordCacheLookup('rendered_fragments', false);
				$this->requestCacheTags?->merge(EdgeCacheMetadata::fromArray($value['edge']));

				return $attempt->result;
			}

			$cached = $this->validValue($value);
			if (null !== $cached) {
				$this->metrics->recordCacheLookup('rendered_fragments', true);
				$this->requestCacheTags?->merge($cached['edge']);

				return ['html' => $cached['html'], 'styles' => $cached['styles']];
			}

			$this->cache->delete($key);
		} catch (\Throwable $exception) {
			if (null !== $attempt->renderFailure) {
				throw $attempt->renderFailure;
			}
			if (null !== $attempt->result) {
				$this->logger?->warning('Rendered fragment cache write failed; using rendered output.', ['exception' => $exception]);
				$this->metrics->recordCacheLookup('rendered_fragments', false);
				if (null !== $attempt->tags) {
					$this->requestCacheTags?->merge($attempt->tags);
				}

				return $attempt->result;
			}
			$this->logger?->warning('Rendered fragment cache read failed; rendering without cache.', ['exception' => $exception]);
		}

		$this->metrics->recordCacheLookup('rendered_fragments', false);
		$tags = new RenderCacheTagCollector();
		$result = $render($tags);
		$this->requestCacheTags?->merge($tags);

		return $result;
	}

	public function invalidateCmsDependencies(): void
	{
		$this->invalidateTags([self::CMS_DEPENDENCY_TAG]);
	}

	/** @param list<mixed> $tags */
	public function invalidateTags(array $tags): void
	{
		$tags = array_values(array_filter($tags, static fn (mixed $tag): bool => is_string($tag) && '' !== $tag && strlen($tag) <= 128 && 1 === preg_match('/^[a-zA-Z0-9_.-]+$/D', $tag)));
		if ([] === $tags) {
			return;
		}

		try {
			$this->cache->invalidateTags($tags);
		} catch (\Throwable $exception) {
			$this->logger?->warning('Rendered fragment cache tag invalidation failed.', ['exception' => $exception]);
		}
	}

	/** @param array<string,mixed> $node */
	private function scopeFor(array $node, BlockRenderContext $context): ?string
	{
		if ($context->editorMode || $context->canEdit || $context->previewMode || null === $context->site) {
			return null;
		}
		if (true === $context->request?->attributes->get('_iikiti_restricted_response')) {
			return null;
		}
		if (null !== $this->publishedContext && !$this->publishedContext->isLive()) {
			return null;
		}

		$siteId = (string) $context->site->getId();
		if ('' === $siteId || '0' === $siteId) {
			return null;
		}

		$mode = $node['cacheMode'] ?? 'none';
		if ('global' === $mode) {
			if ($this->security->getUser() instanceof User) {
				return null;
			}

			return 'global';
		}
		if ('user_group' !== $mode) {
			return null;
		}

		$groupId = $node['cacheGroupId'] ?? null;
		if ((!is_string($groupId) && !is_int($groupId)) || 1 !== preg_match('/^[1-9][0-9]{0,18}$/D', (string) $groupId)) {
			return null;
		}

		$user = $this->security->getUser();
		if (!$user instanceof User) {
			return null;
		}

		$group = $this->entityManager->find(UserGroup::class, (string) $groupId);
		if (!$group instanceof UserGroup ||
			!in_array((string) $group->getSiteId(), ['0', $siteId], true) ||
			!$this->userBelongsToGroup($user, (string) $groupId)) {
			return null;
		}

		return 'user_group:'.$groupId;
	}

	private function userBelongsToGroup(User $user, string $groupId): bool
	{
		$groups = $user->getProperties()->get('groups')?->getValue();
		if (!is_array($groups)) {
			return false;
		}

		foreach ($groups as $memberGroupId) {
			if ((is_string($memberGroupId) || is_int($memberGroupId)) && $groupId === (string) $memberGroupId) {
				return true;
			}
		}

		return false;
	}

	/** @return array{html:string,styles:list<array{id:?string,css:string}>,edge:EdgeCacheMetadata}|null */
	private function validValue(mixed $value): ?array
	{
		if (!is_array($value) || !is_string($value['html'] ?? null) || !is_array($value['styles'] ?? null) || !array_is_list($value['styles'])) {
			return null;
		}

		$styles = [];
		foreach ($value['styles'] as $style) {
			if (!is_array($style) || !array_key_exists('id', $style) || !is_string($style['css'] ?? null)) {
				return null;
			}
			if (null !== $style['id'] && !is_string($style['id'])) {
				return null;
			}
			$styles[] = ['id' => $style['id'], 'css' => $style['css']];
		}

		// Legacy cached entries without 'edge' metadata fail closed (cacheable: false)
		// until they expire within the fragment TTL.
		$edge = array_key_exists('edge', $value) ?
			EdgeCacheMetadata::fromArray($value['edge']) :
			new EdgeCacheMetadata([], false, null, ['legacy-fragment-cache-entry']);

		return ['html' => $value['html'], 'styles' => $styles, 'edge' => $edge];
	}
}
