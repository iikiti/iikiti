<?php

declare(strict_types=1);

namespace iikiti\Extension\Captcha\Spam;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Forms\Event\CaptchaScoreEvent;
use iikiti\CMS\Forms\Spam\FormSpamChallengeProviderInterface;
use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerDescriptorInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Secrets\SecretsApi;
use iikiti\Extension\Captcha\Driver\CaptchaDriverInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class CaptchaFormSpamLayer implements FormSpamLayerInterface, FormSpamChallengeProviderInterface, FormSpamLayerDescriptorInterface
{
	public const PLUGIN_SLUG = 'iikiti-captcha';

	/** @var array<string,CaptchaDriverInterface> */
	private array $drivers;

	/**
	 * @param iterable<CaptchaDriverInterface> $drivers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.captcha.driver')]
		iterable $drivers,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private SecretsApi $secretsApi,
		private EventDispatcherInterface $eventDispatcher,
	) {
		$map = [];
		foreach ($drivers as $driver) {
			$map[$driver->getKey()] = $driver;
		}
		$this->drivers = $map;
	}

	#[\Override]
	public function getKey(): string
	{
		return 'captcha';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 60;
	}

	#[\Override]
	public function getLabel(): string
	{
		return 'CAPTCHA Verification';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Verifies Cloudflare Turnstile, Google reCAPTCHA, or hCaptcha challenge tokens.';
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
		return null !== $this->loadActiveConfig($siteId);
	}

	#[\Override]
	public function getClientDescriptor(int $siteId, array $formSpamConfig): ?array
	{
		if (true === ($formSpamConfig['bypassCaptcha'] ?? false)) {
			return null;
		}
		$cfg = $this->loadActiveConfig($siteId);
		if (null === $cfg) {
			return null;
		}
		$driver = $this->drivers[$cfg['provider']] ?? null;
		if (null === $driver || '' === $cfg['site_key']) {
			return null;
		}

		return $driver->buildClientDescriptor($cfg['site_key'], $cfg['options']);
	}

	#[\Override]
	public function evaluate(FormSpamContext $context): FormSpamLayerResult
	{
		if (true === ($context->formSpamConfig['bypassCaptcha'] ?? false)) {
			return FormSpamLayerResult::pass($this->getKey());
		}
		$cfg = $this->loadActiveConfig($context->siteId);
		if (null === $cfg) {
			return FormSpamLayerResult::pass($this->getKey());
		}
		$driver = $this->drivers[$cfg['provider']] ?? null;
		if (null === $driver) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$site = $this->entityManager->find(Site::class, $context->siteId);
		if (!$site instanceof Site) {
			return FormSpamLayerResult::pass($this->getKey());
		}
		$secretKey = $this->secretsApi->get($site, sprintf('captcha.%s.secret_key', $cfg['provider']));
		if (!is_string($secretKey) || '' === $secretKey) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$token = $context->request->request->getString($driver->getResponseFieldName());
		if ('' === $token && is_array($json = json_decode($context->request->getContent(), true))) {
			$token = is_string($json[$driver->getResponseFieldName()] ?? null) ? trim($json[$driver->getResponseFieldName()]) : '';
		}
		if ('' === $token) {
			sodium_memzero($secretKey);

			return new FormSpamLayerResult(
				layer: $this->getKey(),
				action: FormSpamLayerResult::ACTION_REJECT,
				score: 70,
				code: 'captcha_missing',
				detail: 'Please complete the CAPTCHA verification.',
				firewallStrikeWeight: $cfg['firewall_strike_on_fail'] ? 2 : 0,
				httpStatus: 422,
			);
		}

		try {
			$result = $driver->verify($token, $secretKey, $context->clientIp, $cfg['options']);
		} finally {
			sodium_memzero($secretKey);
		}

		if ($result->upstreamError) {
			if ('open' === $cfg['fail_mode']) {
				return FormSpamLayerResult::pass($this->getKey());
			}

			return new FormSpamLayerResult(
				layer: $this->getKey(),
				action: FormSpamLayerResult::ACTION_REJECT,
				score: 0,
				code: 'captcha_upstream_unavailable',
				detail: 'CAPTCHA verification is temporarily unavailable. Please try again.',
				firewallStrikeWeight: 0,
				httpStatus: 503,
			);
		}

		$threshold = is_numeric($cfg['options']['scoreThreshold'] ?? null) ? (float) $cfg['options']['scoreThreshold'] : 0.5;
		$scoreEvent = new CaptchaScoreEvent($context->siteId, $context->formSlug, $cfg['provider'], $result->success, $result->score, $threshold, $result->errorCodes, $result->rawMeta);
		$this->eventDispatcher->dispatch($scoreEvent, CaptchaScoreEvent::BEFORE);
		$passed = $scoreEvent->passed;
		$this->eventDispatcher->dispatch($scoreEvent, CaptchaScoreEvent::AFTER);

		if (!$passed) {
			return new FormSpamLayerResult(
				layer: $this->getKey(),
				action: FormSpamLayerResult::ACTION_REJECT,
				score: 80,
				code: 'captcha_failed',
				detail: 'CAPTCHA verification failed. Please try again.',
				firewallStrikeWeight: $cfg['firewall_strike_on_fail'] ? 2 : 0,
				httpStatus: 422,
			);
		}

		return FormSpamLayerResult::pass($this->getKey());
	}

	/**
	 * @return array{provider:string,site_key:string,options:array<string,mixed>,fail_mode:string,firewall_strike_on_fail:bool}|null
	 */
	private function loadActiveConfig(int $siteId): ?array
	{
		$site = $this->entityManager->find(Site::class, $siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
			return null;
		}
		$table = $this->tableNames->resolve('captcha_site_configs');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT provider, site_key, provider_options, fail_mode, firewall_strike_on_fail FROM %s WHERE site_id = :siteId AND enabled = TRUE LIMIT 1', $table),
			['siteId' => $siteId],
		);
		if (false === $row) {
			return null;
		}
		$opts = is_string($row['provider_options'] ?? null) ? json_decode($row['provider_options'], true) : ($row['provider_options'] ?? []);

		return [
			'provider' => (string) ($row['provider'] ?? 'turnstile'),
			'site_key' => (string) ($row['site_key'] ?? ''),
			'options' => is_array($opts) ? $opts : [],
			'fail_mode' => (string) ($row['fail_mode'] ?? 'closed'),
			'firewall_strike_on_fail' => filter_var($row['firewall_strike_on_fail'] ?? true, FILTER_VALIDATE_BOOLEAN),
		];
	}
}
