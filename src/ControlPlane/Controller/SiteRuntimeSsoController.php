<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ControlPlane\Auth\FederatedSsoService;
use iikiti\CMS\ControlPlane\Crypto\RuntimeKeyVault;
use iikiti\CMS\ControlPlane\Transport\RuntimeHttpClient;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Runtime\RuntimeModeContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Site Runtime browser endpoints for cross-origin login-CSRF-safe Federated
 * Admin SSO handoff (`/_cp/sso/start` -> Control Plane -> `/_cp/sso/redeem`).
 */
final class SiteRuntimeSsoController extends AbstractController
{
	public function __construct(
		private readonly RuntimeModeContext $runtimeMode,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly RuntimeKeyVault $keyVault,
		private readonly RuntimeHttpClient $runtimeHttpClient,
		private readonly FederatedSsoService $ssoService,
		private readonly EntityManagerInterface $entityManager,
		private readonly SiteRepository $siteRepository,
		private readonly UserRepository $userRepository,
		private readonly UserPasswordHasherInterface $passwordHasher,
		private readonly Security $security,
		private readonly TokenStorageInterface $tokenStorage,
		#[Autowire('%kernel.environment%')]
		private readonly string $environment = 'prod',
	) {
	}

	#[Route('/_cp/sso/start', name: 'runtime_sso_start', methods: ['GET'])]
	public function start(Request $request): Response
	{
		if (!$this->runtimeMode->isSiteRuntime()) {
			throw new NotFoundHttpException('Site Runtime SSO endpoint is disabled on this deployment role.');
		}

		$link = $this->fetchLink();
		if (null === $link) {
			return new Response('Site Runtime is not enrolled with a Control Plane.', Response::HTTP_SERVICE_UNAVAILABLE, ['Cache-Control' => 'private, no-store']);
		}

		$state = bin2hex(random_bytes(24));
		$authorizeUrl = sprintf(
			'%s/_cp/control-plane/sso/authorize?runtime_uuid=%s&state=%s',
			rtrim((string) $link['control_plane_url'], '/'),
			rawurlencode((string) $link['runtime_uuid']),
			rawurlencode($state),
		);

		$isSecure = 'prod' === strtolower($this->environment) || $request->isSecure();
		$response = new RedirectResponse($authorizeUrl, Response::HTTP_FOUND);
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('Referrer-Policy', 'no-referrer');
		$response->headers->setCookie(
			Cookie::create(FederatedSsoService::SSO_COOKIE_NAME)->
				withValue($state)->
				withExpires(time() + 120)->
				withPath('/_cp/sso/')->
				withSecure($isSecure)->
				withHttpOnly(true)->
				withSameSite(Cookie::SAMESITE_LAX),
		);

		return $response;
	}

	#[Route('/_cp/sso/redeem', name: 'runtime_sso_redeem', methods: ['GET'])]
	public function redeem(Request $request): Response
	{
		if (!$this->runtimeMode->isSiteRuntime()) {
			throw new NotFoundHttpException('Site Runtime SSO endpoint is disabled on this deployment role.');
		}

		$isSecure = 'prod' === strtolower($this->environment) || $request->isSecure();
		$code = trim($request->query->getString('code', ''));
		$state = trim($request->query->getString('state', ''));
		$cookieState = $request->cookies->getString(FederatedSsoService::SSO_COOKIE_NAME, '');

		if ('' === $code || '' === $state || '' === $cookieState || !hash_equals($cookieState, $state)) {
			return $this->ssoErrorResponse('Invalid or missing SSO CSRF state.', Response::HTTP_FORBIDDEN, $isSecure);
		}

		$link = $this->fetchLink();
		if (null === $link) {
			return $this->ssoErrorResponse('Site Runtime is not enrolled with a Control Plane.', Response::HTTP_SERVICE_UNAVAILABLE, $isSecure);
		}

		$keys = $this->keyVault->unseal((string) $link['runtime_private_keys_sealed']);
		try {
			$exchange = $this->runtimeHttpClient->sendSigned(
				'POST',
				rtrim((string) $link['control_plane_url'], '/').'/_cp/control-plane/sso/exchange',
				(string) $link['runtime_uuid'],
				'control_plane',
				'runtime',
				$keys['ed25519'],
				['code' => $code, 'state' => $state],
				enforceAllowList: false,
			);
		} finally {
			sodium_memzero($keys['ed25519']);
			sodium_memzero($keys['x25519']);
		}

		if (200 !== $exchange['status'] || !is_array($exchange['json'])) {
			return $this->ssoErrorResponse('SSO handoff code exchange rejected.', Response::HTTP_FORBIDDEN, $isSecure);
		}

		$cpKeys = json_decode((string) ($link['control_plane_public_keys_json'] ?? '{}'), true);
		$payloadB64 = is_string($exchange['json']['payload'] ?? null) ? $exchange['json']['payload'] : '';
		$assertion = $this->ssoService->verifyAssertionPayloadOnRuntime(
			$payloadB64,
			is_string($exchange['json']['signature'] ?? null) ? $exchange['json']['signature'] : '',
			is_string($exchange['json']['kid'] ?? null) ? $exchange['json']['kid'] : '',
			(string) $link['runtime_uuid'],
			is_array($cpKeys) ? $cpKeys : [],
		);
		if (null === $assertion) {
			return $this->ssoErrorResponse('SSO assertion verification failed.', Response::HTTP_FORBIDDEN, $isSecure);
		}

		$site = $this->siteRepository->findOneBy(['uuid' => (string) $link['site_uuid']]);
		if (!$site instanceof Site) {
			return $this->ssoErrorResponse('Bound local site was not found.', Response::HTTP_SERVICE_UNAVAILABLE, $isSecure);
		}

		try {
			$localUser = $this->ssoService->provisionAndReconcileUser(
				$this->entityManager,
				$this->userRepository,
				$this->passwordHasher,
				$site,
				$assertion,
			);
		} catch (\Throwable) {
			return $this->ssoErrorResponse('Unable to provision federated site user.', Response::HTTP_FORBIDDEN, $isSecure);
		}

		// Clear any prior session identity before migrating and logging in the verified federated user.
		$this->tokenStorage->setToken(null);
		$request->getSession()->invalidate();
		$this->security->login($localUser, 'form_login', 'main');

		$response = new RedirectResponse('/admin', Response::HTTP_FOUND);
		$this->clearSsoCookie($response, $isSecure);
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('Referrer-Policy', 'no-referrer');

		return $response;
	}

	private function ssoErrorResponse(string $message, int $status, bool $isSecure): Response
	{
		$response = new Response($message, $status, [
			'Cache-Control' => 'private, no-store',
			'Referrer-Policy' => 'no-referrer',
		]);
		$this->clearSsoCookie($response, $isSecure);

		return $response;
	}

	private function clearSsoCookie(Response $response, bool $isSecure): void
	{
		$response->headers->clearCookie(FederatedSsoService::SSO_COOKIE_NAME, '/_cp/sso/', null, $isSecure, true, Cookie::SAMESITE_LAX);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function fetchLink(): ?array
	{
		$linkTable = $this->tableNames->resolve('runtime_control_plane_link');
		$row = $this->connection->fetchAssociative(sprintf('SELECT * FROM %s WHERE id = 1', $linkTable));

		return is_array($row) ? $row : null;
	}
}
