export function isCategoryPublic(category) {
	return category.bookingAccess ? category.bookingAccess === 'everyone' : Boolean(category.publicBookingEnabled)
}

export function isCategoryWidgetSelectable(category) {
	return category.bookingAccess
		? ['everyone', 'restricted'].includes(category.bookingAccess)
		: Boolean(category.widgetSelectable ?? category.publicBookingEnabled)
}
