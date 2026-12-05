<?php

declare(strict_types=1);

namespace iikiti\CMS\Security;

enum SectionAccessDecision: string
{
	case ALLOW = 'allow';
	case REQUIRE_LOGIN = 'require_login';
	case DENY_FORBIDDEN = 'deny_forbidden';
}
