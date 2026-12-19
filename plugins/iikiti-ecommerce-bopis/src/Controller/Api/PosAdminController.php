<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\BusinessLocations\Repository\BusinessLocationRepository;
use iikiti\Extension\EcommerceBopis\EcommerceBopisBundle;
use iikiti\Extension\EcommerceBopis\Entity\PosSession;
use iikiti\Extension\EcommerceBopis\Entity\PosTerminal;
use iikiti\Extension\EcommerceBopis\Pos\PosCheckoutService;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use iikiti\Extension\EcommerceInventory\Entity\Warehouse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceBopisBundle::PLUGIN_SLUG)]
#[Route('/api/admin/ecommerce/pos')]
final class PosAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly BusinessLocationRepository $locationRepository,
		private readonly PosCheckoutService $posCheckoutService,
		private readonly StoreSettingsRepository $settingsRepository,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.ecommerce_pos_checkout')]
		private readonly RateLimiterFactory $posCheckoutLimiter,
	) {
	}

	#[IsGranted(EcommerceSiteVoter::FULFILL)]
	#[Route('/terminals', name: 'api_admin_ecommerce_pos_terminals_list', methods: ['GET'])]
	public function listTerminals(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<PosTerminal> $terminals */
		$terminals = $this->entityManager->getRepository(PosTerminal::class)->findBy(['siteId' => $siteId]);

		return $this->json(['terminals' => array_map(static fn (PosTerminal $t): array => $t->toArray(), $terminals)]);
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/terminals', name: 'api_admin_ecommerce_pos_terminals_create', methods: ['POST'])]
	public function createTerminal(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$businessLocationId = isset($data['businessLocationId']) && is_int($data['businessLocationId']) ? $data['businessLocationId'] : 0;
		$warehouseId = isset($data['warehouseId']) && is_int($data['warehouseId']) ? $data['warehouseId'] : 0;
		$name = isset($data['name']) && is_string($data['name']) ? trim($data['name']) : '';
		$driverCode = isset($data['driverCode']) && is_string($data['driverCode']) ? trim($data['driverCode']) : '';
		$extId = isset($data['externalTerminalId']) && is_string($data['externalTerminalId']) ? trim($data['externalTerminalId']) : null;

		if ($businessLocationId <= 0 || $warehouseId <= 0 || '' === $name || !in_array($driverCode, ['stripe_terminal', 'square_terminal', 'cash'], true)) {
			return $this->json(['error' => 'businessLocationId, warehouseId, name, and valid driverCode are required.'], 422);
		}
		if (!$this->locationBelongsToSite($siteId, $businessLocationId) || !$this->warehouseBelongsToSite($siteId, $warehouseId)) {
			return $this->json(['error' => 'Location or warehouse not found for this site.'], 404);
		}

		$terminal = new PosTerminal($siteId, $businessLocationId, $warehouseId, $name, $driverCode, $extId);
		$this->entityManager->persist($terminal);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Registered POS terminal "%s" (%s)', $terminal->getName(), $terminal->getDriverCode()),
			action: 'ecom_pos_terminal_saved',
			objectType: 'ecommerce_pos_terminals',
			objectId: $terminal->getId(),
			siteId: $siteId,
		);

		return $this->json($terminal->toArray(), 201);
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/terminals/{id<\d+>}', name: 'api_admin_ecommerce_pos_terminals_delete', methods: ['DELETE'])]
	public function deleteTerminal(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$terminal = $this->entityManager->find(PosTerminal::class, $id);
		if (!$terminal instanceof PosTerminal || $terminal->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Terminal not found.'], 404);
		}

		$name = $terminal->getName();
		$this->entityManager->remove($terminal);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted POS terminal "%s"', $name),
			action: 'ecom_pos_terminal_deleted',
			objectType: 'ecommerce_pos_terminals',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->json(['deleted' => true]);
	}

	#[IsGranted(EcommerceSiteVoter::MANAGE)]
	#[Route('/terminals/discover', name: 'api_admin_ecommerce_pos_terminals_discover', methods: ['POST'])]
	public function discoverTerminals(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$data = json_decode($request->getContent(), true);
		$driverCode = is_array($data) && is_string($data['driverCode'] ?? null) ? trim($data['driverCode']) : '';
		$locationFilter = is_array($data) && is_string($data['locationFilter'] ?? null) ? trim($data['locationFilter']) : null;

		try {
			$readers = $this->posCheckoutService->discoverReaders($siteId, $driverCode, $locationFilter);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		return $this->json(['readers' => $readers]);
	}

	#[IsGranted(EcommerceSiteVoter::FULFILL)]
	#[Route('/sessions', name: 'api_admin_ecommerce_pos_sessions_list', methods: ['GET'])]
	public function listSessions(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<PosSession> $sessions */
		$sessions = $this->entityManager->getRepository(PosSession::class)->findBy(['siteId' => $siteId], ['openedAt' => 'DESC'], 50);

		return $this->json(['sessions' => array_map(static fn (PosSession $s): array => $s->toArray(), $sessions)]);
	}

	#[IsGranted(EcommerceSiteVoter::FULFILL)]
	#[Route('/sessions', name: 'api_admin_ecommerce_pos_sessions_open', methods: ['POST'])]
	public function openSession(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$businessLocationId = isset($data['businessLocationId']) && is_int($data['businessLocationId']) ? $data['businessLocationId'] : 0;
		$warehouseId = isset($data['warehouseId']) && is_int($data['warehouseId']) ? $data['warehouseId'] : 0;
		$openingCashMinor = isset($data['openingCashMinor']) && is_int($data['openingCashMinor']) ? max(0, $data['openingCashMinor']) : 0;
		$terminalId = isset($data['terminalId']) && is_int($data['terminalId']) && $data['terminalId'] > 0 ? $data['terminalId'] : null;

		if ($businessLocationId <= 0 || $warehouseId <= 0) {
			return $this->json(['error' => 'businessLocationId and warehouseId are required.'], 422);
		}
		if (!$this->locationBelongsToSite($siteId, $businessLocationId) || !$this->warehouseBelongsToSite($siteId, $warehouseId)) {
			return $this->json(['error' => 'Location or warehouse not found for this site.'], 404);
		}
		if (null !== $terminalId) {
			$term = $this->entityManager->find(PosTerminal::class, $terminalId);
			if (!$term instanceof PosTerminal || $term->getSiteId() !== $siteId || $term->getBusinessLocationId() !== $businessLocationId) {
				return $this->json(['error' => 'Terminal not found for this site and location.'], 404);
			}
		}

		$settings = $this->settingsRepository->findForSite($siteId) ?? new StoreSettings($siteId);
		$session = new PosSession($siteId, $businessLocationId, $warehouseId, $userId, $openingCashMinor, $settings->getBaseCurrency(), $terminalId);
		$this->entityManager->persist($session);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Opened POS session #%d at location #%d', (int) $session->getId(), $businessLocationId),
			action: 'ecom_pos_session_opened',
			objectType: 'ecommerce_pos_sessions',
			objectId: $session->getId(),
			siteId: $siteId,
		);

		return $this->json($session->toArray(), 201);
	}

	#[IsGranted(EcommerceSiteVoter::FULFILL)]
	#[Route('/sessions/{id<\d+>}/close', name: 'api_admin_ecommerce_pos_sessions_close', methods: ['POST'])]
	public function closeSession(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$userId = $this->requireUserId();
		$session = $this->entityManager->find(PosSession::class, $id);
		if (!$session instanceof PosSession || $session->getSiteId() !== $siteId) {
			return $this->json(['error' => 'POS session not found.'], 404);
		}
		if (PosSession::STATUS_CLOSED === $session->getStatus()) {
			return $this->json(['error' => 'POS session is already closed.'], 409);
		}

		$data = json_decode($request->getContent(), true);
		$countedCashMinor = is_array($data) && is_int($data['countedCashMinor'] ?? null) ? max(0, $data['countedCashMinor']) : $session->getExpectedCashMinor();
		$notes = is_array($data) && is_string($data['notes'] ?? null) ? trim($data['notes']) : null;

		$session->close($userId, $countedCashMinor, $notes);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Closed POS session #%d', $id),
			action: 'ecom_pos_session_closed',
			objectType: 'ecommerce_pos_sessions',
			objectId: $session->getId(),
			siteId: $siteId,
		);

		return $this->json($session->toArray());
	}

	#[IsGranted(EcommerceSiteVoter::FULFILL)]
	#[Route('/catalog', name: 'api_admin_ecommerce_pos_catalog', methods: ['GET'])]
	public function catalog(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$warehouseId = (int) $request->query->get('warehouseId', '0');
		$query = trim((string) $request->query->get('q', ''));
		if ($warehouseId <= 0) {
			return $this->json(['error' => 'warehouseId query parameter is required.'], 422);
		}
		if (!$this->warehouseBelongsToSite($siteId, $warehouseId)) {
			return $this->json(['error' => 'Warehouse not found for this site.'], 404);
		}

		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$params = ['siteId' => $siteId, 'warehouseId' => $warehouseId];
		$searchSql = '';
		if ('' !== $query) {
			$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], strtolower($query));
			$searchSql = " AND (LOWER(v.sku) LIKE :q ESCAPE '\\' OR LOWER(COALESCE(p.title, '')) LIKE :q ESCAPE '\\')";
			$params['q'] = '%'.$escaped.'%';
		}

		$rows = $conn->fetchAllAssociative(
			sprintf(
				'SELECT v.id AS variant_id, v.sku, v.price_minor, v.currency_code, COALESCE(p.title, v.sku) AS title,
				        COALESCE(GREATEST(0, i.on_hand - i.reserved), 0) AS available
				 FROM %1$s.ecommerce_product_variants v
				 LEFT JOIN %1$s.ecommerce_products p ON p.id = v.product_id
				 LEFT JOIN %1$s.ecommerce_inventory_items i ON i.variant_id = v.id AND i.warehouse_id = :warehouseId AND i.site_id = :siteId
				 WHERE v.site_id = :siteId AND v.enabled = TRUE %2$s
				 ORDER BY v.sku ASC
				 LIMIT 60',
				$qSchema,
				$searchSql,
			),
			$params,
		);

		return $this->json(['items' => $rows]);
	}

	#[IsGranted(EcommerceSiteVoter::FULFILL)]
	#[Route('/checkout', name: 'api_admin_ecommerce_pos_checkout', methods: ['POST'])]
	public function checkout(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->posCheckoutLimiter->create($request->getClientIp() ?? 'unknown')->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$sessionId = isset($data['sessionId']) && is_int($data['sessionId']) ? $data['sessionId'] : 0;
		$terminalId = isset($data['terminalId']) && is_int($data['terminalId']) ? $data['terminalId'] : 0;
		$idempotencyKey = isset($data['idempotencyKey']) && is_string($data['idempotencyKey']) ? trim($data['idempotencyKey']) : '';
		$items = isset($data['items']) && is_array($data['items']) ? $data['items'] : [];
		$email = isset($data['customerEmail']) && is_string($data['customerEmail']) ? trim($data['customerEmail']) : null;
		$cashTendered = isset($data['cashTenderedMinor']) && is_int($data['cashTenderedMinor']) ? $data['cashTenderedMinor'] : null;

		if ($sessionId <= 0 || $terminalId <= 0 || '' === $idempotencyKey || [] === $items) {
			return $this->json(['error' => 'sessionId, terminalId, idempotencyKey, and non-empty items are required.'], 422);
		}

		try {
			$checkout = $this->posCheckoutService->initiateCheckout($siteId, $sessionId, $terminalId, $items, $idempotencyKey, $email, $cashTendered);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json($checkout->toArray(), 201);
	}

	#[IsGranted(EcommerceSiteVoter::FULFILL)]
	#[Route('/checkout/{id<\d+>}/status', name: 'api_admin_ecommerce_pos_checkout_status', methods: ['GET'])]
	public function checkoutStatus(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		try {
			$checkout = $this->posCheckoutService->pollStatus($siteId, $id);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		}

		return $this->json($checkout->toArray());
	}

	#[IsGranted(EcommerceSiteVoter::FULFILL)]
	#[Route('/checkout/{id<\d+>}/cancel', name: 'api_admin_ecommerce_pos_checkout_cancel', methods: ['POST'])]
	public function cancelCheckout(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		try {
			$checkout = $this->posCheckoutService->cancelCheckout($siteId, $id);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 404);
		}

		return $this->json($checkout->toArray());
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createAccessDeniedException('Site context is required.');
		}
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		if ($siteId <= 0) {
			throw $this->createAccessDeniedException('Site context is required.');
		}

		return $siteId;
	}

	private function requireUserId(): int
	{
		$user = $this->getUser();
		if ($user instanceof User && null !== $user->getId()) {
			return (int) $user->getId();
		}

		return 0;
	}

	private function locationBelongsToSite(int $siteId, int $businessLocationId): bool
	{
		$loc = $this->locationRepository->find($businessLocationId);

		return $loc instanceof BusinessLocation && (int) $loc->getSiteId() === $siteId;
	}

	private function warehouseBelongsToSite(int $siteId, int $warehouseId): bool
	{
		$wh = $this->entityManager->find(Warehouse::class, $warehouseId);

		return $wh instanceof Warehouse && $wh->getSiteId() === $siteId;
	}
}
