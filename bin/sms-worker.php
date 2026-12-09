<?php
/**
 * Outgoing SMS queue worker.
 *
 *   php bin/sms-worker.php                 # send whatever is due
 *   php bin/sms-worker.php --status        # report the queue, send nothing
 *   php bin/sms-worker.php --test=07XX...  # send one test message
 *   php bin/sms-worker.php --quiet         # only speak if something happened
 *
 * Meant to be run by cron, once a minute:
 *
 *   * * * * * /usr/local/bin/php /home/USER/public_html/bin/sms-worker.php --quiet
 *
 * Messages are queued by App\Core\Notify during a visitor's request and sent
 * here, out of band, so that a gateway which is slow, unreachable or out of
 * credit can never delay a form submission or lose an enquiry.
 *
 * Safe to run as often as you like. Only one copy sends at a time, held by a
 * named database lock, so an overrunning run is never doubled up on by the
 * next one; and a batch is kept well inside the gateway's 60-a-minute limit,
 * so a backlog drains over several runs instead of being refused wholesale.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script can only be run from the command line.\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Sms;
use App\Core\SmsRunner;
use App\Models\SmsMessage;

// The drain itself lives in App\Core\SmsRunner, shared with the Send now
// button on the admin screen. Both go through the same named lock there, so
// cron and a click cannot send the same message twice.
const SMS_BATCH = SmsRunner::BATCH;

$args     = array_slice($argv, 1);
$quiet    = in_array('--quiet', $args, true);
$status   = in_array('--status', $args, true);
$testTo   = null;

foreach ($args as $arg) {
    if (str_starts_with($arg, '--test=')) {
        $testTo = substr($arg, strlen('--test='));
    }
}

$lines = [];

function say(string $line = ''): void
{
    global $lines;
    $lines[] = $line;
}

/** Print what we have to say, unless --quiet and there was nothing to report. */
function flushOut(bool $quiet, bool $worthSaying): void
{
    global $lines;

    if ($quiet && !$worthSaying) {
        return;
    }

    echo PHP_EOL . '  Tack Rack Kenya — SMS queue' . PHP_EOL;
    echo '  ' . str_repeat('=', 44) . PHP_EOL . PHP_EOL;
    echo implode(PHP_EOL, $lines) . PHP_EOL . PHP_EOL;
}

$queue = new SmsMessage();

// ---------------------------------------------------------------------
//  --status — report and stop
// ---------------------------------------------------------------------
if ($status) {
    $counts  = $queue->counts();
    $balance = Sms::configured() ? (new Sms())->balance() : null;

    say('  Gateway    ' . (Sms::enabled() ? 'on, ' . Sms::baseUrl() : (Sms::configured() ? 'CONFIGURED BUT SWITCHED OFF' : 'not configured')));
    say('  Credit     ' . ($balance === null ? 'unknown' : number_format($balance['units'], 2) . ' units'));
    say();
    say('  Queued     ' . $counts['queued'] . ' (' . $queue->countDue() . ' due now)');
    say('  Sent       ' . $counts['sent']);
    say('  Failed     ' . $counts['failed']);
    say('  Cancelled  ' . $counts['cancelled']);
    say();
    say('  Spent today ' . number_format($queue->unitsToday(), 2) . ' units');

    flushOut(false, true);
    exit(0);
}

// ---------------------------------------------------------------------
//  --test — prove the credentials work, without waiting for an enquiry
// ---------------------------------------------------------------------
if ($testTo !== null) {
    if (!Sms::enabled()) {
        say('  SMS is switched off or not configured. Fill in Admin > Settings > sms first.');
        flushOut(false, true);
        exit(1);
    }

    try {
        $number = Sms::normalisePhone($testTo);
    } catch (Throwable $e) {
        say('  ' . $e->getMessage());
        flushOut(false, true);
        exit(1);
    }

    $message = setting('site_name', 'Tack Rack') . ': text notifications are working. '
        . 'Sent ' . date('j M Y, H:i') . '.';

    $result = (new Sms())->send($number, $message);

    // Written down either way, so the admin log and the day's spend account
    // for a test sent from the command line as well as from the screen.
    $queue->record([
        'recipient' => $number,
        'body'      => $message,
        'event'     => 'test.message',
        'audience'  => 'company',
    ], $result);

    say($result['ok']
        ? '  Sent to ' . $number . '. ' . ($result['units'] !== null ? $result['units'] . ' unit(s) charged, ' : '')
            . ($result['balance'] !== null ? $result['balance'] . ' remaining.' : '')
        : '  FAILED  ' . $result['error']);

    flushOut(false, true);
    exit($result['ok'] ? 0 : 1);
}

// ---------------------------------------------------------------------
//  Normal run — drain the queue
// ---------------------------------------------------------------------
if (!Sms::enabled()) {
    say('  SMS is switched off or not configured; nothing was sent.');
    flushOut($quiet, false);
    exit(0);
}

$result = SmsRunner::drain(SMS_BATCH, static function (string $outcome, array $message, ?string $error): void {
    $line = [
        'sent'   => '  sent     #',
        'retry'  => '  retry    #',
        'failed' => '  FAILED   #',
    ][$outcome] ?? '  ?        #';

    say($line . $message['id'] . '  ' . $message['recipient'] . '  '
        . ($outcome === 'sent' ? $message['event'] : (string) $error));
});

if (!$result['ran']) {
    say('  Another worker is already running; stood down.');
    flushOut($quiet, false);
    exit(0);
}

if ($result['freed'] > 0) {
    say('  Freed ' . $result['freed'] . ' message(s) left locked by a run that did not finish.');
}

if ($result['error'] !== null) {
    say('  ERROR  ' . $result['error']);
    flushOut(false, true);
    exit(1);
}

$sent     = $result['sent'];
$failed   = $result['failed'];
$retrying = $result['retrying'];

if ($sent + $failed + $retrying === 0) {
    say('  Nothing due.');
} else {
    say();
    say('  ' . $sent . ' sent, ' . $retrying . ' to retry, ' . $failed . ' given up on.');
}

if ($result['pruned'] > 0) {
    say('  Removed ' . $result['pruned'] . ' delivered message(s) older than 180 days.');
}

flushOut($quiet, $sent + $failed + $retrying > 0);
exit(0);
