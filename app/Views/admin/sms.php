<?php
/**
 * Admin → Text messages. Setting it up, proving it works, and what it did.
 *
 * @var array   $messages
 * @var ?string $status
 * @var array   $counts
 * @var int     $due        messages waiting to go out
 * @var ?int    $overdue    seconds the longest-waiting one has waited
 * @var float   $unitsToday
 * @var array   $recipients company numbers currently being alerted
 * @var bool    $configured address, client ID and key are all present
 * @var bool    $ready      configured, and sending is switched on
 * @var ?array  $skipped    notifications missed while this was off, or null
 * @var ?array  $report     result of "Check everything", shown once
 */

use App\Core\Sms;
use App\Models\SmsMessage;

$badge = [
    'queued'    => ['new', 'Queued'],
    'sent'      => ['live', 'Sent'],
    'failed'    => ['danger', 'Failed'],
    'cancelled' => ['closed', 'Cancelled'],
];

$balance  = Sms::lastBalance();
$hasKey   = trim((string) setting('sms_api_key', '')) !== '';

// The cron job is the one part of this that fails silently: the rows just
// sit there, with no error to find. Five minutes of waiting is generous for
// a job that should run every minute.
$cronStalled = $overdue !== null && $overdue > 300;

$tab = static function (?string $key, string $label, int $count) use ($status): void {
    $href = url('/admin/sms' . ($key === null ? '' : '?status=' . $key));
    echo '<a class="a-tab ' . ($status === $key ? 'is-active' : '') . '" href="' . e($href) . '">'
        . e($label) . ' <span>' . $count . '</span></a>';
};

/** 0722 763 279 reads better than 254722763279. */
$readable = static function (string $number): string {
    if (!str_starts_with($number, '254') || strlen($number) !== 12) {
        return $number;
    }
    $national = '0' . substr($number, 3);
    return substr($national, 0, 4) . ' ' . substr($national, 4, 3) . ' ' . substr($national, 7);
};
?>

<?php /* ---------------------------------------------------------------
        Where this stands, in one line
   --------------------------------------------------------------- */ ?>
<section class="a-panel a-sms-status a-sms-status--<?= $ready ? 'on' : ($configured ? 'paused' : 'off') ?>">
  <div class="a-panel__body">
    <div class="a-sms-status__row">
      <div>
        <h2 class="a-sms-status__title">
          <?php if (!$configured): ?>
            Not connected yet
          <?php elseif (!$ready): ?>
            Connected, but sending is switched off
          <?php else: ?>
            Sending is on
          <?php endif; ?>
        </h2>
        <p class="a-sms-status__note">
          <?php if (!$configured): ?>
            Fill in the three boxes below, save, then press <strong>Check connection</strong>.
            Nothing is sent and nothing is queued until then — email notifications
            carry on as they are.
          <?php elseif (!$ready): ?>
            The credentials are saved. Tick <strong>Send text messages at all</strong>
            and save to start sending.
          <?php else: ?>
            Enquiries reach us by text, and customers hear back about theirs.
            <?php if ($balance !== null): ?>
              <strong><?= e(number_format($balance['units'], 2)) ?></strong> units of credit
              as of <?= e(time_ago($balance['at'])) ?>.
            <?php endif; ?>
          <?php endif; ?>
        </p>
      </div>

      <div class="a-sms-status__figs">
        <div>
          <span class="a-label">Waiting</span>
          <strong><?= (int) $due ?></strong>
          <?php /* Beside the figure it refers to, and only when there is
                   something to send. Cron normally does this; the button is
                   for sites where it is not running yet, and for the minute
                   after fixing something, when nobody wants to wait. */ ?>
          <?php if ($due > 0 && $ready): ?>
            <form method="post" action="<?= e(url('/admin/sms/send-queued')) ?>" style="margin-top:.4rem">
              <?= csrf_field() ?>
              <button class="a-btn a-btn--sm" type="submit">Send now</button>
            </form>
          <?php endif; ?>
        </div>
        <div>
          <span class="a-label">Spent today</span>
          <strong><?= e(number_format($unitsToday, 2)) ?></strong>
        </div>
      </div>
    </div>

    <?php if ($cronStalled): ?>
      <p class="a-sms-alarm">
        <strong><?= (int) $due ?></strong> message<?= $due === 1 ? '' : 's' ?>
        <?= $due === 1 ? 'has' : 'have' ?> been waiting over
        <?= e(floor($overdue / 60)) ?> minutes. The cron job that sends them does not
        appear to be running. Add this on the server, to run every minute:
        <code>php <?= e(BASE_PATH) ?>/bin/sms-worker.php --quiet</code>
      </p>
    <?php endif; ?>

    <?php /* Enquiries that arrived while this was off. Counted because the
             alternative is finding out from the customer. */ ?>
    <?php if ($skipped !== null): ?>
      <p class="a-sms-alarm">
        <strong><?= (int) $skipped['count'] ?></strong>
        notification<?= $skipped['count'] === 1 ? '' : 's' ?>
        <?= $skipped['count'] === 1 ? 'was' : 'were' ?> not sent because text messages
        <?= $configured ? 'are switched off' : 'have never been set up' ?>.
        The most recent was <?= e(time_ago($skipped['at'])) ?>.
        <?= $configured
              ? 'Tick "Send text messages at all" below.'
              : 'Fill in the three fields below, then press Check connection.' ?>
        The enquiries themselves are all safe — only the alerts were missed.
      </p>
    <?php endif; ?>
  </div>
</section>

<div class="a-grid a-grid--2 a-sms-setup" style="margin:1.1rem 0">

  <?php /* -----------------------------------------------------------
          Step one: connect it
     ----------------------------------------------------------- */ ?>
  <section class="a-panel">
    <div class="a-panel__head">
      <h2>Connection</h2>
      <p>From the API section of your Shanfix account.</p>
    </div>

    <form method="post" action="<?= e(url('/admin/sms/save')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="_fields"
             value="sms_base_url,sms_client_id,sms_api_key,sms_sender_id,sms_enabled">

      <div class="a-panel__body a-stack">
        <label class="a-field">
          <span class="a-label">Shanfix address</span>
          <input class="a-input" type="text" name="sms_base_url" spellcheck="false"
                 value="<?= e(setting('sms_base_url', '')) ?>" placeholder="sms.shanfix.co.ke">
        </label>

        <label class="a-field">
          <span class="a-label">API client ID</span>
          <input class="a-input" type="text" name="sms_client_id" spellcheck="false"
                 value="<?= e(setting('sms_client_id', '')) ?>" autocomplete="off">
        </label>

        <label class="a-field">
          <span class="a-label">API key</span>
          <input class="a-input" type="password" name="sms_api_key" autocomplete="new-password"
                 placeholder="<?= $hasKey ? 'Saved — leave blank to keep it' : '' ?>">
          <span class="a-hint">
            <?php if ($hasKey): ?>
              Saved, and never shown again. Leave this blank unless you are replacing it.
            <?php else: ?>
              Stored as given and never displayed back.
            <?php endif; ?>
          </span>
        </label>

        <label class="a-field">
          <span class="a-label">Sender ID <span class="a-faint">— optional</span></span>
          <input class="a-input" type="text" name="sms_sender_id" spellcheck="false"
                 value="<?= e(setting('sms_sender_id', '')) ?>" placeholder="TACKRACK">
          <span class="a-hint">Left blank, Shanfix uses the first approved ID on the account.</span>
        </label>

        <label class="a-check">
          <input type="checkbox" name="sms_enabled" value="1"
                 <?= setting('sms_enabled', '1') === '1' ? 'checked' : '' ?>>
          Send text messages at all
        </label>
      </div>

      <div class="a-panel__foot">
        <button class="a-btn" type="submit">Save</button>
        <?php if ($hasKey): ?>
          <button class="a-btn a-btn--ghost" type="submit"
                  formaction="<?= e(url('/admin/sms/forget-key')) ?>">Clear the key</button>
        <?php endif; ?>
      </div>
    </form>
  </section>

  <?php /* -----------------------------------------------------------
          Step two: prove it works
     ----------------------------------------------------------- */ ?>
  <section class="a-panel">
    <div class="a-panel__head">
      <h2>Test it</h2>
      <p>Two checks, in this order.</p>
    </div>

    <div class="a-panel__body a-stack">
      <div class="a-sms-test">
        <div>
          <strong>1. Check connection</strong>
          <p class="a-hint">
            Asks Shanfix whether it accepts the credentials, and reports the credit
            on the account. Sends nothing and costs nothing.
          </p>
        </div>
        <form method="post" action="<?= e(url('/admin/sms/test-connection')) ?>">
          <?= csrf_field() ?>
          <button class="a-btn a-btn--sm" type="submit" <?= $configured ? '' : 'disabled' ?>>
            Check connection
          </button>
        </form>
      </div>

      <form method="post" action="<?= e(url('/admin/sms/test')) ?>" class="a-sms-test">
        <?= csrf_field() ?>
        <div>
          <strong>2. Send a test message</strong>
          <p class="a-hint">
            Sends one real message to a handset you can look at, straight away rather
            than through the queue. Costs one unit.
          </p>
          <label class="a-field" style="margin-top:.5rem">
            <span class="a-label">Mobile number</span>
            <input class="a-input" type="tel" name="phone" placeholder="0722 123 456"
                   inputmode="tel" autocomplete="off" required>
          </label>
        </div>
        <button class="a-btn a-btn--sm" type="submit" <?= $ready ? '' : 'disabled' ?>>
          Send test
        </button>
      </form>

      <div class="a-sms-test">
        <div>
          <strong>3. Check everything</strong>
          <p class="a-hint">
            Walks the whole chain — credentials, connection, credit, sender ID, who is
            alerted, the cron job — and names whatever is stopping messages. Start here
            when texts are not arriving and you do not know why. Sends nothing.
          </p>
        </div>
        <form method="post" action="<?= e(url('/admin/sms/check')) ?>">
          <?= csrf_field() ?>
          <button class="a-btn a-btn--sm" type="submit">Check everything</button>
        </form>
      </div>
    </div>
  </section>
</div>

<?php /* ---------------------------------------------------------------
        The result of "Check everything". Shown once, then cleared.
   --------------------------------------------------------------- */ ?>
<?php if (!empty($report)): ?>
  <?php
    $blocking = array_values(array_filter($report, static fn ($r) => $r['state'] === 'fail'));
    $mark     = ['ok' => '&#10003;', 'fail' => '&#10007;', 'warn' => '!', 'skip' => '&ndash;'];
  ?>
  <section class="a-panel" style="margin-bottom:1.1rem">
    <div class="a-panel__head">
      <h2><?= $blocking === [] ? 'Everything checks out' : 'Text messages cannot be sent' ?></h2>
      <p>
        <?= $blocking === []
              ? 'Nothing here is stopping messages going out.'
              : e($blocking[0]['title'] . ' — ' . $blocking[0]['detail']) ?>
      </p>
    </div>
    <div class="a-panel__body">
      <ul class="a-sms-check">
        <?php foreach ($report as $row): ?>
          <li class="a-sms-check__row a-sms-check--<?= e($row['state']) ?>">
            <span class="a-sms-check__mark"><?= $mark[$row['state']] ?? '' ?></span>
            <span>
              <strong><?= e($row['title']) ?></strong>
              <span class="a-hint"><?= e($row['detail']) ?></span>
            </span>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>
<?php endif; ?>

<?php /* ---------------------------------------------------------------
        Who hears about what
   --------------------------------------------------------------- */ ?>
<section class="a-panel" style="margin-bottom:1.1rem">
  <div class="a-panel__head">
    <h2>Who we tell</h2>
  </div>

  <form method="post" action="<?= e(url('/admin/sms/save')) ?>">
    <?= csrf_field() ?>
    <input type="hidden" name="_fields" value="sms_notify_numbers,sms_notify_us,sms_notify_customers">

    <div class="a-panel__body a-form-grid a-form-grid--2">
      <label class="a-field a-col-full">
        <span class="a-label">Extra numbers to alert</span>
        <textarea class="a-textarea" name="sms_notify_numbers" rows="3"
                  placeholder="0722 123 456&#10;0733 987 654"><?= e(setting('sms_notify_numbers', '')) ?></textarea>
        <span class="a-hint">
          One per line.
          <?php if ($recipients === []): ?>
            The shop number in Settings → contact is used automatically when it is a mobile;
            right now it is not, so add at least one number here or no alert can reach anybody.
          <?php else: ?>
            The shop number is always included. Alerts currently go to
            <?php foreach ($recipients as $i => $number): ?><?= $i > 0 ? ', ' : '' ?><strong><?= e($readable($number)) ?></strong><?php endforeach; ?>.
          <?php endif; ?>
        </span>
      </label>

      <label class="a-check a-col-full">
        <input type="checkbox" name="sms_notify_us" value="1"
               <?= setting('sms_notify_us', '1') === '1' ? 'checked' : '' ?>>
        Alert us when an enquiry arrives — a quote request, a message, a repair, a fitting or an order
      </label>

      <label class="a-check a-col-full">
        <input type="checkbox" name="sms_notify_customers" value="1"
               <?= setting('sms_notify_customers', '1') === '1' ? 'checked' : '' ?>>
        Keep customers informed about their own enquiry as it moves
      </label>
    </div>

    <div class="a-panel__foot">
      <button class="a-btn" type="submit">Save</button>
    </div>
  </form>
</section>

<?php /* ---------------------------------------------------------------
        What it has done
   --------------------------------------------------------------- */ ?>
<section class="a-panel">
  <div class="a-panel__head">
    <div class="a-tabs">
      <?php
        $tab(null, 'All', (int) $counts['all']);
        $tab('queued', 'Queued', (int) $counts['queued']);
        $tab('sent', 'Sent', (int) $counts['sent']);
        $tab('failed', 'Failed', (int) $counts['failed']);
        $tab('cancelled', 'Cancelled', (int) $counts['cancelled']);
      ?>
    </div>
  </div>

  <?php if ($messages === []): ?>
    <div class="a-empty">
      <svg width="34" height="34" viewBox="0 0 24 24" fill="none"><rect x="3" y="5" width="18" height="13" rx="2.5" stroke="currentColor" stroke-width="1.3"/><path d="M7 10h10M7 13.5h6" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg>
      <h3>Nothing here</h3>
      <p>
        <?= $status === null
            ? 'No text messages yet. They appear here the moment an enquiry, quote or order comes in.'
            : 'There are no ' . e(strtolower(SmsMessage::STATUSES[$status] ?? '')) . ' messages.' ?>
      </p>
    </div>
  <?php else: ?>
    <div class="a-table-wrap">
      <table class="a-table">
        <thead>
          <tr>
            <th>To</th>
            <th>Message</th>
            <th>Event</th>
            <th>When</th>
            <th class="a-table__num">Units</th>
            <th>Status</th>
            <th class="a-table__actions">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($messages as $message): ?>
            <?php [$class, $label] = $badge[$message['status']] ?? ['plain', ucfirst((string) $message['status'])]; ?>
            <tr>
              <td>
                <span class="a-strong"><?= e($readable((string) $message['recipient'])) ?></span>
                <div class="a-cell-media__meta">
                  <?= $message['audience'] === 'company' ? 'Us' : 'Customer' ?>
                </div>
              </td>
              <td style="max-width:34rem">
                <?= e($message['body']) ?>
                <?php if (!empty($message['last_error'])): ?>
                  <div class="a-cell-media__meta" style="color:#B4401F"><?= e($message['last_error']) ?></div>
                <?php endif; ?>
              </td>
              <td class="a-muted">
                <?= e($message['event']) ?>
                <?php if (!empty($message['reference'])): ?>
                  <div class="a-cell-media__meta"><?= e($message['reference']) ?></div>
                <?php endif; ?>
              </td>
              <td class="a-muted">
                <?= e(pretty_date($message['sent_at'] ?: $message['created_at'], true)) ?>
                <?php if ($message['status'] === 'queued' && (int) $message['attempts'] > 0): ?>
                  <div class="a-cell-media__meta">
                    attempt <?= (int) $message['attempts'] ?>, next <?= e(pretty_date($message['due_at'], true)) ?>
                  </div>
                <?php endif; ?>
              </td>
              <td class="a-table__num a-faint">
                <?= $message['units'] !== null ? e(number_format((float) $message['units'], 2)) : '—' ?>
                <?php if (!empty($message['provider_id'])): ?>
                  <?php /* Shanfix's own reference, which is what they ask for. */ ?>
                  <div class="a-cell-media__meta"><?= e($message['provider_id']) ?></div>
                <?php endif; ?>
              </td>
              <td><span class="a-badge a-badge--<?= $class ?>"><?= e($label) ?></span></td>
              <td class="a-table__actions">
                <div class="a-actions">
                  <?php if (in_array($message['status'], ['failed', 'cancelled'], true)): ?>
                    <form method="post" action="<?= e(url('/admin/sms/' . $message['id'] . '/resend')) ?>">
                      <?= csrf_field() ?>
                      <button class="a-icon-btn" type="submit" title="Queue it again">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none"><path d="M20 11a8 8 0 1 1-2.3-5.7M20 4v5h-5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                      </button>
                    </form>
                  <?php endif; ?>
                  <?php if ($message['status'] === 'queued'): ?>
                    <form method="post" action="<?= e(url('/admin/sms/' . $message['id'] . '/cancel')) ?>"
                          data-confirm="Cancel this message? It will not be sent.">
                      <?= csrf_field() ?>
                      <button class="a-icon-btn a-icon-btn--danger" type="submit" title="Do not send">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
                      </button>
                    </form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
