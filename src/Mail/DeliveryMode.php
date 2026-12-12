<?php

declare(strict_types=1);

namespace iikiti\CMS\Mail;

enum DeliveryMode: string
{
	case Auto = 'auto';
	case Sync = 'sync';
	case Async = 'async';
}
