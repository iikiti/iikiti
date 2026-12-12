<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Mode;

use iikiti\CMS\Security\Firewall\Ip\IpCidrNormalizer;
use iikiti\CMS\Url\UriHelper;

/**
 * Immutable global or per-site maintenance / read-only policy.
 */
final readonly class MaintenancePolicy
{
	public const int MAX_TITLE_LENGTH = 160;
	public const int MAX_MESSAGE_LENGTH = 2000;
	public const int MAX_RETRY_AFTER_SECONDS = 604800; // 7 days
	public const int DEFAULT_RETRY_AFTER_SECONDS = 300;
	public const int MAX_ALLOWLISTED_CIDRS = 100;

	/**
	 * @param list<string> $allowlistedCidrs
	 */
	public function __construct(
		public MaintenanceMode $mode = MaintenanceMode::Normal,
		public string $title = '',
		public string $message = '',
		public int $retryAfterSeconds = self::DEFAULT_RETRY_AFTER_SECONDS,
		public ?\DateTimeImmutable $estimatedEndAt = null,
		public ?string $logoUrl = null,
		public array $allowlistedCidrs = [],
		public bool $bypassAdmins = true,
	) {
	}

	public static function normal(): self
	{
		return new self();
	}

	public static function failClosedMaintenance(): self
	{
		return new self(
			mode: MaintenanceMode::Maintenance,
			title: 'Scheduled Maintenance',
			message: 'This service is temporarily unavailable while maintenance is in progress.',
			retryAfterSeconds: self::DEFAULT_RETRY_AFTER_SECONDS,
			bypassAdmins: true,
		);
	}

	/**
	 * Validates and constructs a policy from an untrusted input array (API/CLI).
	 *
	 * @param array<string,mixed> $data
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function fromInput(array $data, bool $isProduction = true): self
	{
		$rawMode = $data['mode'] ?? MaintenanceMode::Normal->value;
		if (!\is_string($rawMode)) {
			throw new \InvalidArgumentException('Maintenance mode must be a string.');
		}
		$mode = MaintenanceMode::tryFrom(strtolower(trim($rawMode)));
		if (null === $mode) {
			throw new \InvalidArgumentException('Invalid maintenance mode. Must be one of: normal, read_only, maintenance.');
		}

		$title = isset($data['title']) && \is_string($data['title']) ? trim($data['title']) : '';
		if (mb_strlen($title) > self::MAX_TITLE_LENGTH) {
			throw new \InvalidArgumentException(sprintf('Title must not exceed %d characters.', self::MAX_TITLE_LENGTH));
		}

		$message = isset($data['message']) && \is_string($data['message']) ? trim($data['message']) : '';
		if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
			throw new \InvalidArgumentException(sprintf('Message must not exceed %d characters.', self::MAX_MESSAGE_LENGTH));
		}

		$retryAfter = self::DEFAULT_RETRY_AFTER_SECONDS;
		if (array_key_exists('retryAfterSeconds', $data) && null !== $data['retryAfterSeconds']) {
			if (!\is_int($data['retryAfterSeconds']) && (!\is_string($data['retryAfterSeconds']) || !ctype_digit($data['retryAfterSeconds']))) {
				throw new \InvalidArgumentException('retryAfterSeconds must be a non-negative integer.');
			}
			$retryAfter = (int) $data['retryAfterSeconds'];
			if ($retryAfter < 0 || $retryAfter > self::MAX_RETRY_AFTER_SECONDS) {
				throw new \InvalidArgumentException(sprintf('retryAfterSeconds must be between 0 and %d.', self::MAX_RETRY_AFTER_SECONDS));
			}
		}

		$estimatedEndAt = null;
		if (array_key_exists('estimatedEndAt', $data) && null !== $data['estimatedEndAt'] && '' !== $data['estimatedEndAt']) {
			if (!\is_string($data['estimatedEndAt'])) {
				throw new \InvalidArgumentException('estimatedEndAt must be an ISO-8601 timestamp string.');
			}
			try {
				$estimatedEndAt = new \DateTimeImmutable(trim($data['estimatedEndAt']))->setTimezone(new \DateTimeZone('UTC'));
			} catch (\Throwable $exception) {
				throw new \InvalidArgumentException('Invalid estimatedEndAt timestamp.', 0, $exception);
			}
		}

		$logoUrl = null;
		if (array_key_exists('logoUrl', $data) && null !== $data['logoUrl']) {
			if (!\is_string($data['logoUrl'])) {
				throw new \InvalidArgumentException('logoUrl must be a string.');
			}
			$trimmedLogo = trim($data['logoUrl']);
			if ('' !== $trimmedLogo) {
				$allowedSchemes = $isProduction ? ['https'] : ['https', 'http'];
				$sanitized = UriHelper::sanitizeWebUrl($trimmedLogo, $allowedSchemes, allowRootRelative: true);
				if (null === $sanitized) {
					throw new \InvalidArgumentException('logoUrl must be a valid HTTPS URL or root-relative path.');
				}
				$logoUrl = $sanitized;
			}
		}

		$cidrs = [];
		if (array_key_exists('allowlistedCidrs', $data) && null !== $data['allowlistedCidrs']) {
			if (!\is_array($data['allowlistedCidrs'])) {
				throw new \InvalidArgumentException('allowlistedCidrs must be a list of IP addresses or CIDR ranges.');
			}
			if (count($data['allowlistedCidrs']) > self::MAX_ALLOWLISTED_CIDRS) {
				throw new \InvalidArgumentException(sprintf('allowlistedCidrs cannot exceed %d entries.', self::MAX_ALLOWLISTED_CIDRS));
			}
			$seen = [];
			foreach ($data['allowlistedCidrs'] as $rawCidr) {
				if (!\is_string($rawCidr)) {
					throw new \InvalidArgumentException('Each allowlisted CIDR must be a string.');
				}
				$trimmed = trim($rawCidr);
				if ('' === $trimmed) {
					continue;
				}
				$normalized = IpCidrNormalizer::normalize($trimmed)['cidr'];
				if (!isset($seen[$normalized])) {
					$seen[$normalized] = true;
					$cidrs[] = $normalized;
				}
			}
		}

		$bypassAdmins = true;
		if (array_key_exists('bypassAdmins', $data)) {
			if (!\is_bool($data['bypassAdmins'])) {
				throw new \InvalidArgumentException('bypassAdmins must be a boolean.');
			}
			$bypassAdmins = $data['bypassAdmins'];
		}

		return new self(
			mode: $mode,
			title: $title,
			message: $message,
			retryAfterSeconds: $retryAfter,
			estimatedEndAt: $estimatedEndAt,
			logoUrl: $logoUrl,
			allowlistedCidrs: $cidrs,
			bypassAdmins: $bypassAdmins,
		);
	}

	/**
	 * Deserializes a stored policy array; throws on malformed payloads so callers can fail closed.
	 *
	 * @param array<string,mixed> $data
	 */
	public static function fromStoredArray(array $data, bool $isProduction = true): self
	{
		return self::fromInput($data, $isProduction);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'mode' => $this->mode->value,
			'title' => $this->title,
			'message' => $this->message,
			'retryAfterSeconds' => $this->retryAfterSeconds,
			'estimatedEndAt' => $this->estimatedEndAt?->format(\DateTimeInterface::ATOM),
			'logoUrl' => $this->logoUrl,
			'allowlistedCidrs' => $this->allowlistedCidrs,
			'bypassAdmins' => $this->bypassAdmins,
		];
	}

	public function effectiveTitle(): string
	{
		if ('' !== $this->title) {
			return $this->title;
		}

		return MaintenanceMode::ReadOnly === $this->mode ? 'Read-Only Maintenance' : 'Scheduled Maintenance';
	}

	public function effectiveMessage(): string
	{
		if ('' !== $this->message) {
			return $this->message;
		}

		return MaintenanceMode::ReadOnly === $this->mode ?
			'This site is temporarily in read-only mode for maintenance. Please try your change again shortly.' :
			'We are currently performing scheduled maintenance. Please check back shortly.';
	}

	public function computeRetryAfterSeconds(?\DateTimeImmutable $now = null): int
	{
		$now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		if (null !== $this->estimatedEndAt) {
			$delta = $this->estimatedEndAt->getTimestamp() - $now->getTimestamp();
			if ($delta > 0) {
				return max(60, min(self::MAX_RETRY_AFTER_SECONDS, $delta));
			}
		}

		return max(0, min(self::MAX_RETRY_AFTER_SECONDS, $this->retryAfterSeconds));
	}
}
