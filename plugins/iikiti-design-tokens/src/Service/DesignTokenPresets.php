<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Service;

use iikiti\Extension\DesignTokens\Model\DesignTokenDefaults;

/**
 * Curated WCAG-AA-compliant starter brand presets for the Token Studio.
 */
final readonly class DesignTokenPresets
{
	/**
	 * @return list<array{id: string, name: string, description: string, tokens: array<string, mixed>}>
	 */
	public function all(): array
	{
		return [
			[
				'id' => 'forma-default',
				'name' => 'Forma Default',
				'description' => 'Accessible forest-green and warm-paper baseline aligned with Forma-2026.',
				'tokens' => DesignTokenDefaults::defaults(),
			],
			[
				'id' => 'high-contrast',
				'name' => 'High-Contrast Accessible',
				'description' => 'WCAG AAA contrast ratios with crisp neutral surfaces and royal cobalt accent.',
				'tokens' => [
					'semantic' => [
						'light' => [
							'bg' => '#ffffff',
							'surface' => '#f5f6f8',
							'surface_elevated' => '#eaecef',
							'text' => '#0b0e14',
							'muted' => '#374151',
							'border' => '#4b5563',
							'accent' => '#0b44a8',
							'accent_hover' => '#08327c',
							'on_accent' => '#ffffff',
							'focus' => '#0b44a8',
							'danger' => '#991b1b',
							'success' => '#14532d',
							'warning' => '#78350f',
							'info' => '#0b44a8',
						],
						'dark' => [
							'bg' => '#090b10',
							'surface' => '#141821',
							'surface_elevated' => '#1f2533',
							'text' => '#ffffff',
							'muted' => '#d1d5db',
							'border' => '#9ca3af',
							'accent' => '#93c5fd',
							'accent_hover' => '#bfdbfe',
							'on_accent' => '#090b10',
							'focus' => '#fde047',
							'danger' => '#fca5a5',
							'success' => '#86efac',
							'warning' => '#fde047',
							'info' => '#93c5fd',
						],
					],
				],
			],
			[
				'id' => 'editorial-warm',
				'name' => 'Editorial Warm',
				'description' => 'Serif headings, terracotta accent, and warm archival paper tones.',
				'tokens' => [
					'semantic' => [
						'light' => [
							'bg' => '#fbf8f3',
							'surface' => '#ffffff',
							'surface_elevated' => '#f3ede3',
							'text' => '#26211c',
							'muted' => '#5c5349',
							'border' => '#7d7265',
							'accent' => '#9a3f22',
							'accent_hover' => '#7a2f17',
							'on_accent' => '#ffffff',
							'focus' => '#1d4ed8',
							'danger' => '#9f1239',
							'success' => '#166534',
							'warning' => '#854d0e',
							'info' => '#1d4ed8',
						],
						'dark' => [
							'bg' => '#181512',
							'surface' => '#231f1b',
							'surface_elevated' => '#2f2924',
							'text' => '#f5f0e8',
							'muted' => '#c7beb2',
							'border' => '#8f8477',
							'accent' => '#f4a382',
							'accent_hover' => '#f8be9f',
							'on_accent' => '#1c120d',
							'focus' => '#93c5fd',
							'danger' => '#fda4af',
							'success' => '#86efac',
							'warning' => '#fcd34d',
							'info' => '#93c5fd',
						],
					],
					'typography' => [
						'font_sans' => 'editorial-serif',
						'line_height_body' => 1.7,
					],
				],
			],
			[
				'id' => 'corporate-slate',
				'name' => 'Corporate Slate',
				'description' => 'Cool slate neutrals with deep indigo primary accent and tight radii.',
				'tokens' => [
					'semantic' => [
						'light' => [
							'bg' => '#f8fafc',
							'surface' => '#ffffff',
							'surface_elevated' => '#f1f5f9',
							'text' => '#0f172a',
							'muted' => '#475569',
							'border' => '#64748b',
							'accent' => '#3730a3',
							'accent_hover' => '#312e81',
							'on_accent' => '#ffffff',
							'focus' => '#2563eb',
							'danger' => '#b91c1c',
							'success' => '#15803d',
							'warning' => '#92400e',
							'info' => '#1d4ed8',
						],
						'dark' => [
							'bg' => '#0f172a',
							'surface' => '#1e293b',
							'surface_elevated' => '#334155',
							'text' => '#f8fafc',
							'muted' => '#cbd5e1',
							'border' => '#94a3b8',
							'accent' => '#a5b4fc',
							'accent_hover' => '#c7d2fe',
							'on_accent' => '#0f172a',
							'focus' => '#93c5fd',
							'danger' => '#fca5a5',
							'success' => '#86efac',
							'warning' => '#fcd34d',
							'info' => '#93c5fd',
						],
					],
					'radii' => [
						'radius_sm' => '0.125rem',
						'radius_md' => '0.25rem',
						'radius_lg' => '0.5rem',
					],
				],
			],
		];
	}
}
