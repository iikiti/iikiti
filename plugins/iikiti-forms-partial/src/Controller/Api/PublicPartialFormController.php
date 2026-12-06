<?php

declare(strict_types=1);

namespace iikiti\Extension\FormsPartial\Controller\Api;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Event\FormSubmissionEvent;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Stateless periodic partial form capture authenticated by HMAC-signed partialToken.
 */
#[AsController]
#[RequiresPlugin('iikiti-forms')]
#[RequiresPlugin('iikiti-forms-partial')]
final class PublicPartialFormController extends AppController
{
	private const MAX_BODY_BYTES = 65_536;

	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly FormDefinitionRepository $forms,
		private readonly FormSubmissionTokenService $tokens,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly EventDispatcherInterface $eventDispatcher,
		#[Autowire(service: 'limiter.forms_submit_ip')]
		private readonly RateLimiterFactory $ipLimiter,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/api/forms/public/{slug}/partial', name: 'api_forms_public_partial_save', methods: ['POST'], requirements: ['slug' => '[a-z0-9][a-z0-9_-]{0,119}'])]
	public function savePartial(string $slug, Request $request): JsonResponse
	{
		$siteId = (int) (SiteRegistry::getCurrent()->getId() ?? 0);
		$form = $this->forms->findActiveBySiteAndSlug($siteId, $slug);
		if (!$form instanceof FormDefinition) {
			return $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND);
		}

		if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
			return $this->json(['error' => 'Partial payload exceeds 64 KiB limit.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
		}
		$clientIp = $request->getClientIp() ?? '0.0.0.0';
		if (!$this->ipLimiter->create($siteId.':partial:'.$clientIp)->consume()->isAccepted()) {
			return $this->json(['error' => 'Too many partial save requests.'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		// Same-site Origin/Referer check.
		$origin = $request->headers->get('Origin');
		if (null !== $origin && '' !== $origin && UriHelper::extractNormalizedHost($origin, stripIpv6Brackets: false) !== strtolower($request->getHost())) {
			return $this->json(['error' => 'Cross-origin partial capture is not allowed.'], Response::HTTP_FORBIDDEN);
		}

		$decoded = json_decode($request->getContent(), true);
		if (!is_array($decoded)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}
		$partialToken = is_string($decoded['partialToken'] ?? null) ? trim($decoded['partialToken']) : '';
		$claims = '' !== $partialToken ? $this->tokens->verifyToken($siteId, $form->getSlug(), $partialToken, 'partial', consumeReplay: false) : null;
		if (null === $claims || !is_string($claims['pid'] ?? null)) {
			return $this->json(['error' => 'Invalid or expired partial token.'], Response::HTTP_UNAUTHORIZED);
		}

		$cfgTable = $this->tableNames->resolve('form_partial_configs');
		$cfgRow = $this->connection->fetchAssociative(
			sprintf('SELECT enabled, abandonment_delay_minutes FROM %s WHERE form_id = :formId LIMIT 1', $cfgTable),
			['formId' => (int) $form->getId()],
		);
		if (false === $cfgRow || !filter_var($cfgRow['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
			return $this->json(['error' => 'Partial capture is not enabled for this form.'], Response::HTTP_FORBIDDEN);
		}
		$delayMinutes = (int) ($cfgRow['abandonment_delay_minutes'] ?? 10);

		$partialUuid = $claims['pid'];
		$rawPayload = is_array($decoded['payload'] ?? null) ? $decoded['payload'] : [];
		$allowedFields = [];
		foreach ($form->getFieldsSchema() as $fieldDef) {
			if (!is_string($fieldDef['name'] ?? null)) {
				continue;
			}
			$type = is_string($fieldDef['type'] ?? null) ? $fieldDef['type'] : 'text';
			if (in_array($type, ['password', 'signature'], true)) {
				continue;
			}
			$allowedFields[$fieldDef['name']] = true;
		}
		$filteredPayload = [];
		foreach ($rawPayload as $k => $v) {
			if (is_string($k) && ([] === $allowedFields || isset($allowedFields[$k])) && !str_starts_with($k, '_')) {
				$filteredPayload[$k] = $v;
			}
		}

		$before = new FormSubmissionEvent($siteId, (int) $form->getId(), $form->getSlug(), $filteredPayload, ['partialUuid' => $partialUuid]);
		$this->eventDispatcher->dispatch($before, FormSubmissionEvent::PARTIAL_SUBMISSION_BEFORE);
		if ($before->isCancelled()) {
			return $this->json(['ok' => false, 'error' => $before->getRejectionReason() ?? 'Partial capture rejected.'], $before->getRejectionStatus());
		}

		$dispatchAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('+%d minutes', max(1, $delayMinutes)));

		$table = $this->tableNames->resolve('form_partial_submissions');
		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (site_id, form_id, form_slug, partial_uuid, status, payload, ip_hash, page_url, locale, last_activity_at, abandoned_dispatch_at, created_at, updated_at)
				 VALUES (:siteId, :formId, :formSlug, :uuid, \'in_progress\', :payload, :ipHash, :pageUrl, :locale, NOW(), :dispatchAt, NOW(), NOW())
				 ON CONFLICT (partial_uuid) DO UPDATE
				 SET payload = EXCLUDED.payload, last_activity_at = NOW(), abandoned_dispatch_at = EXCLUDED.abandoned_dispatch_at, updated_at = NOW()
				 WHERE %s.status = \'in_progress\'',
				$table,
				$table,
			),
			[
				'siteId' => $siteId,
				'formId' => (int) $form->getId(),
				'formSlug' => $form->getSlug(),
				'uuid' => $partialUuid,
				'payload' => json_encode($before->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
				'ipHash' => $this->tokens->hashIp($siteId, $clientIp),
				'pageUrl' => is_string($decoded['pageUrl'] ?? null) ? mb_substr($decoded['pageUrl'], 0, 2048) : null,
				'locale' => $request->getLocale(),
				'dispatchAt' => $dispatchAt->format('Y-m-d H:i:sP'),
			],
		);

		$this->eventDispatcher->dispatch(
			new FormSubmissionEvent($siteId, (int) $form->getId(), $form->getSlug(), $before->payload, ['partialUuid' => $partialUuid]),
			FormSubmissionEvent::PARTIAL_SUBMISSION_AFTER,
		);

		return $this->json(['ok' => true, 'partialUuid' => $partialUuid]);
	}
}
