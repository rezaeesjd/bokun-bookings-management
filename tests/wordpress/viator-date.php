<?php
// Flag bookings whose newest Viator email gives another travel date than Bókun.
if ('cli' !== PHP_SAPI) {
    exit;
}
require __DIR__ . '/bootstrap.php';

$checks = 0;
function verify_viator_date($condition, $label) {
    global $checks;
    if (!$condition) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    $checks++;
    echo 'PASS ' . $label . "\n";
}

// Date lines in the formats Viator uses.
verify_viator_date('2027-01-02' === bokun_viator_email_travel_date("Booking Reference: 1\nTravel Date: 2 January 2027\nMobile"), 'customer care "2 January 2027"');
verify_viator_date('2027-06-22' === bokun_viator_email_travel_date('| Travel Date: Tue, Jun 22, 2027 |'), 'booking notice "Tue, Jun 22, 2027"');
verify_viator_date('2027-01-01' === bokun_viator_email_travel_date('| Travel Date: Fri, Jan 01, 2027 |'), 'booking notice with a zero-padded day');
verify_viator_date('2027-01-01' === bokun_viator_email_travel_date('Travel date/Pax: Fri Jan 1, 2027 - 2 Adults, 1 Child'), 'relayed guest message "Travel date/Pax"');
verify_viator_date('' === bokun_viator_email_travel_date('Please move us to January 2nd'), 'free text without a Travel Date line gives no date');
verify_viator_date('' === bokun_viator_email_travel_date('Travel Date: soon'), 'an unreadable date gives no date');

function viator_message($reference, $id, $kind, $body, $sent_at, $context = array(), $trusted = true) {
    return array(
        'reference' => $reference, 'thread_id' => 'thread-' . $id, 'subject' => 'Viator booking BR-' . $reference,
        'sent_at' => $sent_at, 'rfc_id' => '<' . $id . '@test>', 'provider_id' => $id, 'kind' => $kind, 'trusted' => $trusted,
        'body' => $body, 'reply_to' => '', 'references' => '', 'attachments' => array(), 'email_context' => $context, 'review_reason' => '',
    );
}

update_option('bokun_api_credentials', array(array('api_key' => 'test-florence', 'secret_key' => 'synthetic'), array('api_key' => 'test-via', 'secret_key' => 'synthetic')));
update_option('bokun_messages_settings', array('florence-adventures_context' => 'api_1', 'via-florence_context' => 'api_2', 'model' => 'gpt-4.1-mini', 'auto_draft' => 0));

function viator_booking($reference, $local_start) {
    $start = new DateTimeImmutable($local_start, wp_timezone());
    $post_id = wp_insert_post(array(
        'post_type' => 'bokun_booking', 'post_status' => 'publish', 'post_title' => 'Synthetic ' . $reference,
        'post_date' => $start->format('Y-m-d H:i:s'), 'post_date_gmt' => $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
    ));
    update_post_meta($post_id, '_external_booking_reference', 'BR-' . $reference);
    update_post_meta($post_id, '_bokun_import_context', 'api_1');
    return $post_id;
}

$base = random_int(9400000000, 9499999000);
$amended = viator_booking((string) $base, '2027-01-01 08:00');
$matching = viator_booking((string) ($base + 1), '2027-06-22 08:00');
$untrusted = viator_booking((string) ($base + 2), '2027-03-10 08:00');
$other_business = viator_booking((string) ($base + 3), '2027-04-10 08:00');
$silent = viator_booking((string) ($base + 4), '2027-05-10 08:00');

// Booking 1: a guest message still on Jan 1, then customer care confirms Jan 2.
BOKUN_Messages::ingest('florence-adventures', viator_message((string) $base, 'a1', 'customer', 'Please move us to January 2nd', '2026-12-28 12:38:53', array('Travel date/Pax' => 'Fri Jan 1, 2027 - 2 Adults, 1 Child')));
BOKUN_Messages::ingest('florence-adventures', viator_message((string) $base, 'a2', 'support', "Dear Reservations,\nBooking Reference: $base\nTravel Date: 2 January 2027", '2026-12-28 15:55:42'));
// Booking 2: Viator agrees with Bókun.
BOKUN_Messages::ingest('florence-adventures', viator_message((string) ($base + 1), 'b1', 'support', '| Travel Date: Tue, Jun 22, 2027 |', '2026-12-19 21:29:32'));
// Booking 3: a different date, but from an unverified sender.
BOKUN_Messages::ingest('florence-adventures', viator_message((string) ($base + 2), 'c1', 'support', 'Travel Date: 11 March 2027', '2026-12-20 10:00:00', array(), false));
// Booking 4: a different date in another business's mailbox.
BOKUN_Messages::ingest('via-florence', viator_message((string) ($base + 3), 'd1', 'support', 'Travel Date: 11 April 2027', '2026-12-20 10:00:00'));

$found = bokun_booking_viator_date_mismatches(array($amended, $matching, $untrusted, $other_business, $silent));
verify_viator_date(isset($found[$amended]) && '2027-01-02' === $found[$amended]['date'], 'the newest Viator email (Jan 2) is flagged against Bókun (Jan 1)');
verify_viator_date(!isset($found[$matching]), 'a booking where Viator and Bókun agree is not flagged');
verify_viator_date(!isset($found[$untrusted]), 'an unverified email never raises a flag');
verify_viator_date(!isset($found[$other_business]), 'an email in another business mailbox is ignored');
verify_viator_date(!isset($found[$silent]), 'a booking with no Viator email is not flagged');

// Once Bókun has the new date, the flag goes away.
$moved = new DateTimeImmutable('2027-01-02 08:00', wp_timezone());
wp_update_post(array('ID' => $amended, 'post_date' => $moved->format('Y-m-d H:i:s'), 'post_date_gmt' => $moved->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')));
clean_post_cache($amended);
verify_viator_date(array() === bokun_booking_viator_date_mismatches(array($amended)), 'the flag clears once the booking date matches Viator');

echo "Completed $checks Viator date checks.\n";
