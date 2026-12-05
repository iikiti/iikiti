<?php

declare(strict_types=1);

namespace iikiti\CMS\Telemetry;

enum PluginMetricType: string
{
	case Counter = 'counter';
	case Histogram = 'histogram';
}
