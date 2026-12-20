<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Model;

/**
 * Auto-detected OpenType/SFNT metadata for an uploaded font variant.
 */
final readonly class DetectedFontMetadata
{
	/**
	 * @param list<array{tag:string,min:float,default:float,max:float}> $axes
	 */
	public function __construct(
		public string $familyName,
		public string $subfamilyName,
		public string $postscriptName,
		public string $weight,
		public string $style,
		public string $stretch,
		public bool $isVariable,
		public array $axes,
		public string $categoryGuess,
	) {
	}
}
