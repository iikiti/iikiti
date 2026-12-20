<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller;

use iikiti\CMS\DigitalAsset\Publish\DigitalAssetDeliveryGuardInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DigitalAssetVariant;
use iikiti\CMS\Entity\DigitalAssetVersion;
use iikiti\CMS\Entity\Object\ExternalDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Repository\DigitalAssetVersionRepository;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SectionAccessDecision;
use iikiti\CMS\Security\SectionAccessEvaluator;
use iikiti\CMS\Service\AssetSignedUrlService;
use iikiti\CMS\Service\AssetStreamResponseFactory;
use iikiti\CMS\Web\BlockEditor\PublicAssetApiProxy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class DigitalAssetFileController extends AbstractController
{
	public function __construct(
		private readonly PublicAssetApiProxy $apiProxy,
		private readonly Security $security,
		private readonly MfaAuthenticationGate $mfaGate,
		#[Autowire('%application_role%')]
		private readonly string $applicationRole,
		private readonly AssetStreamResponseFactory $responseFactory,
		private readonly AssetSignedUrlService $signedUrls,
		private readonly ?DigitalAssetVersionRepository $versions = null,
		private readonly ?SectionAccessEvaluator $sectionAccessEvaluator = null,
		/** @var iterable<DigitalAssetDeliveryGuardInterface> */
		#[AutowireIterator('iikiti.digital_asset_delivery_guard')]
		private readonly iterable $deliveryGuards = [],
	) {
	}

	#[Route('/assets/{publicToken}/{variant}', name: 'digital_asset_file', defaults: ['variant' => 'original'], requirements: ['publicToken' => '[a-f0-9]{64}', 'variant' => '[a-z][a-z0-9_-]{0,63}'], methods: ['GET', 'HEAD'])]
	public function __invoke(
		Request $request,
		string $publicToken,
		string $variant,
		DigitalAssetRepository $assets,
		DigitalAssetVariantRepository $variants,
		SiteRegistry $siteRegistry,
	): Response {
		if ('consumer' === $this->applicationRole) {
			return $this->apiProxy->file($request, $publicToken, $variant);
		}
		$user = $this->security->getUser();

		$site = $siteRegistry::getCurrent();
		$asset = $assets->findPublicTokenForSite($publicToken, $site);
		if (!$asset instanceof AbstractDigitalAsset) {
			throw $this->createNotFoundException();
		}
		if ($asset->isEffectivelyPrivate()) {
			if (!$user instanceof User) {
				throw $this->createAccessDeniedException();
			}
			if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
				throw new AccessDeniedHttpException('Complete the MFA challenge before accessing private assets.');
			}
		}

		return $this->deliverAsset($request, $asset, $variant, $variants, null, false, null);
	}

	#[Route('/assets/signed/{publicToken}/{variant}', name: 'digital_asset_signed_file', defaults: ['variant' => 'original'], requirements: ['publicToken' => '[a-f0-9]{64}', 'variant' => '[a-z][a-z0-9_-]{0,63}'], methods: ['GET', 'HEAD'])]
	public function signed(
		Request $request,
		string $publicToken,
		string $variant,
		DigitalAssetRepository $assets,
		DigitalAssetVariantRepository $variants,
		SiteRegistry $siteRegistry,
	): Response {
		if ('consumer' === $this->applicationRole) {
			return $this->apiProxy->signedFile($request, $publicToken, $variant);
		}

		$site = $siteRegistry::getCurrent();
		$asset = $assets->findPublicTokenForSite($publicToken, $site);
		if (!$asset instanceof AbstractDigitalAsset) {
			throw $this->createNotFoundException();
		}

		$query = $request->query->all();
		$disposition = $query['d'] ?? 'inline';
		$versionParam = $query['v'] ?? null;
		if (!is_string($disposition)) {
			throw $this->createAccessDeniedException('Invalid or expired signed asset URL.');
		}

		$version = null;
		if (null !== $versionParam && '' !== $versionParam) {
			if (!is_string($versionParam) || !ctype_digit($versionParam)) {
				throw $this->createAccessDeniedException('Invalid or expired signed asset URL.');
			}
			$version = (int) $versionParam;
		}

		if (!$this->signedUrls->verifyRequest($request, $asset, $site, $variant)) {
			throw $this->createAccessDeniedException('Invalid or expired signed asset URL.');
		}

		if ($asset->isExpired() && AbstractDigitalAsset::EXPIRY_ACTION_MAKE_PRIVATE === $asset->getExpiryAction()) {
			throw $this->createAccessDeniedException('This asset license has expired.');
		}

		return $this->deliverAsset($request, $asset, $variant, $variants, $disposition, true, $version);
	}

	private function deliverAsset(
		Request $request,
		AbstractDigitalAsset $asset,
		string $variant,
		DigitalAssetVariantRepository $variants,
		?string $forcedDisposition,
		bool $isSigned,
		?int $version = null,
	): Response {
		$effectiveVisibility = $asset->isEffectivelyPrivate() ?
			AbstractDigitalAsset::VISIBILITY_PRIVATE :
			$asset->getVisibility();

		$folderRestricted = false;
		if (null !== $this->sectionAccessEvaluator) {
			$user = $this->security->getUser();
			$authenticatedUser = ($user instanceof User && $this->mfaGate->allowsFullyAuthenticatedUser()) ? $user : null;
			$folder = $asset->getFolder();
			$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
			$decision = null !== $folder ?
				$this->sectionAccessEvaluator->evaluate($authenticatedUser, $folder, $currentSite) :
				$this->sectionAccessEvaluator->evaluateSiteDefault($authenticatedUser, $currentSite);

			if (!$isSigned) {
				if (SectionAccessDecision::REQUIRE_LOGIN === $decision) {
					throw new UnauthorizedHttpException('Bearer', 'Authentication required to access this asset.');
				}
				if (SectionAccessDecision::DENY_FORBIDDEN === $decision) {
					throw new AccessDeniedHttpException('You do not have access to this asset folder.');
				}
			}

			$isPublic = null !== $folder ?
				$this->sectionAccessEvaluator->isPubliclyAccessible($folder, $currentSite) :
				!\iikiti\CMS\Value\IntranetSiteConfig::fromSite($currentSite)->isIntranetMode();
			if (!$isPublic) {
				$folderRestricted = true;
				$effectiveVisibility = AbstractDigitalAsset::VISIBILITY_PRIVATE;
			}
		}

		if ($asset instanceof ExternalDigitalAsset) {
			if (null === $asset->getExternalUri()) {
				throw $this->createNotFoundException();
			}
			$redirect = $this->redirect($asset->getExternalUri(), Response::HTTP_FOUND);
			if ($isSigned || AbstractDigitalAsset::VISIBILITY_PRIVATE === $effectiveVisibility) {
				$redirect->headers->set('Cache-Control', 'private, no-store');
			}
			if ($folderRestricted) {
				$redirect->headers->set('CDN-Cache-Control', 'private, no-store');
				$redirect->headers->set('Vary', 'Cookie, Authorization, X-AUTH-TOKEN');
				$redirect->headers->set('X-Robots-Tag', 'noindex, nofollow');
			}

			return $redirect;
		}

		if (null !== $version) {
			if ('original' !== $variant && $version !== $asset->getCurrentVersion()) {
				throw $this->createNotFoundException();
			}

			$versionRecord = $this->versions?->findByAssetAndVersion($asset, $version);
			if (!$versionRecord instanceof DigitalAssetVersion) {
				throw $this->createNotFoundException();
			}

			$actor = $this->security->getUser();
			$actorUser = $actor instanceof User ? $actor : null;
			foreach ($this->deliveryGuards as $deliveryGuard) {
				$deliveryGuard->assertCanDeliver($asset, $versionRecord->getChecksum(), $version, $actorUser);
			}

			if ('original' === $variant) {
				$response = $this->responseFactory->createResponse(
					$request,
					$versionRecord->getStorageKey(),
					$versionRecord->getMimeType(),
					$versionRecord->getOriginalName(),
					$effectiveVisibility,
					$versionRecord->getChecksum(),
					(int) $versionRecord->getSize(),
					$forcedDisposition,
					$isSigned,
				);
				if ($folderRestricted) {
					$response->headers->set('CDN-Cache-Control', 'private, no-store');
					$response->headers->set('Vary', 'Cookie, Authorization, X-AUTH-TOKEN');
					$response->headers->set('X-Robots-Tag', 'noindex, nofollow');
				}

				return $response;
			}
		}

		// Always check delivery guards against the source asset checksum (never a derived variant's checksum).
		$actor = $this->security->getUser();
		$actorUser = $actor instanceof User ? $actor : null;
		foreach ($this->deliveryGuards as $deliveryGuard) {
			$deliveryGuard->assertCanDeliver($asset, $asset->getChecksum(), $version, $actorUser);
		}

		if ('original' === $variant) {
			$key = $asset->getStorageKey();
			$mimeType = $asset->getMimeType();
			$filename = $asset->getOriginalName() ?? $asset->getTitle();
			$checksum = $asset->getChecksum();
			$rawSize = $asset->getSize();
			$size = null !== $rawSize ? (int) $rawSize : null;
		} else {
			$record = $variants->findByAssetAndKey($asset, $variant);
			if (!$record instanceof DigitalAssetVariant) {
				throw $this->createNotFoundException();
			}
			$key = $record->getStorageKey();
			$mimeType = $record->getMimeType();
			$filename = $asset->getTitle().'-'.$record->getKey();
			$checksum = $record->getChecksum();
			$size = (int) $record->getSize();
		}

		if (null === $key) {
			throw $this->createNotFoundException();
		}

		$response = $this->responseFactory->createResponse(
			$request,
			$key,
			$mimeType,
			$filename,
			$effectiveVisibility,
			$checksum,
			$size,
			$forcedDisposition,
			$isSigned,
		);
		if ($folderRestricted) {
			$response->headers->set('CDN-Cache-Control', 'private, no-store');
			$response->headers->set('Vary', 'Cookie, Authorization, X-AUTH-TOKEN');
			$response->headers->set('X-Robots-Tag', 'noindex, nofollow');
		}

		return $response;
	}
}
