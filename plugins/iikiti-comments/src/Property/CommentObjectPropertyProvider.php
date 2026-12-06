<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Property;

use iikiti\CMS\Plugin\ObjectPropertyDefinition;
use iikiti\CMS\Plugin\ObjectPropertyDefinitionProviderInterface;

final readonly class CommentObjectPropertyProvider implements ObjectPropertyDefinitionProviderInterface
{
	#[\Override]
	public function getObjectPropertyDefinitions(): iterable
	{
		yield new ObjectPropertyDefinition(
			objectType: '*',
			propertyName: 'comments_enabled',
		);

		yield new ObjectPropertyDefinition(
			objectType: '*',
			propertyName: 'comments_closed',
		);

		yield new ObjectPropertyDefinition(
			objectType: '*',
			propertyName: 'comments_close_after_days',
		);
	}
}
