import assert from 'node:assert/strict'
import test from 'node:test'
import { isCategoryPortalRestricted, isCategoryWidgetSelectable } from './categoryAccess.js'

test('the portal restriction does not decide whether the widget offers a category', () => {
	const categories = [
		{ id: 1, widgetSelectable: true, portalRestricted: false },
		{ id: 2, widgetSelectable: true, portalRestricted: true },
		{ id: 3, widgetSelectable: false, portalRestricted: false },
		{ id: 4, widgetSelectable: false, portalRestricted: true }
	]
	assert.deepEqual(
		categories.filter(isCategoryWidgetSelectable).map(({ id }) => id),
		[1, 2]
	)
	assert.deepEqual(
		categories.filter(isCategoryPortalRestricted).map(({ id }) => id),
		[2, 4]
	)
})
