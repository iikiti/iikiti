<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Controller\Api\Public;

use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Web\Taxonomy\TaxonomyService;
use iikiti\Extension\Directory\Entity\DirectorySubmissionProfile;
use iikiti\Extension\Directory\Repository\DirectorySubmissionProfileRepository;
use iikiti\Extension\Directory\Service\DirectoryOwnerEditService;
use iikiti\Extension\Directory\Service\DirectoryOwnerEditTokenManager;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[RequiresPlugin('iikiti-directory')]
#[Route('/api/directory/public/edit')]
final class DirectoryOwnerEditController extends AppController
{
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly DirectoryOwnerEditTokenManager $tokenManager,
		private readonly DirectorySubmissionProfileRepository $profiles,
		private readonly CustomContentEntryRepository $entries,
		private readonly TaxonomyService $taxonomyService,
		private readonly DirectoryOwnerEditService $editService,
		#[Autowire(service: 'limiter.forms_submit_ip')]
		private readonly RateLimiterFactory $ipLimiter,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_directory_public_edit_show_header', methods: ['GET'])]
	#[Route('/{token}', name: 'api_directory_public_edit_show', methods: ['GET'])]
	public function show(Request $request, ?string $token = null): JsonResponse
	{
		if (!SiteRegistry::hasCurrent() || (int) (SiteRegistry::getCurrent()->getId() ?? 0) <= 0) {
			return $this->secureJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) SiteRegistry::getCurrent()->getId();
		$clientIp = $request->getClientIp() ?? '0.0.0.0';
		if (!$this->ipLimiter->create('dir_edit_get:'.$siteId.':'.$clientIp)->consume()->isAccepted()) {
			return $this->secureJson(['error' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$resolvedToken = $this->extractToken($request, $token);
		if (null === $resolvedToken) {
			return $this->secureJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$tok = $this->tokenManager->resolveAndVerify($resolvedToken, $siteId, consumeUse: false);
		$profile = $this->profiles->findOneBy(['id' => $tok->getProfileId(), 'siteId' => $siteId]);
		$entry = $this->entries->find($tok->getEntryId());
		if (!$profile instanceof DirectorySubmissionProfile || !$entry instanceof CustomContentEntry || (int) $entry->getSiteId() !== $siteId) {
			return $this->secureJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$allowedTargets = $this->allowedFieldTargets($profile);
		$values = [];
		foreach ($entry->getProperties() as $prop) {
			if (!$prop->isSecret() && in_array($prop->getName(), $allowedTargets, true)) {
				$values[$prop->getName()] = $prop->getValue();
			}
		}

		return $this->secureJson([
			'entryId' => (int) $entry->getId(),
			'title' => $entry->getTitle(),
			'publishState' => $entry->getPublishState() ?? 'draft',
			'editPolicy' => $profile->getEditPolicy(),
			'values' => $values,
			'termIds' => $this->taxonomyService->getTermIdsForObject((int) $entry->getId()),
			'expiresAt' => $tok->getExpiresAt()->format(\DateTimeInterface::ATOM),
		]);
	}

	#[Route('', name: 'api_directory_public_edit_patch_header', methods: ['PATCH'])]
	#[Route('/{token}', name: 'api_directory_public_edit_patch', methods: ['PATCH'])]
	public function patch(Request $request, ?string $token = null): JsonResponse
	{
		if ('cross-site' === strtolower($request->headers->get('Sec-Fetch-Site', ''))) {
			return $this->secureJson(['error' => 'Cross-site requests are forbidden.'], Response::HTTP_FORBIDDEN);
		}
		if (!str_contains(strtolower($request->headers->get('Content-Type', '')), 'application/json')) {
			return $this->secureJson(['error' => 'Content-Type must be application/json.'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
		}
		if (!SiteRegistry::hasCurrent() || (int) (SiteRegistry::getCurrent()->getId() ?? 0) <= 0) {
			return $this->secureJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) SiteRegistry::getCurrent()->getId();
		$clientIp = $request->getClientIp() ?? '0.0.0.0';
		if (!$this->ipLimiter->create('dir_edit_patch:'.$siteId.':'.$clientIp)->consume()->isAccepted()) {
			return $this->secureJson(['error' => 'Too many requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$resolvedToken = $this->extractToken($request, $token);
		if (null === $resolvedToken) {
			return $this->secureJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		// Verify WITHOUT consuming use_count first so 400/403/422 errors do not burn single-use tokens.
		$tok = $this->tokenManager->resolveAndVerify($resolvedToken, $siteId, consumeUse: false);
		$profile = $this->profiles->findOneBy(['id' => $tok->getProfileId(), 'siteId' => $siteId]);
		if (!$profile instanceof DirectorySubmissionProfile) {
			return $this->secureJson(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$decoded = json_decode($request->getContent(), true);
		if (!is_array($decoded)) {
			return $this->secureJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$result = $this->editService->applyOwnerEdit(
			$profile,
			$siteId,
			$tok->getEntryId(),
			$decoded,
			actorType: 'system',
		);

		// Consume token use only after policy & payload validation succeed.
		$this->tokenManager->resolveAndVerify($resolvedToken, $siteId, consumeUse: true);

		return $this->secureJson($result);
	}

	private function extractToken(Request $request, ?string $pathToken): ?string
	{
		$header = trim($request->headers->get('X-Directory-Edit-Token', ''));
		if ('' !== $header) {
			return $header;
		}
		$auth = trim($request->headers->get('Authorization', ''));
		if (str_starts_with(strtolower($auth), 'bearer ')) {
			$bearer = trim(substr($auth, 7));
			if ('' !== $bearer) {
				return $bearer;
			}
		}
		if (null !== $pathToken && '' !== trim($pathToken)) {
			return trim($pathToken);
		}

		return null;
	}

	/** @return list<string> */
	private function allowedFieldTargets(DirectorySubmissionProfile $profile): array
	{
		$targets = array_values(array_map('trim', $profile->getFieldMap()));
		$geo = $profile->getGeoMap();
		if (is_string($geo['targetLatField'] ?? null) && '' !== trim($geo['targetLatField'])) {
			$targets[] = trim($geo['targetLatField']);
		}
		if (is_string($geo['targetLngField'] ?? null) && '' !== trim($geo['targetLngField'])) {
			$targets[] = trim($geo['targetLngField']);
		}

		return array_values(array_unique(array_filter($targets, static fn (string $t): bool => '' !== $t)));
	}

	/** @param array<string,mixed> $data */
	private function secureJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = $this->json($data, $status);
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');
		$response->headers->set('Referrer-Policy', 'no-referrer');

		return $response;
	}
}
