<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\Spam;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamFeedbackContext;
use iikiti\CMS\Forms\Spam\FormSpamFeedbackProviderInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerDescriptorInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\CMS\Forms\Spam\FormSpamPayloadExtractor;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\SpamAkismet\Client\AkismetClient;
use Psr\Log\LoggerInterface;

/**
 * Remote Akismet spam protection layer (opt-in, disabled by default).
 * Evaluates submissions via Akismet comment-check and submits async spam/ham feedback.
 */
final readonly class AkismetFormSpamLayer implements
	FormSpamLayerInterface,
	FormSpamLayerDescriptorInterface,
	FormSpamFeedbackProviderInterface
{
	public const PLUGIN_SLUG = 'iikiti-spam-akismet';
	public const SECRET_KEY_NAME = 'akismet.api_key';

	public function __construct(
		private AkismetClient $client,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private SecretsApi $secretsApi,
		private ?AuditRecorder $auditRecorder = null,
		private ?LoggerInterface $logger = null,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'akismet';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 30;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'Akismet Remote Spam Check';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Checks form submissions against the Akismet REST API and reports admin spam/ham feedback.';
	}

	#[\Override]
	public function isRemote(): bool
	{
		return true;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return self::PLUGIN_SLUG;
	}

	#[\Override]
	public function isConfiguredForSite(int $siteId): bool
	{
		$loaded = $this->loadActiveSiteAndConfig($siteId);
		if (null === $loaded) {
			return false;
		}

		return $this->secretsApi->has($loaded['site'], self::SECRET_KEY_NAME);
	}

	#[\Override]
	public function evaluate(FormSpamContext $context): FormSpamLayerResult
	{
		if (true === ($context->formSpamConfig['bypassAkismet'] ?? false)) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$loaded = $this->loadActiveSiteAndConfig($context->siteId);
		if (null === $loaded) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$apiKey = $this->secretsApi->get($loaded['site'], self::SECRET_KEY_NAME);
		if (!is_string($apiKey) || '' === $apiKey) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$cfg = $loaded['config'];
		$blogUrl = $this->resolveBlogUrl($loaded['site'], $cfg['blog_url'], $context->request->getSchemeAndHttpHost());
		$summary = FormSpamPayloadExtractor::extractContentSummary($context->normalizedPayload, $context->fieldsSchema);

		$params = array_filter([
			'blog' => $blogUrl,
			'user_ip' => $context->clientIp,
			'user_agent' => $context->request->headers->get('User-Agent') ?? '',
			'referrer' => $context->request->headers->get('Referer') ?? '',
			'permalink' => is_string($context->meta['pageUrl'] ?? null) ? $context->meta['pageUrl'] : ($context->request->headers->get('Referer') ?? ''),
			'comment_type' => is_string($context->meta['commentType'] ?? null) ? $context->meta['commentType'] : 'contact-form',
			'comment_author' => $summary['authorName'] ?? '',
			'comment_author_email' => $summary['authorEmail'] ?? '',
			'comment_author_url' => $summary['authorUrl'] ?? '',
			'comment_content' => $summary['content'],
			'blog_lang' => is_string($context->meta['locale'] ?? null) ? $context->meta['locale'] : $context->request->getLocale(),
			'is_test' => $cfg['test_mode'] ? '1' : '0',
		], static fn (string $v): bool => '' !== $v);

		try {
			$result = $this->client->checkComment($apiKey, $params);
		} finally {
			sodium_memzero($apiKey);
		}

		if ($result->upstreamError) {
			$this->logger?->warning('Akismet comment-check upstream error.', [
				'siteId' => $context->siteId,
				'formSlug' => $context->formSlug,
				'debugHelp' => $result->debugHelp,
			]);
			if ('closed' === $cfg['fail_mode']) {
				return new FormSpamLayerResult(
					layer: $this->getKey(),
					action: FormSpamLayerResult::ACTION_REJECT,
					score: 0,
					code: 'akismet_upstream_unavailable',
					detail: 'Spam verification service is temporarily unavailable. Please try again.',
					firewallStrikeWeight: 0,
					httpStatus: 503,
				);
			}

			return FormSpamLayerResult::pass($this->getKey());
		}

		if ($result->isSpam) {
			return new FormSpamLayerResult(
				layer: $this->getKey(),
				action: FormSpamLayerResult::ACTION_FLAG_SPAM,
				score: $result->proTipDiscard ? 80 : 65,
				code: $result->proTipDiscard ? 'akismet_blatant_spam' : 'akismet_spam',
				detail: $result->proTipDiscard ? 'Akismet flagged submission as blatant spam.' : 'Akismet flagged submission as spam.',
				firewallStrikeWeight: $cfg['firewall_strike_on_fail'] ? 1 : 0,
			);
		}

		return FormSpamLayerResult::pass($this->getKey());
	}

	#[\Override]
	public function reportSpam(FormSpamFeedbackContext $context): void
	{
		$this->sendFeedback($context, true);
	}

	#[\Override]
	public function reportHam(FormSpamFeedbackContext $context): void
	{
		$this->sendFeedback($context, false);
	}

	private function sendFeedback(FormSpamFeedbackContext $context, bool $isSpam): void
	{
		$loaded = $this->loadActiveSiteAndConfig($context->siteId);
		if (null === $loaded || !$loaded['config']['send_feedback']) {
			return;
		}

		$apiKey = $this->secretsApi->get($loaded['site'], self::SECRET_KEY_NAME);
		if (!is_string($apiKey) || '' === $apiKey) {
			return;
		}

		$blogUrl = $this->resolveBlogUrl($loaded['site'], $loaded['config']['blog_url'], '');
		$summary = FormSpamPayloadExtractor::extractContentSummary($context->normalizedPayload, $context->fieldsSchema);

		$params = array_filter([
			'blog' => $blogUrl,
			'user_ip' => null !== $context->clientIp && '' !== $context->clientIp ? $context->clientIp : '0.0.0.0',
			'user_agent' => $context->userAgent ?? '',
			'referrer' => $context->refererUrl ?? '',
			'permalink' => $context->pageUrl ?? '',
			'comment_type' => 'contact-form',
			'comment_author' => $summary['authorName'] ?? '',
			'comment_author_email' => $summary['authorEmail'] ?? '',
			'comment_author_url' => $summary['authorUrl'] ?? '',
			'comment_content' => $summary['content'],
			'blog_lang' => $context->locale ?? '',
			'is_test' => $loaded['config']['test_mode'] ? '1' : '0',
		], static fn (string $v): bool => '' !== $v);

		try {
			$ok = $isSpam ? $this->client->submitSpam($apiKey, $params) : $this->client->submitHam($apiKey, $params);
		} finally {
			sodium_memzero($apiKey);
		}

		if ($ok) {
			$this->auditRecorder?->record(
				summary: sprintf('Sent Akismet %s feedback for form submission #%d', $isSpam ? 'spam' : 'ham', $context->submissionId),
				action: 'akismet_feedback_sent',
				objectType: 'form_submissions',
				objectId: $context->submissionId,
				details: ['feedback' => $isSpam ? 'spam' : 'ham', 'form_slug' => $context->formSlug],
				siteId: $context->siteId,
				actorType: 'system',
			);
		}
	}

	/**
	 * @return array{site:Site,config:array{blog_url:?string,fail_mode:string,send_feedback:bool,firewall_strike_on_fail:bool,test_mode:bool}}|null
	 */
	private function loadActiveSiteAndConfig(int $siteId): ?array
	{
		if ($siteId <= 0) {
			return null;
		}
		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			return null;
		}

		$table = $this->tableNames->resolve('akismet_site_configs');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT blog_url, fail_mode, send_feedback, firewall_strike_on_fail, test_mode FROM %s WHERE site_id = :siteId AND enabled = TRUE LIMIT 1', $table),
			['siteId' => $siteId],
		);
		if (false === $row) {
			return null;
		}

		return [
			'site' => $site,
			'config' => [
				'blog_url' => is_string($row['blog_url'] ?? null) && '' !== trim($row['blog_url']) ? trim($row['blog_url']) : null,
				'fail_mode' => 'closed' === ($row['fail_mode'] ?? 'open') ? 'closed' : 'open',
				'send_feedback' => filter_var($row['send_feedback'] ?? true, FILTER_VALIDATE_BOOLEAN),
				'firewall_strike_on_fail' => filter_var($row['firewall_strike_on_fail'] ?? true, FILTER_VALIDATE_BOOLEAN),
				'test_mode' => filter_var($row['test_mode'] ?? false, FILTER_VALIDATE_BOOLEAN),
			],
		];
	}

	private function resolveBlogUrl(Site $site, ?string $configuredUrl, string $fallbackOrigin): string
	{
		if (null !== $configuredUrl && '' !== $configuredUrl) {
			return $configuredUrl;
		}
		$host = method_exists($site, 'getDomain') ? (string) ($site->getDomain() ?? '') : '';
		if ('' !== $host) {
			return str_starts_with($host, 'http://') || str_starts_with($host, 'https://') ? $host : 'https://'.$host;
		}

		return '' !== $fallbackOrigin ? $fallbackOrigin : 'https://localhost';
	}
}
