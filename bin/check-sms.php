<?php
/**
 * Check the SMS notification layer without sending anything.
 *
 *   php bin/check-sms.php
 *
 * Three things are verified.
 *
 *   1. Numbers. Every Kenyan way of writing a mobile number has to reduce to
 *      the one form the gateway accepts, and anything that is not a mobile
 *      has to be refused rather than queued to fail.
 *   2. Wording. Each notification is composed for real-looking data and
 *      checked to be plain ASCII and to fit one 160-character segment. A
 *      curly quote or an em dash slipping into a template would quietly
 *      double the cost of every message carrying it, which is the sort of
 *      thing nobody notices until the bill arrives.
 *   3. The queue. Queue, claim, fail, back off, retry, give up, requeue —
 *      the state machine the cron worker depends on.
 *
 * Nothing is sent: the gateway is switched off for the duration, so the
 * composed messages are read straight off the queue. Rows written by this
 * script are deleted again at the end.
 *
 * Exits non-zero if anything is wrong, so it can gate a deploy.
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Controllers\Admin\SmsController;
use App\Core\Database;
use App\Core\Notify;
use App\Core\Sms;
use App\Core\SmsRunner;
use App\Models\Setting;
use App\Models\SmsMessage;

$failed = 0;
$queue  = new SmsMessage();

function heading(string $title): void
{
    echo PHP_EOL . '  ' . $title . PHP_EOL . '  ' . str_repeat('-', 66) . PHP_EOL;
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failed;
    $failed += $ok ? 0 : 1;
    printf('  %-34s %s' . PHP_EOL, $name, $ok ? 'ok' : 'FAIL  ' . $detail);
}

// =====================================================================
//  1. Numbers
// =====================================================================
heading('Numbers that must reduce to 254 7XX XXX XXX');

$good = [
    '0722123456'       => '254722123456',
    '0722 123 456'     => '254722123456',
    '+254722123456'    => '254722123456',
    '254722123456'     => '254722123456',
    '722123456'        => '254722123456',
    '+254 722 123 456' => '254722123456',
    '0722-123-456'     => '254722123456',
    '(0722) 123456'    => '254722123456',
    '0110123456'       => '254110123456',   // Safaricom 011X
    '0101234567'       => '254101234567',   // Airtel 010X
];

foreach ($good as $input => $expected) {
    try {
        $got = Sms::normalisePhone((string) $input);
        check((string) $input, $got === $expected, "gave {$got}");
    } catch (Throwable $e) {
        check((string) $input, false, 'threw: ' . $e->getMessage());
    }
}

heading('Numbers that must be refused');

$bad = [
    'empty'            => '',
    'landline'         => '020 1234567',
    'too short'        => '0722 123',
    'too long'         => '0722 123 456 789',
    'letters'          => 'call me',
    'wrong country'    => '+44 7700 900123',
    'leading 254 only' => '254',
];

foreach ($bad as $name => $input) {
    $refused = false;

    try {
        Sms::normalisePhone($input);
    } catch (Throwable) {
        $refused = true;
    }

    check($name, $refused, 'was accepted');
}

// =====================================================================
//  2. Length and alphabet
// =====================================================================
heading('Segment counting');

check('160 plain chars is 1 segment', Sms::segments(str_repeat('a', 160)) === 1);
check('161 plain chars is 2',         Sms::segments(str_repeat('a', 161)) === 2);
check('70 unicode chars is 1',        Sms::segments(str_repeat('é', 70)) === 1);
check('71 unicode chars is 2',        Sms::segments(str_repeat('é', 71)) === 2);
check('fit() caps at the maximum',    mb_strlen(Sms::fit(str_repeat('a', 2000))) === Sms::MAX_LENGTH);
check('fit() leaves short text',      Sms::fit('Hello there') === 'Hello there');

// =====================================================================
//  3. The wording of every notification
// =====================================================================
//
// Switch the gateway on, with credentials that are never used because
// nothing is sent, so that Notify composes and queues.
//
// The settings and the rows written below are put back on the way out
// whatever happens, including an uncaught error part way through. That is
// not caution for its own sake: an earlier version of this script changed
// the settings and then failed on the very next line, leaving the gateway
// switched on with test numbers in it. A check that can misconfigure the
// thing it is checking is worse than no check at all.
$highWater = (int) (Database::instance()->value('SELECT COALESCE(MAX(`id`), 0) FROM `sms_messages`'));
$saved     = [];

// Every sms_* setting, rather than a hand-kept list: the setup-form checks
// below write through the real controller, and a list that falls behind what
// the form can write leaves test values in a live installation's settings.
foreach (Database::instance()->all(
    "SELECT `key_name` FROM `settings` WHERE `group_name` = 'sms'"
) as $row) {
    $saved[$row['key_name']] = (string) Setting::get($row['key_name'], '');
}

register_shutdown_function(static function () use ($saved, $highWater): void {
    foreach ($saved as $key => $value) {
        Setting::put($key, $value);
    }

    $removed = Database::instance()
        ->run('DELETE FROM `sms_messages` WHERE `id` > :since', ['since' => $highWater])
        ->rowCount();

    echo PHP_EOL . '  Removed ' . $removed . ' test row(s); settings restored.' . PHP_EOL . PHP_EOL;
});

Setting::put('sms_enabled', '1');
Setting::put('sms_base_url', 'https://sms.invalid');
Setting::put('sms_client_id', 'check');
Setting::put('sms_api_key', 'check');
Setting::put('sms_notify_numbers', "0733000001\n0744000002, 020 1234567");

heading('Who gets alerted');

$numbers = Notify::companyNumbers();

check('extra numbers are picked up', in_array('254733000001', $numbers, true) && in_array('254744000002', $numbers, true), implode(', ', $numbers));
check('the landline is dropped',      !in_array('2540201234567', $numbers, true), implode(', ', $numbers));
check('no number appears twice',      count($numbers) === count(array_unique($numbers)));

// Deliberately awkward customer data: a name with an accent, a subject full
// of the punctuation a word processor inserts, and a long place name.
$customer = ['name' => 'Jané Mwangi-Otieno', 'phone' => '0722123456'];

$events = [
    'quote requested' => static fn () => Notify::quoteRequested([
        'reference' => 'QR-261207-A3F9', 'customer_name' => $customer['name'],
        'phone' => $customer['phone'], 'location' => 'Karen, Nairobi',
    ], 3),

    'quote quoted' => static fn () => Notify::quoteStatus([
        'reference' => 'QR-261207-A3F9', 'customer_name' => $customer['name'],
        'phone' => $customer['phone'], 'status' => 'quoted',
    ]),

    'quote in review' => static fn () => Notify::quoteStatus([
        'reference' => 'QR-261207-A3F9', 'customer_name' => $customer['name'],
        'phone' => $customer['phone'], 'status' => 'in_review',
    ]),

    'quote won' => static fn () => Notify::quoteStatus([
        'reference' => 'QR-261207-A3F9', 'customer_name' => $customer['name'],
        'phone' => $customer['phone'], 'status' => 'won',
    ]),

    'contact received' => static fn () => Notify::contactReceived([
        'name' => $customer['name'], 'email' => 'jane@example.com', 'phone' => $customer['phone'],
        'subject' => 'Enquiry about a “Bates” saddle — second-hand, 17½ inch',
    ]),

    'repair requested' => static fn () => Notify::repairRequested([
        'reference' => 'REP-261207-B1C2', 'name' => $customer['name'],
        'phone' => $customer['phone'], 'item_type' => 'Saddle', 'urgency' => 'competition',
    ]),

    'repair ready' => static fn () => Notify::repairStatus([
        'reference' => 'REP-261207-B1C2', 'name' => $customer['name'],
        'phone' => $customer['phone'], 'item_type' => 'Stirrup leathers', 'status' => 'ready',
    ]),

    'repair in progress' => static fn () => Notify::repairStatus([
        'reference' => 'REP-261207-B1C2', 'name' => $customer['name'], 'phone' => $customer['phone'],
        'item_type' => 'Saddle', 'estimated_ready' => '2027-01-15', 'status' => 'in_progress',
    ]),

    'repair quoted' => static fn () => Notify::repairStatus([
        'reference' => 'REP-261207-B1C2', 'name' => $customer['name'],
        'phone' => $customer['phone'], 'item_type' => 'Bridle', 'status' => 'quoted',
    ]),

    'booking requested' => static fn () => Notify::bookingRequested([
        'reference' => 'FIT-261207-D4E5', 'name' => $customer['name'], 'phone' => $customer['phone'],
        'location' => 'Ngong Racecourse', 'at_yard' => 1, 'preferred_date' => '2027-01-20',
    ]),

    'booking confirmed' => static fn () => Notify::bookingStatus([
        'reference' => 'FIT-261207-D4E5', 'name' => $customer['name'], 'phone' => $customer['phone'],
        'location' => 'Ngong Racecourse', 'at_yard' => 1, 'status' => 'confirmed',
    ], '20 Jan 2027, 10:30'),

    'booking cancelled' => static fn () => Notify::bookingStatus([
        'reference' => 'FIT-261207-D4E5', 'name' => $customer['name'],
        'phone' => $customer['phone'], 'status' => 'cancelled',
    ]),

    'order placed' => static fn () => Notify::orderPlaced([
        'reference' => 'TR-O261207-F6A7', 'customer_name' => $customer['name'], 'phone' => $customer['phone'],
        'total' => 24500, 'delivery_method' => 'courier', 'payment_status' => 'unpaid',
    ]),

    'order dispatched' => static fn () => Notify::orderStatus([
        'reference' => 'TR-O261207-F6A7', 'customer_name' => $customer['name'], 'phone' => $customer['phone'],
        'delivery_method' => 'courier', 'status' => 'dispatched',
    ]),

    'order cancelled' => static fn () => Notify::orderStatus([
        'reference' => 'TR-O261207-F6A7', 'customer_name' => $customer['name'],
        'phone' => $customer['phone'], 'status' => 'cancelled',
    ]),

    'payment received, part' => static fn () => Notify::paymentReceived([
        'reference' => 'TR-O261207-F6A7', 'customer_name' => $customer['name'], 'phone' => $customer['phone'],
        'total' => 24500, 'amount_paid' => 10000,
    ], 10000),

    'payment received, full' => static fn () => Notify::paymentReceived([
        'reference' => 'TR-O261207-F6A7', 'customer_name' => $customer['name'], 'phone' => $customer['phone'],
        'total' => 24500, 'amount_paid' => 24500,
    ], 24500),
];

heading('Every notification composes, and queues to somebody');

foreach ($events as $name => $fire) {
    try {
        check($name, $fire() > 0, 'queued nothing');
    } catch (Throwable $e) {
        check($name, false, 'threw: ' . $e->getMessage());
    }
}

// Now read back everything those events wrote and judge the copy.
$written = Database::instance()->all(
    'SELECT * FROM `sms_messages` WHERE `id` > :since ORDER BY `id` ASC',
    ['since' => $highWater]
);

heading('The messages themselves');

check('something was queued', $written !== [], 'the queue is empty');

$tooLong = $nonAscii = $empty = 0;
$longest = ['', 0];

foreach ($written as $row) {
    $body = (string) $row['body'];

    if (trim($body) === '') {
        $empty++;
    }

    if (preg_match('/^[\x20-\x7E]*$/', $body) !== 1) {
        $nonAscii++;
        echo '    non-ASCII in ' . $row['event'] . ': ' . $body . PHP_EOL;
    }

    if (Sms::segments($body) > 1) {
        $tooLong++;
        echo '    ' . Sms::segments($body) . ' segments for ' . $row['event']
            . ' (' . mb_strlen($body) . ' chars): ' . $body . PHP_EOL;
    }

    if (mb_strlen($body) > $longest[1]) {
        $longest = [(string) $row['event'], mb_strlen($body)];
    }
}

check('none is empty',                 $empty === 0, $empty . ' empty');
check('all are plain ASCII',           $nonAscii === 0, $nonAscii . ' with unicode');
check('all fit one segment',           $tooLong === 0, $tooLong . ' over 160 characters');
check('customer name was transcribed', !str_contains(implode(' ', array_column($written, 'body')), 'Jané'));

printf('  %-34s %s (%d chars)' . PHP_EOL, 'longest message', $longest[0], $longest[1]);

$company = array_filter($written, static fn ($r) => $r['audience'] === 'company');
$client  = array_filter($written, static fn ($r) => $r['audience'] === 'client');

check('both audiences are served', $company !== [] && $client !== [],
    count($company) . ' to us, ' . count($client) . ' to customers');
check('company alerts went to each number',
    count(array_unique(array_column($company, 'recipient'))) === count(Notify::companyNumbers()));
check('every row carries an event', !in_array('', array_column($written, 'event'), true));

// A switch that is off must silence that event and nothing else.
heading('The switches');

Setting::put('sms_notify_us', '0');
$mark = (int) Database::instance()->value('SELECT COALESCE(MAX(`id`), 0) FROM `sms_messages`');
Notify::quoteRequested(['reference' => 'QR-OFF', 'customer_name' => 'Test', 'phone' => '0722123456'], 1);
$after = Database::instance()->all('SELECT `audience` FROM `sms_messages` WHERE `id` > :s', ['s' => $mark]);

check('company switch off silences us', !in_array('company', array_column($after, 'audience'), true));
check('the customer is still told',     in_array('client', array_column($after, 'audience'), true));
Setting::put('sms_notify_us', '1');

Setting::put('sms_notify_customers', '0');
$mark = (int) Database::instance()->value('SELECT COALESCE(MAX(`id`), 0) FROM `sms_messages`');
Notify::quoteRequested(['reference' => 'QR-OFF2', 'customer_name' => 'Test', 'phone' => '0722123456'], 1);
$after = Database::instance()->all('SELECT `audience` FROM `sms_messages` WHERE `id` > :s', ['s' => $mark]);

check('customer switch off silences them', !in_array('client', array_column($after, 'audience'), true));
check('we are still alerted',              in_array('company', array_column($after, 'audience'), true));
Setting::put('sms_notify_customers', '1');

// A customer who gave us a landline gets the email and nothing else.
$mark = (int) Database::instance()->value('SELECT COALESCE(MAX(`id`), 0) FROM `sms_messages`');
Notify::quoteStatus(['reference' => 'QR-LAND', 'customer_name' => 'Test', 'phone' => '020 1234567', 'status' => 'quoted']);
check('an unusable number queues nothing',
    (int) Database::instance()->value('SELECT COUNT(*) FROM `sms_messages` WHERE `id` > :s', ['s' => $mark]) === 0);

// =====================================================================
//  4. The queue's state machine
// =====================================================================
heading('Queue, fail, back off, retry, give up');

$id = $queue->queue([
    'recipient' => '254722123456',
    'body'      => 'State machine check.',
    'event'     => 'check.lifecycle',
    'audience'  => 'client',
    'reference' => 'CHECK-LIFECYCLE',
]);

check('a queued message is due now', in_array($id, array_column($queue->due(500), 'id'), true));

$queue->claim($id);
$row = $queue->find($id);
check('claiming counts the attempt', (int) $row['attempts'] === 1);
check('claiming records the lock',   $row['locked_at'] !== null);

// A failure that could succeed later goes back on the queue, but not at once.
$again = $queue->markFailed($id, 'Rate limit exceeded.', true, 1);
$row   = $queue->find($id);
check('a retryable failure requeues',  $again && $row['status'] === 'queued');
check('and is not due immediately',    strtotime((string) $row['due_at']) > time() + 30, (string) $row['due_at']);
check('the reason is kept',            str_contains((string) $row['last_error'], 'Rate limit'));
check('the lock is released',          $row['locked_at'] === null);
check('it is not in the due batch',    !in_array($id, array_column($queue->due(500), 'id'), true));

// A failure that never could succeed stops there.
$again = $queue->markFailed($id, 'Invalid phone number.', false, 2);
check('a permanent failure gives up',  !$again && $queue->find($id)['status'] === 'failed');

// And the last attempt gives up even if the error looked temporary.
$again = $queue->markFailed($id, 'Rate limit exceeded.', true, SmsMessage::MAX_ATTEMPTS);
check('the final attempt gives up',    !$again && $queue->find($id)['status'] === 'failed');

$queue->requeue($id);
$row = $queue->find($id);
check('requeue clears the attempts',   (int) $row['attempts'] === 0 && $row['status'] === 'queued');
check('and makes it due again',        in_array($id, array_column($queue->due(500), 'id'), true));

$queue->cancel($id);
check('cancelling takes it off',       $queue->find($id)['status'] === 'cancelled');
check('a cancelled message is not due', !in_array($id, array_column($queue->due(500), 'id'), true));

// The duplicate-send guard: a message a worker has claimed and not yet
// finished with must not be picked up by the next run, or a message the
// gateway already accepted would go out twice.
$queue->updateById($id, ['status' => 'queued', 'due_at' => date('Y-m-d H:i:s'), 'locked_at' => date('Y-m-d H:i:s')]);
check('a freshly claimed message waits', !in_array($id, array_column($queue->due(500), 'id'), true));
check('the count agrees with the batch', $queue->countDue() === count($queue->due(10000)));

// A worker that died mid-send must not leave a message locked for ever.
$queue->updateById($id, ['locked_at' => date('Y-m-d H:i:s', time() - 3600)]);
check('but a stale claim is picked up',  in_array($id, array_column($queue->due(500), 'id'), true));
check('a stale lock is released',        $queue->releaseStale() >= 1 && $queue->find($id)['locked_at'] === null);

$queue->markSent($id, ['id' => 'SHANFIX-TEST-1', 'units' => 1.0]);
$row = $queue->find($id);
check('marking sent records the id',   $row['provider_id'] === 'SHANFIX-TEST-1' && $row['status'] === 'sent');
check('and clears any error',          $row['last_error'] === null);

// =====================================================================
//  The setup form
// =====================================================================
//
// Driven through the controller's own save(), because the three traps in it
// are all invisible to the eye: an unticked checkbox posts nothing at all,
// so absent has to mean off or a box could never be cleared; the API key is
// rendered blank so it is never sent back to the browser, so blank has to
// mean "keep it"; and two forms share the action, so each must only write
// what it carried.
heading('Saving the setup form');

$probe = new class extends SmsController {
    /**
     * The real one sends a Location header and exits, which would end this
     * check at the first call. Everything before it has already run.
     */
    protected function redirect(string $path): void
    {
    }
};

$save = static function (array $post) use ($probe): void {
    $_POST = $post;
    $probe->save();
    $_POST = [];
};

Setting::put('sms_base_url', 'https://sms.example.com');
Setting::put('sms_client_id', 'the-client');
Setting::put('sms_api_key', 'the-secret');
Setting::put('sms_enabled', '1');
Setting::put('sms_notify_us', '1');
Setting::put('sms_notify_customers', '1');
Setting::put('sms_notify_numbers', '0733000001');

// The connection panel, saved with the key box left blank.
$save([
    '_fields'       => 'sms_base_url,sms_client_id,sms_api_key,sms_sender_id,sms_enabled',
    'sms_base_url'  => 'sms.other.example',
    'sms_client_id' => 'a-new-client',
    'sms_api_key'   => '',
    'sms_sender_id' => 'TACKRACK',
    'sms_enabled'   => '1',
]);

check('a blank key box keeps the saved key', Setting::get('sms_api_key', '') === 'the-secret');
check('the other fields are written',        Setting::get('sms_client_id', '') === 'a-new-client');
check('it did not touch the other panel',    Setting::get('sms_notify_numbers', '') === '0733000001');

// A key actually typed in must replace the old one.
$save([
    '_fields'     => 'sms_api_key',
    'sms_api_key' => '  a-newer-secret  ',
]);
check('a typed key replaces it, trimmed',    Setting::get('sms_api_key', '') === 'a-newer-secret');

// Unticking. The checkbox posts nothing, so the field list is what proves
// the form owned it and meant to turn it off.
$save([
    '_fields' => 'sms_base_url,sms_client_id,sms_api_key,sms_sender_id,sms_enabled',
    'sms_base_url'  => 'sms.other.example',
    'sms_client_id' => 'a-new-client',
    'sms_api_key'   => '',
    'sms_sender_id' => 'TACKRACK',
]);
check('an unticked box switches off',        Setting::get('sms_enabled', '1') === '0');
check('and the other switches are untouched', Setting::get('sms_notify_us', '') === '1');

// The other panel, in both directions.
$save(['_fields' => 'sms_notify_numbers,sms_notify_us,sms_notify_customers',
       'sms_notify_numbers' => "0733000001, 0744000002\n\n  0755000003  "]);
check('both switches here go off together',
    Setting::get('sms_notify_us', '') === '0' && Setting::get('sms_notify_customers', '') === '0');
check('numbers are tidied to one per line',
    Setting::get('sms_notify_numbers', '') === "0733000001\n0744000002\n0755000003",
    json_encode(Setting::get('sms_notify_numbers', '')));
check('saving it left the credentials alone', Setting::get('sms_api_key', '') === 'a-newer-secret');

$save(['_fields' => 'sms_notify_numbers,sms_notify_us,sms_notify_customers',
       'sms_notify_numbers' => '', 'sms_notify_us' => '1', 'sms_notify_customers' => '1']);
check('and back on again',
    Setting::get('sms_notify_us', '') === '1' && Setting::get('sms_notify_customers', '') === '1');
check('numbers can be cleared',               Setting::get('sms_notify_numbers', '') === '');

// A field not named in _fields must be ignored even if it is posted, so a
// stray input cannot write a setting the form had no business touching.
$save(['_fields' => 'sms_notify_us', 'sms_notify_us' => '1', 'sms_api_key' => 'injected']);
check('an unlisted field is ignored',         Setting::get('sms_api_key', '') === 'a-newer-secret');

heading('Base URL normalisation');

foreach ([
    'https://sms.example.com'                      => 'https://sms.example.com',
    'https://sms.example.com/'                     => 'https://sms.example.com',
    'sms.example.com'                              => 'https://sms.example.com',
    'https://sms.example.com/api/v1'               => 'https://sms.example.com',
    'https://sms.example.com/api/v1/sendsms.php'   => 'https://sms.example.com',
    'http://localhost/bulksms'                     => 'http://localhost/bulksms',
] as $input => $expected) {
    Setting::put('sms_base_url', (string) $input);
    $got = Sms::baseUrl();
    check((string) $input, $got === $expected, "gave {$got}");
}

// ---------------------------------------------------------------------
heading('Cron and the Send now button cannot both send the same message');

$root = dirname(__DIR__);
// ---------------------------------------------------------------------

// The admin screen can drain the queue on demand, which matters on a site
// where cron is not running yet. The danger is obvious: press it during a
// cron run and every waiting message goes out twice. Both paths go through
// one named lock, and the second one to arrive stands down rather than
// waiting -- waiting would only mean sending twice a moment later.

check(
    'the worker and the button share one lock',
    SmsRunner::LOCK === 'tackrack_sms_worker',
    'the lock name moved; cron and the button no longer exclude each other'
);
check(
    'the worker takes its batch size from the runner',
    str_contains((string) @file_get_contents($root . '/bin/sms-worker.php'), 'SmsRunner::BATCH'),
    'the worker has its own copy of the drain again'
);

// Hold the lock on a second connection -- GET_LOCK is per connection, and
// the same connection may take the same lock twice without complaint.
$dbConfig = config('db');
$holder   = new PDO(
    sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $dbConfig['host'] ?? '127.0.0.1',
        (int) ($dbConfig['port'] ?? 3306) ?: 3306,
        $dbConfig['database'] ?? '',
        $dbConfig['charset'] ?? 'utf8mb4'
    ),
    $dbConfig['username'] ?? '',
    $dbConfig['password'] ?? ''
);

$held = (int) $holder->query("SELECT GET_LOCK('" . SmsRunner::LOCK . "', 0)")->fetchColumn();
check('a second connection can hold the lock', $held === 1, 'could not set the test up');

$queue->queue([
    'recipient' => '0722763279',
    'body'      => 'Tack Rack: lock test.',
    'event'     => 'check.lock',
    'audience'  => 'company',
]);

$blocked = SmsRunner::drain(10);
check(
    'a run while the lock is held stands down',
    $blocked['ran'] === false,
    'it went ahead anyway, so a message can be sent twice'
);
check(
    'and sends nothing',
    $blocked['sent'] === 0,
    $blocked['sent'] . ' message(s) went out behind another run'
);

$holder->query("SELECT RELEASE_LOCK('" . SmsRunner::LOCK . "')");
$holder = null;

$free = SmsRunner::drain(10);
check(
    'and runs once the lock is free',
    $free['ran'] === true,
    'the lock was not released, so nothing will ever drain again'
);

// ---------------------------------------------------------------------
heading('An enquiry nobody was told about leaves a trace');
// ---------------------------------------------------------------------

// A quote request arrived on the live site and no text was sent, because
// text messages had never been set up. Notify found SMS disabled, returned
// 0, and said nothing anywhere. Nobody can fix what nobody can see, so the
// near miss is now counted and shown on the Text messages screen.

Setting::put('sms_base_url', '');
Setting::put('sms_client_id', '');
Setting::put('sms_api_key', '');
Setting::put('sms_skipped', '0');
Setting::put('sms_skipped_at', '');

check('an unconfigured install is not "enabled"', !Sms::enabled());
check('nothing missed yet', Sms::skipped() === null);

Notify::quoteRequested([
    'reference'     => 'TR-CHECK-0001',
    'customer_name' => 'Jane Wanjiru',
    'phone'         => '0722123456',
    'location'      => 'Karen',
], 2);

$missed = Sms::skipped();
check(
    'a quote request with SMS off is counted',
    $missed !== null && $missed['count'] >= 1,
    'the failure is still silent'
);
check(
    'and it records when',
    $missed !== null && strtotime((string) $missed['at']) > time() - 120,
    'no timestamp, so the screen cannot say how long this has been going on'
);

$firstCount = (int) ($missed['count'] ?? 0);
Notify::contactReceived(['name' => 'A', 'phone' => '0722123456', 'subject' => 'x']);
check(
    'a second enquiry adds to it',
    (int) (Sms::skipped()['count'] ?? 0) > $firstCount,
    'the count does not move, so it cannot show how much was missed'
);

// A deliberate "do not alert us" is a choice, not a fault, and must not be
// counted -- otherwise the screen cries wolf at somebody who meant it.
Setting::put('sms_base_url', 'https://sms.example.com');
Setting::put('sms_client_id', 'cid');
Setting::put('sms_api_key', 'key');
Setting::put('sms_enabled', '1');
Setting::put('sms_notify_us', '0');
Setting::put('sms_notify_customers', '0');
Setting::put('sms_skipped', '0');
Setting::put('sms_skipped_at', '');

Notify::contactReceived(['name' => 'B', 'phone' => '0722123456', 'subject' => 'y']);
check(
    'switching alerts off deliberately is not counted',
    Sms::skipped() === null,
    'a deliberate choice is being reported as a fault'
);

// Settings and test rows are undone by the shutdown function registered
// above, so there is nothing to tidy up here.
echo PHP_EOL . '  ' . ($failed === 0 ? 'ALL PASSED' : $failed . ' FAILED') . PHP_EOL;

exit($failed === 0 ? 0 : 1);
