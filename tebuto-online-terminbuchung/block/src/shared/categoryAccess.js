export function isCategoryWidgetSelectable(category) {
	return Boolean(category.widgetSelectable)
}

/** Only affects the client portal: in the widget a restricted category stays bookable for everyone. */
export function isCategoryPortalRestricted(category) {
	return Boolean(category.portalRestricted)
}
