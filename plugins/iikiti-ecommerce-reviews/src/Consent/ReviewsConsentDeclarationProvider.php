<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceReviews\Consent;

use iikiti\CMS\Consent\ConsentDeclarationProviderInterface;
use iikiti\CMS\Consent\ConsentPluginDeclaration;
use iikiti\Extension\EcommerceReviews\EcommerceReviewsBundle;

final readonly class ReviewsConsentDeclarationProvider implements ConsentDeclarationProviderInterface
{
	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceReviewsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getConsentDeclarations(): ConsentPluginDeclaration
	{
		return new ConsentPluginDeclaration(pluginSlug: EcommerceReviewsBundle::PLUGIN_SLUG);
	}
}
