<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Page;

use Doctrine\Common\Collections\ArrayCollection;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ReusableBlockRepository;
use iikiti\CMS\Repository\ReusableBlockUsageRepository;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeResolver;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use iikiti\CMS\Web\BlockEditor\EditorSettingsManager;
use iikiti\CMS\Web\BlockEditor\FrontendConfigProvider;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\CMS\Web\BlockEditor\Render\CustomCssCollector;
use iikiti\CMS\Web\Template\TemplateRenderer;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Dedicated live visual editor endpoint for a single {@see ReusableBlock}.
 * Renders the component inside the site's active theme layout with
 * `contextType: 'reusable_block'`.
 */
#[AsController]
class ReusableBlockEditorController extends AppController
{
	#[Route('/_editor/reusable-blocks/{id}', name: 'editor_reusable_block', requirements: ['id' => '\d+'], methods: ['GET', 'HEAD'])]
	public function edit(
		int $id,
		Request $request,
		ReusableBlockRepository $repository,
		ReusableBlockUsageRepository $usages,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		MfaAuthenticationGate $mfaGate,
		FrontendConfigProvider $configProvider,
		EditorSettingsManager $settingsManager,
		TemplateRenderer $templateRenderer,
		Environment $twig,
		?EditingModeResolver $editingModeResolver = null,
	): Response {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return new RedirectResponse('/login');
		}
		if (!$mfaGate->allowsFullyAuthenticatedUser()) {
			return new RedirectResponse('/api/auth/mfa/challenge');
		}

		$block = $repository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$block instanceof ReusableBlock) {
			throw new NotFoundHttpException(sprintf('Reusable block #%d not found.', $id));
		}

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		$blockSiteId = (int) $block->getSiteId();
		if (0 !== $blockSiteId && $blockSiteId !== $siteId) {
			throw new NotFoundHttpException(sprintf('Reusable block #%d not found.', $id));
		}

		$policy = new ContentAccessPolicy($permissionChecker, $siteAccessPolicy);
		if (!$policy->canAccessTarget($user, 'reusable_block', 'write', $block)) {
			throw new AccessDeniedHttpException('You do not have permission to edit this reusable block.');
		}

		$syntheticTemplate = new Template();
		$prop = (new \ReflectionClass(DbObject::class))->getProperty('properties');
		$prop->setValue($syntheticTemplate, new ArrayCollection());
		$syntheticTemplate->setLayout(Template::DEFAULT_LAYOUT);
		$syntheticTemplate->setRegions([
			['id' => 'main', 'name' => 'Reusable Block', 'role' => 'main', 'allowed_types' => []],
		]);

		$settingsState = $settingsManager->state($block);
		$epoch = (int) (is_numeric($rawEpoch = $block->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue()) ? $rawEpoch : 0);
		$config = $configProvider->build(
			contextId: $id,
			contextType: 'reusable_block',
			user: $user,
			version: $block->getDraftVersion(),
			settingsContext: [
				'type' => 'reusable_block',
				'id' => $id,
				'label' => 'Component Settings',
				'values' => $settingsState['values'],
				'version' => $settingsState['version'],
				'hasDraft' => $settingsState['hasDraft'],
				'options' => [],
				'editingMode' => $editingModeResolver?->resolveForTarget($block, $site)->toArray(),
			],
			epoch: $epoch,
		);

		$editorMode = true;
		$customCss = new CustomCssCollector();
		$renderContext = new BlockRenderContext(
			editorMode: $editorMode,
			canEdit: true,
			site: $site,
			object: $block,
			request: $request,
			customCssCollector: $customCss,
		);

		$trees = $block->getBlocksDraft() ?? $block->getBlocks() ?? ['main' => []];
		$twig->addGlobal('iikiti_can_edit', true);
		$twig->addGlobal('iikiti_editor_mode', true);
		$twig->addGlobal('iikiti_config', $config);

		$body = $templateRenderer->render($syntheticTemplate, $renderContext, $trees);
		$usageCount = ($usages->countDistinctContextsByBlockIds([$id])[$id] ?? 0);
		$blockTitle = $block->getTitle();
		$displayTitle = '' !== $blockTitle ? $blockTitle : 'Untitled Component';
		$banner = sprintf(
			'<aside class="iikiti-reusable-banner" style="padding:8px 16px;background:#1e293b;color:#f8fafc;font:500 13px/1.4 system-ui,sans-serif;display:flex;justify-content:space-between;align-items:center"><span><strong>%s</strong> (%s) — updates %d placement(s) on publish</span><a href="/admin#/content/reusable-blocks" style="color:#93c5fd">Back to Admin</a></aside>',
			htmlspecialchars($displayTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			htmlspecialchars($block->getKind(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			$usageCount,
		);

		$html = $twig->render('base/layout.twig', [
			'doc' => ['title' => ('' !== $blockTitle ? $blockTitle : 'Reusable Block').' — Editor'],
			'iikiti_page_locale' => 'en',
			'iikiti_page_body' => $body,
			'iikiti_editor_noindex' => true,
			'iikiti_use_fragment_composer' => false,
			'iikiti_editor_mode' => true,
			'iikiti_can_edit' => true,
			'iikiti_config' => $config,
			'iikiti_config_json' => null !== $config ? json_encode($config, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : null,
			'iikiti_icon_font' => false,
			'iikiti_icon_font_paths' => [],
			'iikiti_scope_classes' => [],
			'iikiti_custom_css' => $customCss->stylesheet(),
			'iikiti_head_html' => [],
			'iikiti_body_classes' => ['iikiti-editor-body'],
			'iikiti_body_before' => [$banner],
			'iikiti_body_after' => [],
			'iikiti_json_blocks' => [],
		]);

		return new Response($html, Response::HTTP_OK, [
			'Content-Type' => 'text/html; charset=utf-8',
			'Cache-Control' => 'private, no-store, max-age=0',
			'X-Robots-Tag' => 'noindex, nofollow',
		]);
	}
}
