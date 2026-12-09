<?php
namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\Notify;
use App\Core\Session;
use App\Core\Sms;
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
