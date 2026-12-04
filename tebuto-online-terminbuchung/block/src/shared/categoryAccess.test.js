import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import test from 'node:test'
import { fileURLToPath } from 'node:url'
import { isCategoryPublic, isCategoryWidgetSelectable } from './categoryAccess.js'

test('restricted selections survive while defaults stay public', () => {
	const categories = [
		{ id: 1, bookingAccess: 'everyone' },
		{ id: 2, bookingAccess: 'restricted', widgetSelectable: false }
	]
	assert.deepEqual(
		categories.filter(isCategoryWidgetSelectable).map(({ id }) => id),
		[1, 2]
	)
	assert.deepEqual(
		categories.filter(isCategoryPublic).map(({ id }) => id),
		[1]
	)
	assert.equal(isCategoryWidgetSelectable(categories[1]), true)
	assert.equal(isCategoryPublic({ bookingAccess: 'restricted', publicBookingEnabled: true }), false)
	assert.equal(isCategoryWidgetSelectable({ publicBookingEnabled: true }), true)
	assert.equal(isCategoryWidgetSelectable({ publicBookingEnabled: false }), false)
})

test('PHP preserves restricted categories in aggregation, saved selections and shortcode metadata', () => {
	const root = fileURLToPath(new URL('../../../', import.meta.url))
	const result = execFileSync(
		'php',
		[
			'-r',
			`
		define('ABSPATH', '/');
		function add_shortcode(...$args) {}
		function add_action(...$args) {}
		function wp_unslash($value) { return $value; }
		function sanitize_text_field($value) { return $value; }
		require $argv[1] . '/includes/class-tebuto-api.php';
		require $argv[1] . '/includes/shortcode.php';
		require $argv[1] . '/admin/save-settings.php';
		$reflection = new ReflectionClass('Tebuto_API');
		$api = $reflection->newInstanceWithoutConstructor();
		$map = $reflection->getMethod('map_aggregated_category_row');
		$rows = [];
		foreach (['everyone', 'restricted'] as $index => $access) {
			$rows[] = $map->invoke($api, ['id' => $index + 1, 'name' => 'Category', 'color' => '#009087', 'bookingAccess' => $access], 7, 'Therapist', true);
		}
		$output = [];
		foreach (['1,2', '2'] as $selection) {
			$_POST = ['categories' => $selection];
			$saved = tebuto_sanitize_widget_categories(1);
			$output[] = ['saved' => $saved, 'mapped' => tebuto_map_categories_for_widget($rows, array_map('intval', explode(',', $saved)), true)];
		}
		echo json_encode(['rows' => $rows, 'selections' => $output]);
	`,
			root
		],
		{ encoding: 'utf8' }
	)
	const { rows, selections } = JSON.parse(result)
	assert.equal(rows[1].widgetSelectable, true)
	assert.equal(rows[1].publicBookingEnabled, false)
	assert.equal(selections[0].saved, '1,2')
	assert.deepEqual(
		selections[0].mapped.map(({ id }) => id),
		[1, 2]
	)
	assert.equal(selections[1].saved, '2')
	assert.deepEqual(
		selections[1].mapped.map(({ id }) => id),
		[2]
	)
	assert.equal(selections[1].mapped[0].isFromSubaccount, true)
})
