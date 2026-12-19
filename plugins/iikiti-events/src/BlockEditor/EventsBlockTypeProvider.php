<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\BlockEditor;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;
use iikiti\CMS\Web\BlockEditor\BlockType\CommonBlockFields;
use iikiti\Extension\Events\EventsBundle;

final class EventsBlockTypeProvider implements BlockTypeInterface
{
	public function getBlockTypes(): array
	{
		return [
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'events_calendar',
				label: 'Events Calendar',
				category: 'Events & Bookings',
				acceptsChildren: false,
				contentFields: [
					['key' => 'viewMode', 'label' => 'Default View', 'type' => 'select', 'default' => 'list', 'options' => [
						['value' => 'list', 'label' => 'Upcoming List'],
						['value' => 'month', 'label' => 'Month Grid'],
					]],
					['key' => 'limit', 'label' => 'Max Events', 'type' => 'number', 'default' => 12, 'min' => 1, 'max' => 100],
					['key' => 'showIcsLink', 'label' => 'Show Subscribe (.ics) Link', 'type' => 'toggle', 'default' => true],
				],
				renderTemplate: '@Events/blocks/events_calendar.twig',
				elementFields: CommonBlockFields::elementFields(),
				source: EventsBundle::PLUGIN_SLUG,
			)),
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'event_card',
				label: 'Event Card',
				category: 'Events & Bookings',
				acceptsChildren: false,
				contentFields: [
					['key' => 'slug', 'label' => 'Event Slug', 'type' => 'text', 'default' => ''],
					['key' => 'showVenue', 'label' => 'Show Venue / Online Badge', 'type' => 'toggle', 'default' => true],
					['key' => 'showPrice', 'label' => 'Show Starting Price', 'type' => 'toggle', 'default' => true],
				],
				renderTemplate: '@Events/blocks/event_card.twig',
				elementFields: CommonBlockFields::elementFields(),
				source: EventsBundle::PLUGIN_SLUG,
			)),
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'event_ticket_widget',
				label: 'Event Ticket Widget',
				category: 'Events & Bookings',
				acceptsChildren: false,
				contentFields: [
					['key' => 'slug', 'label' => 'Event Slug', 'type' => 'text', 'default' => ''],
					['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Register / Get Tickets'],
				],
				renderTemplate: '@Events/blocks/event_ticket_widget.twig',
				elementFields: CommonBlockFields::elementFields(),
				source: EventsBundle::PLUGIN_SLUG,
			)),
			CommonBlockFields::withCommonStyleFields(new BlockType(
				type: 'resource_booking_widget',
				label: 'Resource Booking Widget',
				category: 'Events & Bookings',
				acceptsChildren: false,
				contentFields: [
					['key' => 'slug', 'label' => 'Resource Slug', 'type' => 'text', 'default' => ''],
					['key' => 'heading', 'label' => 'Heading', 'type' => 'text', 'default' => 'Book an Appointment'],
					['key' => 'daysAhead', 'label' => 'Days Ahead', 'type' => 'number', 'default' => 14, 'min' => 1, 'max' => 90],
				],
				renderTemplate: '@Events/blocks/resource_booking_widget.twig',
				elementFields: CommonBlockFields::elementFields(),
				source: EventsBundle::PLUGIN_SLUG,
			)),
		];
	}
}
