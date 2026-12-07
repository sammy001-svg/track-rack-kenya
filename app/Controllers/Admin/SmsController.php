<?php
namespace App\Controllers\Admin;

use App\Core\Controller;
use App\Core\Notify;
use App\Core\Session;
use App\Core\Sms;
use App\Models\SmsMessage;
use Throwable;

/**
 * Admin → Text messages.
 *
 * Shows every message the site has sent or is about to send, what it cost,
 * and anything that failed — with the credit remaining on the Shanfix
 * account at the top, because the way an SMS notification system goes quiet
 * is almost always that the units ran out.
 *
 * Credentials and switches live on the settings screen; this one is about
 * what has actually happened.
 */
class SmsController extends Controller
{
    public function index(): void
    {
        $model  = new SmsMessage();
        $status = array_key_exists((string) ($_GET['status'] ?? ''), SmsMessage::STATUSES)
            ? (string) $_GET['status']
            : null;

        // Reading the credit means a call to Shanfix. It is worth the wait on
        // a page somebody opened deliberately, but it must not be able to
        // break the page if the gateway is down.
        $balance = null;

        if (Sms::configured()) {
            try {
                $balance = (new Sms())->balance();
            } catch (Throwable) {
                $balance = null;
            }
        }

        $this->view('admin.sms', [
            'pageTitle'  => 'Text messages',
            'messages'   => $model->forAdmin($status),
            'status'     => $status,
            'counts'     => $model->counts(),
            'due'        => $model->countDue(),
            'unitsToday' => $model->unitsToday(),
            'balance'    => $balance,
            'recipients' => Notify::companyNumbers(),
            'ready'      => Sms::enabled(),
            'configured' => Sms::configured(),
        ], 'layouts.admin');
    }

    /** Send a message to one number now, to prove the credentials work. */
    public function test(): void
    {
        if (!Sms::enabled()) {
            Session::flash('error', 'Switch SMS on and fill in the Shanfix credentials first.');
            $this->redirect('/admin/sms');
        }

        try {
            $number = Sms::normalisePhone((string) ($_POST['phone'] ?? ''));
        } catch (Throwable $e) {
            Session::flash('error', $e->getMessage());
            $this->redirect('/admin/sms');
        }

        // Sent directly rather than queued: the point of a test is to find
        // out now whether it works, not in a minute's time.
        $result = (new Sms())->send(
            $number,
            setting('site_name', 'Tack Rack') . ': notifications are working. Sent ' . date('j M Y, H:i') . '.'
        );

        if ($result['ok']) {
            Session::flash('success', 'Test message sent to ' . $number
                . ($result['balance'] !== null ? '. ' . $result['balance'] . ' units remaining.' : '.'));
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
