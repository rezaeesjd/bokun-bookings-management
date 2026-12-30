<?php
// Earlier messages in the dashboard's "Message client" composer.
if ('cli' !== PHP_SAPI) {
    exit;
}
define('DOING_AJAX', true);
require __DIR__ . '/bootstrap.php';

$checks = 0;
function verify_history($condition, $label) {
    global $checks;
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    $checks++;
    echo 'PASS ' . $label . "\n";
}

class Message_History_Ajax_End extends RuntimeException {}
add_filter('wp_die_ajax_handler', static function () {
    return static function () { throw new Message_History_Ajax_End(); };
});
add_filter('pre_wp_mail', '__return_true');

function history_ajax($callback, $parameters) {
    $_POST = $parameters;
    $_REQUEST = $parameters;
    ob_start();
    try {
        $callback();
    } catch (Message_History_Ajax_End $end) {
    } finally {
        $output = ob_get_clean();
    }
    return json_decode($output, true);
}

function history_message($reference, $id, $kind, $body, $sent_at, $trusted = true) {
    return array(
        'reference' => $reference, 'thread_id' => 'thread-' . $reference, 'subject' => 'Viator booking BR-' . $reference,
        'sent_at' => $sent_at, 'rfc_id' => '<' . $id . '@test>', 'provider_id' => $id, 'kind' => $kind, 'trusted' => $trusted,
        'body' => $body, 'reply_to' => '', 'references' => '', 'attachments' => array(), 'email_context' => array(), 'review_reason' => '',
    );
}

$admin = get_user_by('login', 'messages_admin');
wp_set_current_user($admin->ID);
update_option('bokun_api_credentials', array(array('api_key' => 'test-florence', 'secret_key' => 'synthetic'), array('api_key' => 'test-via', 'secret_key' => 'synthetic')));
update_option('bokun_messages_settings', array('florence-adventures_context' => 'api_1', 'via-florence_context' => 'api_2', 'model' => 'gpt-4.1-mini', 'auto_draft' => 0));

$reference = (string) random_int(9300000000, 9399999999);
$code = 'HIST-' . $reference;
$post_id = wp_insert_post(array('post_type' => 'bokun_booking', 'post_status' => 'publish', 'post_title' => 'Synthetic history booking'));
update_post_meta($post_id, '_confirmation_code', $code);
update_post_meta($post_id, '_email', 'guest@example.test');
update_post_meta($post_id, '_external_booking_reference', 'BR-' . $reference);
update_post_meta($post_id, '_bokun_import_context', 'api_1');
$plain_id = wp_insert_post(array('post_type' => 'bokun_booking', 'post_status' => 'publish', 'post_title' => 'Booking with no messages'));

verify_history(array() === bokun_booking_message_history($post_id), 'a booking with no messages has an empty history');

// Inbox: one client email and one inbox reply for this business, one client
// email with the same reference in another business.
BOKUN_Messages::ingest('florence-adventures', history_message($reference, 'c1', 'customer', "Where do we meet?\n<b>bold</b>", gmdate('Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS)));
BOKUN_Messages::ingest('florence-adventures', history_message($reference, 'o1', 'outgoing', 'Meet at the fountain.', gmdate('Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS)));
BOKUN_Messages::ingest('via-florence', history_message($reference, 'x1', 'customer', 'Other business message', gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)));

// An older dashboard send logged before message text was saved.
global $wpdb;
$wpdb->insert($wpdb->prefix . 'bokun_booking_history', array(
    'post_id' => $post_id, 'booking_id' => $code, 'action_type' => 'message-sent', 'is_checked' => 1,
    'user_name' => 'Earlier Operator', 'actor_source' => 'wp_user', 'created_at' => wp_date('Y-m-d H:i:s', time() - 4 * DAY_IN_SECONDS),
));

$history = bokun_booking_message_history($post_id);
verify_history(3 === count($history), 'history merges inbox messages and the older logged send');
verify_history(array('outgoing', 'customer', 'dashboard') === array_column($history, 'kind'), 'history is ordered newest first');
verify_history(!in_array('Other business message', array_column($history, 'body'), true), 'a message for the same reference in another business is excluded');
verify_history("Where do we meet?\n<b>bold</b>" === $history[1]['body'], 'client text is returned unchanged for text-only rendering');
verify_history('' === $history[2]['body'] && '' !== $history[2]['note'] && 'Earlier Operator' === $history[2]['by'], 'an older send shows its sender and a note that its text was not saved');
verify_history('' !== $history[0]['date'], 'each entry has a display date');

$counts = bokun_booking_message_counts(array($post_id, $plain_id));
verify_history(3 === $counts[$post_id] && 0 === $counts[$plain_id], 'grid badge matches the history count and ignores other businesses');

// Sending from the composer saves the text and returns the refreshed history.
$nonce = wp_create_nonce('bokun_send_message_nonce');
$sent = history_ajax('bokun_send_booking_message', array('security' => $nonce, 'booking_id' => $code, 'message_type' => 'custom', 'subject' => 'Pickup time', 'message' => 'Your pickup is at 9:00.'));
verify_history(!empty($sent['success']) && 4 === count($sent['data']['history']), 'a successful send returns the updated history');
verify_history('dashboard' === $sent['data']['history'][0]['kind'] && 'Your pickup is at 9:00.' === $sent['data']['history'][0]['body'] && 'Pickup time' === $sent['data']['history'][0]['subject'], 'the new message is first, with its subject and text');
verify_history(1 === count(get_post_meta($post_id, BOKUN_SENT_MESSAGE_META)), 'the sent text is stored on the booking');
verify_history(4 === count(bokun_booking_message_history($post_id)), 'the logged send for a saved message is not listed twice');

// The same text also arriving from the mailbox Sent folder is listed once.
BOKUN_Messages::ingest('florence-adventures', history_message($reference, 'o2', 'outgoing', "Your pickup is at  9:00.\n", gmdate('Y-m-d H:i:s')));
verify_history(4 === count(bokun_booking_message_history($post_id)), 'a dashboard send echoed by the mailbox is not listed twice');

// Endpoint access.
$response = history_ajax('bokun_booking_message_history_ajax', array('security' => $nonce, 'booking_id' => $code));
verify_history(!empty($response['success']) && 4 === count($response['data']['history']), 'the history endpoint returns the booking history');
$response = history_ajax('bokun_booking_message_history_ajax', array('security' => 'invalid', 'booking_id' => $code));
verify_history(empty($response['success']) && empty($response['data']['history']), 'the history endpoint rejects an invalid nonce');
$response = history_ajax('bokun_booking_message_history_ajax', array('security' => $nonce, 'booking_id' => 'NOT-A-BOOKING'));
verify_history(empty($response['success']), 'an unknown booking returns no history');
$subscriber = wp_insert_user(array('user_login' => 'history_subscriber_' . $reference, 'user_pass' => wp_generate_password(24), 'role' => 'subscriber', 'user_email' => 'history-' . $reference . '@example.test'));
wp_set_current_user($subscriber);
$response = history_ajax('bokun_booking_message_history_ajax', array('security' => wp_create_nonce('bokun_send_message_nonce'), 'booking_id' => $code));
verify_history(empty($response['success']) && empty($response['data']['history']), 'a non-staff user cannot read the history');
wp_set_current_user(0);
$response = history_ajax('bokun_booking_message_history_ajax', array('security' => wp_create_nonce('bokun_send_message_nonce'), 'booking_id' => $code));
verify_history(empty($response['success']) && empty($response['data']['history']), 'a guest cannot read the history');

echo "Completed $checks message history checks.\n";
