<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Fragment;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Web\Fragment\FragmentContext;
use iikiti\CMS\Web\Fragment\FragmentProviderInterface;
use iikiti\CMS\Web\Fragment\FragmentResult;
use iikiti\Extension\Comments\Controller\Page\CommentFormFallbackController;
use iikiti\Extension\Comments\Service\CommentFormSpecFactory;
use iikiti\Extension\Comments\Service\CommentPolicyEvaluator;
use iikiti\Extension\Comments\Service\CommentSettings;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

final readonly class CommentSectionFragmentProvider implements FragmentProviderInterface
{
	public function __construct(
		private SiteRegistry $siteRegistry,
		private EntityManagerInterface $entityManager,
		private CommentPolicyEvaluator $policyEvaluator,
		private CommentFormSpecFactory $formSpecFactory,
		private CommentSettings $settings,
		private Security $security,
		private CsrfTokenManagerInterface $csrfTokenManager,
		private Environment $twig,
	) {
	}

	#[\Override]
	public function getName(): string
	{
		return 'iikiti-comments.section';
	}

	#[\Override]
	public function render(FragmentContext $context): FragmentResult
	{
		$site = $this->siteRegistry->getCurrent();
		$objectId = $context->params['objectId'] ?? null;
		if (null === $site || !is_numeric($objectId) || (int) $objectId <= 0) {
			return new FragmentResult('');
		}

		$target = $this->entityManager->find(DbObject::class, (int) $objectId);
		if (!$target instanceof DbObject || (int) $target->getSiteId() !== (int) $site->getId()) {
			return new FragmentResult('');
		}

		if (!$this->policyEvaluator->areCommentsEnabledForTarget($site, $target)) {
			return new FragmentResult('');
		}

		$user = $this->security->getUser();
		$viewer = $user instanceof User ? $user : null;
		$targetId = (int) $target->getId();
		$spec = $this->formSpecFactory->createForTarget($site, $targetId, $viewer);
		$eligibility = $this->policyEvaluator->canPost($site, $target, $viewer);
		$config = $this->settings->getForSite($site);

		$html = $this->twig->render('@Comments/comment_section.twig', [
			'target_id' => $targetId,
			'form_spec' => $spec,
			'can_post' => $eligibility->allowed,
			'post_message' => $eligibility->message,
			'is_logged_in' => null !== $viewer,
			'max_thread_depth' => (int) ($config['maxThreadDepth'] ?? 3),
			'csrf_token' => null !== $viewer ? $this->csrfTokenManager->getToken(CommentFormFallbackController::CSRF_TOKEN_ID)->getValue() : null,
			'redirect_to' => $context->request?->getRequestUri() ?? '/',
		]);

		return new FragmentResult($html);
	}
}
