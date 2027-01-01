<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Page;

use iikiti\CMS\Api\AuthenticationApi;
use iikiti\CMS\Authentication\Login\LoginOptionRegistry;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Authentication controller.
 */
#[AsController]
class AuthenticationController extends AppController
{
	#[Route('/login', name: 'html_login', methods: ['GET'])]
	public function html_login(
		Request $request,
		SessionInterface $session,
		AuthenticationApi $authApi,
		?LoginOptionRegistry $loginOptions = null,
	): Response {
		$authInfo = $authApi->getAuthenticationInfo();
		$currentSite = null;
		try {
			$currentSite = SiteRegistry::getCurrent();
		} catch (\Throwable) {
			$currentSite = null;
		}

		$requestHost = strtolower($request->getHost());
		if (null !== $currentSite) {
			// Pin auth_site_host to the request's actual site so ?siteHost= cannot
			// switch local-login policy across tenants.
			$siteHost = $requestHost;
		} else {
			$siteHost = $request->query->get('siteHost');
			if (!is_string($siteHost) || '' === trim($siteHost)) {
				$siteHost = $session->get('auth_site_host', $requestHost);
			}
			$siteHost = strtolower((string) $siteHost);
		}
		$session->set('auth_site_host', $siteHost);

		return $this->render(
			'login.twig',
			[
				'doc' => ['title' => 'iikiti login'],
				'last_username' => $authInfo->username,
				'error' => $authInfo->error,
				'site_host' => $siteHost,
				'site_scheme' => $request->getScheme(),
				'login_options' => $loginOptions?->getOptions($request, $currentSite) ?? [],
			]
		);
	}

	#[Route('/api/auth/login', name: 'api_auth_login', methods: ['POST'], firewall: 'main')]
	public function api_login_fallback(): Response
	{
		// Stateful form_login intercepts this API endpoint before controller dispatch.
		throw new UnauthorizedHttpException('FormLogin', 'The API login authenticator did not run.');
	}

	#[Route('/logout', name: 'html_logout_page', methods: ['GET'])]
	public function html_logout(): Response
	{
		if (null === $this->security->getUser()) {
			return new RedirectResponse('/');
		}

		$response = $this->render(
			'logout.twig',
			[
				'doc' => ['title' => 'Sign out'],
			],
		);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/api/auth/logout', name: 'html_logout', methods: ['POST'], firewall: 'main')]
	public function logout(): void
	{
		// This method is intentionally empty as Symfony's security system
		// intercepts the request before it reaches this method
	}
}
