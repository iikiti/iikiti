<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Controller;

use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Web\BlockEditor\PublicAssetApiProxy;
use iikiti\Extension\Pwa\Manifest\WebManifestBuilder;
use iikiti\Extension\Pwa\Settings\PwaSettingsSchemaProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PwaPublicController extends AbstractController
{
	public function __construct(
		private readonly PluginActivationChecker $activationChecker,
		private readonly SettingsManager $settingsManager,
		private readonly WebManifestBuilder $manifestBuilder,
		private readonly ConsentGateInterface $consentGate,
		private readonly ?DatabaseCacheManager $cacheManager = null,
		private readonly ?PublicAssetApiProxy $assetProxy = null,
		private readonly ?ProfilerTimer $timer = null,
		#[Autowire('%application_role%')]
		private readonly string $applicationRole = 'api',
	) {
	}

	#[Route('/manifest.webmanifest', name: 'pwa_web_manifest', methods: ['GET', 'HEAD'], priority: 50)]
	#[Route('/api/public/pwa/manifest', name: 'api_public_pwa_manifest', methods: ['GET', 'HEAD'], priority: 50)]
	public function manifest(Request $request): Response
	{
		if ('consumer' === $this->applicationRole && '/api/public/pwa/manifest' !== $request->getPathInfo() && null !== $this->assetProxy) {
			return $this->assetProxy->pwaDocument($request, 'manifest');
		}

		$resolved = $this->resolveEnabledSiteAndValues();
		if (null === $resolved) {
			return new Response('', Response::HTTP_NOT_FOUND, ['Cache-Control' => 'no-store']);
		}

		[$site, $values] = $resolved;
		$siteId = (int) $site->getId();
		$compute = function () use ($site, $values): string {
			$build = fn (): array => $this->manifestBuilder->build($site, $values);
			$manifest = null !== $this->timer ? $this->timer->measure('iikiti.pwa.manifest', $build, 'pwa') : $build();

			return json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		};

		$json = null !== $this->cacheManager ?
			$this->cacheManager->getOrSet('pwa_manifest_'.$siteId, $compute, ['pwa_site_'.$siteId], 300) :
			$compute();
		$etag = '"'.hash('sha256', $json).'"';

		$response = new Response($json, Response::HTTP_OK, [
			'Content-Type' => 'application/manifest+json; charset=utf-8',
			'Cache-Control' => 'public, max-age=300',
			'Vary' => 'Host, X-SITE-HOST',
			'ETag' => $etag,
		]);
		$response->isNotModified($request);

		return $response;
	}

	#[Route('/_pwa/config', name: 'pwa_public_config', methods: ['GET', 'HEAD'], priority: 50)]
	#[Route('/api/public/pwa/config', name: 'api_public_pwa_config', methods: ['GET', 'HEAD'], priority: 50)]
	public function config(Request $request): Response
	{
		if ('consumer' === $this->applicationRole && '/api/public/pwa/config' !== $request->getPathInfo() && null !== $this->assetProxy) {
			return $this->assetProxy->pwaDocument($request, 'config');
		}

		$resolved = $this->resolveEnabledSiteAndValues();
		if (null === $resolved) {
			return new JsonResponse(['error' => 'not_found'], Response::HTTP_NOT_FOUND, ['Cache-Control' => 'no-store']);
		}

		[$site, $values] = $resolved;
		$siteId = (int) $site->getId();
		$compute = function () use ($siteId, $values): string {
			$promptMode = (string) ($values['promptMode'] ?? 'manual');
			if (!in_array($promptMode, ['manual', 'soft_banner', 'floating_button'], true)) {
				$promptMode = 'manual';
			}

			$payload = [
				'enabled' => true,
				'offlineEnabled' => (bool) ($values['offlineEnabled'] ?? false),
				'requireFunctionalConsent' => (bool) ($values['requireFunctionalConsent'] ?? true),
				'consentEnforced' => $this->consentGate->isEnforcedForSite($siteId),
				'cacheVersion' => max(1, (int) ($values['cacheVersion'] ?? 1)),
				'swUrl' => '/sw.js',
				'promptMode' => $promptMode,
				'promptDelaySeconds' => max(0, min(300, (int) ($values['promptDelaySeconds'] ?? 15))),
				'promptTitle' => (string) ($values['promptTitle'] ?? 'Install app'),
				'promptMessage' => (string) ($values['promptMessage'] ?? ''),
				'iosInstructions' => (bool) ($values['iosInstructions'] ?? true),
			];

			return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		};

		$json = null !== $this->cacheManager ?
			$this->cacheManager->getOrSet('pwa_config_'.$siteId, $compute, ['pwa_site_'.$siteId], 300) :
			$compute();
		$etag = '"'.hash('sha256', $json).'"';
		$response = new Response($json, Response::HTTP_OK, [
			'Content-Type' => 'application/json; charset=utf-8',
			'Cache-Control' => 'public, max-age=300',
			'Vary' => 'Host, X-SITE-HOST',
			'ETag' => $etag,
		]);
		$response->isNotModified($request);

		return $response;
	}

	#[Route('/_pwa/offline', name: 'pwa_offline_fallback', methods: ['GET', 'HEAD'], priority: 50)]
	#[Route('/api/public/pwa/offline', name: 'api_public_pwa_offline', methods: ['GET', 'HEAD'], priority: 50)]
	public function offline(Request $request): Response
	{
		if ('consumer' === $this->applicationRole && '/api/public/pwa/offline' !== $request->getPathInfo() && null !== $this->assetProxy) {
			return $this->assetProxy->pwaDocument($request, 'offline');
		}

		$resolved = $this->resolveEnabledSiteAndValues();
		if (null === $resolved) {
			return new Response('Offline', Response::HTTP_NOT_FOUND, ['Cache-Control' => 'no-store']);
		}

		[$site, $values] = $resolved;
		if (false === ($values['offlineEnabled'] ?? false)) {
			return new Response('Offline', Response::HTTP_NOT_FOUND, ['Cache-Control' => 'no-store']);
		}

		$rawTitle = $site->getProperties()->get('title')?->getValue() ?? $site->getProperties()->get('name')?->getValue();
		$siteName = $this->esc(is_string($rawTitle) && '' !== trim($rawTitle) ? trim($rawTitle) : 'Site');
		$rawLocale = $site->getProperties()->get('locale')?->getValue();
		$siteLocale = $this->esc(is_string($rawLocale) && '' !== trim($rawLocale) ? trim($rawLocale) : 'en');
		$heading = $this->esc((string) ($values['offlineHeading'] ?? 'You are offline'));
		$message = $this->esc((string) ($values['offlineMessage'] ?? 'Check your connection and try again.'));
		$themeColor = WebManifestBuilder::normalizeHexColor((string) ($values['themeColor'] ?? ''), '#1e293b');
		$backgroundColor = WebManifestBuilder::normalizeHexColor((string) ($values['backgroundColor'] ?? ''), '#ffffff');
		$btnTextColor = self::highContrastForeground($themeColor);
		$headingColor = self::contrastRatio($themeColor, '#ffffff') >= 4.5 ? $themeColor : '#0f172a';
		$headingColorDark = self::contrastRatio($themeColor, '#1e293b') >= 4.5 ? $themeColor : '#f1f5f9';

		$logoUrl = $this->manifestBuilder->resolvePublicAssetUrl($site, $values, 'offlineLogoAssetId');
		$logoHtml = null !== $logoUrl ?
			'<img class="logo" src="'.$this->esc($logoUrl).'" alt="'.$siteName.'">' :
			'';

		$css = ':root{color-scheme:light dark}'.
			'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;font-family:system-ui,-apple-system,sans-serif;background:'.$backgroundColor.';color:#0f172a;padding:1.5rem;box-sizing:border-box}'.
			'.card{max-width:28rem;width:100%;text-align:center;border:1px solid #e2e8f0;border-top:4px solid '.$themeColor.';border-radius:1rem;padding:2rem;background:#fff;box-shadow:0 10px 30px rgba(15,23,42,.06)}'.
			'.logo{max-width:6rem;max-height:4rem;margin:0 auto 1rem;display:block;object-fit:contain}'.
			'h1{font-size:1.5rem;margin:0 0 .75rem;color:'.$headingColor.'}'.
			'p{font-size:1rem;line-height:1.5;color:#475569;margin:0 0 1.5rem}'.
			'.actions{display:flex;gap:.75rem;justify-content:center;flex-wrap:wrap}'.
			'.btn,.link{min-height:2.75rem;display:inline-flex;align-items:center;justify-content:center;padding:0 1.25rem;border-radius:.5rem;text-decoration:none;font-weight:600;box-sizing:border-box}'.
			'.btn{background:'.$themeColor.';color:'.$btnTextColor.'}'.
			'.link{border:1px solid #cbd5e1;color:#334155;background:transparent}'.
			'.btn:focus-visible,.link:focus-visible{outline:2px solid '.$headingColor.';outline-offset:2px}'.
			'@media(prefers-color-scheme:dark){body{background:#0f172a;color:#f1f5f9}.card{background:#1e293b;border-color:#334155}h1{color:'.$headingColorDark.'}p{color:#cbd5e1}.link{border-color:#475569;color:#e2e8f0}}';
		$styleHash = base64_encode(hash('sha256', $css, true));

		$html = '<!doctype html><html lang="'.$siteLocale.'"><head>'.
			'<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'.
			'<meta name="theme-color" content="'.$themeColor.'">'.
			'<title>'.$heading.' — '.$siteName.'</title>'.
			'<style>'.$css.'</style></head>'.
			'<body><main class="card">'.$logoHtml.
			'<h1>'.$heading.'</h1><p>'.$message.'</p>'.
			'<div class="actions"><a class="btn" href="">Try again</a><a class="link" href="/">Go to homepage</a></div>'.
			'</main></body></html>';

		$request->attributes->set('_iikiti_edge_csp_hash_mode', true);
		$etag = '"'.hash('sha256', $html).'"';

		$response = new Response($html, Response::HTTP_OK, [
			'Content-Type' => 'text/html; charset=utf-8',
			'Cache-Control' => 'public, max-age=300',
			'Vary' => 'Host, X-SITE-HOST',
			'ETag' => $etag,
			'X-Iikiti-Offline' => 'allow',
			'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'sha256-{$styleHash}'",
		]);
		$response->isNotModified($request);

		return $response;
	}

	public static function highContrastForeground(string $hexBackground): string
	{
		return self::contrastRatio($hexBackground, '#ffffff') >= self::contrastRatio($hexBackground, '#0f172a') ?
			'#ffffff' :
			'#0f172a';
	}

	public static function contrastRatio(string $hexA, string $hexB): float
	{
		$lumA = self::relativeLuminance($hexA);
		$lumB = self::relativeLuminance($hexB);
		$lighter = max($lumA, $lumB);
		$darker = min($lumA, $lumB);

		return ($lighter + 0.05) / ($darker + 0.05);
	}

	private static function relativeLuminance(string $hex): float
	{
		$hex = ltrim($hex, '#');
		if (6 !== strlen($hex)) {
			return 0.0;
		}
		$channels = [];
		for ($i = 0; $i < 6; $i += 2) {
			$c = hexdec(substr($hex, $i, 2)) / 255.0;
			$channels[] = $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
		}

		return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
	}

	/** @return array{Site, array<string, mixed>}|null */
	private function resolveEnabledSiteAndValues(): ?array
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			return null;
		}
		$site = SiteRegistry::getCurrent();
		if (null === $site->getId() || IntranetSiteConfig::fromSite($site)->isIntranetMode()) {
			return null;
		}
		if (!$this->activationChecker->isActiveForSite(PwaSettingsSchemaProvider::PLUGIN_SLUG, $site)) {
			return null;
		}

		$settings = $this->settingsManager->read(SettingsScope::Site, (int) $site->getId(), PwaSettingsSchemaProvider::NAMESPACE);
		$values = is_array($settings['values'] ?? null) ? $settings['values'] : [];
		if (false === ($values['enabled'] ?? false)) {
			return null;
		}

		return [$site, $values];
	}

	private function esc(string $value): string
	{
		return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}
}
