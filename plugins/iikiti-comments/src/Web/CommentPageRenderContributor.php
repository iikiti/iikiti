<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Web;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Web\BlockEditor\PageRenderContribution;
use iikiti\CMS\Web\BlockEditor\PageRenderContributorInterface;
use iikiti\Extension\Comments\Service\CommentPolicyEvaluator;
use Symfony\Component\HttpFoundation\Request;

final readonly class CommentPageRenderContributor implements PageRenderContributorInterface
{
	public function __construct(
		private CommentPolicyEvaluator $policyEvaluator,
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
		if ($editorMode || null === $site || null === $object) {
			return null;
		}

		if (!$this->policyEvaluator->areCommentsEnabledForTarget($site, $object)) {
			return null;
		}

		return new PageRenderContribution(
			headHtml: [
				'<link rel="stylesheet" href="/plugin-assets/iikiti-comments/dist/site.css">',
				'<script type="module" src="/plugin-assets/iikiti-forms/dist/frontend.js"></script>',
				'<script type="module" src="/plugin-assets/iikiti-comments/dist/site.js"></script>',
			],
		);
	}
}
