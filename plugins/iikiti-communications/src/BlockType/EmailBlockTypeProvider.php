<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\BlockType;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;

final class EmailBlockTypeProvider implements BlockTypeInterface
{
	/** @var list<string> */
	public const array ALLOWED_EMAIL_BLOCKS = [
		'email_section',
		'email_columns',
		'email_button',
		'email_spacer',
		'email_divider',
		'email_footer',
		'email_data_list',
		'heading',
		'inline_text',
		'text',
		'image',
	];

	public function getBlockTypes(): array
	{
		return [
			new BlockType(
				type: 'email_section',
				label: 'Email Section',
				category: 'email',
				acceptsChildren: true,
				allowedChildTypes: ['heading', 'text', 'image', 'email_button', 'email_columns', 'email_spacer', 'email_divider', 'email_footer', 'email_data_list'],
				contentFields: [
					['name' => 'backgroundColor', 'type' => 'color', 'label' => 'Background Color'],
					['name' => 'padding', 'type' => 'string', 'label' => 'Padding'],
				],
				defaults: ['backgroundColor' => '#ffffff', 'padding' => '24px'],
				source: 'email',
			),
			new BlockType(
				type: 'email_columns',
				label: 'Email Columns',
				category: 'email',
				acceptsChildren: true,
				allowedChildTypes: ['heading', 'text', 'image', 'email_button', 'email_spacer', 'email_divider'],
				contentFields: [
					['name' => 'columns', 'type' => 'integer', 'label' => 'Columns (2-3)'],
				],
				defaults: ['columns' => 2],
				source: 'email',
			),
			new BlockType(
				type: 'email_button',
				label: 'Email Button',
				category: 'email',
				contentFields: [
					['name' => 'label', 'type' => 'string', 'label' => 'Button Label'],
					['name' => 'url', 'type' => 'url', 'label' => 'Button URL'],
					['name' => 'align', 'type' => 'select', 'label' => 'Alignment'],
					['name' => 'backgroundColor', 'type' => 'color', 'label' => 'Background Color'],
					['name' => 'textColor', 'type' => 'color', 'label' => 'Text Color'],
				],
				defaults: ['label' => 'Learn more', 'url' => 'https://example.com', 'align' => 'center', 'backgroundColor' => '#111827', 'textColor' => '#ffffff'],
				source: 'email',
			),
			new BlockType(
				type: 'email_spacer',
				label: 'Email Spacer',
				category: 'email',
				contentFields: [
					['name' => 'height', 'type' => 'integer', 'label' => 'Height (px)'],
				],
				defaults: ['height' => 24],
				source: 'email',
			),
			new BlockType(
				type: 'email_divider',
				label: 'Email Divider',
				category: 'email',
				contentFields: [
					['name' => 'color', 'type' => 'color', 'label' => 'Color'],
					['name' => 'thickness', 'type' => 'integer', 'label' => 'Thickness (px)'],
				],
				defaults: ['color' => '#e5e7eb', 'thickness' => 1],
				source: 'email',
			),
			new BlockType(
				type: 'email_footer',
				label: 'Email Footer (Unsubscribe)',
				category: 'email',
				contentFields: [
					['name' => 'companyName', 'type' => 'string', 'label' => 'Company Name'],
					['name' => 'unsubscribeLabel', 'type' => 'string', 'label' => 'Unsubscribe Label'],
					['name' => 'preferencesLabel', 'type' => 'string', 'label' => 'Preferences Label'],
					['name' => 'showPostalAddress', 'type' => 'boolean', 'label' => 'Show Postal Address'],
				],
				defaults: ['companyName' => '', 'unsubscribeLabel' => 'Unsubscribe', 'preferencesLabel' => 'Manage preferences', 'showPostalAddress' => true],
				source: 'email',
			),
			new BlockType(
				type: 'email_data_list',
				label: 'Email Data List',
				category: 'email',
				contentFields: [
					['name' => 'listVariable', 'type' => 'string', 'label' => 'List Variable Name'],
					['name' => 'itemTitleField', 'type' => 'string', 'label' => 'Title Field'],
					['name' => 'itemSubtitleField', 'type' => 'string', 'label' => 'Subtitle Field'],
					['name' => 'itemValueField', 'type' => 'string', 'label' => 'Value Field'],
				],
				defaults: ['listVariable' => 'items', 'itemTitleField' => 'name', 'itemSubtitleField' => '', 'itemValueField' => 'price'],
				source: 'email',
			),
		];
	}
}
