<?php
if ('cli' !== PHP_SAPI) {
    exit;
}
define('DOING_AJAX', true);
$GLOBALS['wp_filter']['option_active_plugins'][1][] = array('function' => static function () { return array(); }, 'accepted_args' => 0);
require __DIR__ . '/bootstrap.php';

define('BOKUN_API_BASE_URL', 'https://api.bokun.io');
define('BOKUN_API_BOOKING_API', '/booking.json/booking-search');
define('BOKUN_DAILY_IMPORT_HOOK', 'bokun_daily_import');
define('BOKUN_INCLUDES_DIR', dirname(__DIR__, 2) . '/includes/');
require BOKUN_INCLUDES_DIR . 'bokun-webhook.php';
require BOKUN_INCLUDES_DIR . 'bokun-bookings-manager.php';
require BOKUN_INCLUDES_DIR . 'bokun_settings.class.php';

$import_test = array('checks' => array(), 'failures' => array(), 'responses' => array(), 'requests' => array(), 'lock' => '1', 'worker_lock' => '1', 'lock_acquires' => 0, 'lock_releases' => 0, 'last_status' => null);

class Import_Integration_DB {
    private $database;
    public function __construct($database) { $this->database = $database; }
    public function __get($property) { return $this->database->$property; }
    public function __isset($property) { return isset($this->database->$property); }
    public function __set($property, $value) { $this->database->$property = $value; }
    public function __call($method, $arguments) { return $this->database->$method(...$arguments); }
    public function get_var($query = null, $column = 0, $row = 0) {
        global $import_test;
        if (is_string($query) && str_contains($query, 'GET_LOCK(')) {
            $import_test['lock_acquires']++;
            return str_contains($query, 'webhook_worker') ? $import_test['worker_lock'] : $import_test['lock'];
        }
        if (is_string($query) && str_contains($query, 'RELEASE_LOCK(')) {
            $import_test['lock_releases']++;
            return '1';
        }
        return $this->database->get_var($query, $column, $row);
    }
}

class Import_Integration_Ajax_End extends RuntimeException {}

function verify_import_case($condition, $label) {
    global $import_test;
    $import_test['checks'][] = $label;
    if (!$condition) {
        $import_test['failures'][] = $label;
    }
}

function import_http_response($data, $code = 200) {
    return array('headers' => array(), 'body' => is_string($data) ? $data : wp_json_encode($data), 'response' => array('code' => $code, 'message' => 'Synthetic fixture'), 'cookies' => array());
}

function import_fixture($responses) {
    global $import_test;
    $import_test['responses'] = $responses;
    $import_test['requests'] = array();
}

function import_error_result($result) {
    return is_wp_error($result) || (is_string($result) && str_starts_with(strtolower($result), 'error'));
}

function import_ajax($callback, $parameters = array()) {
    global $import_test;
    $_POST = $parameters;
    $_REQUEST = $parameters;
    $import_test['last_status'] = null;
    ob_start();
    try {
        $callback();
    } catch (Import_Integration_Ajax_End $error) {
    } finally {
        $output = ob_get_clean();
    }
    return array('data' => json_decode($output, true), 'status' => $import_test['last_status'], 'raw' => $output);
}

function import_snapshot() {
    global $wpdb;
    return array(
        'bookings' => $wpdb->get_results("SELECT ID,post_status,post_modified FROM {$wpdb->posts} WHERE post_type='bokun_booking' ORDER BY ID", ARRAY_A),
        'terms' => $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->term_taxonomy}"),
        'progress' => get_option('bokun_import_progress_api_1', null),
    );
}

$wpdb = new Import_Integration_DB($wpdb);
add_filter('pre_wp_mail', '__return_false');
add_filter('pre_http_request', static function ($previous, $arguments, $url) {
    global $import_test;
    $import_test['requests'][] = array('url' => $url, 'payload' => json_decode($arguments['body'] ?? '{}', true), 'arguments' => $arguments);
    if ($url !== BOKUN_API_BASE_URL . BOKUN_API_BOOKING_API && !preg_match('~^https://api\\.bokun\\.io/booking\\.json/booking/[1-9][0-9]*$~D', $url)) {
        return new WP_Error('network_disabled', 'All non-fixture requests are disabled in this isolated test.');
    }
    if (!$import_test['responses']) {
        return new WP_Error('fixture_exhausted', 'No synthetic page is configured.');
    }
    return array_shift($import_test['responses']);
}, 10, 3);
add_filter('wp_die_ajax_handler', static function () {
    return static function () { throw new Import_Integration_Ajax_End(); };
});
add_filter('status_header', static function ($header, $code) {
    $GLOBALS['import_test']['last_status'] = $code;
    return $header;
}, 10, 2);

update_option('bokun_api_credentials', array(array('api_key' => 'synthetic-access', 'secret_key' => 'synthetic-secret')), false);
delete_option('bokun_webhook_pending');
delete_option('bokun_webhook_last_result');
delete_option('bokun_webhook_last_run_start');
$admin = get_user_by('login', 'messages_admin');
if (!$admin) {
    throw new RuntimeException('Synthetic fixture administrator is missing.');
}
$fixture_suffix = strtolower(wp_generate_password(8, false));
$subscriber_id = wp_insert_user(array('user_login' => 'import_test_subscriber_' . $fixture_suffix, 'user_pass' => wp_generate_password(24), 'role' => 'subscriber', 'user_email' => 'import-subscriber-' . $fixture_suffix . '@example.test'));
$editor_id = wp_insert_user(array('user_login' => 'import_test_editor_' . $fixture_suffix, 'user_pass' => wp_generate_password(24), 'role' => 'editor', 'user_email' => 'import-editor-' . $fixture_suffix . '@example.test'));
if (is_wp_error($subscriber_id) || is_wp_error($editor_id)) {
    throw new RuntimeException('Could not create isolated role fixtures.');
}

$first = array('items' => array(array('confirmationCode' => 'SYNTHETIC-PAGE-ONE')), 'totalPages' => 2);
foreach (array(
    'transport failure' => new WP_Error('synthetic_timeout', 'Synthetic timeout'),
    'HTTP failure' => import_http_response(array('error' => 'Synthetic failure'), 503),
    'malformed JSON' => import_http_response('{invalid'),
    'missing items' => import_http_response(array('totalPages' => 2)),
    'non-array items' => import_http_response(array('items' => 'invalid')),
) as $label => $second) {
    import_fixture(array(import_http_response($first), $second));
    $result = bokun_fetch_bookings('api_1');
    verify_import_case(import_error_result($result) && 2 === count($import_test['requests']), 'page-two ' . $label . ' does not return earlier bookings as success');
}

import_fixture(array(import_http_response($first), import_http_response(array('items' => array(), 'totalPages' => 3, 'hasMore' => true))));
verify_import_case(import_error_result(bokun_fetch_bookings('api_1')), 'an empty intermediate page with more pages cannot return a partial success');
import_fixture(array(import_http_response(array('items' => array('invalid-booking-row'), 'totalPages' => 1))));
verify_import_case(import_error_result(bokun_fetch_bookings('api_1')), 'malformed booking rows cannot be returned as valid import data');
import_fixture(array(import_http_response(array('items' => array(array('confirmationCode' => 'SYNTHETIC-VALID')), 'totalPages' => 'invalid'))));
verify_import_case(import_error_result(bokun_fetch_bookings('api_1')), 'malformed pagination metadata cannot end the search as success');
foreach (array(
    'negative totalPages' => array('totalPages' => -1),
    'fractional totalPages' => array('totalPages' => 1.5),
    'non-progressing nextPage' => array('totalPages' => 2, 'nextPage' => 1, 'hasMore' => true),
    'nextPage beyond totalPages' => array('totalPages' => 2, 'nextPage' => 3),
    'contradictory hasMore' => array('totalPages' => 1, 'hasMore' => true),
    'zero nextPage with remaining totalPages' => array('totalPages' => 2, 'nextPage' => 0),
    'zero nextPage with hasMore' => array('nextPage' => 0, 'hasMore' => true),
    'nonsense hasMore' => array('hasMore' => 'nonsense'),
    'conflicting top-level and nested hasMore' => array('hasMore' => false, 'paging' => array('hasMore' => true)),
    'conflicting normalized hasMore strings' => array('hasMore' => 'false', 'paging' => array('hasMore' => 'true')),
) as $label => $paging) {
    import_fixture(array(import_http_response(array_merge(array('items' => array(array('confirmationCode' => 'SYNTHETIC-PAGING'))), $paging)), import_http_response(array('items' => array(), 'totalPages' => 0))));
    $result = bokun_fetch_bookings('api_1');
    verify_import_case(import_error_result($result) && 1 === count($import_test['requests']), $label . ' is rejected without skipping or guessing pages');
}
import_fixture(array(import_http_response(array('items' => array(array('confirmationCode' => 'SYNTHETIC-BOOLEAN')), 'hasMore' => 'false'))));
$boolean_result = bokun_fetch_bookings('api_1');
verify_import_case(is_array($boolean_result) && 1 === count($boolean_result) && 1 === count($import_test['requests']), 'hasMore string false is normalized as the final page instead of truthy continuation');
import_fixture(array_fill(0, 1001, import_http_response(array('items' => array(array('confirmationCode' => 'SYNTHETIC-BOUNDED')), 'hasMore' => true))));
$bounded_result = bokun_fetch_bookings('api_1');
verify_import_case(import_error_result($bounded_result) && is_string($bounded_result) && str_contains($bounded_result, 'page limit') && 1000 === count($import_test['requests']), 'a nonterminating paginated feed fails at page 1000 without returning a partial import');

import_fixture(array(import_http_response(array('items' => array(), 'totalPages' => 0))));
$empty_result = bokun_fetch_bookings('api_1');
$today = new DateTime('today', new DateTimeZone('GMT'));
verify_import_case('No bookings available to process.' === $empty_result, 'a valid empty API result is distinguished from an API error');
verify_import_case((clone $today)->modify('+1 month')->format('Y-m-d\TH:i:s\Z') === $import_test['requests'][0]['payload']['startDateRange']['to'], 'default import lookahead remains one calendar month');
$lookahead = static function () { return 120; };
add_filter('bokun_booking_start_date_lookahead_days', $lookahead);
import_fixture(array(import_http_response(array('items' => array(), 'totalPages' => 0))));
bokun_fetch_bookings('api_1');
verify_import_case((clone $today)->modify('+120 days')->format('Y-m-d\TH:i:s\Z') === $import_test['requests'][0]['payload']['startDateRange']['to'], 'a filtered forward window reaches the requested later travel dates');
remove_filter('bokun_booking_start_date_lookahead_days', $lookahead);
$excessive_lookahead = static function () { return 999999; };
add_filter('bokun_booking_start_date_lookahead_days', $excessive_lookahead);
import_fixture(array(import_http_response(array('items' => array(), 'totalPages' => 0))));
bokun_fetch_bookings('api_1');
verify_import_case((clone $today)->modify('+3650 days')->format('Y-m-d\TH:i:s\Z') === $import_test['requests'][0]['payload']['startDateRange']['to'], 'the filtered lookahead is bounded to prevent an excessive import');
remove_filter('bokun_booking_start_date_lookahead_days', $excessive_lookahead);

rest_get_server();
foreach (array('guest' => 0, 'subscriber' => $subscriber_id) as $label => $user_id) {
    wp_set_current_user($user_id);
    $snapshot = import_snapshot();
    import_fixture(array());
    $response = rest_do_request(new WP_REST_Request('POST', '/bokun/v1/import-bookings'));
    verify_import_case(in_array($response->get_status(), array(401, 403), true) && !$import_test['requests'], $label . ' cannot invoke the REST import');
    $direct = bokun_import_bookings();
    verify_import_case(is_wp_error($direct) && 'import_forbidden' === $direct->get_error_code(), $label . ' cannot bypass REST permission through the import callback');
    foreach (array('manual import' => array($bokun_settings, 'bokun_bookings_manager_page'), 'import progress' => array($bokun_settings, 'bokun_get_import_progress'), 'booking status' => 'update_booking_status', 'team members' => 'bokun_handle_add_team_member', 'product metadata' => 'bokun_update_partner_page_id') as $operation => $callback) {
        $result = import_ajax($callback, array('security' => 'intentionally-invalid', 'booking_id' => 'SYNTHETIC-NO-BOOKING', 'checked' => '1', 'type' => 'not-available', 'team_member_name' => 'Unauthorized Fixture'));
        verify_import_case(false === ($result['data']['success'] ?? null) && 403 === $result['status'], $label . ' is denied ' . $operation . ' before nonce or mutation work');
    }
    verify_import_case($snapshot === import_snapshot() && !$import_test['requests'], $label . ' denied operations leave booking data and import progress unchanged');
}

foreach (array('Editor' => $editor_id, 'Administrator' => $admin->ID) as $label => $user_id) {
    wp_set_current_user($user_id);
    verify_import_case(bokun_can_send_booking_message(), $label . ' retains the trusted staff capability');
    import_fixture(array(import_http_response(array('items' => array(), 'totalPages' => 0))));
    $response = rest_do_request(new WP_REST_Request('POST', '/bokun/v1/import-bookings'));
    verify_import_case(1 === count($import_test['requests']) && !in_array($response->get_status(), array(401, 403), true), $label . ' may reach the mocked API through the REST import');
    verify_import_case(200 === $response->get_status() && 0 === ($response->get_data()['summary']['total'] ?? null), $label . ' receives a successful no-data REST import rather than a server error');
    import_fixture(array(import_http_response(array('items' => array(), 'totalPages' => 0))));
    $nonce = wp_create_nonce('bokun_api_auth_nonce');
    $result = import_ajax(array($bokun_settings, 'bokun_bookings_manager_page'), array('security' => $nonce, 'mode' => 'api_1'));
    verify_import_case(true === ($result['data']['success'] ?? null) && 1 === count($import_test['requests']), $label . ' may run the manual import with a valid nonce');
    $result = import_ajax(array($bokun_settings, 'bokun_get_import_progress'), array('security' => $nonce, 'mode' => 'api_1'));
    verify_import_case(true === ($result['data']['success'] ?? null), $label . ' may read import progress with a valid nonce');
}

wp_set_current_user($admin->ID);
foreach (array('busy' => '0', 'unavailable' => null) as $label => $lock_result) {
    $import_test['lock'] = $lock_result;
    import_fixture(array());
    $result = bokun_import_bookings();
    verify_import_case(is_wp_error($result) && !$import_test['requests'], 'REST import fails closed when the import lock is ' . $label);
    $result = import_ajax(array($bokun_settings, 'bokun_bookings_manager_page'), array('security' => wp_create_nonce('bokun_api_auth_nonce'), 'mode' => 'api_1'));
    verify_import_case(false === ($result['data']['success'] ?? null) && 409 === $result['status'] && !$import_test['requests'], 'manual import fails closed when the import lock is ' . $label);
    $result = bokun_run_daily_import();
    verify_import_case(is_wp_error($result) && !$import_test['requests'], 'daily import fails closed when the import lock is ' . $label);
    update_option(BOKUN_WEBHOOK_ENABLED_OPTION, 1, false);
    update_option(BOKUN_WEBHOOK_SECRET_OPTION, str_repeat('S', 48), false);
    update_option(BOKUN_WEBHOOK_PENDING_OPTION, 'synthetic-pending-' . $label, false);
    delete_option(BOKUN_WEBHOOK_LAST_RUN_OPTION);
    delete_option(BOKUN_WEBHOOK_RESULT_OPTION);
    $result = bokun_webhook_run_sync();
    verify_import_case(is_wp_error($result) && !$import_test['requests'] && get_option(BOKUN_WEBHOOK_PENDING_OPTION) === 'synthetic-pending-' . $label, 'webhook import retains pending work when the import lock is ' . $label);
}
$import_test['lock'] = '1';
$before_releases = $import_test['lock_releases'];
import_fixture(array(new WP_Error('synthetic_failure', 'Synthetic failure')));
$result = bokun_run_daily_import();
verify_import_case(is_wp_error($result) && 'import_failed' === $result->get_error_code() && $import_test['lock_releases'] > $before_releases, 'daily import reports an API failure and releases the shared import lock');
import_fixture(array(import_http_response(array('items' => array(), 'totalPages' => 0))));
verify_import_case(true === bokun_run_daily_import(), 'daily import confirms a successful empty sync');
verify_import_case('scheduled' === bokun_get_import_last_runs()['api_1']['last_run_trigger'], 'daily import records the scheduled trigger');
verify_import_case(!has_action('wp_ajax_nopriv_bokun_save_api_credentials'), 'anonymous API-credential mutation action remains unregistered');

register_post_type('bokun_booking', array('public' => true));
foreach (array('booking_status', 'product_tags', 'alarm_status', 'team_member') as $taxonomy) {
    register_taxonomy($taxonomy, 'bokun_booking');
}
$unrelated = wp_insert_post(array('post_type' => 'bokun_booking', 'post_title' => 'UNRELATED-PAST', 'post_status' => 'publish', 'post_date' => '2025-01-01 12:00:00'));
update_post_meta($unrelated, '_confirmation_code', 'UNRELATED-PAST');
$booking = array('id' => 123, 'confirmationCode' => 'TEST-123', 'creationDate' => '2026-10-25T12:00:00Z', 'externalBookingReference' => 'API-AUTHORITATIVE', 'customer' => array('firstName' => 'Synthetic', 'lastName' => 'Webhook'), 'productBookings' => array(array('id' => 456, 'confirmationCode' => 'TEST-T456', 'parentBookingId' => 123, 'startDate' => 1793442600000, 'startDateTime' => 1793442600000, 'status' => 'CONFIRMED', 'product' => array('id' => 0, 'title' => 'Synthetic webhook tour'))));
import_fixture(array(import_http_response(array('bookingId' => 123, 'confirmationCode' => 'TEST-123')), import_http_response(array('items' => array($booking)))));
$result = bokun_import_webhook_booking('123', microtime(true) + 40);
verify_import_case(true === $result && 2 === count($import_test['requests']), 'one webhook uses a bounded identity lookup and exact confirmation-code search');
verify_import_case(array('confirmationCode' => 'TEST-123', 'page' => 1, 'pageSize' => 10, 'itemsPerPage' => 10) === $import_test['requests'][1]['payload'], 'the targeted search has no travel-date restriction or full-history pagination');
verify_import_case(0 === $import_test['requests'][0]['arguments']['redirection'] && $import_test['requests'][0]['arguments']['timeout'] <= 15, 'targeted API requests bound time and never forward credentials through redirects');
$posts = get_posts(array('post_type' => 'bokun_booking', 'post_status' => 'any', 'meta_key' => '_confirmation_code', 'meta_value' => 'TEST-123', 'fields' => 'ids'));
verify_import_case(1 === count($posts) && 'API-AUTHORITATIVE' === get_post_meta($posts[0], '_external_booking_reference', true), 'the real importer stores only the authoritative API booking');
verify_import_case('publish' === get_post_status($unrelated), 'a one-booking webhook refresh leaves unrelated past bookings published');
verify_import_case('webhook' === bokun_get_import_last_runs()['api_1']['last_success_trigger'], 'completed targeted refreshes record the webhook trigger on the dashboard');
$booking['externalBookingReference'] = 'API-UPDATED';
$booking['productBookings'][0]['status'] = 'CANCELLED';
bokun_assign_tag_to_post($posts[0], 'Refunded by Partner', 'booking_status');
import_fixture(array(import_http_response(array('items' => array($booking)))));
verify_import_case(true === bokun_import_webhook_booking('TEST-123', microtime(true) + 40) && 'API-UPDATED' === get_post_meta($posts[0], '_external_booking_reference', true) && 'CANCELLED' === get_post_meta($posts[0], '_booking_status_origin', true), 'updates and cancellations refresh the existing booking rather than creating duplicates');
verify_import_case(has_term('CANCELLED', 'booking_status', $posts[0]) && !has_term('CONFIRMED', 'booking_status', $posts[0]) && has_term('Refunded by Partner', 'booking_status', $posts[0]), 'a cancellation replaces the stale API status and preserves operator workflow labels');
$booking['productBookings'][0]['status'] = 'CONFIRMED';
import_fixture(array(import_http_response(array('items' => array($booking)))));
verify_import_case(true === bokun_import_webhook_booking('TEST-123', microtime(true) + 40) && has_term('CONFIRMED', 'booking_status', $posts[0]) && !has_term('CANCELLED', 'booking_status', $posts[0]), 'an authoritative reinstatement removes the old cancellation label');
update_post_meta($posts[0], '_user_channel_refunded', 1);
import_fixture(array(import_http_response(array('items' => array($booking)))));
verify_import_case(true === bokun_import_webhook_booking('TEST-123', microtime(true) + 40) && has_term('Refunded', 'booking_status', $posts[0]) && !has_term('CONFIRMED', 'booking_status', $posts[0]) && 'REFUNDED' === get_post_meta($posts[0], '_booking_effective_status', true), 'a manual channel refund still overrides an API confirmation');
delete_post_meta($posts[0], '_user_channel_refunded');
import_fixture(array(import_http_response(array('bookingId' => 999, 'confirmationCode' => 'OTHER-999'))));
verify_import_case(is_wp_error(bokun_import_webhook_booking('123', microtime(true) + 40)) && 1 === count($import_test['requests']), 'a mismatched booking identity cannot reach persistence');
import_fixture(array(import_http_response(array('items' => array($booking)), 500)));
verify_import_case(is_wp_error(bokun_import_webhook_booking('TEST-123', microtime(true) + 40)), 'a targeted API error is retained for retry');
import_fixture(array());
verify_import_case(is_wp_error(bokun_import_webhook_booking('123', microtime(true) - 1)) && !$import_test['requests'], 'an exhausted worker budget never starts an API request');
import_fixture(array(import_http_response(array(), 404)));
verify_import_case(is_wp_error(bokun_import_webhook_booking('123', microtime(true) + 40)), 'an invisible booking never acknowledges successful synchronization');
$booking['id'] = 124;
$booking['confirmationCode'] = 'TEST-124';
import_fixture(array(import_http_response(array(), 403), import_http_response(array('items' => array($booking)))));
verify_import_case(true === bokun_import_webhook_booking('124', microtime(true) + 40) && '124' === $import_test['requests'][1]['payload']['textFilter'], 'search-only credentials can resolve an exact numeric ID when the details endpoint is forbidden');
$booking['id'] = 125;
$booking['confirmationCode'] = 'TEST-125';
import_fixture(array(import_http_response(array('items' => array($booking)))));
verify_import_case(true === bokun_import_webhook_booking('125', microtime(true) + 40, 'TEST-125') && 1 === count($import_test['requests']) && 'TEST-125' === $import_test['requests'][0]['payload']['confirmationCode'], 'a notification confirmation-code hint avoids the restricted details endpoint and still verifies the numeric ID');
$booking['id'] = 999;
import_fixture(array(import_http_response(array('items' => array($booking))), import_http_response(array('items' => array($booking)))));
verify_import_case(is_wp_error(bokun_import_webhook_booking('126', microtime(true) + 40, 'TEST-125')), 'a code hint cannot import another booking ID even when its code matches');


// Financial snapshot regression: these are synthetic data only. Check the
// actual persisted booking and status update path, not just a formatting helper.
$money_booking = $booking;
$money_booking['id'] = 801;
$money_booking['confirmationCode'] = 'TEST-MONEY-801';
$money_booking['externalBookingReference'] = 'TEST-MONEY-OTA';
$money_booking['channel'] = array('title' => 'Viator.com');
$money_booking['seller'] = array('title' => 'Viator.com');
$money_booking['productBookings'][0]['id'] = 802;
$money_booking['productBookings'][0]['parentBookingId'] = 801;
$money_booking['productBookings'][0]['channelId'] = 'OTA_VIATOR';
$money_booking['productBookings'][0]['seller'] = array('title' => 'Viator.com');
$money_booking['productBookings'][0]['status'] = 'CONFIRMED';
$money_booking['productBookings'][0]['totalPriceAmount'] = 0;
$money_booking['productBookings'][0]['customerInvoice'] = array('total' => 263.49, 'totalDue' => 263.49, 'currency' => 'EUR');
$money_booking['productBookings'][0]['resellerInvoice'] = array('total' => 263.49, 'totalCommission' => 79.05, 'totalDue' => 184.44, 'totalSansCommission' => '184.44', 'currency' => 'EUR');
$money_booking['productBookings'][0]['notes'] = array(array('type' => 'GENERAL', 'body' => 'Fixture details'), array('type' => 'FINANCE', 'body' => 'Viator amount: EUR 184.44'));
bokun_save_bookings_as_posts(array($money_booking), 'api_1', false);
$money_posts = get_posts(array('post_type' => 'bokun_booking', 'post_status' => 'any', 'meta_key' => '_confirmation_code', 'meta_value' => 'TEST-MONEY-801', 'fields' => 'ids'));
$money_post_id = (int) ($money_posts[0] ?? 0);
verify_import_case(1 === count($money_posts) && $money_post_id > 0, 'money fixture imports as one booking');
verify_import_case('184.44' === get_post_meta($money_post_id, 'productBookings_0_resellerInvoice_totalDue', true) &&
    '263.49' === get_post_meta($money_post_id, 'productBookings_0_resellerInvoice_total', true) &&
    '79.05' === get_post_meta($money_post_id, 'productBookings_0_resellerInvoice_totalCommission', true) &&
    '263.49' === get_post_meta($money_post_id, 'productBookings_0_customerInvoice_totalDue', true),
    'invoice money retains cents while retaining distinct gross and commission');
verify_import_case('Viator amount: EUR 184.44 (Bókun invoice)' === bokun_get_viator_amount_display($money_post_id), 'confirmed booking uses current net invoice due rather than product total or gross');
$snapshot = get_post_meta($money_post_id, '_bokun_current_viator_invoice', true);
verify_import_case(is_array($snapshot) && '184.44' === ($snapshot['amount'] ?? null) && 'EUR' === ($snapshot['currency'] ?? null) &&
    'productBookings_0_resellerInvoice_totalDue' === ($snapshot['source'] ?? null) && ($snapshot['synced_at'] ?? 0) > 0, 'amount, source, currency and sync time are stored together');

// Full cancellation with stale original note and customer invoice.
$money_booking['productBookings'][0]['status'] = 'CANCELLED';
$money_booking['productBookings'][0]['resellerInvoice']['totalDue'] = 0;
bokun_save_bookings_as_posts(array($money_booking), 'api_1', false);
verify_import_case('Viator amount: EUR 0.00 (Bókun invoice)' === bokun_get_viator_amount_display($money_post_id) &&
    'Viator amount: EUR 184.44' === get_post_meta($money_post_id, 'productBookings_0_notes_1_body', true) &&
    '263.49' === get_post_meta($money_post_id, 'productBookings_0_customerInvoice_totalDue', true), 'full cancellation uses source zero without changing historical note or customer invoice');

// Nonzero fee is not silently zeroed by the cancellation flag.
$money_booking['productBookings'][0]['resellerInvoice']['totalDue'] = '12.35';
bokun_save_bookings_as_posts(array($money_booking), 'api_1', false);
verify_import_case('Viator amount: EUR 12.35 (Bókun invoice)' === bokun_get_viator_amount_display($money_post_id), 'cancellation fee stays nonzero');
$money_booking['productBookings'][0]['resellerInvoice']['currency'] = '';
bokun_save_bookings_as_posts(array($money_booking), 'api_1', false);
verify_import_case(!metadata_exists('post', $money_post_id, '_bokun_current_viator_invoice') &&
    'Viator original amount: EUR 184.44 (current invoice unavailable)' === bokun_get_viator_amount_display($money_post_id), 'missing currency invalidates current snapshot, rather than showing stale current or false zero');
unset($money_booking['productBookings'][0]['resellerInvoice']);
bokun_save_bookings_as_posts(array($money_booking), 'api_1', false);
verify_import_case(!metadata_exists('post', $money_post_id, '_bokun_current_viator_invoice') &&
    'Viator original amount: EUR 184.44 (current invoice unavailable)' === bokun_get_viator_amount_display($money_post_id), 'omitted invoice stays unknown despite legacy numeric meta remaining');
$money_booking['productBookings'][0]['resellerInvoice'] = array('totalDue' => 'invalid', 'currency' => 'EUR');
bokun_save_bookings_as_posts(array($money_booking), 'api_1', false);
verify_import_case(!metadata_exists('post', $money_post_id, '_bokun_current_viator_invoice'), 'malformed monetary data is never a verified zero');

// Another account, with no finance note and a valid seller invoice.
$money_booking['id'] = 803;
$money_booking['confirmationCode'] = 'TEST-MONEY-803';
$money_booking['productBookings'][0]['id'] = 804;
$money_booking['productBookings'][0]['parentBookingId'] = 803;
$money_booking['productBookings'][0]['status'] = 'CONFIRMED';
$money_booking['productBookings'][0]['resellerInvoice'] = array('total' => 206.46, 'totalDue' => 206.46, 'currency' => 'EUR');
$money_booking['productBookings'][0]['notes'] = array();
bokun_save_bookings_as_posts(array($money_booking), 'api_2', false);
$no_note_posts = get_posts(array('post_type' => 'bokun_booking', 'post_status' => 'any', 'meta_key' => '_confirmation_code', 'meta_value' => 'TEST-MONEY-803', 'fields' => 'ids'));
$no_note_id = (int) ($no_note_posts[0] ?? 0);
verify_import_case(1 === count($no_note_posts) && 'Viator amount: EUR 206.46 (Bókun invoice)' === bokun_get_viator_amount_display($no_note_id), 'other account uses current invoice even without any Viator finance note');
$money_booking['productBookings'][] = $money_booking['productBookings'][0];
bokun_save_bookings_as_posts(array($money_booking), 'api_2', false);
verify_import_case('Viator amount: unavailable (current invoice not synced)' === bokun_get_viator_amount_display($no_note_id), 'a multi-product booking cannot imply the first line is the full amount');

// Do not display a Viator amount for a non-Viator booking.
$direct_booking = $money_booking;
$direct_booking['id'] = 805;
$direct_booking['confirmationCode'] = 'TEST-MONEY-DIRECT';
$direct_booking['channel'] = array('title' => 'Direct');
$direct_booking['seller'] = array('title' => 'Direct');
$direct_booking['productBookings'] = array($money_booking['productBookings'][0]);
$direct_booking['productBookings'][0]['id'] = 806;
$direct_booking['productBookings'][0]['parentBookingId'] = 805;
$direct_booking['productBookings'][0]['channelId'] = 'DIRECT';
$direct_booking['productBookings'][0]['seller'] = array('title' => 'Direct');
unset($direct_booking['productBookings'][0]['resellerInvoice']);
bokun_save_bookings_as_posts(array($direct_booking), 'api_2', false);
$direct_posts = get_posts(array('post_type' => 'bokun_booking', 'post_status' => 'any', 'meta_key' => '_confirmation_code', 'meta_value' => 'TEST-MONEY-DIRECT', 'fields' => 'ids'));
verify_import_case(1 === count($direct_posts) && '' === bokun_get_viator_amount_display((int) $direct_posts[0]), 'non-Viator direct booking does not display a false Viator amount');
verify_import_case(null === bokun_invoice_decimal(null) && null === bokun_invoice_decimal(INF) && null === bokun_invoice_decimal('NaN') && '0' === bokun_invoice_decimal(0), 'decimal parser distinguishes actual zero from invalid amounts');

foreach ($import_test['checks'] as $label) {
    echo (in_array($label, $import_test['failures'], true) ? 'FAIL ' : 'PASS ') . $label . "\n";
}
echo 'Completed ' . count($import_test['checks']) . ' isolated WordPress import checks; failures: ' . count($import_test['failures']) . ".\n";
exit($import_test['failures'] ? 1 : 0);
