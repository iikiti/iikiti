<?php

declare(strict_types=1);

namespace iikiti\CMS\Mail;

enum EmailCategory: string
{
	case Security = 'security';
	case Transactional = 'transactional';
	case System = 'system';
	case Marketing = 'marketing';
}
