<?php

declare(strict_types=1);

namespace iikiti\CMS\Export\Contract;

enum ExportFieldType: string
{
	case String = 'string';
	case Int = 'int';
	case Float = 'float';
	case Bool = 'bool';
	case Datetime = 'datetime';
	case Enum = 'enum';
}
