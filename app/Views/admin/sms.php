<?php
/**
 * Admin → Text messages.
 *
 * @var array   $messages
 * @var ?string $status
 * @var array   $counts
 * @var int     $due
 * @var float   $unitsToday
 * @var ?array  $balance     units/currency/client, or null if unreadable
 * @var array   $recipients  company numbers currently being alerted
 * @var bool    $ready       switched on and configured
 * @var bool    $configured  credentials present, switched on or not
 */

use App\Models\SmsMessage;

$badge = [
    'queued'    => ['new', 'Queued'],
    'sent'      => ['live', 'Sent'],
    'failed'    => ['danger', 'Failed'],
    'cancelled' => ['closed', 'Cancelled'],
];

$tab = static function (?string $key, string $label, int $count) use ($status): void {
    $href = url('/admin/sms' . ($key === null ? '' : '?status=' . $key));
    echo '<a class="a-tab ' . ($status === $key ? 'is-active' : '') . '" href="' . e($href) . '">'
        . e($label) . ' <span>' . $count . '</span></a>';
};

// 0722 763 279 reads better than 254722763279 on screen.
$readable = static function (string $number): string {
    if (!str_starts_with($number, '254') || strlen($number) !== 12) {
        return $number;
    }
    $national = '0' . substr($number, 3);
    return substr($national, 0, 4) . ' ' . substr($national, 4, 3) . ' ' . substr($national, 7);
};
?>

<?php if (!$configured): ?>
  <section class="a-panel" style="margin-bottom:1.1rem">
    <div class="a-panel__body">
      <h2 style="margin:0 0 .5rem">Text messages are not set up yet</h2>
      <p class="a-muted" style="margin:0 0 .9rem;max-width:58ch">
        Notifications go out through Shanfix SMS. Add the address of your Shanfix installation,
        the API client ID and the API key on the settings screen, then switch SMS on. Until then
        nothing is queued and nothing is sent — email notifications carry on as before.
      </p>
      <a class="a-btn" href="<?= e(url('/admin/settings')) ?>">Open settings</a>
    </div>
  </section>
<?php elseif (!$ready): ?>
  <section class="a-panel" style="margin-bottom:1.1rem">
    <div class="a-panel__body">
      <h2 style="margin:0 0 .5rem">Switched off</h2>
      <p class="a-muted" style="margin:0 0 .9rem;max-width:58ch">
        The Shanfix credentials are in place but <strong>Send SMS notifications</strong> is set to 0,
        so nothing is being queued or sent.
      </p>
      <a class="a-btn" href="<?= e(url('/admin/settings')) ?>">Switch it on</a>
    </div>
  </section>
<?php endif; ?>

<div class="a-grid a-grid--2" style="margin-bottom:1.1rem">
  <section class="a-panel">
    <div class="a-panel__head"><h2>Account</h2></div>
    <div class="a-panel__body a-stack">
      <div>
        <span class="a-label">Credit remaining</span>
        <p style="margin:.2rem 0 0;font:600 1.35rem/1.2 Georgia,serif">
          <?php if ($balance === null): ?>
            <span class="a-faint" style="font-size:1rem">
              <?= $configured ? 'Could not be read just now' : 'Not configured' ?>
            </span>
          <?php else: ?>
            <?= e(number_format($balance['units'], 2)) ?>
            <span class="a-faint" style="font-size:.8rem;font-weight:400">units</span>
          <?php endif; ?>
        </p>
        <?php if ($balance !== null && $balance['client'] !== ''): ?>
          <span class="a-hint">Shanfix account: <?= e($balance['client']) ?></span>
        <?php endif; ?>
      </div>

      <div>
        <span class="a-label">Spent today</span>
        <p style="margin:.2rem 0 0"><?= e(number_format($unitsToday, 2)) ?> units</p>
      </div>

      <div>
        <span class="a-label">We are alerted on</span>
        <?php if ($recipients === []): ?>
          <p class="a-faint" style="margin:.2rem 0 0">
            No usable mobile number. Add one under <em>Numbers to alert</em> in settings — the
            shop number is used automatically if it is a mobile.
          </p>
        <?php else: ?>
          <p style="margin:.2rem 0 0">
            <?php foreach ($recipients as $number): ?>
              <span class="a-badge a-badge--plain" style="margin:0 .3rem .3rem 0"><?= e($readable($number)) ?></span>
            <?php endforeach; ?>
          </p>
        <?php endif; ?>
        <span class="a-hint">Every enquiry alert goes to each of these.</span>
      </div>
    </div>
  </section>

  <section class="a-panel">
    <div class="a-panel__head"><h2>Send a test</h2></div>
    <form method="post" action="<?= e(url('/admin/sms/test')) ?>">
      <?= csrf_field() ?>
      <div class="a-panel__body a-stack">
        <label class="a-field">
          <span class="a-label">Mobile number</span>
          <input class="a-input" type="tel" name="phone" placeholder="0722 123 456"
                 inputmode="tel" autocomplete="off" required>
          <span class="a-hint">
            Sent immediately rather than queued, so you find out now whether the credentials work.
            It costs one unit.
          </span>
        </label>

        <?php if ($due > 0): ?>
          <p class="a-muted" style="margin:0">
            <strong><?= (int) $due ?></strong> message<?= $due === 1 ? '' : 's' ?> waiting to go out.
            These are sent by the cron job, usually within a minute.
          </p>
        <?php endif; ?>
      </div>
      <div class="a-panel__foot">
        <button class="a-btn" type="submit" <?= $ready ? '' : 'disabled' ?>>Send test message</button>
      </div>
    </form>
  </section>
</div>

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
            ? 'No text messages have been queued yet. They appear here the moment an enquiry, quote or order comes in.'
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
