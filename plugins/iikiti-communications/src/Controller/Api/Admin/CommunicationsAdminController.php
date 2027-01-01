<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\EmailSenderRegistry;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\Extension\Communications\Campaign\NewsletterSendDispatcher;
use iikiti\Extension\Communications\Entity\CommMessage;
use iikiti\Extension\Communications\Entity\CommSuppression;
use iikiti\Extension\Communications\Entity\EmailCampaign;
use iikiti\Extension\Communications\Entity\EmailTemplate;
use iikiti\Extension\Communications\Entity\EmailTransport;
use iikiti\Extension\Communications\Entity\SubscriberList;
use iikiti\Extension\Communications\Mail\HubEmailSender;
use iikiti\Extension\Communications\Render\EmailRenderer;
use iikiti\Extension\Communications\Repository\EmailCampaignRepository;
use iikiti\Extension\Communications\Repository\EmailTemplateRepository;
use iikiti\Extension\Communications\Repository\EmailTransportRepository;
use iikiti\Extension\Communications\Repository\SubscriberListRepository;
use iikiti\Extension\Communications\Service\CommunicationsSecretStore;
use iikiti\Extension\Communications\Service\CommunicationsSettings;
use iikiti\Extension\Communications\Service\EmailHasher;
use iikiti\Extension\Communications\Service\SubscriberManager;
use iikiti\Extension\Communications\Settings\CommunicationsSettingsSchemaProvider;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Mime\Address;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[Route('/api/admin/plugins/iikiti-communications')]
#[RequiresPlugin(HubEmailSender::PLUGIN_SLUG)]
#[IsGranted('ROLE_SITE_MANAGER')]
final readonly class CommunicationsAdminController
{
	public function __construct(
		private Security $security,
		private SiteAccessPolicy $siteAccessPolicy,
		private SudoModeGuard $sudoModeGuard,
		private EntityManagerInterface $entityManager,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EmailSenderRegistry $senderRegistry,
		private EmailSenderInterface $emailSender,
		private EmailRenderer $emailRenderer,
		private EmailTemplateRepository $templateRepository,
		private EmailTransportRepository $transportRepository,
		private SubscriberListRepository $listRepository,
		private EmailCampaignRepository $campaignRepository,
		private CommunicationsSecretStore $secretStore,
		private CommunicationsSettings $settings,
		private SettingsManager $settingsManager,
		private EmailHasher $emailHasher,
		private SubscriberManager $subscriberManager,
		private NewsletterSendDispatcher $newsletterDispatcher,
		private AuditRecorder $auditRecorder,
		#[Autowire(service: 'limiter.communications_test_send')]
		private RateLimiterFactory $testSendLimiter,
	) {
	}

	#[Route('/senders', name: 'api_admin_comm_senders_list', methods: ['GET'])]
	public function listSenders(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();

		$items = [];
		foreach ($this->senderRegistry->all() as $d) {
			$policy = $this->settings->getSenderPolicy($siteId, $d->key);
			$items[] = [
				'key' => $d->key,
				'label' => $d->label,
				'ownerPlugin' => $d->ownerPlugin,
				'category' => $d->category->value,
				'critical' => $d->critical,
				'enabled' => $d->critical ? true : $policy['enabled'],
				'templateId' => $policy['templateId'],
			];
		}

		return $this->noStore(['senders' => $items]);
	}

	#[Route('/senders/{senderKey}', name: 'api_admin_comm_senders_update', methods: ['PUT'])]
	public function updateSender(string $senderKey, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		if (!$this->senderRegistry->has($senderKey)) {
			return $this->noStore(['error' => 'Unknown sender key'], Response::HTTP_NOT_FOUND);
		}
		$descriptor = $this->senderRegistry->get($senderKey);
		$payload = $this->jsonPayload($request);
		$enabled = (bool) ($payload['enabled'] ?? true);
		if ($descriptor->critical && !$enabled) {
			return $this->noStore(['error' => 'Critical senders cannot be disabled'], Response::HTTP_BAD_REQUEST);
		}
		$templateId = isset($payload['templateId']) && is_numeric($payload['templateId']) ? (int) $payload['templateId'] : null;

		$siteId = (int) $site->getId();
		if (null !== $templateId) {
			$template = $this->templateRepository->find($templateId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if (!$template instanceof EmailTemplate || ((int) $template->getSiteId() !== $siteId && 0 !== (int) $template->getSiteId())) {
				return $this->noStore(['error' => 'Template not found'], Response::HTTP_NOT_FOUND);
			}
		}
		$values = $this->settings->forSite($siteId);
		$policies = is_array($values['senderPolicies'] ?? null) ? $values['senderPolicies'] : [];
		$policies[$senderKey] = ['enabled' => $enabled, 'templateId' => $templateId];
		$values['senderPolicies'] = $policies;

		$user = $this->security->getUser();
		$this->settingsManager->save(
			SettingsScope::Site,
			$siteId,
			CommunicationsSettingsSchemaProvider::NAMESPACE,
			$values,
			$user instanceof User ? $user : null,
		);

		$this->auditRecorder->record(
			summary: sprintf('Updated sender policy for "%s".', $senderKey),
			action: 'comm_sender_policy_changed',
			objectType: 'EmailSender',
			siteId: $siteId,
			details: ['senderKey' => $senderKey, 'enabled' => $enabled, 'templateId' => $templateId],
		);

		return $this->noStore(['ok' => true, 'senderKey' => $senderKey, 'enabled' => $enabled, 'templateId' => $templateId]);
	}

	#[Route('/templates', name: 'api_admin_comm_templates_list', methods: ['GET'])]
	public function listTemplates(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$all = $this->templateRepository->findBy(['site' => [$siteId, 0]], null, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		$items = [];
		foreach ($all as $t) {
			$tSiteId = (int) $t->getSiteId();
			$items[] = [
				'id' => $t->getId(),
				'siteId' => $tSiteId,
				'name' => (string) ($t->getProperties()->get('name')?->getValue() ?? 'Template #'.$t->getId()),
				'kind' => $t->getKind(),
				'senderKey' => $t->getSenderKey(),
				'subject' => $t->getSubject(),
				'preheader' => $t->getPreheader(),
			];
		}

		return $this->noStore(['templates' => $items]);
	}

	#[Route('/templates', name: 'api_admin_comm_templates_create', methods: ['POST'])]
	public function createTemplate(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$payload = $this->jsonPayload($request);
		$name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
		if ('' === $name) {
			return $this->noStore(['error' => 'Template name is required'], Response::HTTP_BAD_REQUEST);
		}

		$template = new EmailTemplate()->
			setKind(is_string($payload['kind'] ?? null) ? $payload['kind'] : EmailTemplate::KIND_MESSAGE)->
			setSenderKey(is_string($payload['senderKey'] ?? null) && '' !== $payload['senderKey'] ? $payload['senderKey'] : null)->
			setSubject(is_string($payload['subject'] ?? null) ? $payload['subject'] : $name)->
			setPreheader(is_string($payload['preheader'] ?? null) ? $payload['preheader'] : null);
		$template->setSiteId((int) $site->getId());
		$template->setProperty('name', $name);
		$template->setProperty('blocks_draft', is_array($payload['blocks'] ?? null) ? $payload['blocks'] : ['body' => []]);
		$this->entityManager->persist($template);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created email template "%s".', $name),
			action: 'comm_template_published',
			objectType: 'EmailTemplate',
			objectId: (int) $template->getId(),
			siteId: (int) $site->getId(),
		);

		return $this->noStore(['id' => $template->getId(), 'name' => $name], Response::HTTP_CREATED);
	}

	#[Route('/templates/{id<\d+>}/preview', name: 'api_admin_comm_templates_preview', methods: ['POST'])]
	public function previewTemplate(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$template = $this->templateRepository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$template instanceof EmailTemplate || ((int) $template->getSiteId() !== (int) $site->getId() && 0 !== (int) $template->getSiteId())) {
			return $this->noStore(['error' => 'Template not found'], Response::HTTP_NOT_FOUND);
		}

		$senderKey = $template->getSenderKey();
		$descriptor = null !== $senderKey && $this->senderRegistry->has($senderKey) ? $this->senderRegistry->get($senderKey) : null;
		$context = null !== $descriptor ? $descriptor->sampleContext : [];
		$rendered = $this->emailRenderer->render($template, $context, $descriptor);

		return $this->noStore([
			'subject' => $rendered->subject,
			'preheader' => $rendered->preheader,
			'html' => $rendered->html,
			'text' => $rendered->text,
		]);
	}

	#[Route('/templates/{id<\d+>}/test-send', name: 'api_admin_comm_templates_test_send', methods: ['POST'])]
	public function testSendTemplate(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			return $this->noStore(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (!$this->testSendLimiter->create('user:'.$user->getId())->consume(1)->isAccepted()) {
			return $this->noStore(['error' => 'Rate limit exceeded'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$emails = $user->getEmails() ?? [];
		$userEmail = $emails[0] ?? $user->getUserIdentifier();
		if (false === filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
			return $this->noStore(['error' => 'Current user has no valid email address'], Response::HTTP_BAD_REQUEST);
		}

		$template = $this->templateRepository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$template instanceof EmailTemplate || ((int) $template->getSiteId() !== (int) $site->getId() && 0 !== (int) $template->getSiteId())) {
			return $this->noStore(['error' => 'Template not found'], Response::HTTP_NOT_FOUND);
		}

		$senderKey = $template->getSenderKey();
		$descriptor = null !== $senderKey && $this->senderRegistry->has($senderKey) ? $this->senderRegistry->get($senderKey) : null;
		$sampleCtx = null !== $descriptor ? $descriptor->sampleContext : [];
		$rendered = $this->emailRenderer->render($template, $sampleCtx, $descriptor);

		$result = $this->emailSender->send(new OutboundEmail(
			senderKey: null !== $descriptor ? $descriptor->key : 'communications.newsletter',
			siteId: (int) $site->getId(),
			recipients: [new Address($userEmail)],
			context: null !== $descriptor ? $descriptor->sampleContext : ['campaignName' => 'Test', 'unsubscribeUrl' => '#', 'postalAddress' => 'Test'],
			deliveryMode: DeliveryMode::Sync,
			subjectOverride: '[TEST] '.$rendered->subject,
			htmlOverride: $rendered->html,
			textOverride: $rendered->text,
		));

		$this->auditRecorder->record(
			summary: sprintf('Sent test email for template #%d to current user.', $id),
			action: 'comm_test_sent',
			objectType: 'EmailTemplate',
			objectId: $id,
			siteId: (int) $site->getId(),
		);

		return $this->noStore(['status' => $result->status, 'error' => $result->error]);
	}

	#[Route('/transports', name: 'api_admin_comm_transports_list', methods: ['GET'])]
	public function listTransports(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$user = $this->security->getUser();
		$isGlobalAdmin = $user instanceof User && $this->siteAccessPolicy->isGlobalAdmin($user);
		$siteId = (int) $site->getId();
		$all = $this->transportRepository->findBy(['site' => [$siteId, 0]], ['priority' => 'ASC'], null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		$items = [];
		foreach ($all as $t) {
			$tSiteId = (int) $t->getSiteId();
			$redactGlobal = 0 === $tSiteId && !$isGlobalAdmin;
			$items[] = [
				'id' => $t->getId(),
				'siteId' => $tSiteId,
				'name' => (string) ($t->getProperties()->get('name')?->getValue() ?? strtoupper($t->getProvider())),
				'provider' => $t->getProvider(),
				'categories' => $t->getCategories(),
				'priority' => $t->getPriority(),
				'enabled' => $t->isEnabled(),
				'config' => $redactGlobal ? [] : $t->getConfig(),
				'webhookUrl' => $redactGlobal ? null : '/api/communications/webhooks/'.$t->getId(),
				'hasSecret' => $this->secretStore->hasSecret($t, CommunicationsSecretStore::KEY_API_KEY) ||
					$this->secretStore->hasSecret($t, CommunicationsSecretStore::KEY_SMTP_PASSWORD) ||
					$this->secretStore->hasSecret($t, CommunicationsSecretStore::KEY_AWS_ACCESS_KEY_ID),
			];
		}

		return $this->noStore(['transports' => $items]);
	}

	#[Route('/transports', name: 'api_admin_comm_transports_create', methods: ['POST'])]
	#[IsGranted('ROLE_ADMIN')]
	public function createTransport(Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication();
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			return $this->noStore(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->jsonPayload($request);
		$isGlobal = true === ($payload['global'] ?? false);
		if ($isGlobal) {
			if (!$this->siteAccessPolicy->isGlobalAdmin($user)) {
				return $this->noStore(['error' => 'Only global administrators may create global transports'], Response::HTTP_FORBIDDEN);
			}
		} elseif (!$this->siteAccessPolicy->isGlobalAdmin($user) && !$this->siteAccessPolicy->hasSiteRole($user, $site, 'ROLE_ADMIN')) {
			return $this->noStore(['error' => 'Site administrator role required to create transports'], Response::HTTP_FORBIDDEN);
		}

		$provider = is_string($payload['provider'] ?? null) ? $payload['provider'] : EmailTransport::PROVIDER_SMTP;
		$name = is_string($payload['name'] ?? null) && '' !== trim($payload['name']) ? trim($payload['name']) : strtoupper($provider).' Transport';
		$targetSiteId = $isGlobal ? 0 : (int) $site->getId();

		/** @var list<string> $categories */
		$categories = is_array($payload['categories'] ?? null) ? array_values(array_filter($payload['categories'], 'is_string')) : [];
		$config = is_array($payload['config'] ?? null) ? $payload['config'] : [];

		$transport = new EmailTransport()->
			setProvider($provider)->
			setCategories($categories)->
			setPriority(is_int($payload['priority'] ?? null) ? $payload['priority'] : 10)->
			setEnabled((bool) ($payload['enabled'] ?? true))->
			setConfig($config);
		$transport->setSiteId($targetSiteId);
		$transport->setProperty('name', $name);

		$this->connection->beginTransaction();
		try {
			// Two-step write: persist & flush first so SecretsApi has a persisted owner ID.
			$this->entityManager->persist($transport);
			$this->entityManager->flush();

			$secretSet = false;
			$secrets = is_array($payload['secrets'] ?? null) ? $payload['secrets'] : [];
			foreach ([
				'apiKey' => CommunicationsSecretStore::KEY_API_KEY,
				'smtpPassword' => CommunicationsSecretStore::KEY_SMTP_PASSWORD,
				'awsAccessKeyId' => CommunicationsSecretStore::KEY_AWS_ACCESS_KEY_ID,
				'awsSecretAccessKey' => CommunicationsSecretStore::KEY_AWS_SECRET_ACCESS_KEY,
				'webhookSecrets' => CommunicationsSecretStore::KEY_WEBHOOK_SECRETS,
			] as $inputKey => $secretKey) {
				if (isset($secrets[$inputKey]) && '' !== $secrets[$inputKey] && [] !== $secrets[$inputKey]) {
					$this->secretStore->setSecret($transport, $secretKey, $secrets[$inputKey]);
					$secretSet = true;
				}
			}
			$this->entityManager->flush();
			$this->connection->commit();
		} catch (\Throwable $e) {
			$this->connection->rollBack();
			throw $e;
		}

		$this->auditRecorder->record(
			summary: sprintf('Created %s email transport "%s".', $provider, $name),
			action: 'comm_transport_changed',
			objectType: 'EmailTransport',
			objectId: (int) $transport->getId(),
			siteId: $targetSiteId,
		);
		if ($secretSet) {
			$this->auditRecorder->record(
				summary: sprintf('Stored encrypted credentials for transport #%d.', (int) $transport->getId()),
				action: 'comm_transport_secret_set',
				objectType: 'EmailTransport',
				objectId: (int) $transport->getId(),
				siteId: $targetSiteId,
			);
		}

		return $this->noStore([
			'id' => $transport->getId(),
			'webhookUrl' => '/api/communications/webhooks/'.$transport->getId(),
		], Response::HTTP_CREATED);
	}

	#[Route('/deliveries', name: 'api_admin_comm_deliveries_list', methods: ['GET'])]
	public function listDeliveries(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$table = $this->tableNames->resolve('comm_messages');
		$where = ['site_id = :siteId'];
		$params = ['siteId' => $siteId];

		$status = $request->query->get('status');
		if (is_string($status) && '' !== $status) {
			$where[] = 'status = :status';
			$params['status'] = $status;
		}
		$senderKey = $request->query->get('senderKey');
		if (is_string($senderKey) && '' !== $senderKey) {
			$where[] = 'sender_key = :senderKey';
			$params['senderKey'] = $senderKey;
		}
		$email = $request->query->get('email');
		if (is_string($email) && '' !== trim($email)) {
			$where[] = 'recipient_hash = :hash';
			$params['hash'] = $this->emailHasher->hash($email);
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, sender_key, category, recipient, status, transport_id, provider_message_id, error, queued_at, sent_at FROM %s WHERE %s ORDER BY id DESC LIMIT 100', $table, implode(' AND ', $where)),
			$params,
		);

		return $this->noStore(['deliveries' => $rows]);
	}

	#[Route('/deliveries/{id<\d+>}/events', name: 'api_admin_comm_delivery_events', methods: ['GET'])]
	public function listDeliveryEvents(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$msg = $this->entityManager->find(CommMessage::class, $id);
		if (!$msg instanceof CommMessage || $msg->getSiteId() !== (int) $site->getId()) {
			return $this->noStore(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$table = $this->tableNames->resolve('comm_message_events');
		$events = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, type, occurred_at, meta FROM %s WHERE message_id = :mid ORDER BY occurred_at ASC', $table),
			['mid' => $id],
		);

		return $this->noStore(['events' => $events]);
	}

	#[Route('/suppressions', name: 'api_admin_comm_suppressions_list', methods: ['GET'])]
	public function listSuppressions(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$table = $this->tableNames->resolve('comm_suppressions');
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, email_hash, reason, source, created_at, expires_at FROM %s WHERE site_id = :siteId ORDER BY id DESC LIMIT 100', $table),
			['siteId' => (int) $site->getId()],
		);

		return $this->noStore(['suppressions' => $rows]);
	}

	#[Route('/suppressions', name: 'api_admin_comm_suppressions_add', methods: ['POST'])]
	public function addSuppression(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$payload = $this->jsonPayload($request);
		$email = is_string($payload['email'] ?? null) ? trim($payload['email']) : '';
		if (false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return $this->noStore(['error' => 'Valid email is required'], Response::HTTP_BAD_REQUEST);
		}
		$reason = is_string($payload['reason'] ?? null) && '' !== trim($payload['reason']) ? trim($payload['reason']) : 'manual';
		$siteId = (int) $site->getId();
		$hash = $this->emailHasher->hash($email);

		$sup = new CommSuppression($siteId, $hash, $reason, 'admin');
		try {
			$this->entityManager->persist($sup);
			$this->entityManager->flush();
		} catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
			return $this->noStore(['error' => 'Email is already suppressed on this site'], Response::HTTP_CONFLICT);
		}

		$this->auditRecorder->record(
			summary: sprintf('Added email suppression (%s).', $reason),
			action: 'comm_suppression_added',
			objectType: 'CommSuppression',
			objectId: (int) $sup->getId(),
			siteId: $siteId,
		);

		return $this->noStore(['id' => $sup->getId()], Response::HTTP_CREATED);
	}

	#[Route('/suppressions/{id<\d+>}', name: 'api_admin_comm_suppressions_delete', methods: ['DELETE'])]
	public function deleteSuppression(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$sup = $this->entityManager->find(CommSuppression::class, $id);
		if (!$sup instanceof CommSuppression || $sup->getSiteId() !== (int) $site->getId()) {
			return $this->noStore(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}
		$this->entityManager->remove($sup);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Removed email suppression #%d.', $id),
			action: 'comm_suppression_removed',
			objectType: 'CommSuppression',
			objectId: $id,
			siteId: (int) $site->getId(),
		);

		return $this->noStore(['ok' => true]);
	}

	#[Route('/lists', name: 'api_admin_comm_lists_list', methods: ['GET'])]
	public function listLists(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$all = $this->listRepository->findBy(['site' => $siteId], null, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		$items = [];
		foreach ($all as $l) {
			$items[] = [
				'id' => $l->getId(),
				'name' => (string) ($l->getProperties()->get('name')?->getValue() ?? $l->getSlug()),
				'slug' => $l->getSlug(),
				'doubleOptIn' => $l->isDoubleOptIn(),
				'consentVersion' => $l->getConsentVersion(),
			];
		}

		return $this->noStore(['lists' => $items]);
	}

	#[Route('/lists', name: 'api_admin_comm_lists_create', methods: ['POST'])]
	public function createList(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$payload = $this->jsonPayload($request);
		$name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
		$slug = is_string($payload['slug'] ?? null) ? trim($payload['slug']) : '';
		if ('' === $name || '' === $slug) {
			return $this->noStore(['error' => 'Name and slug are required'], Response::HTTP_BAD_REQUEST);
		}

		$list = new SubscriberList()->
			setSlug($slug)->
			setDoubleOptIn((bool) ($payload['doubleOptIn'] ?? true))->
			setConsentText(is_string($payload['consentText'] ?? null) ? $payload['consentText'] : '')->
			setConsentVersion(is_string($payload['consentVersion'] ?? null) ? $payload['consentVersion'] : '1.0')->
			setTrackingDisclosed((bool) ($payload['trackingDisclosed'] ?? false));
		$list->setSiteId((int) $site->getId());
		$list->setProperty('name', $name);
		$this->entityManager->persist($list);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created subscriber list "%s".', $name),
			action: 'comm_list_changed',
			objectType: 'SubscriberList',
			objectId: (int) $list->getId(),
			siteId: (int) $site->getId(),
		);

		return $this->noStore(['id' => $list->getId(), 'slug' => $slug], Response::HTTP_CREATED);
	}

	#[Route('/lists/{id<\d+>}/import', name: 'api_admin_comm_lists_import', methods: ['POST'])]
	public function importSubscribers(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$payload = $this->jsonPayload($request);
		if (true !== ($payload['consentAttested'] ?? false)) {
			return $this->noStore(['error' => 'Prior consent attestation is required for subscriber imports'], Response::HTTP_BAD_REQUEST);
		}
		$list = $this->listRepository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$list instanceof SubscriberList || (int) $list->getSiteId() !== (int) $site->getId()) {
			return $this->noStore(['error' => 'List not found'], Response::HTTP_NOT_FOUND);
		}

		$emails = is_array($payload['emails'] ?? null) ? $payload['emails'] : [];
		$imported = 0;
		foreach (array_slice($emails, 0, 1000) as $rawEmail) {
			if (!is_string($rawEmail) || false === filter_var(trim($rawEmail), FILTER_VALIDATE_EMAIL)) {
				continue;
			}
			$this->subscriberManager->subscribe($site, $list, trim($rawEmail), null, null, 'import', true);
			++$imported;
		}

		$this->auditRecorder->record(
			summary: sprintf('Imported %d subscribers into list #%d.', $imported, $id),
			action: 'comm_subscribers_imported',
			objectType: 'SubscriberList',
			objectId: $id,
			siteId: (int) $site->getId(),
		);

		return $this->noStore(['imported' => $imported]);
	}

	#[Route('/campaigns', name: 'api_admin_comm_campaigns_list', methods: ['GET'])]
	public function listCampaigns(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$all = $this->campaignRepository->findBy(['site' => $siteId], null, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		$items = [];
		foreach ($all as $c) {
			$items[] = [
				'id' => $c->getId(),
				'name' => (string) ($c->getProperties()->get('name')?->getValue() ?? 'Campaign #'.$c->getId()),
				'kind' => $c->getKind(),
				'status' => $c->getStatus(),
				'listId' => $c->getListId(),
				'templateId' => $c->getTemplateId(),
			];
		}

		return $this->noStore(['campaigns' => $items]);
	}

	#[Route('/campaigns', name: 'api_admin_comm_campaigns_create', methods: ['POST'])]
	public function createCampaign(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$payload = $this->jsonPayload($request);
		$name = is_string($payload['name'] ?? null) ? trim($payload['name']) : '';
		if ('' === $name) {
			return $this->noStore(['error' => 'Campaign name is required'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = (int) $site->getId();
		$listId = isset($payload['listId']) && is_numeric($payload['listId']) ? (int) $payload['listId'] : null;
		$templateId = isset($payload['templateId']) && is_numeric($payload['templateId']) ? (int) $payload['templateId'] : null;
		if (null !== $listId) {
			$list = $this->listRepository->find($listId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if (!$list instanceof SubscriberList || (int) $list->getSiteId() !== $siteId) {
				return $this->noStore(['error' => 'Subscriber list not found'], Response::HTTP_NOT_FOUND);
			}
		}
		if (null !== $templateId) {
			$tpl = $this->templateRepository->find($templateId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
			if (!$tpl instanceof EmailTemplate || ((int) $tpl->getSiteId() !== $siteId && 0 !== (int) $tpl->getSiteId())) {
				return $this->noStore(['error' => 'Email template not found'], Response::HTTP_NOT_FOUND);
			}
		}

		$campaign = new EmailCampaign()->
			setKind(is_string($payload['kind'] ?? null) ? $payload['kind'] : EmailCampaign::KIND_NEWSLETTER)->
			setListId($listId)->
			setTemplateId($templateId);
		$campaign->setSiteId($siteId);
		$campaign->setProperty('name', $name);
		$this->entityManager->persist($campaign);
		$this->entityManager->flush();

		return $this->noStore(['id' => $campaign->getId()], Response::HTTP_CREATED);
	}

	#[Route('/campaigns/{id<\d+>}/send', name: 'api_admin_comm_campaigns_send', methods: ['POST'])]
	public function sendCampaign(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$campaign = $this->campaignRepository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$campaign instanceof EmailCampaign || (int) $campaign->getSiteId() !== (int) $site->getId()) {
			return $this->noStore(['error' => 'Campaign not found'], Response::HTTP_NOT_FOUND);
		}

		try {
			$dispatched = $this->newsletterDispatcher->dispatch($campaign, $request->getSchemeAndHttpHost());
		} catch (\LogicException|\InvalidArgumentException $e) {
			return $this->noStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		$this->auditRecorder->record(
			summary: sprintf('Dispatched campaign #%d (%d recipients).', $id, $dispatched),
			action: 'comm_campaign_scheduled',
			objectType: 'EmailCampaign',
			objectId: $id,
			siteId: (int) $site->getId(),
		);

		return $this->noStore(['dispatched' => $dispatched, 'status' => $campaign->getStatus()]);
	}

	#[Route('/campaigns/{id<\d+>}/cancel', name: 'api_admin_comm_campaigns_cancel', methods: ['POST'])]
	public function cancelCampaign(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$campaign = $this->campaignRepository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$campaign instanceof EmailCampaign || (int) $campaign->getSiteId() !== (int) $site->getId()) {
			return $this->noStore(['error' => 'Campaign not found'], Response::HTTP_NOT_FOUND);
		}
		$campaign->setStatus(EmailCampaign::STATUS_CANCELLED);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Cancelled campaign #%d.', $id),
			action: 'comm_campaign_cancelled',
			objectType: 'EmailCampaign',
			objectId: $id,
			siteId: (int) $site->getId(),
		);

		return $this->noStore(['status' => $campaign->getStatus()]);
	}

	/**
	 * @return array{0: Site|null, 1: JsonResponse|null}
	 */
	private function resolveAuthorizedSite(Request $request): array
	{
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			return [null, $this->noStore(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN)];
		}
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site) {
			return [null, $this->noStore(['error' => 'Site context required'], Response::HTTP_BAD_REQUEST)];
		}
		if (!$this->siteAccessPolicy->isGlobalAdmin($user) && !$this->siteAccessPolicy->hasSiteRole($user, $site, 'ROLE_SITE_MANAGER')) {
			return [null, $this->noStore(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN)];
		}

		return [$site, null];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function jsonPayload(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function noStore(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, ['Cache-Control' => 'no-store']);
	}
}
