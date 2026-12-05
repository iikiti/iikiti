<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Controller;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\Extension\AiAuthoring\Exception\AiLayoutValidationException;
use iikiti\Extension\AiAuthoring\Prompt\LayoutPromptBuilder;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringApplyRequest;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringGenerateRequest;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(AiAuthoringConfig::PLUGIN_SLUG)]
final class AiAuthoringEditorController extends AbstractController
{
	public function __construct(
		private readonly AiAuthoringService $authoringService,
		private readonly MfaAuthenticationGate $mfaGate,
	) {
	}

	#[Route('/api/editor/ai-authoring/generate', name: 'api_editor_ai_authoring_generate', methods: ['POST'])]
	public function generate(Request $request): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->json(['error' => 'Multi-factor authentication is required.'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$req = new AiAuthoringGenerateRequest(
			contextType: is_string($payload['contextType'] ?? null) ? $payload['contextType'] : 'object',
			contextId: is_numeric($payload['contextId'] ?? null) ? (int) $payload['contextId'] : 0,
			regionId: is_string($payload['regionId'] ?? null) ? $payload['regionId'] : 'main',
			mode: is_string($payload['mode'] ?? null) ? $payload['mode'] : LayoutPromptBuilder::MODE_APPEND_REGION,
			prompt: is_string($payload['prompt'] ?? null) ? $payload['prompt'] : '',
			targetBlockId: is_string($payload['targetBlockId'] ?? null) ? $payload['targetBlockId'] : null,
			contentLocale: is_string($payload['contentLocale'] ?? null) ? $payload['contentLocale'] : null,
			refinementNote: is_string($payload['refinementNote'] ?? null) ? $payload['refinementNote'] : null,
			allowedRegionTypes: is_array($payload['allowedRegionTypes'] ?? null) ? array_values(array_filter($payload['allowedRegionTypes'], 'is_string')) : null,
		);

		try {
			$result = $this->authoringService->generate($req, $user);

			return $this->json($result->toArray(), Response::HTTP_OK);
		} catch (AiLayoutValidationException $e) {
			return $this->json([
				'error' => $e->getMessage(),
				'violations' => $e->violations,
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (HttpExceptionInterface $e) {
			return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
		} catch (\RuntimeException) {
			return $this->json(['error' => 'AI authoring provider request failed.'], Response::HTTP_BAD_GATEWAY);
		}
	}

	#[Route('/api/editor/ai-authoring/apply', name: 'api_editor_ai_authoring_apply', methods: ['POST'])]
	public function apply(Request $request): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}
		if (!$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->json(['error' => 'Multi-factor authentication is required.'], Response::HTTP_FORBIDDEN);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$req = new AiAuthoringApplyRequest(
			proposalId: is_string($payload['proposalId'] ?? null) ? $payload['proposalId'] : '',
			contextType: is_string($payload['contextType'] ?? null) ? $payload['contextType'] : 'object',
			contextId: is_numeric($payload['contextId'] ?? null) ? (int) $payload['contextId'] : 0,
			ifMatchVersion: $request->headers->get('If-Match'),
			contentLocale: is_string($payload['contentLocale'] ?? null) ? $payload['contentLocale'] : null,
			lockToken: $request->headers->get('X-Editor-Lock-Token'),
			tabId: $request->headers->get('X-Editor-Tab-Id'),
		);

		try {
			$result = $this->authoringService->apply($req, $user);

			return $this->json($result->toArray(), Response::HTTP_OK);
		} catch (AiLayoutValidationException $e) {
			return $this->json([
				'error' => $e->getMessage(),
				'violations' => $e->violations,
			], Response::HTTP_UNPROCESSABLE_ENTITY);
		} catch (HttpExceptionInterface $e) {
			return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
		}
	}
}
