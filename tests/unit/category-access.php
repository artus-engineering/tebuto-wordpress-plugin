<?php
/** Category contract against synthetic API responses: php tests/unit/category-access.php */
define('ABSPATH', __DIR__);
define('TEBUTO_API_URL', 'https://api.example.test');
define('TEBUTO_SSL_VERIFY', true);
define('TEBUTO_META_PREFIX', '');
define('TEBUTO_COLOR_FALLBACK', '#009087');
class WP_Error {
    private $code;
    public function __construct($code = '') { $this->code = $code; }
    public function get_error_code() { return $this->code; }
}
class JsonSuccess extends Exception {
    public $data;
    public function __construct($data) { parent::__construct('json'); $this->data = $data; }
}
$responses = [];
function add_action(...$args) {}
function add_shortcode(...$args) {}
function add_filter(...$args) {}
function __($text) { return $text; }
function esc_attr($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_html($value) { return esc_attr($value); }
function sanitize_html_class($value) { return $value; }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_hex_color($value) { return $value; }
function wp_unslash($value) { return $value; }
function wp_json_encode($value) { return json_encode($value); }
function absint($value) { return abs((int) $value); }
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_current_user_id() { return 1; }
function current_user_can($capability) { return true; }
function check_ajax_referer(...$args) { return true; }
function wp_send_json_success($data) { throw new JsonSuccess($data); }
function get_user_meta($id, $key) {
    return ['access_token' => 'token', 'refresh_token' => 'refresh', 'therapist_id' => '1', 'tebuto_user_id' => '5', 'therapist_name' => 'Praxis'][$key] ?? '';
}
function wp_remote_request($url, $args) {
    global $responses;
    return ['code' => 200, 'body' => json_encode($responses[substr($url, strlen(TEBUTO_API_URL))] ?? [])];
}
function wp_remote_get($url, $args) { return wp_remote_request($url, $args); }
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }

$plugin = dirname(__DIR__, 2) . '/tebuto-online-terminbuchung';
foreach (['includes/helpers.php', 'includes/class-tebuto-api.php', 'includes/shortcode.php', 'includes/ajax-handlers.php', 'admin/ui/components.php', 'admin/save-settings.php', 'admin/pages/categories-page.php'] as $file) {
    require $plugin . '/' . $file;
}

function check_same($expected, $actual, $message) {
    if ($expected !== $actual) {
        throw new RuntimeException($message . "\nexpected: " . json_encode($expected) . "\nactual:   " . json_encode($actual));
    }
}
/** A category as the API with booking channels returns it. */
function category($id, $access, $portal, $link, $widget, $extra = []) {
    $isInitial = !empty($extra['parentCategoryId']);
    return array_merge([
        'id' => $id, 'name' => "Kategorie $id", 'color' => '#009087', 'isInheritedCategory' => false, 'parentCategoryId' => null,
        'bookingAccess' => $access, 'portalEnabled' => $portal, 'bookingLinkEnabled' => $link, 'widgetEnabled' => $widget,
        'publicBookingEnabled' => ($link || $widget) && !$isInitial, 'privateBookingEnabled' => $portal && !$isInitial,
    ], $extra);
}
/** Category ID => [widgetSelectable, portalRestricted], as the block editor receives it. */
function configurator_rows() {
    try {
        tebuto_ajax_get_categories();
    } catch (JsonSuccess $response) {
        $rows = [];
        foreach ($response->data as $row) { $rows[$row['id']] = [$row['widgetSelectable'], $row['portalRestricted']]; }
        ksort($rows);
        return $rows;
    }
    throw new RuntimeException('No categories returned');
}
function default_selection() {
    $_POST = [];
    $ids = array_map('intval', explode(',', tebuto_sanitize_widget_categories(1)));
    sort($ids);
    return $ids;
}
function badges($category) { return trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('</span>', ' |', tebuto_ui_category_booking_badges($category))))); }

$open = category(1, 'everyone', true, true, true, ['initialCategoryId' => 4]);
$linkOnly = category(2, 'everyone', true, true, false);
$restricted = category(3, 'restricted', true, true, true);
$initial = category(4, 'everyone', true, true, true, ['parentCategoryId' => 1]);
$processOnly = category(5, 'restricted', false, false, false);
$responses = [
    '/who-am-i' => ['id' => 5, 'isMultiUserManager' => true],
    '/therapists/1/event-categories' => [$open, $linkOnly, $restricted, $initial, $processOnly],
];

// The widget switch decides, never the portal restriction or the legacy flag that also covers booking links.
check_same([1 => [true, false], 2 => [false, false], 3 => [true, true], 5 => [false, false]], configurator_rows(), 'Configurator rows');
check_same([1, 3], default_selection(), 'Default selection must match what the widget offers');
$_POST = ['categories' => '3'];
check_same('3', tebuto_sanitize_widget_categories(1), 'An explicit selection must survive');
$html = tebuto_enrich_attrs_for_provider_filter([], 1, '');
$published = array_column(json_decode(html_entity_decode($html['data-configured-categories'], ENT_QUOTES, 'UTF-8'), true), 'id');
check_same([1, 3], $published, 'Public markup must not name categories the widget does not offer');

check_same('Im Widget |', badges($open), 'Badges: open');
check_same('Nicht im Widget |', badges($linkOnly), 'Badges: booking link only');
check_same('Im Widget | Portal eingeschränkt |', badges($restricted), 'Badges: restricted');
check_same('Ersttermin |', badges($initial), 'Badges: initial appointment');
check_same('Nicht im Widget |', badges($processOnly), 'Badges: portal off');

// Subaccounts add their own categories, never inherited mirrors or initial appointments.
$responses['/users/5/managed-users'] = ['users' => [['therapists' => [['id' => 2, 'name' => 'Team']]]]];
$responses['/therapists/2/event-categories'] = [
    category(21, 'restricted', true, true, true),
    category(22, 'everyone', true, true, true, ['isInheritedCategory' => true]),
    category(23, 'everyone', true, true, true, ['parentCategoryId' => 21]),
];
check_same([1, 3, 21], default_selection(), 'Default selection with subaccounts');
$attrs = tebuto_enrich_attrs_for_subaccount_categories([], 1, '3,21');
$mapped = json_decode(html_entity_decode($attrs['data-configured-categories'], ENT_QUOTES, 'UTF-8'), true);
$from_subaccount = array_column($mapped, 'isFromSubaccount', 'id');
ksort($from_subaccount);
check_same([3 => false, 21 => true], $from_subaccount, 'Subaccount metadata');
unset($responses['/users/5/managed-users']);

// API versions without booking channels: a non-public category is never offered in the widget.
$responses['/therapists/1/event-categories'] = [
    ['id' => 6, 'name' => 'Alt öffentlich', 'publicBookingEnabled' => true, 'privateBookingEnabled' => true],
    ['id' => 7, 'name' => 'Alt privat', 'publicBookingEnabled' => false, 'privateBookingEnabled' => true],
];
check_same([6 => [true, false], 7 => [false, false]], configurator_rows(), 'Legacy configurator rows');
check_same([6], default_selection(), 'Legacy default selection');

$form = ['category_name' => 'Beratung', 'category_color' => '#009087'];
foreach (['everyone', 'restricted'] as $access) {
    $_POST = $form + ['category_booking_access' => $access];
    check_same($access, tebuto_get_category_form_data(true)['bookingAccess'], 'Posted booking access');
}
$_POST = $form;
check_same('everyone', tebuto_get_category_form_data()['bookingAccess'], 'New categories are open by default');
check_same(false, array_key_exists('bookingAccess', tebuto_get_category_form_data(true)), 'An update without the field must keep the stored access');
$_POST = $form + ['category_booking_access' => 'nobody'];
check_same('invalid_booking_access', tebuto_get_category_form_data(true)->get_error_code(), 'Unknown booking access');

// Payment and tax are set in Tebuto: an update must not send them, a new category needs the API's required defaults.
$_POST = $form;
check_same([], array_values(array_intersect(['currency', 'taxRate', 'paymentEnabled', 'duration'], array_keys(tebuto_get_category_form_data(true)))), 'An update must keep payment, tax and duration');
$created = tebuto_get_category_form_data();
check_same(['EUR', '0', false, 50], [$created['currency'], $created['taxRate'], $created['paymentEnabled'], $created['duration']], 'Defaults of a new category');

/** The cancellation fee fields the API receives for the posted values. */
function outage_fee($post, $isUpdate) {
    global $form;
    $_POST = $form + $post;
    return array_filter(tebuto_get_category_form_data($isUpdate), function ($key) { return strpos($key, 'outageFee') === 0; }, ARRAY_FILTER_USE_KEY);
}
foreach ([false, true] as $isUpdate) {
    $fee = ['category_outage_fee_amount' => '72.5', 'category_outage_fee_hours' => '24'];
    check_same(['outageFeeEnabled' => true, 'outageFeePrice' => '72.50', 'outageFeeHours' => 24], outage_fee($fee + ['category_outage_fee' => '1'], $isUpdate), 'Cancellation fee on');
    check_same(['outageFeeEnabled' => false, 'outageFeePrice' => null, 'outageFeeHours' => null], outage_fee($fee, $isUpdate), 'Cancellation fee off');
}
echo "Category checks passed\n";
