<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Controller\Api\Public;

use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Forms\Spam\FormSpamChallengeProviderInterface;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Directory\Entity\DirectorySubmissionProfile;
use iikiti\Extension\Directory\Repository\DirectorySubmissionProfileRepository;
use iikiti\Extension\Directory\Service\DirectorySubmissionProcessor;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;
use iikiti\Extension\Forms\Spam\FormSpamConfigResolver;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[AsController]
#[RequiresPlugin('iikiti-directory')]
#[Route('/api/directory/public')]
final class DirectorySubmissionController extends AppController
{
	/**
	 * @param iterable<FormSpamChallengeProviderInterface> $challengeProviders
	 */
	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly DirectorySubmissionProfileRepository $profiles,
		private readonly FormDefinitionRepository $forms,
		private readonly FormSubmissionTokenService $tokens,
		private readonly DirectorySubmissionProcessor $processor,
		#[Autowire(service: 'limiter.forms_submit_ip')]
		private readonly RateLimiterFactory $ipLimiter,
		#[Autowire(service: 'limiter.forms_submit_form')]
		private readonly RateLimiterFactory $profileLimiter,
		#[AutowireIterator('iikiti.forms.spam_challenge_provider')]
		private readonly iterable $challengeProviders = [],
		private readonly ?FormSpamConfigResolver $spamConfigResolver = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/{profileSlug}/bootstrap', name: 'api_directory_public_bootstrap', methods: ['GET'], requirements: ['profileSlug' => '[a-z0-9][a-z0-9_-]{0,119}'])]
	public function bootstrap(string $profileSlug): JsonResponse
	{
		if (!SiteRegistry::hasCurrent() || (int) (SiteRegistry::getCurrent()->getId() ?? 0) <= 0) {
			return $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) SiteRegistry::getCurrent()->getId();
		$profile = $this->profiles->findEnabledBySiteAndSlug($siteId, $profileSlug);
		if (!$profile instanceof DirectorySubmissionProfile) {
			return $this->json(['error' => 'Submission profile not found.'], Response::HTTP_NOT_FOUND);
		}
		$form = $this->forms->findOneBy(['id' => $profile->getFormId(), 'siteId' => $siteId, 'status' => FormDefinition::STATUS_ACTIVE]);
		if (!$form instanceof FormDefinition || !$form->isContentIntake()) {
			return $this->json(['error' => 'Bound form is unavailable or not in Content Intake mode.'], Response::HTTP_CONFLICT);
		}

		$effectiveSpamConfig = null !== $this->spamConfigResolver
			? $this->spamConfigResolver->resolve($siteId, $form->getSpamConfig())
			: $form->getSpamConfig();

		$challenges = [];
		foreach ($this->challengeProviders as $provider) {
			$desc = $provider->getClientDescriptor($siteId, $effectiveSpamConfig);
			if (null !== $desc) {
				$challenges[] = $desc;
			}
		}

		$user = $this->getUser();
		$response = $this->json([
			'profileSlug' => $profile->getSlug(),
			'profileTitle' => $profile->getTitle(),
			'submissionMode' => FormDefinition::SUBMISSION_MODE_CONTENT_INTAKE,
			'contentTypeSlug' => $profile->getContentTypeSlug(),
			'initialWorkflowTransition' => $profile->getInitialWorkflowTransition(),
			'editPolicy' => $profile->getEditPolicy(),
			'ownerEditEnabled' => $profile->isOwnerEditEnabled(),
			'uploadsAllowed' => $user instanceof User || $profile->isAnonymousUploadsEnabled(),
			'uploadConstraints' => $profile->getUploadConstraints(),
			'submissionToken' => $this->tokens->issueToken($siteId, $form->getSlug(), 'submit'),
			'fields' => $form->getFieldsSchema(),
			'challenges' => $challenges,
		]);
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');

		return $response;
	}

	#[Route('/{profileSlug}/submit', name: 'api_directory_public_submit', methods: ['POST'], requirements: ['profileSlug' => '[a-z0-9][a-z0-9_-]{0,119}'])]
	public function submit(string $profileSlug, Request $request): JsonResponse
	{
		if ('cross-site' === strtolower($request->headers->get('Sec-Fetch-Site', ''))) {
			return $this->json(['error' => 'Cross-site requests are forbidden.'], Response::HTTP_FORBIDDEN);
		}
		if (!SiteRegistry::hasCurrent() || (int) (SiteRegistry::getCurrent()->getId() ?? 0) <= 0) {
			return $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) $site->getId();
		$profile = $this->profiles->findEnabledBySiteAndSlug($siteId, $profileSlug);
		if (!$profile instanceof DirectorySubmissionProfile) {
			return $this->json(['error' => 'Submission profile not found.'], Response::HTTP_NOT_FOUND);
		}
		$form = $this->forms->findOneBy(['id' => $profile->getFormId(), 'siteId' => $siteId, 'status' => FormDefinition::STATUS_ACTIVE]);
		if (!$form instanceof FormDefinition || !$form->isContentIntake()) {
			return $this->json(['error' => 'Bound form is unavailable or not in Content Intake mode.'], Response::HTTP_CONFLICT);
		}

		$clientIp = $request->getClientIp() ?? '0.0.0.0';
		if (!$this->ipLimiter->create('dir:'.$siteId.':'.$clientIp)->consume()->isAccepted() ||
			!$this->profileLimiter->create('dir:'.$siteId.':'.$profile->getSlug())->consume()->isAccepted()) {
			return $this->json(['error' => 'Too many submissions. Please try again shortly.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$rawInput = $this->extractInput($request);
		$rawToken = is_string($rawInput['_iikiti_form_token'] ?? null) ? $rawInput['_iikiti_form_token'] : $request->headers->get('X-Iikiti-Form-Token');
		$user = $this->getUser();

		$result = $this->processor->process(
			$profile,
			$form,
			$site,
			$rawInput,
			$request,
			$user instanceof User ? $user : null,
			$rawToken,
		);

		$httpStatus = $result['httpStatus'];
		unset($result['httpStatus']);

		$response = $this->json($result, $httpStatus);
		$response->headers->set('Cache-Control', 'private, no-store, max-age=0');

		return $response;
	}

	/** @return array<string,mixed> */
	private function extractInput(Request $request): array
	{
		$contentType = strtolower($request->headers->get('Content-Type', ''));
		if (str_contains($contentType, 'application/json')) {
			$decoded = json_decode($request->getContent(), true);

			return is_array($decoded) ? $decoded : [];
		}

		return $request->request->all();
	}
}
