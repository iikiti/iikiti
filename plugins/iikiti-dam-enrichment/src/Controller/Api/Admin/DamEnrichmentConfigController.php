<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Controller\Api\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\ApplicationRegistry;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\DamEnrichment\Ocr\LocalTesseractOcrExtractor;
use iikiti\Extension\DamEnrichment\Provider\AiEnrichmentProviderRegistry;
use iikiti\Extension\DamEnrichment\Repository\DamEnrichmentProposalRepository;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfig;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfigResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin API controller for configuring and testing the `iikiti-dam-enrichment`
 * plugin. Requires `ROLE_SUPER_ADMIN`, with Sudo Mode on writes and live tests.
 */
#[AsController]
final class DamEnrichmentConfigController extends AbstractController
{
	private const MAX_BODY_BYTES = 16384;

	/** @var list<string> */
	private const ALLOWED_FIELDS = [
		'enabled',
		'provider',
		'endpoint',
		'model',
		'apiKey',
		'clearApiKey',
		'timeoutSeconds',
		'ocrMode',
		'tesseractLanguages',
		'ocrMaxPages',
		'scannedPdfMinChars',
		'ocrImagesEnabled',
		'maxOcrBytes',
		'localeOverrides',
		'maxLocalesPerRun',
		'tagNamespace',
		'maxTagsPerAsset',
		'enrichPrivateAssets',
		'allowLocalOcrOnPrivateAssets',
		'reviewerRoleKey',
		'requireReviewBeforePublish',
	];

	public function __construct(
		private readonly ApplicationRegistry $applicationRegistry,
		private readonly EntityManagerInterface $entityManager,
		private readonly SecretsApi $secretsApi,
		private readonly DamEnrichmentConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly AiEnrichmentProviderRegistry $providerRegistry,
		private readonly LocalTesseractOcrExtractor $localOcrExtractor,
		private readonly DamEnrichmentProposalRepository $proposals,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	#[Route('/api/admin/plugins/iikiti-dam-enrichment/config', name: 'api_admin_plugin_dam_enrichment_config_get', methods: ['GET'])]
	public function getConfig(): JsonResponse
	{
		$this->requireGlobalAdmin();
		$application = $this->resolveApplication();
		$this->assertPluginActive($application);

		$config = $this->configResolver->resolveForApplication($application);

		return $this->json([
			'config' => $config->toPublicArray(),
			'diagnostics' => [
				'tesseractAvailable' => $this->localOcrExtractor->isTesseractAvailable(),
				'pdftoppmAvailable' => $this->localOcrExtractor->isPdftoppmAvailable(),
				'pendingProposals' => $this->proposals->countPending(),
			],
		]);
	}

	#[Route('/api/admin/plugins/iikiti-dam-enrichment/config', name: 'api_admin_plugin_dam_enrichment_config_put', methods: ['PUT'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function putConfig(Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();
		$application = $this->resolveApplication();
		$this->assertPluginActive($application);

		try {
			$payload = $this->decodeJson($request);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], 422);
		}
		$unknown = array_diff(array_keys($payload), self::ALLOWED_FIELDS);
		if ([] !== $unknown) {
			return $this->json(['error' => sprintf('Unknown configuration field(s): %s', implode(', ', $unknown))], 422);
		}

		$current = $this->configResolver->resolveForApplication($application);

		$clearApiKey = (bool) ($payload['clearApiKey'] ?? false);
		$submittedKey = is_string($payload['apiKey'] ?? null) ? trim($payload['apiKey']) : '';
		$nextProvider = array_key_exists('provider', $payload) ?
			(is_string($payload['provider']) ? strtolower(trim($payload['provider'])) : null) :
			$current->provider;
		$nextEndpoint = array_key_exists('endpoint', $payload) ?
			(is_string($payload['endpoint']) ? rtrim(trim($payload['endpoint']), '/') : null) :
			$current->endpoint;

		if (null === $nextProvider || null === $nextEndpoint) {
			return $this->json(['error' => 'provider and endpoint must be strings.'], 422);
		}

		if ('' !== $current->apiKey && !$clearApiKey && '' === $submittedKey && ($nextProvider !== $current->provider || $nextEndpoint !== $current->endpoint)) {
			return $this->json(['error' => 'Changing provider or endpoint requires re-entering the API key or setting clearApiKey to true.'], 422);
		}

		$apiKey = $clearApiKey ? '' : ('' !== $submittedKey ? $submittedKey : $current->apiKey);
		$apiKeySource = $clearApiKey ? 'none' : ('' !== $submittedKey ? 'secret' : $current->apiKeySource);

		try {
			$localeOverrides = array_key_exists('localeOverrides', $payload) ?
				(is_array($payload['localeOverrides']) ? array_values(array_map('strval', $payload['localeOverrides'])) : throw new \InvalidArgumentException('localeOverrides must be an array.')) :
				$current->localeOverrides;

			$candidate = new DamEnrichmentConfig(
				enabled: array_key_exists('enabled', $payload) ? (bool) $payload['enabled'] : $current->enabled,
				provider: $nextProvider,
				endpoint: $nextEndpoint,
				model: array_key_exists('model', $payload) ? $this->requireString($payload['model'], 'model') : $current->model,
				apiKey: $apiKey,
				apiKeySource: $apiKeySource,
				timeoutSeconds: array_key_exists('timeoutSeconds', $payload) ? $this->requireInt($payload['timeoutSeconds'], 'timeoutSeconds') : $current->timeoutSeconds,
				ocrMode: array_key_exists('ocrMode', $payload) ? $this->requireString($payload['ocrMode'], 'ocrMode') : $current->ocrMode,
				tesseractLanguages: array_key_exists('tesseractLanguages', $payload) ? $this->requireString($payload['tesseractLanguages'], 'tesseractLanguages') : $current->tesseractLanguages,
				ocrMaxPages: array_key_exists('ocrMaxPages', $payload) ? $this->requireInt($payload['ocrMaxPages'], 'ocrMaxPages') : $current->ocrMaxPages,
				scannedPdfMinChars: array_key_exists('scannedPdfMinChars', $payload) ? $this->requireInt($payload['scannedPdfMinChars'], 'scannedPdfMinChars') : $current->scannedPdfMinChars,
				ocrImagesEnabled: array_key_exists('ocrImagesEnabled', $payload) ? (bool) $payload['ocrImagesEnabled'] : $current->ocrImagesEnabled,
				maxOcrBytes: array_key_exists('maxOcrBytes', $payload) ? $this->requireInt($payload['maxOcrBytes'], 'maxOcrBytes') : $current->maxOcrBytes,
				localeOverrides: $localeOverrides,
				maxLocalesPerRun: array_key_exists('maxLocalesPerRun', $payload) ? $this->requireInt($payload['maxLocalesPerRun'], 'maxLocalesPerRun') : $current->maxLocalesPerRun,
				tagNamespace: array_key_exists('tagNamespace', $payload) ? $this->requireString($payload['tagNamespace'], 'tagNamespace') : $current->tagNamespace,
				maxTagsPerAsset: array_key_exists('maxTagsPerAsset', $payload) ? $this->requireInt($payload['maxTagsPerAsset'], 'maxTagsPerAsset') : $current->maxTagsPerAsset,
				enrichPrivateAssets: array_key_exists('enrichPrivateAssets', $payload) ? (bool) $payload['enrichPrivateAssets'] : $current->enrichPrivateAssets,
				allowLocalOcrOnPrivateAssets: array_key_exists('allowLocalOcrOnPrivateAssets', $payload) ? (bool) $payload['allowLocalOcrOnPrivateAssets'] : $current->allowLocalOcrOnPrivateAssets,
				reviewerRoleKey: array_key_exists('reviewerRoleKey', $payload) ? $this->requireString($payload['reviewerRoleKey'], 'reviewerRoleKey') : $current->reviewerRoleKey,
				requireReviewBeforePublish: array_key_exists('requireReviewBeforePublish', $payload) ? (bool) $payload['requireReviewBeforePublish'] : $current->requireReviewBeforePublish,
			);
		} catch (\InvalidArgumentException $exception) {
			return $this->json(['error' => $exception->getMessage()], 422);
		}

		if ($clearApiKey) {
			$this->secretsApi->delete($application, DamEnrichmentConfig::API_KEY_SECRET_PROPERTY);
		} elseif ('' !== $submittedKey) {
			$this->secretsApi->set($application, DamEnrichmentConfig::API_KEY_SECRET_PROPERTY, $submittedKey);
		}

		$configuration = $application->getConfiguration();
		$plugins = $configuration->get('plugins');
		if (!is_array($plugins)) {
			$plugins = [];
		}
		$plugins[DamEnrichmentConfig::PLUGIN_SLUG] = [
			'enabled' => $candidate->enabled,
			'provider' => $candidate->provider,
			'endpoint' => $candidate->endpoint,
			'model' => $candidate->model,
			'timeoutSeconds' => $candidate->timeoutSeconds,
			'ocrMode' => $candidate->ocrMode,
			'tesseractLanguages' => $candidate->tesseractLanguages,
			'ocrMaxPages' => $candidate->ocrMaxPages,
			'scannedPdfMinChars' => $candidate->scannedPdfMinChars,
			'ocrImagesEnabled' => $candidate->ocrImagesEnabled,
			'maxOcrBytes' => $candidate->maxOcrBytes,
			'localeOverrides' => $candidate->localeOverrides,
			'maxLocalesPerRun' => $candidate->maxLocalesPerRun,
			'tagNamespace' => $candidate->tagNamespace,
			'maxTagsPerAsset' => $candidate->maxTagsPerAsset,
			'enrichPrivateAssets' => $candidate->enrichPrivateAssets,
			'allowLocalOcrOnPrivateAssets' => $candidate->allowLocalOcrOnPrivateAssets,
			'reviewerRoleKey' => $candidate->reviewerRoleKey,
			'requireReviewBeforePublish' => $candidate->requireReviewBeforePublish,
		];
		$configuration->set('plugins', $plugins);
		$application->setConfiguration($configuration);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			'Updated AI DAM Enrichment configuration',
			'updated_configuration',
			'Application',
			$application->getId(),
			$current->toPublicArray(),
			$candidate->toPublicArray(),
			['plugin' => DamEnrichmentConfig::PLUGIN_SLUG],
		);

		return $this->json([
			'config' => $this->configResolver->resolveForApplication($application)->toPublicArray(),
		]);
	}

	#[Route('/api/admin/plugins/iikiti-dam-enrichment/test', name: 'api_admin_plugin_dam_enrichment_test', methods: ['POST'])]
	#[IsGranted('IS_AUTHENTICATED_RECENTLY')]
	public function testConnection(): JsonResponse
	{
		$this->requireGlobalAdmin();
		$application = $this->resolveApplication();
		$this->assertPluginActive($application);

		$config = $this->configResolver->resolveForApplication($application);
		$tesseractOk = $this->localOcrExtractor->isTesseractAvailable();
		$pdftoppmOk = $this->localOcrExtractor->isPdftoppmAvailable();

		if (!$config->isConfigured()) {
			return $this->json([
				'ok' => false,
				'error' => 'AI provider credentials or model are not configured.',
				'tesseractAvailable' => $tesseractOk,
				'pdftoppmAvailable' => $pdftoppmOk,
			], 422);
		}

		if (!$config->isEndpointAllowed()) {
			return $this->json([
				'ok' => false,
				'error' => sprintf('Configured endpoint "%s" is blocked by SSRF policy.', $config->resolvedEndpoint()),
				'tesseractAvailable' => $tesseractOk,
				'pdftoppmAvailable' => $pdftoppmOk,
			], 422);
		}

		$provider = $this->providerRegistry->resolve($config->provider);
		if (null === $provider) {
			return $this->json([
				'ok' => false,
				'error' => sprintf('No provider adapter registered for "%s".', $config->provider),
				'tesseractAvailable' => $tesseractOk,
				'pdftoppmAvailable' => $pdftoppmOk,
			], 422);
		}

		try {
			$provider->testConnection($config);
		} catch (\Throwable $exception) {
			return $this->json([
				'ok' => false,
				'error' => $exception->getMessage(),
				'tesseractAvailable' => $tesseractOk,
				'pdftoppmAvailable' => $pdftoppmOk,
			], 502);
		}

		return $this->json([
			'ok' => true,
			'provider' => $config->provider,
			'model' => $config->model,
			'tesseractAvailable' => $tesseractOk,
			'pdftoppmAvailable' => $pdftoppmOk,
		]);
	}

	private function requireGlobalAdmin(): User
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw new AccessDeniedHttpException('Global administrator privileges are required.');
		}

		return $user;
	}

	private function resolveApplication(): Application
	{
		return $this->applicationRegistry->getCurrent();
	}

	private function assertPluginActive(Application $application): void
	{
		if (!$this->activationChecker->isActiveForApplication(DamEnrichmentConfig::PLUGIN_SLUG, $application)) {
			throw $this->createNotFoundException('Plugin is not active.');
		}
	}

	/**
	 * @return array<string,mixed>
	 */
	private function decodeJson(Request $request): array
	{
		$content = $request->getContent();
		if (strlen($content) > self::MAX_BODY_BYTES) {
			throw new \InvalidArgumentException('Request payload exceeds size limit.');
		}
		if ('' === trim($content)) {
			return [];
		}
		$decoded = json_decode($content, true);

		return is_array($decoded) ? $decoded : [];
	}

	private function requireString(mixed $value, string $field): string
	{
		if (!is_string($value)) {
			throw new \InvalidArgumentException(sprintf('%s must be a string.', $field));
		}

		return $value;
	}

	private function requireInt(mixed $value, string $field): int
	{
		if (is_int($value)) {
			return $value;
		}
		if (is_string($value) && 1 === preg_match('/^-?\d+$/D', trim($value))) {
			return (int) trim($value);
		}

		throw new \InvalidArgumentException(sprintf('%s must be an integer.', $field));
	}
}
