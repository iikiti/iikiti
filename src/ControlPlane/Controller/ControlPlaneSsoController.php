<?php

declare(strict_types=1);

namespace iikiti\CMS\ControlPlane\Controller;

use Doctrine\DBAL\Connection;
use iikiti\CMS\ControlPlane\Auth\FederatedSsoService;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Runtime\RuntimeModeContext;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Control Plane browser endpoint for initiating Federated Admin SSO handoff
 * after verifying deployment role, full MFA authentication, and site access.
 */
final class ControlPlaneSsoController extends AbstractController
{
	public function __construct(
		private readonly RuntimeModeContext $runtimeMode,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SiteRepository $siteRepository,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly MfaAuthenticationGate $mfaGate,
		private readonly FederatedSsoService $ssoService,
	) {
	}

	#[Route('/_cp/control-plane/sso/authorize', name: 'cp_sso_authorize', methods: ['GET'])]
	public function authorize(Request $request): Response
	{
		if (!$this->runtimeMode->isControlPlane()) {
			throw new NotFoundHttpException('Control Plane SSO endpoint is disabled on this deployment role.');
		}

		$user = $this->getUser();
		if (!$user instanceof User || !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			throw new AccessDeniedHttpException('Full MFA-verified authentication is required.');
		}

		$runtimeUuid = trim($request->query->getString('runtime_uuid', ''));
		$state = trim($request->query->getString('state', ''));
		if ('' === $runtimeUuid || '' === $state) {
			return new Response('Missing runtime_uuid or state.', Response::HTTP_BAD_REQUEST, ['Cache-Control' => 'private, no-store']);
		}

		$runtimesTable = $this->tableNames->resolve('cp_site_runtimes');
		$siteId = $this->connection->fetchOne(
			sprintf("SELECT site_id FROM %s WHERE runtime_uuid = :uuid AND status = 'active'", $runtimesTable),
			['uuid' => $runtimeUuid],
		);
		if (false === $siteId) {
			return new Response('Unknown or inactive Site Runtime.', Response::HTTP_NOT_FOUND, ['Cache-Control' => 'private, no-store']);
		}

		$site = $this->siteRepository->find((int) $siteId);
		if (!$site instanceof Site || !$this->siteAccessPolicy->canManageSite($user, $site)) {
			throw new AccessDeniedHttpException('You do not have permission to manage this site.');
		}

		// Derive roles strictly for the target site (never leak cross-site/global roles).
		$siteRoles = $this->siteAccessPolicy->isGlobalAdmin($user) ?
			['ROLE_ADMIN'] :
			array_values(array_map(
				static fn (mixed $role): string => $role instanceof \BackedEnum ? (string) $role->value : (string) $role,
				$user->getSiteRoles((int) $site->getId()),
			));

		$handoff = $this->ssoService->createHandoffCode($runtimeUuid, $state, $user, $siteRoles);
		$redirectUrl = sprintf(
			'%s/_cp/sso/redeem?code=%s&state=%s',
			$handoff['runtimeBaseUrl'],
			rawurlencode($handoff['code']),
			rawurlencode($state),
		);

		$response = new RedirectResponse($redirectUrl, Response::HTTP_FOUND);
		$response->headers->set('Cache-Control', 'private, no-store');
		$response->headers->set('Referrer-Policy', 'no-referrer');

		return $response;
	}
}
