<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Controller;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Storage\AssetStorageInterface;
use iikiti\CMS\Web\BlockEditor\PublicAssetApiProxy;
use iikiti\Extension\Fonts\Repository\FontFamilyRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves self-hosted WOFF2 font binaries under `/plugin-assets/iikiti-fonts/f/{token}.woff2`
 * (and `/api/public/plugin-assets/iikiti-fonts/f/{token}.woff2` for Consumer-mode parity).
 *
 * Mounted at priority 10 so it matches ahead of `PublicPluginAssetController`.
 */
#[AsController]
final class FontAssetController extends AbstractController
{
	public const string PLUGIN_SLUG = 'iikiti-fonts';

	public function __construct(
		private readonly FontFamilyRepository $repository,
		private readonly AssetStorageInterface $storage,
		#[Autowire('%application_role%')]
		private readonly string $applicationRole = 'all',
		private readonly ?PublicAssetApiProxy $apiProxy = null,
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
	}

	#[Route('/plugin-assets/iikiti-fonts/f/{token}.woff2', name: 'iikiti_fonts_asset', requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET', 'HEAD'], priority: 10)]
	#[Route('/api/public/plugin-assets/iikiti-fonts/f/{token}.woff2', name: 'api_public_asset_fonts', requirements: ['token' => '[a-f0-9]{64}'], methods: ['GET', 'HEAD'], priority: 10)]
	public function serve(Request $request, string $token): Response
	{
		if (1 !== preg_match('/^[a-f0-9]{64}$/D', $token)) {
			throw $this->createNotFoundException('Invalid font token.');
		}

		// Consumer runtime is DB-less: proxy directly to the API runtime.
		if ('consumer' === $this->applicationRole && null !== $this->apiProxy) {
			return $this->apiProxy->pluginAsset($request, self::PLUGIN_SLUG, 'f/'.$token.'.woff2');
		}

		$site = SiteRegistry::isInitialized() && SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null !== $this->activationChecker) {
			$active = null !== $site ?
				$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site) :
				$this->activationChecker->isActive(self::PLUGIN_SLUG);
			if (!$active) {
				throw $this->createNotFoundException('Web Fonts plugin is not active.');
			}
		}

		$binary = $this->repository->findBinaryByTokenForSite($token, $site);
		if (null === $binary || !$this->storage->exists($binary->storageKey)) {
			throw $this->createNotFoundException('Font asset not found.');
		}

		$response = new StreamedResponse();
		$response->setEtag('"'.$token.'"');
		$response->headers->set('Content-Type', 'font/woff2');
		$response->headers->set('Cache-Control', 'public, max-age=31536000, immutable');
		$response->headers->set('X-Content-Type-Options', 'nosniff');
		$response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
		if ($binary->bytes > 0) {
			$response->headers->set('Content-Length', (string) $binary->bytes);
		}

		if ($response->isNotModified($request)) {
			return $response;
		}

		$storageKey = $binary->storageKey;
		$isHead = $request->isMethod('HEAD');
		$response->setCallback(function () use ($storageKey, $isHead): void {
			if ($isHead) {
				return;
			}
			$stream = $this->storage->readStream($storageKey);
			try {
				fpassthru($stream);
			} finally {
				fclose($stream);
			}
		});

		return $response;
	}
}
