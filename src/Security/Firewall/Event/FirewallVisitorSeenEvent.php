<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Firewall\Event;

use iikiti\CMS\Security\Firewall\FirewallAction;
use iikiti\CMS\Security\Firewall\FirewallFinding;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched synchronously during Stage 1 of the firewall pipeline for each visitor request.
 *
 * Listeners can inspect the canonical client IP, forwarded IP chain, and any cached PTR hostname
 * (without blocking on DNS) and monotonically escalate the decision to challenge or deny, or
 * record strikes against the visitor.
 */
final class FirewallVisitorSeenEvent extends Event
{
	public const string NAME = 'iikiti.firewall.visitor_seen';

	private FirewallAction $action = FirewallAction::Report;
	private bool $challengeRequested = false;
	private int $statusCode = Response::HTTP_FORBIDDEN;
	private string $denyMessage = 'Request blocked by security policy.';

	/** @var list<FirewallFinding> */
	private array $findings = [];

	/** @var list<array{reasonCode: string, reasonMessage: string, weight: int}> */
	private array $strikes = [];

	/**
	 * @param list<string>        $ipChain
	 * @param array<string,mixed> $dosPolicy
	 */
	public function __construct(
		public readonly string $clientIp,
		public readonly array $ipChain,
		public readonly int|string|null $siteId,
		public readonly string $method,
		public readonly string $path,
		public readonly string $routeGroup,
		public readonly ?string $cachedHostname = null,
		public readonly ?bool $cachedHostnameVerified = null,
		public readonly array $dosPolicy = [],
	) {
	}

	/**
	 * Escalates the request to an immediate denial (monotonic: cannot be downgraded).
	 */
	public function deny(
		string $ruleId,
		string $reason,
		int $statusCode = Response::HTTP_FORBIDDEN,
		bool $recordStrike = true,
		int $strikeWeight = 1,
		string $responseMessage = 'Request blocked by security policy.',
	): void {
		$this->action = FirewallAction::Deny;
		$this->statusCode = ($statusCode >= 400 && $statusCode <= 599) ? $statusCode : Response::HTTP_FORBIDDEN;
		$this->denyMessage = $responseMessage;
		$this->findings[] = new FirewallFinding($ruleId, $reason, FirewallAction::Deny);
		if ($recordStrike) {
			$this->recordStrike($ruleId, $reason, $strikeWeight);
		}
	}

	/**
	 * Requests an interactive challenge for the visitor (superseded if any listener calls deny()).
	 */
	public function challenge(string $ruleId, string $reason): void
	{
		$this->challengeRequested = true;
		$this->findings[] = new FirewallFinding($ruleId, $reason, FirewallAction::Report);
	}

	/**
	 * Records a weighted strike against the visitor's subnet via FirewallAutoBanManager.
	 */
	public function recordStrike(string $reasonCode, string $reasonMessage, int $weight = 1): void
	{
		$this->strikes[] = [
			'reasonCode' => $reasonCode,
			'reasonMessage' => $reasonMessage,
			'weight' => max(1, $weight),
		];
	}

	public function getAction(): FirewallAction
	{
		return $this->action;
	}

	public function isDenied(): bool
	{
		return FirewallAction::Deny === $this->action;
	}

	public function isChallengeRequested(): bool
	{
		return !$this->isDenied() && $this->challengeRequested;
	}

	public function getStatusCode(): int
	{
		return $this->statusCode;
	}

	public function getDenyMessage(): string
	{
		return $this->denyMessage;
	}

	/** @return list<FirewallFinding> */
	public function getFindings(): array
	{
		return $this->findings;
	}

	/** @return list<array{reasonCode: string, reasonMessage: string, weight: int}> */
	public function getStrikes(): array
	{
		return $this->strikes;
	}
}
