<?php

declare(strict_types=1);

namespace iikiti\Extension\TranslationCrowdin\Controller;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\Extension\Translation\Service\TranslationConnectorBindingService;
use iikiti\Extension\TranslationCrowdin\Connector\CrowdinTranslationConnector;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Fail-closed inbound Crowdin webhook receiver.
 * - Enforces bounded body size (256 KB).
 * - Returns uniform 401 for missing site, inactive plugin, intranet mode,
 *   disabled binding, invalid HMAC, or replayed delivery (no existence oracle).
 * - Deduplicates deliveries in cache for 600s to block replays even when
 *   Crowdin omits a signed timestamp header.
 */
#[AsController]
#[Route('/api/translation/webhooks/crowdin/{siteId}', name: 'api_translation_webhook_crowdin', requirements: ['siteId' => '\d+'], methods: ['POST'])]
final class CrowdinWebhookController extends AppController
{
	private const MAX_BODY_BYTES = 262144; // 256 KB
	private const REPLAY_TTL_SECONDS = 600;

	public function __invoke(
		int $siteId,
		Request $request,
		EntityManagerInterface $entityManager,
		PluginActivationChecker $activationChecker,
		TranslationConnectorBindingService $bindings,
		CrowdinTranslationConnector $connector,
		CacheItemPoolInterface $cache,
		?AuditRecorder $auditRecorder = null,
	): JsonResponse {
		$rawBody = $request->getContent();
		if (strlen($rawBody) > self::MAX_BODY_BYTES) {
			return $this->json(['error' => 'Payload too large.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
		}

		$site = $entityManager->find(Site::class, $siteId);
		if (
			!$site instanceof Site ||
			IntranetSiteConfig::fromSite($site)->isIntranetMode() ||
			!$activationChecker->isActiveForSite('iikiti-translation', $site) ||
			!$activationChecker->isActiveForSite(CrowdinTranslationConnector::PLUGIN_SLUG, $site)
		) {
			return $this->json(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}

		$binding = $bindings->getBinding($siteId, CrowdinTranslationConnector::KEY);
		if (null === $binding || true !== ($binding['enabled'] ?? false)) {
			return $this->json(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}

		$parsed = $connector->verifyAndParseWebhook($request, $site, $binding);
		if (null === $parsed) {
			return $this->json(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}

		$sig = $request->headers->get('X-Crowdin-Signature', '');
		$replayKey = 'iikiti.crowdin_wh.'.$siteId.'.'.hash('sha256', $rawBody.'|'.$sig);
		$item = $cache->getItem($replayKey);
		if ($item->isHit()) {
			return $this->json(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED);
		}
		$item->set(1);
		$item->expiresAfter(self::REPLAY_TTL_SECONDS);
		$cache->save($item);

		$auditRecorder?->record(
			summary: sprintf('Accepted Crowdin webhook event "%s" for site #%d.', $parsed['event'], $siteId),
			action: 'translation_crowdin_webhook',
			objectType: 'translation_webhook',
			siteId: $siteId,
			actorType: 'system',
			details: ['event' => $parsed['event']],
		);

		$res = $this->json(['accepted' => true, 'event' => $parsed['event']], Response::HTTP_ACCEPTED);
		$res->headers->set('Cache-Control', 'private, no-store');

		return $res;
	}
}
