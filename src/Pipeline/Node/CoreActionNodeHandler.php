<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Node;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Notification\NotificationDispatcher;
use iikiti\CMS\Notification\NotificationMessage;
use iikiti\CMS\Notification\NotificationSeverity;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Webhook\PublicHttpUrlValidator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class CoreActionNodeHandler implements PipelineActionHandlerInterface
{
	private const MAX_EMAIL_RECIPIENTS = 25;
	private const MAX_HTTP_RESPONSE_BYTES = 262144; // 256 KiB

	/** @var list<string> */
	private const ALLOWED_EMAIL_SENDERS = ['pipeline.notification'];

	public function __construct(
		private EmailSenderInterface $emailSender,
		private AuditRecorder $auditRecorder,
		private ConsentGateInterface $consentGate,
		private HttpClientInterface $httpClient,
		private RequestStack $requestStack,
		private PublicHttpUrlValidator $urlValidator = new PublicHttpUrlValidator(),
		private ?NotificationDispatcher $notificationDispatcher = null,
	) {
	}

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		return match ($context->nodeKey) {
			'core.condition.consent_check' => $this->handleConsentCheck($context),
			'core.action.send_email' => $this->handleSendEmail($context),
			'core.action.send_in_app_notification' => $this->handleSendInAppNotification($context),
			'core.action.audit_log' => $this->handleAuditLog($context),
			'core.action.http_request' => $this->handleHttpRequest($context),
			default => PipelineNodeResult::throwError('unknown_core_action', sprintf('Unknown core action "%s".', $context->nodeKey)),
		};
	}

	private function handleConsentCheck(PipelineNodeContext $context): PipelineNodeResult
	{
		$category = is_string($context->config['category'] ?? null) ? $context->config['category'] : 'analytics';
		$request = $this->requestStack->getCurrentRequest();
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$granted = null !== $request && null !== $site && $this->consentGate->isCategoryAllowed($request, $site, $category);

		return PipelineNodeResult::continue(
			outputs: ['granted_flag' => $granted, 'category' => $category],
			activeBranches: [$granted ? 'granted' : 'denied'],
		);
	}

	private function handleSendEmail(PipelineNodeContext $context): PipelineNodeResult
	{
		$rawRecipient = $context->inputs['recipient'] ?? $context->config['recipient'] ?? null;
		$rawList = [];
		if (is_string($rawRecipient)) {
			$rawList[] = $rawRecipient;
		} elseif (is_array($rawRecipient)) {
			if (isset($rawRecipient['email']) && is_string($rawRecipient['email'])) {
				$rawList[] = $rawRecipient['email'];
			} else {
				foreach ($rawRecipient as $addr) {
					if (is_string($addr)) {
						$rawList[] = $addr;
					} elseif (is_array($addr) && isset($addr['email']) && is_string($addr['email'])) {
						$rawList[] = $addr['email'];
					}
				}
			}
		}

		if (count($rawList) > self::MAX_EMAIL_RECIPIENTS) {
			return PipelineNodeResult::throwError('too_many_recipients', sprintf('Send Email node allows at most %d recipients.', self::MAX_EMAIL_RECIPIENTS));
		}

		$recipients = [];
		try {
			foreach ($rawList as $addr) {
				$trimmed = trim($addr);
				if ('' !== $trimmed) {
					$recipients[] = new Address($trimmed);
				}
			}
		} catch (RfcComplianceException $e) {
			return PipelineNodeResult::throwError('invalid_email_address', $e->getMessage());
		}

		if ([] === $recipients) {
			return PipelineNodeResult::throwError('missing_email_recipient', 'Send Email node requires at least one valid recipient.');
		}

		$requestedSender = is_string($context->config['senderKey'] ?? null) ? $context->config['senderKey'] : 'pipeline.notification';
		$senderKey = in_array($requestedSender, self::ALLOWED_EMAIL_SENDERS, true) ? $requestedSender : 'pipeline.notification';

		$subject = is_string($context->inputs['subject'] ?? $context->config['subject'] ?? null) ?
			(string) ($context->inputs['subject'] ?? $context->config['subject']) :
			null;
		$text = is_string($context->inputs['text'] ?? $context->config['text'] ?? null) ?
			(string) ($context->inputs['text'] ?? $context->config['text']) :
			null;
		$html = is_string($context->inputs['html'] ?? $context->config['html'] ?? null) ?
			(string) ($context->inputs['html'] ?? $context->config['html']) :
			null;

		$result = $this->emailSender->send(new OutboundEmail(
			senderKey: $senderKey,
			siteId: $context->siteId,
			recipients: $recipients,
			context: is_array($context->inputs['context'] ?? null) ? $context->inputs['context'] : [],
			deliveryMode: DeliveryMode::Auto,
			subjectOverride: $subject,
			htmlOverride: $html,
			textOverride: $text,
		));

		return PipelineNodeResult::continue([
			'sent' => true,
			'messageId' => $result->messageId,
		]);
	}

	private function handleAuditLog(PipelineNodeContext $context): PipelineNodeResult
	{
		$summary = is_string($context->inputs['summary'] ?? $context->config['summary'] ?? null) ?
			(string) ($context->inputs['summary'] ?? $context->config['summary']) :
			sprintf('Pipeline node %s executed', $context->nodeId);

		$this->auditRecorder->record(
			action: 'pipeline_action_logged',
			objectType: 'pipeline',
			objectId: $context->nodeId,
			summary: $summary,
			siteId: $context->siteId > 0 ? $context->siteId : null,
			actorType: 'system',
		);

		return PipelineNodeResult::continue(['logged' => true]);
	}

	private function handleHttpRequest(PipelineNodeContext $context): PipelineNodeResult
	{
		$url = is_string($context->inputs['url'] ?? $context->config['url'] ?? null) ?
			trim((string) ($context->inputs['url'] ?? $context->config['url'])) :
			'';

		try {
			$validatedUrl = $this->urlValidator->assertValid($url);
		} catch (\InvalidArgumentException $e) {
			return PipelineNodeResult::throwError('unsafe_url', $e->getMessage());
		}

		$host = UriHelper::extractNormalizedHost($validatedUrl, stripIpv6Brackets: true, stripTrailingDot: true) ?? '';
		$pinnedIp = $this->resolveAndValidatePublicIp($host);
		if (null === $pinnedIp) {
			return PipelineNodeResult::throwError('unsafe_url', 'Target host failed DNS resolution or resolved to a private/reserved IP address.');
		}

		$method = strtoupper(is_string($context->config['method'] ?? null) ? $context->config['method'] : 'POST');
		if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
			return PipelineNodeResult::throwError('invalid_http_method', sprintf('Unsupported HTTP method "%s".', $method));
		}

		$timeout = min(15.0, max(1.0, (float) ($context->config['timeout'] ?? 5.0)));
		$options = [
			'max_redirects' => 0,
			'timeout' => $timeout,
			'max_duration' => $timeout,
			'resolve' => [$host => $pinnedIp],
		];
		if (isset($context->inputs['body']) && is_array($context->inputs['body'])) {
			$options['json'] = $context->inputs['body'];
		}

		$response = $this->httpClient->request($method, $validatedUrl, $options);
		$statusCode = $response->getStatusCode();

		$body = '';
		foreach ($this->httpClient->stream($response, $timeout) as $chunk) {
			$content = $chunk->getContent();
			if (strlen($body) + strlen($content) > self::MAX_HTTP_RESPONSE_BYTES) {
				$response->cancel();

				return PipelineNodeResult::throwError('response_too_large', 'HTTP response exceeded 256 KiB safety limit.');
			}
			$body .= $content;
		}

		return PipelineNodeResult::continue([
			'statusCode' => $statusCode,
			'body' => $body,
		]);
	}

	private function resolveAndValidatePublicIp(string $host): ?string
	{
		if ('' === $host) {
			return null;
		}

		if (false !== filter_var($host, FILTER_VALIDATE_IP)) {
			return $this->isPublicIp($host) ? $host : null;
		}

		$records = @dns_get_record($host, \DNS_A | \DNS_AAAA);
		if (!is_array($records) || [] === $records) {
			return null;
		}

		$firstValid = null;
		foreach ($records as $rec) {
			$ip = $rec['ip'] ?? $rec['ipv6'] ?? null;
			if (!is_string($ip)) {
				continue;
			}
			if (!$this->isPublicIp($ip)) {
				return null;
			}
			$firstValid ??= $ip;
		}

		return $firstValid;
	}

	private function isPublicIp(string $ip): bool
	{
		if (false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return false;
		}

		$packed = @inet_pton($ip);
		if (!is_string($packed)) {
			return false;
		}

		// Block IPv4-mapped IPv6 (::ffff:0:0/96)
		if (16 === strlen($packed) && str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")) {
			return false;
		}

		// Block CGNAT 100.64.0.0/10
		if (4 === strlen($packed) && 100 === ord($packed[0]) && (ord($packed[1]) & 0xC0) === 64) {
			return false;
		}

		return true;
	}

	private function handleSendInAppNotification(PipelineNodeContext $context): PipelineNodeResult
	{
		if (null === $this->notificationDispatcher) {
			return PipelineNodeResult::continue(outputs: ['createdCount' => 0]);
		}

		// Prevent recursive notification_created -> send_in_app_notification loops.
		if ('core.trigger.notification_created' === ($context->inputs['_triggerKey'] ?? $context->config['_triggerKey'] ?? null)) {
			return PipelineNodeResult::continue(outputs: ['createdCount' => 0]);
		}

		$title = is_string($context->inputs['title'] ?? null) ? trim($context->inputs['title']) : (is_string($context->config['title'] ?? null) ? trim($context->config['title']) : '');
		$body = is_string($context->inputs['body'] ?? null) ? trim($context->inputs['body']) : (is_string($context->config['body'] ?? null) ? trim($context->config['body']) : '');
		if ('' === $title) {
			return PipelineNodeResult::throwError('missing_notification_title', 'Pipeline notification action requires a non-empty title.');
		}

		$rawUserIds = $context->inputs['recipientUserIds'] ?? $context->config['recipientUserIds'] ?? [];
		$userIds = [];
		if (is_array($rawUserIds)) {
			foreach ($rawUserIds as $id) {
				if (is_numeric($id) && (int) $id > 0) {
					$userIds[] = (int) $id;
					if (count($userIds) >= self::MAX_EMAIL_RECIPIENTS) {
						break;
					}
				}
			}
		}

		$rawRoles = $context->inputs['recipientRoleKeys'] ?? $context->config['recipientRoleKeys'] ?? [];
		$roleKeys = [];
		if (is_array($rawRoles)) {
			foreach ($rawRoles as $role) {
				if (is_string($role) && '' !== trim($role)) {
					$roleKeys[] = trim($role);
					if (count($roleKeys) >= 10) {
						break;
					}
				}
			}
		}

		$actionUrl = is_string($context->inputs['actionUrl'] ?? null) ?
			trim($context->inputs['actionUrl']) :
			(is_string($context->config['actionUrl'] ?? null) ? trim($context->config['actionUrl']) : null);

		$created = $this->notificationDispatcher->dispatch(new NotificationMessage(
			category: 'pipeline.alert',
			title: $title,
			body: $body,
			recipientUserIds: array_values(array_unique($userIds)),
			recipientRoleKeys: array_values(array_unique($roleKeys)),
			siteId: $context->siteId,
			severity: NotificationSeverity::Info,
			actionUrl: '' !== (string) $actionUrl ? $actionUrl : null,
		));

		return PipelineNodeResult::continue(outputs: ['createdCount' => count($created)]);
	}
}
