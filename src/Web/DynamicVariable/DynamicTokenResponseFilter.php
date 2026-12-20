<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Filters\AbstractFilter;
use iikiti\CMS\Filters\ResponseFilterInterface;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Resolves inline `{{namespace.key|format}}` and `<iikiti-token>` tokens in
 * HTML responses during `OutputParser`'s single deferred DOM pass.
 *
 * Runs at priority `20` (before `EdgeCacheResponseSubscriber` at `-5`/`-20`),
 * ensuring `user.*` uncacheable markers and `date.*` `maxAge` caps are always
 * applied before edge-cache headers are evaluated.
 */
final class DynamicTokenResponseFilter extends AbstractFilter implements ResponseFilterInterface
{
	public function __construct(
		private readonly DynamicVariableResolver $resolver,
		private readonly ?RequestCacheTagCollector $requestCacheTags = null,
		private readonly ?TokenStorageInterface $tokenStorage = null,
		private readonly ?MfaAuthenticationGate $mfaGate = null,
		private readonly ?PublishedContentContext $publishedContext = null,
	) {
	}

	public function getPriority(): int
	{
		return 20;
	}

	public function filter(ResponseEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		$request = $event->getRequest();
		$response = $event->getResponse();
		if (!self::isHtmlResponseType($request, $response)) {
			return;
		}

		$path = $request->getPathInfo();
		if (
			str_starts_with($path, '/api/') ||
			'/api' === $path ||
			str_starts_with($path, '/admin') ||
			str_starts_with($path, '/_profiler') ||
			str_starts_with($path, '/_wdt')
		) {
			return;
		}

		// Skip editor mode so authors continue seeing editable tokens.
		if ($request->query->has('edit') || true === $request->attributes->get('_iikiti_editor_mode')) {
			return;
		}

		$content = (string) $response->getContent();
		if (!str_contains($content, '{{') && !str_contains($content, '<iikiti-token')) {
			return;
		}

		$indexed = self::getHtmlDocument($event);
		$doc = $indexed->document();
		$body = $doc->body;
		if (!$body instanceof \Dom\Element) {
			return;
		}

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$user = null;
		// Short-circuit on null token so anonymous requests never start a PHP session.
		if (null !== $this->tokenStorage) {
			$token = $this->tokenStorage->getToken();
			if (null !== $token) {
				$candidate = $token->getUser();
				if ($candidate instanceof User && (null === $this->mfaGate || $this->mfaGate->allowsFullyAuthenticatedUser())) {
					$user = $candidate;
				}
			}
		}

		$locale = $request->getLocale();
		if ('' === $locale) {
			$locale = $site?->getDefaultLocale()?->getTag();
		}

		$context = new DynamicVariableContext(
			site: $site,
			object: null,
			item: null,
			user: $user,
			now: $this->publishedContext?->getAsOf(),
			publishScope: $this->publishedContext?->getMode(),
			locale: $locale,
			deliveryMode: false,
			editorMode: false,
			preserveUserTokens: false,
		);

		$this->resolver->resolveDomDocument($doc, $body, $context, $this->requestCacheTags);
		self::saveHtmlDocument($event, $doc);
	}
}
