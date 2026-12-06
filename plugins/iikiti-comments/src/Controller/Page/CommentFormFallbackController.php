<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Controller\Page;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Comments\CommentsBundle;
use iikiti\Extension\Comments\Service\CommentSubmissionService;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Progressive-enhancement non-JS form POST fallback running under the `main`
 * firewall so session-authenticated users and guests can post comments without JS.
 */
#[AsController]
#[RequiresPlugin(CommentsBundle::PLUGIN_SLUG)]
final class CommentFormFallbackController extends AppController
{
	public const CSRF_TOKEN_ID = 'iikiti_comment_submit';

	public function __construct(
		private readonly SiteRegistry $siteRegistry,
		private readonly EntityManagerInterface $entityManager,
		private readonly ContentObjectAccessGuard $accessGuard,
		private readonly CommentSubmissionService $submissionService,
		private readonly CsrfTokenManagerInterface $csrfTokenManager,
	) {
	}

	#[Route('/comments/target/{targetId<\d+>}/submit', name: 'comments_fallback_submit', methods: ['POST'])]
	public function submit(int $targetId, Request $request): Response
	{
		$site = $this->siteRegistry->getCurrent();
		if (null === $site) {
			throw $this->createNotFoundException('Site context unavailable.');
		}

		$target = $this->entityManager->find(DbObject::class, $targetId);
		if (!$target instanceof DbObject || (int) $target->getSiteId() !== (int) $site->getId()) {
			throw $this->createNotFoundException('Target object not found.');
		}

		$user = $this->getUser();
		$viewer = $user instanceof User ? $user : null;
		$this->accessGuard->assertCanViewOrNotFound($viewer, $target, $site);

		// Enforce CSRF token for session-authenticated users on the main firewall.
		if (null !== $viewer) {
			$csrfValue = $request->request->getString('_csrf_token');
			if (!$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $csrfValue))) {
				return new Response('Invalid CSRF token.', 403);
			}
		}

		$rawInput = $request->request->all();
		$bypassTimeTrap = '' === trim((string) ($rawInput['_iikiti_form_token'] ?? ''));
		$result = $this->submissionService->submit($site, $target, $request, $rawInput, $viewer, bypassTimeTrap: $bypassTimeTrap);
		$redirectTo = $this->sanitizeRelativeRedirect($request->request->getString('_redirect_to', '/'));

		if ($request->hasSession()) {
			$flashBag = $request->getSession()->getFlashBag();
			if ($result['ok']) {
				$flashBag->add('success', 'Your comment has been submitted.');
			} else {
				$flashBag->add('error', $result['error'] ?? 'Unable to submit comment.');
			}
		}

		return new RedirectResponse($redirectTo, 303);
	}

	private function sanitizeRelativeRedirect(string $candidate): string
	{
		$trimmed = trim($candidate);
		if ('' === $trimmed || !str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//') || str_contains($trimmed, '\\')) {
			return '/';
		}

		return $trimmed;
	}
}
