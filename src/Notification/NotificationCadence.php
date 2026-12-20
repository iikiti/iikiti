<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

enum NotificationCadence: string
{
	case Instant = 'instant';
	case Daily = 'daily';
	case Weekly = 'weekly';
	case Off = 'off';
}
