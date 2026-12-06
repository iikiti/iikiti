<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

/**
 * Curated, conservative list of common contact-form spam phrases.
 * Chosen to minimize false positives on legitimate business inquiries.
 */
final class DefaultSpamPhrases
{
	/** @var list<string> */
	public const PHRASES = [
		'guaranteed first page',
		'first page of google',
		'rank your website',
		'boost your seo',
		'increase your website traffic',
		'high da backlinks',
		'buy backlinks',
		'guest post opportunity',
		'link building service',
		'affordable seo services',
		'monthly seo package',
		'buy instagram followers',
		'buy youtube views',
		'buy tiktok followers',
		'make money fast',
		'earn money from home',
		'work from home opportunity',
		'guaranteed passive income',
		'double your bitcoin',
		'crypto investment opportunity',
		'forex trading signals',
		'binary options trading',
		'online casino bonus',
		'free casino spins',
		'sports betting tips',
		'cheap viagra',
		'buy cialis online',
		'no prescription needed',
		'weight loss miracle',
		'click here to claim',
		'claim your free prize',
		'you have been selected as a winner',
		'congratulations you won',
		'nigerian prince',
		'wire transfer urgently',
		'adult dating site',
		'hot singles in your area',
		'unsubscribe from future emails',
		'bulk email marketing list',
		'b2b email database',
	];
}
