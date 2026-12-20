<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

enum NotificationSeverity: string
{
	case Info = 'info';
	case Success = 'success';
	case Warning = 'warning';
	case Critical = 'critical';
}
