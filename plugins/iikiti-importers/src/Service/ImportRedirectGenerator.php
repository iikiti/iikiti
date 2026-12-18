<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\Redirects\Entity\RedirectRule;
use iikiti\Extension\Redirects\Service\RedirectManager;

/**
 * Optionally generates exact 301 redirects for legacy imported URLs when the
 * `iikiti-redirects` plugin is installed and active for the target site.
 */
final readonly class ImportRedirectGenerator
{
	public const string REDIRECTS_PLUGIN_SLUG = 'iikiti-redirects';

	public function __construct(
		private PluginActivationChecker $activationChecker,
		private ?RedirectManager $redirectManager = null,
	) {
	}

	public function isAvailableForSite(Site $site): bool
	{
		return null !== $this->redirectManager && $this->activationChecker->isActiveForSite(self::REDIRECTS_PLUGIN_SLUG, $site);
	}

	/**
	 * @return array{status: 'created'|'skipped', reason?: string, ruleId?: int}
	 */
	public function createLegacyRedirect(
		Site $site,
		string $oldPath,
		string $newPath,
		?int $actorUserId = null,
		?string $notes = null,
	): array {
		if (!$this->isAvailableForSite($site) || null === $this->redirectManager) {
			return ['status' => 'skipped', 'reason' => 'iikiti-redirects plugin is not active for this site.'];
		}

		$from = $this->normalizePath($oldPath);
		$to = $this->normalizePath($newPath);
		if (null === $from || null === $to) {
			return ['status' => 'skipped', 'reason' => 'Invalid source or target redirect path.'];
		}
		if ($from === $to || '/' === $from) {
			return ['status' => 'skipped', 'reason' => 'Self-redirect or root-path redirect skipped.'];
		}

		try {
			$result = $this->redirectManager->create(
				$site,
				[
					'actionType' => RedirectRule::ACTION_REDIRECT,
					'matchType' => RedirectRule::MATCH_EXACT,
					'sourcePattern' => $from,
					'targetUrl' => $to,
					'statusCode' => 301,
					'preserveQueryString' => true,
					'enabled' => true,
					'priority' => 100,
					'notes' => $notes ?? 'Auto-created by iikiti-importers',
				],
				$actorUserId,
			);

			return [
				'status' => 'created',
				'ruleId' => $result['rule']->getId() ?? 0,
			];
		} catch (\DomainException $e) {
			if (409 === $e->getCode()) {
				return ['status' => 'skipped', 'reason' => 'Redirect rule already exists for this source path.'];
			}

			return ['status' => 'skipped', 'reason' => $e->getMessage()];
		}
	}

	private function normalizePath(string $raw): ?string
	{
		$trimmed = trim($raw);
		if ('' === $trimmed) {
			return null;
		}
		// Strip scheme/host if a full legacy URL was provided.
		if (str_contains($trimmed, '://')) {
			$uri = \Uri\Rfc3986\Uri::parse($trimmed);
			$trimmed = null !== $uri ? $uri->getPath() : '';
		}
		$trimmed = '/'.ltrim($trimmed, '/');
		if (strlen($trimmed) > 1) {
			$trimmed = rtrim($trimmed, '/');
		}
		if ('' === $trimmed || strlen($trimmed) > 512) {
			return null;
		}

		return $trimmed;
	}
}
