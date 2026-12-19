<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\StaticExportTarget;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\StaticExport\StaticExportBuild;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\StaticExportTargetRepository;
use iikiti\CMS\Repository\StaticExport\StaticExportBuildRepository;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Web\StaticExport\RunStaticExportMessage;
use iikiti\CMS\Webhook\PublicHttpUrlValidator;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_SITE_MANAGER')]
#[Route('/api/site/{siteId}/static-export', requirements: ['siteId' => '\d+'])]
final readonly class StaticExportController
{
	public function __construct(
		private SiteRepository $sites,
		private StaticExportTargetRepository $targets,
		private StaticExportBuildRepository $builds,
		private SiteAccessPolicy $siteAccessPolicy,
		private Security $security,
		private EntityManagerInterface $entityManager,
		private MessageBusInterface $messageBus,
		private PublicHttpUrlValidator $urlValidator,
		private ?SudoModeGuard $sudoModeGuard = null,
		private ?SecretsApi $secrets = null,
		private ?AuditRecorder $auditRecorder = null,
		#[Autowire('%kernel.project_dir%')]
		private string $projectDir = '',
	) {
	}

	#[Route('/targets', name: 'api_site_static_export_targets_list', methods: ['GET'])]
	public function listTargets(int $siteId): JsonResponse
	{
		$this->resolveAuthorizedSite($siteId);
		$items = [];
		foreach ($this->targets->findBy(['site' => (string) $siteId], ['id' => 'ASC'], null, null, ['filterBySite' => false]) as $target) {
			$items[] = $this->serializeTarget($target);
		}

		return new JsonResponse(['items' => $items]);
	}

	#[Route('/targets', name: 'api_site_static_export_targets_create', methods: ['POST'])]
	public function createTarget(int $siteId, Request $request): JsonResponse
	{
		$this->resolveAuthorizedSite($siteId);
		$this->sudoModeGuard?->requireRecentAuthentication();
		$payload = $this->decodeJsonBody($request);
		$validatedWebhookUrl = $this->validateWebhookUrlFromPayload($payload);

		$user = $this->security->getUser();
		$creatorId = $user instanceof User && null !== $user->getId() ? $user->getId() : 0;

		$target = new StaticExportTarget();
		$target->setSiteId((string) $siteId);
		$target->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
		$target->setCreatorId($creatorId);
		$this->applyTargetFields($target, $payload, true);

		$this->entityManager->persist($target);
		$this->entityManager->flush();

		$this->storeSecrets($target, $payload, $validatedWebhookUrl);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Created static export target "%s" for site #%d', $target->getName(), $siteId),
			action: 'static_export_target_created',
			objectType: 'StaticExportTarget',
			objectId: $target->getId(),
			details: ['mode' => $target->getMode(), 'provider' => $target->getProvider()],
			siteId: $siteId,
		);

		return new JsonResponse($this->serializeTarget($target), Response::HTTP_CREATED);
	}

	#[Route('/targets/{id}', name: 'api_site_static_export_targets_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
	public function updateTarget(int $siteId, int $id, Request $request): JsonResponse
	{
		$this->resolveAuthorizedSite($siteId);
		$this->sudoModeGuard?->requireRecentAuthentication();
		$target = $this->resolveTarget($siteId, $id);
		$payload = $this->decodeJsonBody($request);
		$validatedWebhookUrl = $this->validateWebhookUrlFromPayload($payload);

		$this->applyTargetFields($target, $payload, false);
		$this->storeSecrets($target, $payload, $validatedWebhookUrl);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Updated static export target "%s" (#%d) for site #%d', $target->getName(), $id, $siteId),
			action: 'static_export_target_updated',
			objectType: 'StaticExportTarget',
			objectId: $target->getId(),
			details: ['mode' => $target->getMode(), 'provider' => $target->getProvider()],
			siteId: $siteId,
		);

		return new JsonResponse($this->serializeTarget($target));
	}

	#[Route('/targets/{id}', name: 'api_site_static_export_targets_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	public function deleteTarget(int $siteId, int $id): JsonResponse
	{
		$this->resolveAuthorizedSite($siteId);
		$this->sudoModeGuard?->requireRecentAuthentication();
		$target = $this->resolveTarget($siteId, $id);
		$name = $target->getName();

		$this->entityManager->remove($target);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Deleted static export target "%s" (#%d) for site #%d', $name, $id, $siteId),
			action: 'static_export_target_deleted',
			objectType: 'StaticExportTarget',
			objectId: $id,
			details: ['name' => $name],
			siteId: $siteId,
		);

		return new JsonResponse(['deleted' => true, 'id' => $id]);
	}

	#[Route('/targets/{id}/trigger', name: 'api_site_static_export_targets_trigger', requirements: ['id' => '\d+'], methods: ['POST'])]
	public function trigger(int $siteId, int $id): JsonResponse
	{
		$this->resolveAuthorizedSite($siteId);
		$target = $this->resolveTarget($siteId, $id);
		if (!$target->isEnabled()) {
			throw new BadRequestHttpException('Cannot trigger a disabled static export target.');
		}

		$user = $this->security->getUser();
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;

		$build = new StaticExportBuild($siteId, $id, 'manual', $userId);
		$this->entityManager->persist($build);
		$this->entityManager->flush();

		$buildId = $build->getId() ?? 0;
		$this->messageBus->dispatch(new RunStaticExportMessage($buildId, $siteId, $id));

		$this->auditRecorder?->record(
			summary: sprintf('Triggered static export target "%s" (#%d) for site #%d', $target->getName(), $id, $siteId),
			action: 'static_export_triggered',
			objectType: 'StaticExportTarget',
			objectId: $id,
			details: ['build_id' => $buildId, 'trigger_source' => 'manual'],
			siteId: $siteId,
		);

		return new JsonResponse($build->toArray(), Response::HTTP_ACCEPTED);
	}

	#[Route('/builds', name: 'api_site_static_export_builds_list', methods: ['GET'])]
	public function listBuilds(int $siteId): JsonResponse
	{
		$this->resolveAuthorizedSite($siteId);
		$items = array_map(
			static fn (StaticExportBuild $build): array => $build->toArray(),
			$this->builds->findRecentForSite($siteId),
		);

		return new JsonResponse(['items' => $items]);
	}

	#[Route('/builds/{buildId}/download', name: 'api_site_static_export_builds_download', requirements: ['buildId' => '\d+'], methods: ['GET'])]
	public function downloadBuild(int $siteId, int $buildId): Response
	{
		$this->resolveAuthorizedSite($siteId);
		$build = $this->builds->find($buildId);
		if (!$build instanceof StaticExportBuild || $build->getSiteId() !== $siteId) {
			throw new NotFoundHttpException('Static export build not found.');
		}
		$artifactPath = $build->getArtifactPath();
		if (null === $artifactPath || is_link($artifactPath) || !is_file($artifactPath) || !str_ends_with($artifactPath, '.tar.gz')) {
			throw new NotFoundHttpException('No downloadable archive is available for this build.');
		}
		$siteRoot = realpath(rtrim($this->projectDir, '/').'/var/static-exports/'.$siteId);
		$realArtifact = realpath($artifactPath);
		if (false === $siteRoot || false === $realArtifact || !str_starts_with($realArtifact, $siteRoot.'/')) {
			throw new NotFoundHttpException('No downloadable archive is available for this build.');
		}

		$response = new BinaryFileResponse($realArtifact);
		$response->setContentDisposition(
			ResponseHeaderBag::DISPOSITION_ATTACHMENT,
			sprintf('iikiti-static-export-%d-%d.tar.gz', $siteId, $buildId),
		);

		return $response;
	}

	/** @param array<string,mixed> $payload */
	private function applyTargetFields(StaticExportTarget $target, array $payload, bool $creating): void
	{
		if ($creating || array_key_exists('name', $payload)) {
			$name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
			if ('' === $name || strlen($name) > 120) {
				throw new BadRequestHttpException('Target name (1-120 chars) is required.');
			}
			$target->setName($name);
		}
		if ($creating || array_key_exists('mode', $payload)) {
			$mode = is_string($payload['mode'] ?? null) ? trim($payload['mode']) : '';
			if (!in_array($mode, StaticExportTarget::VALID_MODES, true)) {
				throw new BadRequestHttpException('Invalid export target mode.');
			}
			$target->setMode($mode);
		}
		if ($creating || array_key_exists('provider', $payload)) {
			$provider = is_string($payload['provider'] ?? null) ? trim($payload['provider']) : '';
			if (!in_array($provider, StaticExportTarget::VALID_PROVIDERS, true)) {
				throw new BadRequestHttpException('Invalid export target provider.');
			}
			$target->setProvider($provider);
		}
		if (array_key_exists('enabled', $payload)) {
			$target->setEnabled(true === $payload['enabled']);
		} elseif ($creating) {
			$target->setEnabled(true);
		}
		if (array_key_exists('autoTriggerOnPublish', $payload)) {
			$target->setAutoTriggerOnPublish(true === $payload['autoTriggerOnPublish']);
		}
		if (array_key_exists('debounceSeconds', $payload) && is_numeric($payload['debounceSeconds'])) {
			$target->setDebounceSeconds((int) $payload['debounceSeconds']);
		}
		if (array_key_exists('outputPath', $payload)) {
			$rawPath = $payload['outputPath'];
			if (null !== $rawPath && '' !== $rawPath) {
				if (!is_string($rawPath) || 1 !== preg_match('/^[A-Za-z0-9_-]{1,64}$/D', trim($rawPath))) {
					throw new BadRequestHttpException('outputPath must be a single safe directory name (letters, digits, hyphens, underscores; 1-64 chars).');
				}
				$target->setOutputPath(trim($rawPath));
			} else {
				$target->setOutputPath(null);
			}
		}
		if (array_key_exists('includeAssets', $payload)) {
			$target->setIncludeAssets(true === $payload['includeAssets']);
		}
		if (array_key_exists('createArchive', $payload)) {
			$target->setCreateArchive(true === $payload['createArchive']);
		}
		if (array_key_exists('locales', $payload) && is_array($payload['locales'])) {
			$target->setLocales(array_values(array_filter($payload['locales'], 'is_string')));
		}
		if (array_key_exists('githubRepo', $payload)) {
			$target->setGithubRepo(is_string($payload['githubRepo']) ? $payload['githubRepo'] : null);
		}
	}

	/** @param array<string,mixed> $payload */
	private function validateWebhookUrlFromPayload(array $payload): ?string
	{
		if (!is_string($payload['webhookUrl'] ?? null) || '' === trim($payload['webhookUrl'])) {
			return null;
		}
		try {
			return $this->urlValidator->assertValid(trim($payload['webhookUrl']));
		} catch (\InvalidArgumentException $exception) {
			throw new BadRequestHttpException($exception->getMessage(), $exception);
		}
	}

	/** @param array<string,mixed> $payload */
	private function storeSecrets(StaticExportTarget $target, array $payload, ?string $validatedWebhookUrl): void
	{
		if (null === $this->secrets) {
			return;
		}
		if (null !== $validatedWebhookUrl) {
			$this->secrets->set($target, 'webhook_url', $validatedWebhookUrl);
		}
		if (is_string($payload['signingSecret'] ?? null) && '' !== trim($payload['signingSecret'])) {
			$this->secrets->set($target, 'signing_secret', trim($payload['signingSecret']));
		}
		if (is_string($payload['authToken'] ?? null) && '' !== trim($payload['authToken'])) {
			$this->secrets->set($target, 'auth_token', trim($payload['authToken']));
		}
	}

	/** @return array<string,mixed> */
	private function serializeTarget(StaticExportTarget $target): array
	{
		return [
			'id' => $target->getId(),
			'name' => $target->getName(),
			'mode' => $target->getMode(),
			'provider' => $target->getProvider(),
			'enabled' => $target->isEnabled(),
			'autoTriggerOnPublish' => $target->isAutoTriggerOnPublish(),
			'debounceSeconds' => $target->getDebounceSeconds(),
			'outputPath' => $target->getOutputPath(),
			'includeAssets' => $target->includesAssets(),
			'createArchive' => $target->createsArchive(),
			'locales' => $target->getLocales(),
			'githubRepo' => $target->getGithubRepo(),
		];
	}

	private function resolveAuthorizedSite(int $siteId): Site
	{
		$site = $this->sites->find($siteId);
		if (!$site instanceof Site) {
			throw new NotFoundHttpException(sprintf('Site %d not found.', $siteId));
		}
		$user = $this->security->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site)) {
			throw new AccessDeniedHttpException('You do not have permission to manage static export for this site.');
		}

		return $site;
	}

	private function resolveTarget(int $siteId, int $id): StaticExportTarget
	{
		$target = $this->targets->find($id, options: ['filterBySite' => false]);
		if (!$target instanceof StaticExportTarget || (string) $target->getSiteId() !== (string) $siteId) {
			throw new NotFoundHttpException('Static export target not found.');
		}

		return $target;
	}

	/** @return array<string,mixed> */
	private function decodeJsonBody(Request $request): array
	{
		try {
			$decoded = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException $exception) {
			throw new BadRequestHttpException('Invalid JSON request body.', $exception);
		}
		if (!is_array($decoded)) {
			throw new BadRequestHttpException('JSON body must be an object.');
		}

		return $decoded;
	}
}
