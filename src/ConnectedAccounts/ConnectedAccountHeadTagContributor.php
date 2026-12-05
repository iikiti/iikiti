<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ConnectedAccount;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Repository\ConnectedAccountSiteLinkRepository;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;
use iikiti\CMS\Web\BlockEditor\HeadTagRegistry;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Contributes inert, consent-gated `<head>` tag payloads for site-linked
 * Connected Accounts (e.g., GA4, GTM) with server-side deduplication via HeadTagRegistry.
 */
final readonly class ConnectedAccountHeadTagContributor implements PageRenderContributorInterface
{
	public function __construct(
		private ConnectedAccountSiteLinkRepository $siteLinks,
		private ConnectedAccountRepository $accounts,
		private ConnectedAccountProviderRegistry $providers,
		private HeadTagRegistry $headTagRegistry,
	) {
	}

	#[\Override]
	public function contribute(
		Request $request,
		?Site $site,
		?DbObject $object,
		Template $template,
		bool $editorMode,
		array $state,
	): ?PageRenderContribution {
		if ($editorMode || !$site instanceof Site || null === $site->getId()) {
			return null;
		}

		try {
			$links = $this->siteLinks->findEnabledForSite((int) $site->getId(), headTagOnly: true);
		} catch (\Doctrine\DBAL\Exception\TableNotFoundException) {
			return null;
		}
		if ([] === $links) {
			return null;
		}

		$tags = [];
		foreach ($links as $link) {
			$account = $this->accounts->find($link->getAccountId());
			if (!$account instanceof ConnectedAccount || !$this->providers->has($account->getProvider())) {
				continue;
			}
			$descriptor = $this->providers->get($account->getProvider())->buildHeadTagDescriptor($link);
			if (null === $descriptor) {
				continue;
			}
			if (!$this->headTagRegistry->claim($descriptor->dedupProvider, $descriptor->resourceId)) {
				continue;
			}
			$tags[] = $descriptor->toArray();
		}

		if ([] === $tags) {
			return null;
		}

		return new PageRenderContribution(
			headHtml: ['<script defer src="/js/connected-head-loader.js"></script>'],
			jsonBlocks: [
				'iikiti-connected-head-tags' => [
					'tags' => $tags,
				],
			],
		);
	}
}
