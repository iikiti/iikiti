<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Model;

/**
 * Accessible baseline design tokens aligned with Forma-2026 defaults.
 */
final class DesignTokenDefaults
{
	/**
	 * Curated safe font-stack presets (zero external CDN requests).
	 *
	 * @var array<string, string>
	 */
	public const array FONT_STACK_PRESETS = [
		'system-sans' => 'ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif',
		'geometric-sans' => 'Avenir, Montserrat, Corbel, "URW Gothic", source-sans-pro, sans-serif',
		'humanist-sans' => 'Seravek, "Gill Sans Nova", Ubuntu, Calibri, "DejaVu Sans", source-sans-pro, sans-serif',
		'editorial-serif' => 'Iowan Old Style, "Palatino Linotype", "URW Palladio L", P052, Georgia, serif',
		'transitional-serif' => 'Charter, "Bitstream Charter", "Sitka Text", Cambria, Georgia, serif',
		'system-mono' => 'ui-monospace, "Cascadia Code", "Source Code Pro", Menlo, Consolas, "DejaVu Sans Mono", monospace',
	];

	/**
	 * @var list<string>
	 */
	public const array SEMANTIC_KEYS = [
		'bg',
		'surface',
		'surface_elevated',
		'text',
		'muted',
		'border',
		'accent',
		'accent_hover',
		'on_accent',
		'focus',
		'danger',
		'success',
		'warning',
		'info',
	];

	/**
	 * @var list<string>
	 */
	public const array SPACING_KEYS = [
		'space_1',
		'space_2',
		'space_3',
		'space_4',
		'space_5',
		'space_6',
	];

	/**
	 * @var list<string>
	 */
	public const array RADII_KEYS = [
		'radius_sm',
		'radius_md',
		'radius_lg',
		'radius_pill',
	];

	/**
	 * @return array<string, mixed>
	 */
	public static function defaults(): array
	{
		return [
			'palettes' => [
				'primary' => [
					'50' => '#eef8f4',
					'100' => '#d5eee5',
					'200' => '#adddcd',
					'300' => '#78c5ae',
					'400' => '#43a58c',
					'500' => '#21846d',
					'600' => '#165b4a',
					'700' => '#104638',
					'800' => '#0e372d',
					'900' => '#0c2c24',
					'950' => '#071c17',
				],
				'secondary' => [
					'50' => '#f0f7ff',
					'100' => '#dfeeff',
					'200' => '#b9dcff',
					'300' => '#7cc1ff',
					'400' => '#38a1ff',
					'500' => '#0e81ee',
					'600' => '#0759a5',
					'700' => '#084785',
					'800' => '#0c3d6e',
					'900' => '#10345b',
					'950' => '#0a213c',
				],
				'neutral' => [
					'50' => '#faf9f5',
					'100' => '#f2f5f0',
					'200' => '#e2e6e1',
					'300' => '#c0cbc3',
					'400' => '#89968e',
					'500' => '#737d76',
					'600' => '#46534c',
					'700' => '#2b3831',
					'800' => '#1c2621',
					'900' => '#18241f',
					'950' => '#121916',
				],
			],
			'semantic' => [
				'light' => [
					'bg' => '#faf9f5',
					'surface' => '#ffffff',
					'surface_elevated' => '#f2f5f0',
					'text' => '#18241f',
					'muted' => '#46534c',
					'border' => '#737d76',
					'accent' => '#165b4a',
					'accent_hover' => '#104638',
					'on_accent' => '#ffffff',
					'focus' => '#0759a5',
					'danger' => '#a42323',
					'success' => '#17653d',
					'warning' => '#754400',
					'info' => '#0759a5',
				],
				'dark' => [
					'bg' => '#121916',
					'surface' => '#1c2621',
					'surface_elevated' => '#25322b',
					'text' => '#f2f5f0',
					'muted' => '#c0cbc3',
					'border' => '#89968e',
					'accent' => '#91dfb9',
					'accent_hover' => '#b4f0d1',
					'on_accent' => '#102019',
					'focus' => '#a8d7ff',
					'danger' => '#ff9e9e',
					'success' => '#9de2b4',
					'warning' => '#ffd18a',
					'info' => '#a8d7ff',
				],
			],
			'typography' => [
				'font_sans' => 'system-sans',
				'font_serif' => 'editorial-serif',
				'font_mono' => 'system-mono',
				'base_size_rem' => 1.0,
				'scale_ratio' => 1.25,
				'line_height_body' => 1.6,
				'line_height_heading' => 1.15,
				'reading_width_ch' => 74,
				'content_width_rem' => 72.0,
			],
			'spacing' => [
				'space_1' => '0.5rem',
				'space_2' => '1rem',
				'space_3' => '1.5rem',
				'space_4' => '2.5rem',
				'space_5' => '4rem',
				'space_6' => '6rem',
			],
			'radii' => [
				'radius_sm' => '0.25rem',
				'radius_md' => '0.5rem',
				'radius_lg' => '1rem',
				'radius_pill' => '9999px',
			],
		];
	}
}
