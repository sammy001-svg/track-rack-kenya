<?php
namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\Notify;
use App\Core\Session;
use App\Core\Sms;
use App\Core\SmsRunner;
use App\Models\Setting;
use App\Models\SmsMessage;
use Throwable;

/**
 * Admin → Text messages.
 *
 * Everything to do with SMS is on this one screen: the three credentials
 * that connect it, the two buttons that prove it works, who gets told what,
 * and every message sent or waiting.
 *
 * It is deliberately not on the general settings page. Setting this up and
 * finding out whether it worked are the same task, and splitting them
 * across two screens is how somebody ends up with credentials saved, a flag
 * left off, and no idea which of the two is wrong.
 */
class SmsController extends Controller
{
    /**
     * How much "Send now" attempts in one press. Smaller than the cron
     * batch, and time-boxed, because somebody is sitting watching a page
     * load: a gateway having a slow minute must not turn into a request
     * that hangs until PHP gives up. What is left waits for the next pass.
     */
    private const SEND_NOW_BATCH   = 25;
    private const SEND_NOW_SECONDS = 20;

    /** What the setup form may write, and how each value is cleaned. */
    private const FIELDS = [
        'sms_base_url'         => 'text',
        'sms_client_id'        => 'text',
        'sms_api_key'          => 'secret',
        'sms_sender_id'        => 'text',
        'sms_notify_numbers'   => 'lines',
        'sms_enabled'          => 'switch',
        'sms_notify_us'        => 'switch',
        'sms_notify_customers' => 'switch',
    ];

    public function index(): void
    {
        $model  = new SmsMessage();
        $status = array_key_exists((string) ($_GET['status'] ?? ''), SmsMessage::STATUSES)
            ? (string) $_GET['status']
            : null;

        $this->view('admin.sms', [
            'pageTitle'  => 'Text messages',
            'messages'   => $model->forAdmin($status),
            'status'     => $status,
            'counts'     => $model->counts(),
            'due'        => $model->countDue(),
            'overdue'    => $model->oldestDueAge(),
            'unitsToday' => $model->unitsToday(),
            'recipients' => Notify::companyNumbers(),
            'configured' => Sms::configured(),
            'ready'      => Sms::enabled(),
            'skipped'    => Sms::skipped(),
            'report'     => Session::pull('_sms_report'),
        ], 'layouts.admin');
    }

    /**
     * Save whichever part of the screen was submitted.
     *
     * Two forms post here — the connection details and who gets told — so
     * each names the fields it is responsible for in `_fields`. Only those
     * are written. Without that, saving one panel would blank the other's
     * values, and the alternative of echoing every value into hidden inputs
     * on both forms means the API key would be sent back to the browser.
     */
    public function save(): void
    {
        $owned = array_intersect(
            array_filter(array_map('trim', explode(',', (string) ($_POST['_fields'] ?? '')))),
            array_keys(self::FIELDS)
        );

        if ($owned === []) {
            Session::flash('error', 'Nothing was submitted.');
            $this->redirect('/admin/sms');
        }

        foreach ($owned as $key) {
            $kind = self::FIELDS[$key];
            $raw  = $_POST[$key] ?? null;

            switch ($kind) {
                case 'switch':
                    // An unticked checkbox posts nothing at all, which is
                    // why this cannot be driven by isset() alone — absent
                    // has to mean off, or a box could never be unticked.
                    Setting::put($key, $raw === null ? '0' : '1');
                    break;

                case 'secret':
                    // The field is rendered empty so the key is never sent
                    // back to the browser. Blank therefore means "leave it
                    // as it is", and clearing it is a separate button.
                    if (is_string($raw) && trim($raw) !== '') {
                        Setting::put($key, trim($raw));
                    }
                    break;

                case 'lines':
                    Setting::put($key, implode("\n", array_filter(
                        array_map('trim', preg_split('/[\r\n,;]+/', (string) $raw) ?: []),
                        static fn ($line) => $line !== ''
                    )));
                    break;

                default:
                    Setting::put($key, trim((string) $raw));
            }
        }

        Session::flash('success', Sms::configured()
            ? 'Saved. Use “Check connection” to confirm the credentials.'
            : 'Saved. Add the Shanfix address, client ID and API key to start sending.');

        $this->redirect('/admin/sms');
    }

    /** Forget the stored API key, so a new one can be entered. */
    public function forgetKey(): void
    {
        Setting::put('sms_api_key', '');

        Session::flash('success', 'The API key has been cleared. Enter the new one and save.');
        $this->redirect('/admin/sms');
    }

    /**
     * Check the credentials against Shanfix without sending anything.
     *
     * This is the first thing to try after filling the form in. It costs
     * nothing, and it separates the two failures that otherwise look
     * identical: credentials Shanfix will not accept, and an address that
     * does not answer.
     */
    /**
     * Walk the whole chain and report where it breaks.
     *
     * "The texts are not arriving" has about ten possible causes, and all
     * of them look identical from the outside: nothing happens. Credentials
     * missing, a key typed wrong, no credit, no approved sender ID, nobody
     * on the alert list, a switch off, cron not running. Hunting them one
     * at a time by trial and error is what this exists to stop.
     *
     * Checks are ordered the way the system actually works, so the first
     * failure is the one to fix first; everything after it is reported too,
     * because fixing one problem only to meet the next is its own kind of
     * misery.
     */
    public function runCheck(): void
    {
        $sms    = new Sms();
        $queue  = new SmsMessage();
        $report = [];

        $add = static function (
            array &$report,
            string $state,
            string $title,
            string $detail
        ): void {
            $report[] = ['state' => $state, 'title' => $title, 'detail' => $detail];
        };

        // ---- 1. The three credentials -------------------------------
        $url = trim((string) Setting::get('sms_base_url', ''));
        $cid = trim((string) Setting::get('sms_client_id', ''));
        $key = trim((string) Setting::get('sms_api_key', ''));

        $add($report, $url !== '' ? 'ok' : 'fail', 'Shanfix address',
            $url !== ''
                ? 'Set to ' . $url . ', and requests go to ' . Sms::baseUrl() . '/api/v1/'
                : 'Empty. Nothing can be sent without it. It is the web address of your Shanfix installation.');

        $add($report, $cid !== '' ? 'ok' : 'fail', 'API client ID',
            $cid !== ''
                ? 'Set. Sent to Shanfix as the X-Client-Id header.'
                : 'Empty. Copy it from the API section of your Shanfix account.');

        $add($report, $key !== '' ? 'ok' : 'fail', 'API key',
            $key !== ''
                ? 'Saved. It is never shown again, so if you are unsure it is right, paste it in once more.'
                : 'Empty. Copy it from the API section of your Shanfix account.');

        // ---- 2. The master switch -----------------------------------
        $on = Setting::get('sms_enabled', '0') === '1';
        $add($report, $on ? 'ok' : 'fail', 'Sending is switched on',
            $on
                ? 'Text messages are allowed to go out.'
                : 'Switched off, so nothing is queued at all. Tick "Send text messages at all".');

        // ---- 3. Does Shanfix answer, and accept us? -----------------
        if ($url === '' || $cid === '' || $key === '') {
            $add($report, 'skip', 'Connection to Shanfix',
                'Not tried: fill in the three fields above first.');
        } else {
            $probe = $sms->probe();

            if ($probe['ok']) {
                $units  = (float) ($probe['raw']['sms_units'] ?? 0);
                $client = (string) ($probe['raw']['client_name'] ?? '');

                $add($report, 'ok', 'Connection to Shanfix',
                    'Reached, and the credentials were accepted'
                    . ($client !== '' ? ' as ' . $client : '') . '.');

                $add($report, $units > 0 ? 'ok' : 'fail', 'Credit on the account',
                    $units > 0
                        ? number_format($units, 2) . ' units remaining.'
                        : 'No units left. Shanfix accepts the credentials but will refuse every '
                          . 'message until the account is topped up.');
            } else {
                $why       = (string) ($probe['error'] ?? 'Unknown error.');
                $transport = str_contains($why, 'Could not reach');

                $add($report, 'fail', 'Connection to Shanfix', $why . ' ' . ($transport
                    ? 'That is a network or address problem, not a password one: check the '
                      . 'Shanfix address is right and reachable from this server.'
                    : 'Shanfix answered but refused us. The client ID or API key is wrong, '
                      . 'or the Shanfix account is not active.'));

                $add($report, 'skip', 'Credit on the account',
                    'Not tried: Shanfix has to accept the credentials first.');
            }
        }

        // ---- 4. Sender ID -------------------------------------------
        $sender = trim((string) Setting::get('sms_sender_id', ''));
        $add($report, $sender !== '' ? 'ok' : 'warn', 'Sender ID',
            $sender !== ''
                ? 'Messages will be sent as "' . $sender . '". It must be approved on the Shanfix account.'
                : 'Blank, so Shanfix uses the first approved sender ID on the account. If there is '
                  . 'none, every send is refused with "No approved sender ID on your account".');

        // ---- 5. Who actually gets told ------------------------------
        $numbers = Notify::companyNumbers();
        $add($report, $numbers !== [] ? 'ok' : 'fail', 'Numbers alerted when an enquiry arrives',
            $numbers !== []
                ? count($numbers) . ' number(s): ' . implode(', ', $numbers)
                : 'None. The shop telephone number in Site settings is not a mobile, and no extra '
                  . 'numbers have been added, so there is nobody to alert.');

        $us   = setting('sms_notify_us', '1') === '1';
        $them = setting('sms_notify_customers', '1') === '1';

        $add($report, $us ? 'ok' : 'warn', 'Alert us when an enquiry arrives',
            $us ? 'On.' : 'Off, so you are told nothing. This is a setting, not a fault.');

        $add($report, $them ? 'ok' : 'warn', 'Keep customers informed',
            $them ? 'On.' : 'Off, so customers hear nothing. This is a setting, not a fault.');

        // ---- 6. Is anything draining the queue? ---------------------
        $due     = $queue->countDue();
        $overdue = $queue->oldestDueAge();

        if ($due === 0) {
            $add($report, 'ok', 'The cron job that sends them',
                'Nothing is waiting. Either everything has gone out, or nothing has been queued yet.');
        } elseif ($overdue !== null && $overdue > 300) {
            $add($report, 'fail', 'The cron job that sends them',
                $due . ' message(s) have been waiting ' . floor($overdue / 60) . ' minutes. '
                . 'Messages are queued and sent by cron, so without it they sit here for ever. '
                . 'Add this on the server, to run every minute: php ' . BASE_PATH . '/bin/sms-worker.php --quiet');
        } else {
            $add($report, 'ok', 'The cron job that sends them',
                $due . ' waiting, none for long. They should clear within the minute.');
        }

        // ---- 7. Anything already gone wrong -------------------------
        $counts = $queue->counts();
        $failed = (int) ($counts['failed'] ?? 0);

        if ($failed > 0) {
            $last = $queue->forAdmin('failed')[0]['last_error'] ?? '';
            $add($report, 'fail', 'Messages that failed',
                $failed . ' so far. Most recent reason: ' . ($last !== '' ? $last : 'not recorded')
                . '. They are listed below and can be resent.');
        } else {
            $add($report, 'ok', 'Messages that failed', 'None.');
        }

        // ---- 8. Enquiries nobody was told about ---------------------
        $missed = Sms::skipped();
        if ($missed !== null) {
            $add($report, 'fail', 'Enquiries that went unannounced',
                $missed['count'] . ' notification(s) were never sent because text messages were '
                . 'off or unset. The enquiries themselves are safe in the admin — only the alerts '
                . 'were lost. This clears as soon as one message gets through.');
        }

        Session::set('_sms_report', $report);
        $this->redirect('/admin/sms');
    }

    /**
     * Send everything that is waiting, now, without waiting for cron.
     *
     * Cron is still how this normally runs. This is for the times it is not
     * running yet, or is not running at all: a newly installed site, a
     * server where the job has not been added, or the minute after fixing
     * something, when nobody wants to sit and watch the queue.
     *
     * It goes through the same lock as the worker, so pressing this during
     * a cron run does nothing rather than sending everything twice. The
     * batch is time-boxed because a web request cannot sit through forty
     * gateway timeouts; whatever is left waits for the next pass.
     */
    public function sendQueued(): void
    {
        if (!Sms::enabled()) {
            Session::flash('error',
                'Text messages are switched off or not set up, so there is nothing to send with. '
                . 'Press "Check everything" to see what is missing.');
            $this->redirect('/admin/sms');
        }

        $queue = new SmsMessage();

        if ($queue->countDue() === 0) {
            Session::flash('error', 'Nothing is waiting to go out.');
            $this->redirect('/admin/sms');
        }

        $result = SmsRunner::drain(self::SEND_NOW_BATCH, null, self::SEND_NOW_SECONDS);

        if (!$result['ran']) {
            Session::flash('error',
                'The cron job is sending them right now. Give it a moment, then reload this page.');
            $this->redirect('/admin/sms');
        }

        if ($result['error'] !== null) {
            Session::flash('error', 'Stopped partway: ' . $result['error']
                . ' Anything already sent is recorded below.');
            $this->redirect('/admin/sms');
        }

        $parts = [];
        $result['sent'] > 0     && $parts[] = $result['sent'] . ' sent';
        $result['retrying'] > 0 && $parts[] = $result['retrying'] . ' will be tried again';
        $result['failed'] > 0   && $parts[] = $result['failed'] . ' failed';

        $still = $queue->countDue();

        if ($still > 0) {
            $parts[] = $still . ' still waiting — press it again, or let cron take them';
        }

        Session::flash(
            $result['sent'] > 0 || $parts === [] ? 'success' : 'error',
            $parts === []
                ? 'Nothing went out. The messages are still queued.'
                : ucfirst(implode(', ', $parts)) . '.'
        );

        $this->redirect('/admin/sms');
    }

    public function testConnection(): void
    {
        if (!Sms::configured()) {
            Session::flash('error', 'Add the Shanfix address, client ID and API key first.');
            $this->redirect('/admin/sms');
        }

        try {
            $balance = (new Sms())->balance();
        } catch (Throwable $e) {
            $balance = null;
        }

        if ($balance === null) {
            Session::flash('error',
                'Shanfix did not accept that. Check the address and credentials, then try again. '
                . 'The reason is recorded in storage/logs/sms.log.');
            $this->redirect('/admin/sms');
        }

        Session::flash('success', sprintf(
            'Connected to Shanfix%s. %s units of credit remaining.',
            $balance['client'] !== '' ? ' as ' . $balance['client'] : '',
            number_format($balance['units'], 2)
        ));

        $this->redirect('/admin/sms');
    }

    /**
     * Send one real message, to prove delivery end to end.
     *
     * Sent directly rather than queued: the point of a test is to find out
     * now, not in a minute's time when the cron job next runs. Testing the
     * cron is what the queue indicator on the screen is for.
     */
    public function test(): void
    {
        if (!Sms::enabled()) {
            Session::flash('error', Sms::configured()
                ? 'Sending is switched off. Tick “Send text messages at all” and save.'
                : 'Add the Shanfix address, client ID and API key first.');
            $this->redirect('/admin/sms');
        }

        try {
            $number = Sms::normalisePhone((string) ($_POST['phone'] ?? ''));
        } catch (Throwable $e) {
            Session::flash('error', $e->getMessage());
            $this->redirect('/admin/sms');
        }

        $body = setting('site_name', 'Tack Rack') . ': text notifications are working. Sent '
            . date('j M Y, H:i') . '.';

        $result = (new Sms())->send($number, $body);

        // Recorded either way, so the log and the day's spend account for it.
        (new SmsMessage())->record([
            'recipient' => $number,
            'body'      => $body,
            'event'     => 'test.message',
            'audience'  => 'company',
        ], $result);

        if ($result['ok']) {
            Session::flash('success', 'Test message sent to ' . $number . '. It should arrive within seconds.'
                . ($result['balance'] !== null ? ' ' . $result['balance'] . ' units remaining.' : ''));
        } else {
            Session::flash('error', 'Shanfix refused it: ' . $result['error']);
        }

        $this->redirect('/admin/sms');
    }

    /** Put a failed message back on the queue. */
    public function resend(string $id): void
    {
        $model   = new SmsMessage();
        $message = $model->find((int) $id);

        if ($message === null) {
            Session::flash('error', 'That message no longer exists.');
            $this->redirect('/admin/sms');
        }

        // Only something that did not go out. Requeueing a delivered message
        // would overwrite the record of when it was sent and what it cost,
        // which is the one thing this table exists to remember.
        if (!in_array($message['status'], ['failed', 'cancelled'], true)) {
            Session::flash('error', 'That message has already been sent, or is still queued.');
            $this->redirect('/admin/sms');
        }

        $model->requeue((int) $id);

        Session::flash('success', 'Queued again for ' . $message['recipient'] . '.');
        $this->redirect('/admin/sms');
    }

    /** Stop trying, without losing the record that it was attempted. */
    public function cancel(string $id): void
    {
        $model = new SmsMessage();

        if ($model->find((int) $id) === null) {
            Session::flash('error', 'That message no longer exists.');
            $this->redirect('/admin/sms');
        }

        $model->cancel((int) $id);

        Session::flash('success', 'Message cancelled.');
        $this->redirect('/admin/sms');
    }
}
