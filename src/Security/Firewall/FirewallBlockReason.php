<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Firewall;

/**
 * Bounded, low-cardinality reason for a firewall denial or challenge.
 */
enum FirewallBlockReason: string
{
	case IpBlock = 'ip_block';
	case BotBlock = 'bot_block';
	case BotChallenge = 'bot_challenge';
	case DosBlock = 'dos_block';
	case RateLimit = 'rate_limit';
	case Concurrency = 'concurrency';
	case InspectionLimit = 'inspection_limit';
	case EvaluationFailed = 'evaluation_failed';
	case VisitorPolicy = 'visitor_policy';
	case Rule = 'rule';
}
