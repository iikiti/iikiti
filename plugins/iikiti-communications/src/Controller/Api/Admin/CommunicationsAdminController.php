<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Connectors\ConnectorErrorSanitizer;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\ConnectedAccountSiteLink;
use iikiti\CMS\Entity\Object\ConnectedAccount;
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
use iikiti\Extension\Communications\Service\EmailResendService;
use iikiti\Extension\Communications\Service\SubscriberManager;
use iikiti\Extension\Communications\Service\TransportRouter;
use iikiti\Extension\Communications\Settings\CommunicationsSettingsSchemaProvider;
use iikiti\Extension\Communications\Transport\EmailTransportProviderRegistry;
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
		private EmailTransportProviderRegistry $providerRegistry,
		private TransportRouter $transportRouter,
		private EmailResendService $resendService,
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

	#[Route('/transports/providers', name: 'api_admin_comm_transports_providers', methods: ['GET'])]
	public function listTransportProviders(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$user = $this->security->getUser();
		$isGlobalAdmin = $user instanceof User && $this->siteAccessPolicy->isGlobalAdmin($user);
		$siteId = (int) $site->getId();

		$providers = $this->providerRegistry->allActiveForSite($siteId);
		$descriptors = [];
		$oauthProviderKeys = [];
		foreach ($providers as $provider) {
			$desc = $provider->getDescriptor();
			$descriptors[] = $desc->toArray();
			if (null !== $desc->connectedAccountProviderKey) {
				$oauthProviderKeys[] = $desc->connectedAccountProviderKey;
			}
		}

		$accounts = [];
		if ([] !== $oauthProviderKeys) {
			$linkTable = $this->tableNames->resolve('connected_account_site_links');
			$linkedIds = [];
			if (!$isGlobalAdmin) {
				$rows = $this->connection->fetchFirstColumn(
					sprintf('SELECT account_id FROM %s WHERE site_id = :siteId AND enabled = TRUE', $linkTable),
					['siteId' => $siteId],
				);
				$linkedIds = array_map(static fn (mixed $v): int => (int) $v, $rows);
			}

			$allAccounts = $this->entityManager->getRepository(ConnectedAccount::class)->findBy(
				['provider' => array_values(array_unique($oauthProviderKeys))],
				null,
				null,
				null,
				['filterBySite' => false, 'filterByPublished' => false],
			);
			foreach ($allAccounts as $account) {
				$accId = (int) $account->getId();
				if (!$isGlobalAdmin && !in_array($accId, $linkedIds, true)) {
					continue;
				}
				$accounts[] = [
					'id' => $accId,
					'label' => $account->getLabel(),
					'provider' => $account->getProvider(),
					'status' => $account->getStatus(),
				];
			}
		}

		return $this->noStore([
			'providers' => $descriptors,
			'connectedAccounts' => $accounts,
			'isGlobalAdmin' => $isGlobalAdmin,
		]);
	}

	#[Route('/transports', name: 'api_admin_comm_transports_create', methods: ['POST'])]
	#[IsGranted('ROLE_ADMIN')]
	public function createTransport(Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication('mail:relays:write');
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
		$isGlobalAdmin = $this->siteAccessPolicy->isGlobalAdmin($user);
		if ($isGlobal) {
			if (!$isGlobalAdmin) {
				return $this->noStore(['error' => 'Only global administrators may create global transports'], Response::HTTP_FORBIDDEN);
			}
		} elseif (!$isGlobalAdmin && !$this->siteAccessPolicy->hasSiteRole($user, $site, 'ROLE_ADMIN')) {
			return $this->noStore(['error' => 'Site administrator role required to create transports'], Response::HTTP_FORBIDDEN);
		}

		$providerKey = is_string($payload['provider'] ?? null) ? trim($payload['provider']) : EmailTransport::PROVIDER_SMTP;
		$targetSiteId = $isGlobal ? 0 : (int) $site->getId();
		if (!$this->providerRegistry->isActiveForSite($providerKey, $targetSiteId)) {
			return $this->noStore(['error' => sprintf('Email transport provider "%s" is unknown or not active for this scope.', $providerKey)], Response::HTTP_BAD_REQUEST);
		}
		$provider = $this->providerRegistry->get($providerKey);

		/** @var array<string, mixed> $config */
		$config = is_array($payload['config'] ?? null) ? $payload['config'] : [];
		try {
			$provider->validateConfig($config);
			$this->authorizeConnectedAccountBinding($provider->getDescriptor()->connectedAccountProviderKey, $config, $targetSiteId, $isGlobalAdmin, true);
		} catch (\InvalidArgumentException|\RuntimeException $e) {
			return $this->noStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		$name = is_string($payload['name'] ?? null) && '' !== trim($payload['name']) ? trim($payload['name']) : strtoupper($providerKey).' Transport';
		/** @var list<string> $categories */
		$categories = is_array($payload['categories'] ?? null) ? array_values(array_filter($payload['categories'], 'is_string')) : [];

		$transport = new EmailTransport()->
			setProvider($providerKey)->
			setCategories($categories)->
			setPriority(is_int($payload['priority'] ?? null) ? $payload['priority'] : 10)->
			setEnabled((bool) ($payload['enabled'] ?? true))->
			setConfig($config);
		$transport->setSiteId($targetSiteId);
		$transport->setProperty('name', $name);

		$allowedSecrets = $provider->getSecretKeys();
		$this->connection->beginTransaction();
		try {
			// Two-step write: persist & flush first so SecretsApi has a persisted owner ID.
			$this->entityManager->persist($transport);
			$this->entityManager->flush();

			$secretSet = false;
			$secrets = is_array($payload['secrets'] ?? null) ? $payload['secrets'] : [];
			foreach ($allowedSecrets as $inputKey => $secretKey) {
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
			summary: sprintf('Created %s email transport "%s".', $providerKey, $name),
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

	#[Route('/transports/{id<\d+>}', name: 'api_admin_comm_transports_update', methods: ['PUT'])]
	#[IsGranted('ROLE_ADMIN')]
	public function updateTransport(int $id, Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication('mail:relays:write');
		[$transport, $site, $isGlobalAdmin, $error] = $this->resolveAuthorizedTransport($id, $request);
		if (null !== $error || !$transport instanceof EmailTransport || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$providerKey = $transport->getProvider();
		$targetSiteId = (int) $transport->getSiteId();
		if (!$this->providerRegistry->isActiveForSite($providerKey, $targetSiteId)) {
			return $this->noStore(['error' => sprintf('Email transport provider "%s" is not active for this scope.', $providerKey)], Response::HTTP_BAD_REQUEST);
		}
		$provider = $this->providerRegistry->get($providerKey);

		$payload = $this->jsonPayload($request);
		/** @var array<string, mixed> $config */
		$config = array_key_exists('config', $payload) && is_array($payload['config']) ? $payload['config'] : $transport->getConfig();
		try {
			$provider->validateConfig($config);
			$this->authorizeConnectedAccountBinding($provider->getDescriptor()->connectedAccountProviderKey, $config, $targetSiteId, $isGlobalAdmin, true);
		} catch (\InvalidArgumentException|\RuntimeException $e) {
			return $this->noStore(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}

		if (is_string($payload['name'] ?? null) && '' !== trim($payload['name'])) {
			$transport->setProperty('name', trim($payload['name']));
		}
		if (is_array($payload['categories'] ?? null)) {
			/** @var list<string> $categories */
			$categories = array_values(array_filter($payload['categories'], 'is_string'));
			$transport->setCategories($categories);
		}
		if (isset($payload['priority']) && is_int($payload['priority'])) {
			$transport->setPriority($payload['priority']);
		}
		if (array_key_exists('enabled', $payload)) {
			$transport->setEnabled((bool) $payload['enabled']);
		}
		$transport->setConfig($config);

		$secretSet = false;
		$secrets = is_array($payload['secrets'] ?? null) ? $payload['secrets'] : [];
		foreach ($provider->getSecretKeys() as $inputKey => $secretKey) {
			if (isset($secrets[$inputKey]) && '' !== $secrets[$inputKey] && [] !== $secrets[$inputKey]) {
				$this->secretStore->setSecret($transport, $secretKey, $secrets[$inputKey]);
				$secretSet = true;
			}
		}

		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Updated %s email transport #%d.', $providerKey, $id),
			action: 'comm_transport_changed',
			objectType: 'EmailTransport',
			objectId: $id,
			siteId: $targetSiteId,
		);
		if ($secretSet) {
			$this->auditRecorder->record(
				summary: sprintf('Rotated encrypted credentials for transport #%d.', $id),
				action: 'comm_transport_secret_set',
				objectType: 'EmailTransport',
				objectId: $id,
				siteId: $targetSiteId,
			);
		}

		return $this->noStore(['ok' => true, 'id' => $id]);
	}

	#[Route('/transports/{id<\d+>}', name: 'api_admin_comm_transports_delete', methods: ['DELETE'])]
	#[IsGranted('ROLE_ADMIN')]
	public function deleteTransport(int $id, Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication('mail:relays:write');
		[$transport, , , $error] = $this->resolveAuthorizedTransport($id, $request);
		if (null !== $error || !$transport instanceof EmailTransport) {
			return $error ?? $this->noStore(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$targetSiteId = (int) $transport->getSiteId();
		$secretKeys = [
			CommunicationsSecretStore::KEY_API_KEY,
			CommunicationsSecretStore::KEY_SMTP_PASSWORD,
			CommunicationsSecretStore::KEY_AWS_ACCESS_KEY_ID,
			CommunicationsSecretStore::KEY_AWS_SECRET_ACCESS_KEY,
			CommunicationsSecretStore::KEY_WEBHOOK_SECRETS,
		];
		$provider = $this->providerRegistry->find($transport->getProvider());
		if (null !== $provider) {
			foreach ($provider->getSecretKeys() as $providerSecretKey) {
				$secretKeys[] = $providerSecretKey;
			}
		}
		foreach (array_unique($secretKeys) as $secretKey) {
			if ($this->secretStore->hasSecret($transport, $secretKey)) {
				$this->secretStore->deleteSecret($transport, $secretKey);
			}
		}

		$this->entityManager->remove($transport);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted email transport #%d.', $id),
			action: 'comm_transport_changed',
			objectType: 'EmailTransport',
			objectId: $id,
			siteId: $targetSiteId,
		);

		return $this->noStore(['ok' => true]);
	}

	#[Route('/transports/{id<\d+>}/default', name: 'api_admin_comm_transports_set_default', methods: ['PUT'])]
	#[IsGranted('ROLE_ADMIN')]
	public function setDefaultTransport(int $id, Request $request): JsonResponse
	{
		$this->sudoModeGuard->requireRecentAuthentication('mail:relays:write');
		[$transport, , , $error] = $this->resolveAuthorizedTransport($id, $request);
		if (null !== $error || !$transport instanceof EmailTransport) {
			return $error ?? $this->noStore(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$targetSiteId = (int) $transport->getSiteId();
		$all = $this->transportRepository->findBy(
			['site' => $targetSiteId],
			['priority' => 'ASC'],
			null,
			null,
			['filterBySite' => false, 'filterByPublished' => false],
		);
		$minPriority = 10;
		foreach ($all as $candidate) {
			if ((int) $candidate->getId() === $id) {
				continue;
			}
			$minPriority = min($minPriority, $candidate->getPriority());
		}

		$newPriority = $minPriority > 0 ? 0 : $minPriority - 10;
		$transport->setPriority($newPriority);
		$transport->setEnabled(true);
		$this->entityManager->flush();
		$this->transportRouter->reset();

		$this->auditRecorder->record(
			summary: sprintf('Set email transport #%d as default relay (priority %d).', $id, $newPriority),
			action: 'comm_transport_changed',
			objectType: 'EmailTransport',
			objectId: $id,
			siteId: $targetSiteId,
		);

		return $this->noStore(['ok' => true, 'id' => $id, 'priority' => $newPriority]);
	}

	#[Route('/backlog', name: 'api_admin_comm_backlog', methods: ['GET'])]
	public function backlog(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$siteId = (int) $site->getId();
		$limit = max(1, min(200, $request->query->getInt('limit', 50)));
		$offset = max(0, $request->query->getInt('offset', 0));
		$table = $this->tableNames->resolve('comm_messages');

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				"SELECT id, sender_key, category, status, recipients_json, subject, transport_id, last_provider_key, attempt_count, error, created_at, last_attempt_at FROM %s WHERE site_id = :siteId AND status IN ('queued', 'retrying', 'failed') ORDER BY created_at DESC LIMIT %d OFFSET %d",
				$table,
				$limit,
				$offset,
			),
			['siteId' => $siteId],
		);
		$total = (int) $this->connection->fetchOne(
			sprintf("SELECT COUNT(*) FROM %s WHERE site_id = :siteId AND status IN ('queued', 'retrying', 'failed')", $table),
			['siteId' => $siteId],
		);

		return $this->noStore([
			'items' => $rows,
			'total' => $total,
			'limit' => $limit,
			'offset' => $offset,
		]);
	}

	#[Route('/deliveries/bulk-resend', name: 'api_admin_comm_deliveries_bulk_resend', methods: ['POST'])]
	#[IsGranted('ROLE_ADMIN')]
	public function bulkResend(Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			return $this->noStore(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->jsonPayload($request);
		$rawIds = $payload['messageIds'] ?? [];
		if (!is_array($rawIds) || [] === $rawIds) {
			return $this->noStore(['error' => 'messageIds must be a non-empty array.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}
		$ids = array_values(array_unique(array_filter(array_map(static fn (mixed $v): int => is_numeric($v) ? (int) $v : 0, $rawIds), static fn (int $v): bool => $v > 0)));
		if (count($ids) > 50) {
			return $this->noStore(['error' => 'Maximum 50 messages may be resent per bulk request.'], Response::HTTP_UNPROCESSABLE_ENTITY);
		}

		$strategy = is_string($payload['strategy'] ?? null) ? $payload['strategy'] : 'default';
		$transportId = isset($payload['transportId']) && is_numeric($payload['transportId']) ? (int) $payload['transportId'] : null;
		$results = [];

		foreach ($ids as $messageId) {
			try {
				$result = $this->emailResendService->resend(
					messageId: $messageId,
					siteId: (int) $site->getId(),
					strategy: $strategy,
					transportIdOverride: $transportId,
					actorUserId: (int) $user->getId(),
				);
				$results[] = ['messageId' => $messageId, 'ok' => true, 'status' => $result['status'] ?? 'sent'];
			} catch (\Throwable $e) {
				$results[] = ['messageId' => $messageId, 'ok' => false, 'error' => $e->getMessage()];
			}
		}

		return $this->noStore(['results' => $results, 'total' => count($results)]);
	}

	#[Route('/transports/{id<\d+>}/test', name: 'api_admin_comm_transports_test', methods: ['POST'])]
	#[IsGranted('ROLE_ADMIN')]
	public function testTransport(int $id, Request $request): JsonResponse
	{
		[$transport, $site, , $error] = $this->resolveAuthorizedTransport($id, $request);
		if (null !== $error || !$transport instanceof EmailTransport || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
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

		$siteId = (int) $site->getId();
		$fromEmail = $this->settings->getFromEmail($siteId) ?? $userEmail;
		$fromName = $this->settings->getFromName($siteId);
		$mime = new \Symfony\Component\Mime\Email()->
			from(null !== $fromName && '' !== $fromName ? new Address($fromEmail, $fromName) : new Address($fromEmail))->
			to(new Address($userEmail))->
			subject('[TEST] Email Transport #'.$id.' ('.strtoupper($transport->getProvider()).')')->
			text('This is a test email sent from iikiti Communications to verify transport #'.$id.'.', 'utf-8');
		$mime->getHeaders()->addTextHeader('X-Iikiti-Pipeline-Alert', '1');

		try {
			$mailerTransport = $this->transportRouter->buildTransport($transport);
			$provider = $this->providerRegistry->find($transport->getProvider());
			$provider?->prepareMessage($mime, $transport);
			$sent = $mailerTransport->send($mime);

			$this->auditRecorder->record(
				summary: sprintf('Tested email transport #%d successfully.', $id),
				action: 'comm_test_sent',
				objectType: 'EmailTransport',
				objectId: $id,
				siteId: (int) $transport->getSiteId(),
			);

			return $this->noStore([
				'ok' => true,
				'status' => 'sent',
				'providerMessageId' => null !== $sent ? $sent->getMessageId() : null,
			]);
		} catch (\Throwable $e) {
			return $this->noStore([
				'ok' => false,
				'status' => 'failed',
				'error' => ConnectorErrorSanitizer::sanitize($e->getMessage(), 'Transport test failed.'),
			], Response::HTTP_BAD_GATEWAY);
		}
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
			sprintf(
				'SELECT id, sender_key, category, recipient, subject, status, transport_id, last_provider_key, provider_message_id, error, last_error_code, attempt_count, last_attempt_at, (payload_encrypted IS NOT NULL AND (payload_expires_at IS NULL OR payload_expires_at > NOW())) AS has_copy, queued_at, sent_at FROM %s WHERE %s ORDER BY id DESC LIMIT 100',
				$table,
				implode(' AND ', $where),
			),
			$params,
		);

		return $this->noStore(['deliveries' => $rows]);
	}

	#[Route('/deliveries/{id<\d+>}/resend', name: 'api_admin_comm_deliveries_resend', methods: ['POST'])]
	public function resendDelivery(int $id, Request $request): JsonResponse
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST);
		}
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			return $this->noStore(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}
		if (!$this->testSendLimiter->create('resend:user:'.$user->getId())->consume(1)->isAccepted()) {
			return $this->noStore(['error' => 'Rate limit exceeded'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$message = $this->entityManager->find(CommMessage::class, $id);
		if (!$message instanceof CommMessage || $message->getSiteId() !== (int) $site->getId()) {
			return $this->noStore(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->jsonPayload($request);
		$transportId = isset($payload['transportId']) && is_numeric($payload['transportId']) ? (int) $payload['transportId'] : null;
		$strategy = is_string($payload['strategy'] ?? null) && '' !== $payload['strategy'] ?
			$payload['strategy'] :
			(null !== $transportId ? EmailResendService::STRATEGY_SPECIFIC : EmailResendService::STRATEGY_DEFAULT);

		$result = $this->resendService->resend(
			message: $message,
			transportIdOverride: $transportId,
			strategy: $strategy,
			triggerSource: 'manual',
		);

		$statusCode = match ($result->status) {
			'sent' => Response::HTTP_OK,
			'suppressed' => Response::HTTP_CONFLICT,
			default => (null !== $result->error && (str_contains($result->error, 'expired') || str_contains($result->error, 'unavailable') || str_contains($result->error, 'Max resend attempts'))) ?
				Response::HTTP_UNPROCESSABLE_ENTITY :
				Response::HTTP_BAD_GATEWAY,
		};

		return $this->noStore([
			'status' => $result->status,
			'providerMessageId' => $result->providerMessageId,
			'error' => $result->error,
		], $statusCode);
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
	 * @return array{0: EmailTransport|null, 1: Site|null, 2: bool, 3: JsonResponse|null}
	 */
	private function resolveAuthorizedTransport(int $id, Request $request): array
	{
		[$site, $error] = $this->resolveAuthorizedSite($request);
		if (null !== $error || !$site instanceof Site) {
			return [null, null, false, $error ?? $this->noStore(['error' => 'Site required'], Response::HTTP_BAD_REQUEST)];
		}
		$user = $this->security->getUser();
		if (!$user instanceof User) {
			return [null, null, false, $this->noStore(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN)];
		}
		$isGlobalAdmin = $this->siteAccessPolicy->isGlobalAdmin($user);

		$transport = $this->transportRepository->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$transport instanceof EmailTransport) {
			return [null, null, false, $this->noStore(['error' => 'Not found'], Response::HTTP_NOT_FOUND)];
		}

		$transportSiteId = (int) $transport->getSiteId();
		if (0 === $transportSiteId) {
			if (!$isGlobalAdmin) {
				return [null, null, false, $this->noStore(['error' => 'Only global administrators may manage global transports'], Response::HTTP_FORBIDDEN)];
			}
		} else {
			if ($transportSiteId !== (int) $site->getId()) {
				return [null, null, false, $this->noStore(['error' => 'Not found'], Response::HTTP_NOT_FOUND)];
			}
			if (!$isGlobalAdmin && !$this->siteAccessPolicy->hasSiteRole($user, $site, 'ROLE_ADMIN')) {
				return [null, null, false, $this->noStore(['error' => 'Site administrator role required to manage transports'], Response::HTTP_FORBIDDEN)];
			}
		}

		return [$transport, $site, $isGlobalAdmin, null];
	}

	/**
	 * Ensures global ConnectedAccount bindings for site-scoped transports have an explicit ConnectedAccountSiteLink.
	 *
	 * @param array<string, mixed> $config
	 */
	private function authorizeConnectedAccountBinding(
		?string $expectedProviderKey,
		array $config,
		int $targetSiteId,
		bool $isGlobalAdmin,
		bool $autoLinkForGlobalAdmin,
	): void {
		if (null === $expectedProviderKey) {
			return;
		}
		$accountId = isset($config['connectedAccountId']) && is_numeric($config['connectedAccountId']) ? (int) $config['connectedAccountId'] : 0;
		if ($accountId <= 0) {
			throw new \InvalidArgumentException('A valid connectedAccountId is required.');
		}
		$account = $this->entityManager->find(ConnectedAccount::class, $accountId);
		if (!$account instanceof ConnectedAccount || $account->getProvider() !== $expectedProviderKey) {
			throw new \InvalidArgumentException(sprintf('Connected account #%d is invalid for provider "%s".', $accountId, $expectedProviderKey));
		}
		if ($targetSiteId <= 0) {
			if (!$isGlobalAdmin) {
				throw new \RuntimeException('Only global administrators may bind accounts to global transports.');
			}

			return;
		}

		$linkTable = $this->tableNames->resolve('connected_account_site_links');
		$exists = $this->connection->fetchOne(
			sprintf('SELECT 1 FROM %s WHERE account_id = :aid AND site_id = :sid AND enabled = TRUE LIMIT 1', $linkTable),
			['aid' => $accountId, 'sid' => $targetSiteId],
		);
		if (false !== $exists && null !== $exists) {
			return;
		}

		if ($isGlobalAdmin && $autoLinkForGlobalAdmin) {
			$link = new ConnectedAccountSiteLink(
				accountId: $accountId,
				siteId: $targetSiteId,
				resourceType: 'email_relay',
				resourceId: $expectedProviderKey.':'.$accountId,
				resourceLabel: $account->getLabel(),
			);
			$this->entityManager->persist($link);
			$this->entityManager->flush();

			return;
		}

		throw new \RuntimeException(sprintf('Connected account #%d is not authorized for site #%d.', $accountId, $targetSiteId));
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
