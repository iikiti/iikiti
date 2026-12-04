export interface SearchableSelectOption {
	value: string;
	label: string;
	description?: string;
	badge?: string;
	group?: string;
	keywords?: string[];
	disabled?: boolean;
}

export interface GroupedSearchableOptions {
	group: string | null;
	items: SearchableSelectOption[];
}

export function filterSearchableOptions(
	options: SearchableSelectOption[],
	query: string,
): SearchableSelectOption[] {
	const needle = query.trim().toLowerCase();
	if (!needle) {
		return options;
	}
	const tokens = needle.split(/\s+/).filter(Boolean);

	return options.filter((opt) => {
		const haystack = [
			opt.label,
			opt.value,
			opt.description ?? '',
			opt.badge ?? '',
			opt.group ?? '',
			...(opt.keywords ?? []),
		]
			.join(' ')
			.toLowerCase();

		return tokens.every((token) => haystack.includes(token));
	});
}

export function groupSearchableOptions(
	options: SearchableSelectOption[],
): GroupedSearchableOptions[] {
	const groups = new Map<string | null, SearchableSelectOption[]>();

	for (const opt of options) {
		const key = opt.group && opt.group.trim() !== '' ? opt.group : null;
		const bucket = groups.get(key);
		if (bucket) {
			bucket.push(opt);
		} else {
			groups.set(key, [opt]);
		}
	}

	return Array.from(groups.entries()).map(([group, items]) => ({ group, items }));
}
