<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\EcommerceBundles\EcommerceBundlesBundle;
use iikiti\Extension\EcommerceBundles\Entity\MerchandisingRule;
use iikiti\Extension\EcommerceBundles\Service\MerchandisingRuleEvaluator;
use iikiti\Extension\EcommerceCore\Security\EcommerceSiteVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EcommerceBundlesBundle::PLUGIN_SLUG)]
#[IsGranted(EcommerceSiteVoter::MANAGE)]
#[Route('/api/admin/ecommerce/merchandising-rules')]
final class AdminMerchandisingRuleController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly MerchandisingRuleEvaluator $ruleEvaluator,
		private readonly AuditRecorder $auditRecorder,
	) {
	}

	#[Route('', name: 'api_admin_ecommerce_merch_rules_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		/** @var list<MerchandisingRule> $rules */
		$rules = $this->entityManager->getRepository(MerchandisingRule::class)->findBy(
			['siteId' => $siteId],
			['priority' => 'DESC', 'id' => 'DESC'],
		);

		return $this->json([
			'rules' => array_map(static fn (MerchandisingRule $r): array => $r->toArray(), $rules),
		]);
	}

	#[Route('', name: 'api_admin_ecommerce_merch_rules_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		try {
			$rule = new MerchandisingRule(
				siteId: $siteId,
				name: (string) ($payload['name'] ?? 'Untitled Rule'),
				placement: (string) ($payload['placement'] ?? MerchandisingRule::PLACEMENT_CART),
				offerType: (string) ($payload['offerType'] ?? MerchandisingRule::OFFER_CROSS_SELL),
			);
			$this->applyPayload($rule, $payload);
		} catch (\DateMalformedStringException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->persist($rule);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created merchandising rule "%s" (%s)', $rule->getName(), $rule->getPlacement()),
			action: 'ecom_upsell_rule_saved',
			objectType: 'ecommerce_merchandising_rules',
			objectId: $rule->getId(),
			details: ['placement' => $rule->getPlacement(), 'offer_type' => $rule->getOfferType()],
			siteId: $siteId,
		);

		return $this->json(['rule' => $rule->toArray()], 201);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_ecommerce_merch_rules_update', methods: ['PUT', 'PATCH'])]
	public function update(int $id, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$rule = $this->entityManager->find(MerchandisingRule::class, $id);
		if (!$rule instanceof MerchandisingRule || $rule->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Rule not found.'], 404);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		try {
			$this->applyPayload($rule, $payload);
		} catch (\DateMalformedStringException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Updated merchandising rule #%d "%s"', (int) $rule->getId(), $rule->getName()),
			action: 'ecom_upsell_rule_saved',
			objectType: 'ecommerce_merchandising_rules',
			objectId: $rule->getId(),
			details: ['placement' => $rule->getPlacement(), 'enabled' => $rule->isEnabled()],
			siteId: $siteId,
		);

		return $this->json(['rule' => $rule->toArray()]);
	}

	#[Route('/{id<\d+>}', name: 'api_admin_ecommerce_merch_rules_delete', methods: ['DELETE'])]
	public function delete(int $id): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$rule = $this->entityManager->find(MerchandisingRule::class, $id);
		if (!$rule instanceof MerchandisingRule || $rule->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Rule not found.'], 404);
		}

		$ruleId = $rule->getId();
		$this->entityManager->remove($rule);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted merchandising rule #%d', (int) $ruleId),
			action: 'ecom_upsell_rule_deleted',
			objectType: 'ecommerce_merchandising_rules',
			objectId: $ruleId,
			siteId: $siteId,
		);

		return $this->json(['ok' => true]);
	}

	#[Route('/preview', name: 'api_admin_ecommerce_merch_rules_preview', methods: ['POST'])]
	public function preview(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], 400);
		}

		$placement = (string) ($payload['placement'] ?? MerchandisingRule::PLACEMENT_CART);
		$variantIds = array_values(array_filter(array_map('intval', is_array($payload['contextVariantIds'] ?? null) ? $payload['contextVariantIds'] : []), static fn (int $v): bool => $v > 0));
		$productIds = array_values(array_filter(array_map('intval', is_array($payload['contextProductIds'] ?? null) ? $payload['contextProductIds'] : []), static fn (int $v): bool => $v > 0));
		$subtotalMinor = (int) ($payload['subtotalMinor'] ?? 0);

		$recs = $this->ruleEvaluator->evaluate(
			siteId: $siteId,
			placement: $placement,
			contextVariantIds: $variantIds,
			contextProductIds: $productIds,
			subtotalMinor: $subtotalMinor,
			mintTokens: false,
		);

		return $this->json(['recommendations' => $recs]);
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function applyPayload(MerchandisingRule $rule, array $payload): void
	{
		if (isset($payload['name'])) {
			$rule->setName((string) $payload['name']);
		}
		if (isset($payload['placement'])) {
			$rule->setPlacement((string) $payload['placement']);
		}
		if (isset($payload['offerType'])) {
			$rule->setOfferType((string) $payload['offerType']);
		}
		if (isset($payload['priority'])) {
			$rule->setPriority((int) $payload['priority']);
		}
		if (isset($payload['conditions']) && is_array($payload['conditions'])) {
			$rule->setConditions($payload['conditions']);
		}
		if (isset($payload['targetVariantIds']) && is_array($payload['targetVariantIds'])) {
			$rule->setTargetVariantIds(array_values(array_map('intval', $payload['targetVariantIds'])));
		}
		if (isset($payload['discountBps'])) {
			$rule->setDiscountBps((int) $payload['discountBps']);
		}
		if (isset($payload['maxRecommendations'])) {
			$rule->setMaxRecommendations((int) $payload['maxRecommendations']);
		}
		if (isset($payload['headline'])) {
			$rule->setHeadline((string) $payload['headline']);
		}
		if (isset($payload['ctaLabel'])) {
			$rule->setCtaLabel((string) $payload['ctaLabel']);
		}
		if (array_key_exists('enabled', $payload)) {
			$rule->setEnabled((bool) $payload['enabled']);
		}
		if (array_key_exists('startsAt', $payload)) {
			$rule->setStartsAt(is_string($payload['startsAt']) && '' !== $payload['startsAt'] ? new \DateTimeImmutable($payload['startsAt']) : null);
		}
		if (array_key_exists('endsAt', $payload)) {
			$rule->setEndsAt(is_string($payload['endsAt']) && '' !== $payload['endsAt'] ? new \DateTimeImmutable($payload['endsAt']) : null);
		}
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::hasCurrent()) {
			throw $this->createNotFoundException('No active site.');
		}
		$siteId = SiteRegistry::getCurrent()->getId();
		if (null === $siteId || $siteId <= 0) {
			throw $this->createNotFoundException('No active site.');
		}

		return (int) $siteId;
	}
}
