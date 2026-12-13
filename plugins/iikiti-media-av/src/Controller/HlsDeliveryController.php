<?php

declare(strict_types=1);

namespace iikiti\Extension\MediaAv\Controller;

use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Security\GuestApiUser;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Service\AssetStreamResponseFactory;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\CMS\Web\BlockEditor\PublicAssetApiProxy;
use iikiti\Extension\MediaAv\Service\HlsTranscoder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Delivers HLS playlists (.m3u8) and MPEG-TS segments (.ts) while enforcing
 * plugin activation, MFA completion, site access grants, consumer proxying,
 * effective license privacy, and extension/MIME consistency.
 */
final class HlsDeliveryController extends AbstractController
{
	public function __construct(
		private readonly Security $security,
		private readonly MfaAuthenticationGate $mfaGate,
		private readonly AssetStreamResponseFactory $responseFactory,
		private readonly ?PublicAssetApiProxy $apiProxy = null,
		#[Autowire('%application_role%')]
		private readonly string $applicationRole = 'standalone',
		private readonly ?PluginActivationChecker $activationChecker = null,
		private readonly ?SectionAccessEvaluator $sectionAccessEvaluator = null,
	) {
	}

	#[Route(
		'/assets/{publicToken}/hls/{segment}',
		name: 'media_av_hls_delivery',
		requirements: [
			'publicToken' => '[a-f0-9]{64}',
			'segment' => '[a-z0-9][a-z0-9_-]{0,55}\.(?:m3u8|ts)',
		],
		methods: ['GET', 'HEAD'],
	)]
	public function __invoke(
		Request $request,
		string $publicToken,
		string $segment,
		DigitalAssetRepository $assets,
		DigitalAssetVariantRepository $variants,
		SiteRegistry $siteRegistry,
	): Response {
		if ('consumer' === $this->applicationRole && null !== $this->apiProxy) {
			return $this->apiProxy->hls($request, $publicToken, $segment);
		}

		return $this->deliverHls($request, $publicToken, $segment, $assets, $variants, $siteRegistry);
	}

	#[RequiresPlugin('iikiti-media-av')]
	#[Route(
		'/api/public/assets/{publicToken}/hls/{segment}',
		name: 'api_public_asset_media_av_hls',
		requirements: [
			'publicToken' => '[a-f0-9]{64}',
			'segment' => '[a-z0-9][a-z0-9_-]{0,55}\.(?:m3u8|ts)',
		],
		methods: ['GET', 'HEAD'],
	)]
	public function publicApi(
		Request $request,
		string $publicToken,
		string $segment,
		DigitalAssetRepository $assets,
		DigitalAssetVariantRepository $variants,
		SiteRegistry $siteRegistry,
	): Response {
		$user = $this->security->getUser();
		if (!$user instanceof User && !$user instanceof GuestApiUser) {
			throw new AccessDeniedHttpException('A site-scoped API credential is required.');
		}
		if ($user instanceof GuestApiUser) {
			$domain = $siteRegistry::getCurrent()->getProperties()->get(Site::DOMAIN_PROPERTY_KEY)?->getValue();
			if (!is_string($domain) || 0 !== strcasecmp($user->getSiteHost(), $domain)) {
				throw new AccessDeniedHttpException('Guest API credential is scoped to another site.');
			}
		}
		if ($user instanceof User) {
			$user->setCurrentSite($siteRegistry::getCurrent());
		}

		return $this->deliverHls($request, $publicToken, $segment, $assets, $variants, $siteRegistry);
	}

	private function deliverHls(
		Request $request,
		string $publicToken,
		string $segment,
		DigitalAssetRepository $assets,
		DigitalAssetVariantRepository $variants,
		SiteRegistry $siteRegistry,
	): Response {
		if (null !== $this->activationChecker && !$this->activationChecker->isActive('iikiti-media-av')) {
			throw $this->createNotFoundException();
		}

		$user = $this->security->getUser();

		$site = $siteRegistry::getCurrent();
		$asset = $assets->findPublicTokenForSite($publicToken, $site);
		if (!$asset instanceof AbstractDigitalAsset) {
			throw $this->createNotFoundException();
		}

		$isEffectivelyPrivate = $asset->isEffectivelyPrivate();
		$effectiveVisibility = $isEffectivelyPrivate ?
			AbstractDigitalAsset::VISIBILITY_PRIVATE :
			$asset->getVisibility();
		if ($isEffectivelyPrivate) {
			if (!$user instanceof User) {
				throw $this->createAccessDeniedException();
			}
			if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
				throw new AccessDeniedHttpException('Complete the MFA challenge before accessing private assets.');
			}
		}

		$folderRestricted = false;
		if (null !== $this->sectionAccessEvaluator) {
			$authenticatedUser = ($user instanceof User && $this->mfaGate->allowsFullyAuthenticatedUser()) ? $user : null;
			$folder = $asset->getFolder();
			$decision = null !== $folder ?
				$this->sectionAccessEvaluator->evaluate($authenticatedUser, $folder, $site) :
				$this->sectionAccessEvaluator->evaluateSiteDefault($authenticatedUser, $site);

			if (SectionAccessDecision::REQUIRE_LOGIN === $decision) {
				throw new UnauthorizedHttpException('Bearer', 'Authentication required to access this asset.');
			}
			if (SectionAccessDecision::DENY_FORBIDDEN === $decision) {
				throw new AccessDeniedHttpException('You do not have access to this asset folder.');
			}

			$isPublic = null !== $folder ?
				$this->sectionAccessEvaluator->isPubliclyAccessible($folder, $site) :
				!IntranetSiteConfig::fromSite($site)->isIntranetMode();
			if (!$isPublic) {
				$folderRestricted = true;
				$effectiveVisibility = AbstractDigitalAsset::VISIBILITY_PRIVATE;
			}
		}

		$variantKey = HlsTranscoder::variantKeyForSegment($segment);
		if (null === $variantKey) {
			throw $this->createNotFoundException();
		}

		$record = $variants->findByAssetAndKey($asset, $variantKey);
		if (!$record instanceof DigitalAssetVariant) {
			throw $this->createNotFoundException();
		}

		$expectedMime = str_ends_with($segment, '.m3u8') ?
			HlsTranscoder::PLAYLIST_MIME_TYPE :
			HlsTranscoder::SEGMENT_MIME_TYPE;
		if (strtolower(trim($record->getMimeType())) !== $expectedMime) {
			throw $this->createNotFoundException();
		}

		$response = $this->responseFactory->createResponse(
			$request,
			$record->getStorageKey(),
			$record->getMimeType(),
			$segment,
			$effectiveVisibility,
			$record->getChecksum(),
			(int) $record->getSize(),
			null,
			false,
			true,
			!str_ends_with($segment, '.m3u8'),
		);

		if ($folderRestricted) {
			$response->headers->set('CDN-Cache-Control', 'private, no-store');
			$response->headers->set('Vary', 'Cookie, Authorization, X-AUTH-TOKEN');
			$response->headers->set('X-Robots-Tag', 'noindex, nofollow');
		}

		return $response;
	}
}
