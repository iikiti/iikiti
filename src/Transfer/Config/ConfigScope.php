<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config;

enum ConfigScope: string
{
	case GLOBAL = 'global';
	case SITE = 'site';
}
