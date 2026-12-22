<?php

declare(strict_types=1);

namespace iikiti\Extension\PopupsAndBanners\Controller\Editor;

use Doctrine\Common\Collections\ArrayCollection;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use iikiti\CMS\Web\BlockEditor\EditorSettingsManager;
use iikiti\CMS\Web\BlockEditor\FrontendConfigProvider;
use iikiti\CMS\Web\BlockEditor\Render\BlockRenderContext;
use iikiti\CMS\Web\BlockEditor\Render\CustomCssCollector;
use iikiti\CMS\Web\Template\TemplateRenderer;
use iikiti\Extension\PopupsAndBanners\BlockEditor\PopupCampaignEditorTarget;
use iikiti\Extension\PopupsAndBanners\Entity\PopupCampaign;
use iikiti\Extension\PopupsAndBanners\Repository\PopupCampaignRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

#[AsController]
class PopupCampaignEditorController extends AppController
{
	#[Route('/_editor/popups/{id}', name: 'editor_popup_campaign', requirements: ['id' => '\d+'], methods: ['GET', 'HEAD'])]
	public function edit(
		int $id,
		Request $request,
		PopupCampaignRepository $repository,
		PopupCampaignEditorTarget $editorTarget,
		PermissionChecker $permissionChecker,
		SiteAccessPolicy $siteAccessPolicy,
		MfaAuthenticationGate $mfaGate,
		FrontendConfigProvider $configProvider,
		EditorSettingsManager $settingsManager,
		TemplateRenderer $templateRenderer,
		Environment $twig,
	): Response {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return new RedirectResponse('/login');
		}
		if (!$mfaGate->allowsFullyAuthenticatedUser()) {
			return new RedirectResponse('/api/auth/mfa/challenge');
		}

		$campaign = $repository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$campaign instanceof PopupCampaign) {
			throw new NotFoundHttpException(sprintf('Popup campaign #%d not found.', $id));
		}

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		$campaignSiteId = (int) $campaign->getSiteId();
		if (0 !== $campaignSiteId && $campaignSiteId !== $siteId) {
			throw new NotFoundHttpException(sprintf('Popup campaign #%d not found.', $id));
		}

		if (!$editorTarget->canAccessTarget($user, $campaign, $permissionChecker, $siteAccessPolicy, 'write')) {
			throw new AccessDeniedHttpException('You do not have permission to edit this popup campaign.');
		}

		$syntheticTemplate = new Template();
		$prop = new \ReflectionClass(DbObject::class)->getProperty('properties');
		$prop->setValue($syntheticTemplate, new ArrayCollection());
		$syntheticTemplate->setLayout(Template::DEFAULT_LAYOUT);
		$syntheticTemplate->setRegions([
			['id' => 'main', 'name' => 'Popup Content', 'role' => 'main', 'allowed_types' => []],
		]);

		$settingsState = $settingsManager->state($campaign);
		$epoch = (int) (is_numeric($rawEpoch = $campaign->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue()) ? $rawEpoch : 0);
		$config = $configProvider->build(
			contextId: $id,
			contextType: PopupCampaignEditorTarget::CONTEXT_TYPE,
			user: $user,
			version: $campaign->getDraftVersion(),
			settingsContext: [
				'type' => PopupCampaignEditorTarget::CONTEXT_TYPE,
				'id' => $id,
				'label' => 'Popup Settings',
				'values' => $settingsState['values'],
				'version' => $settingsState['version'],
				'hasDraft' => $settingsState['hasDraft'],
				'options' => [],
			],
			epoch: $epoch,
		);

		$customCss = new CustomCssCollector();
		$renderContext = new BlockRenderContext(
			editorMode: true,
			canEdit: true,
			site: $site,
			object: $campaign,
			request: $request,
			customCssCollector: $customCss,
		);

		$trees = $campaign->getBlocksDraft() ?? $campaign->getBlocks();
		$twig->addGlobal('iikiti_can_edit', true);
		$twig->addGlobal('iikiti_editor_mode', true);
		$twig->addGlobal('iikiti_config', $config);

		$body = $templateRenderer->render($syntheticTemplate, $renderContext, $trees);
		$title = '' !== $campaign->getTitle() ? $campaign->getTitle() : 'Untitled Popup';
		$popupType = $campaign->getPopupType();
		$maxWidth = (int) ($campaign->getDisplayOptions()['maxWidthPx'] ?? (PopupCampaign::TYPE_MODAL === $popupType ? 560 : 380));
		$clampedMaxWidth = PopupCampaign::TYPE_MODAL === $popupType ?
			max(280, min(960, $maxWidth)) :
			max(240, min(640, $maxWidth));

		// Put all editor frame/banner styles in the nonced stylesheet (no inline style="..." attributes under strict CSP).
		$editorChromeCss = sprintf(
			".iikiti-popup-editor-banner{padding:8px 16px;background:#0f172a;color:#f8fafc;font:500 13px/1.4 system-ui,sans-serif;display:flex;justify-content:space-between;align-items:center}\n".
			".iikiti-popup-editor-banner a{color:#93c5fd;text-decoration:underline}\n".
			".iikiti-popup-editor-frame--modal{max-width:%dpx;margin:2rem auto;border:1px solid #cbd5e1;border-radius:12px;box-shadow:0 20px 50px rgba(15,23,42,.18);padding:1rem;background:#fff;color:#0f172a}\n".
			".iikiti-popup-editor-frame--slide_in{max-width:%dpx;margin:2rem 2rem 2rem auto;border:1px solid #cbd5e1;border-radius:10px;box-shadow:0 12px 30px rgba(15,23,42,.14);padding:1rem;background:#fff;color:#0f172a}\n".
			".iikiti-popup-editor-frame--announcement_bar{width:100%%;padding:0.625rem 1rem;background:#0f172a;color:#f8fafc;border-bottom:1px solid #334155}\n".
			".iikiti-popup-editor-frame--announcement_bar a{color:inherit;text-decoration:underline}\n",
			$clampedMaxWidth,
			$clampedMaxWidth,
		);

		$frameClass = match ($popupType) {
			PopupCampaign::TYPE_MODAL => 'iikiti-popup-editor-frame--modal',
			PopupCampaign::TYPE_SLIDE_IN => 'iikiti-popup-editor-frame--slide_in',
			default => 'iikiti-popup-editor-frame--announcement_bar',
		};

		$framedBody = sprintf(
			'<div data-popup-editor-frame="%s" class="%s">%s</div>',
			htmlspecialchars($popupType, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			$frameClass,
			$body,
		);

		$banner = sprintf(
			'<aside class="iikiti-popup-editor-banner" aria-label="Popup editor navigation"><span><strong>%s</strong> (%s · %s · %s)</span><a href="/admin#/popups">Back to Popups &amp; Banners</a></aside>',
			htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			htmlspecialchars($popupType, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			htmlspecialchars($campaign->getPlacement(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
			htmlspecialchars($campaign->getPurpose(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
		);

		$combinedCss = trim($editorChromeCss."\n".$customCss->stylesheet());
		$locale = '' !== $request->getLocale() ? $request->getLocale() : 'en';

		$html = $twig->render('base/layout.twig', [
			'doc' => ['title' => $title.' — Popup Editor'],
			'iikiti_page_locale' => $locale,
			'iikiti_page_body' => $framedBody,
			'iikiti_editor_noindex' => true,
			'iikiti_use_fragment_composer' => false,
			'iikiti_editor_mode' => true,
			'iikiti_can_edit' => true,
			'iikiti_config' => $config,
			'iikiti_config_json' => null !== $config ? json_encode($config, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) : null,
			'iikiti_icon_font' => false,
			'iikiti_icon_font_paths' => [],
			'iikiti_scope_classes' => [],
			'iikiti_custom_css' => $combinedCss,
			'iikiti_head_html' => [],
			'iikiti_body_classes' => ['iikiti-editor-body'],
			'iikiti_body_before' => [$banner],
			'iikiti_body_after' => [],
			'iikiti_json_blocks' => [],
		]);

		return new Response($html, Response::HTTP_OK, [
			'Content-Type' => 'text/html; charset=UTF-8',
			'Cache-Control' => 'private, no-store',
		]);
	}
}
