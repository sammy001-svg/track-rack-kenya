<?php
namespace App\Models;

use App\Core\Model;

/**
 * The outgoing SMS queue, which doubles as the permanent record of every
 * message the site has ever sent.
 *
 * A row is written in the request that caused it and sent later by
 * bin/sms-worker.php. Keeping sent messages rather than deleting them is
 * deliberate: when a customer says they were never told their saddle was
 * ready, the answer should be a timestamp and a gateway reference, not a
 * shrug.
 */
class SmsMessage extends Model
{
    protected string $table = 'sms_messages';

    /** Give up after this many tries and leave the message as failed. */
    public const MAX_ATTEMPTS = 5;

    /**
     * How long to wait before each retry, in minutes, indexed by the number
     * of attempts already made. Short at first, because most failures are a
     * rate limit or a blip; long afterwards, because the rest are an empty
     * account or an outage, and neither is fixed by asking again at once.
     */
    private const BACKOFF = [1 => 2, 2 => 10, 3 => 30, 4 => 120];

    /** A message a worker claimed and then never finished is freed after this. */
    private const STALE_MINUTES = 15;

    /**
     * What makes a message ready to send.
     *
     * A message another worker has claimed is skipped until the claim goes
     * stale. That is what guards against the worst failure this table can
     * have: a run killed by a script timeout *after* the gateway accepted a
     * message but before the row was marked sent. Without the lock check the
     * next run would find it still queued and send it again, and the
     * customer would get the same text twice.
     *
     * `due_at` and `locked_at` are both stamped by PHP, so the moment they
     * are judged against is bound from PHP too rather than read out of
     * MySQL's NOW(). See Model::now(): two clocks either side of the
     * comparison would leave messages sitting in the queue for however much
     * the two disagree.
     */
    private const DUE = '`status` = \'queued\'
        AND `due_at` <= :due_now
        AND (`locked_at` IS NULL OR `locked_at` < :stale_before)';

    /** @return array{due_now:string, stale_before:string} */
    private static function dueParams(): array
    {
        return [
            'due_now'      => self::now(),
            'stale_before' => date('Y-m-d H:i:s', time() - self::STALE_MINUTES * 60),
        ];
    }

    public const STATUSES = [
        'queued'    => 'Queued',
        'sent'      => 'Sent',
        'failed'    => 'Failed',
        'cancelled' => 'Cancelled',
    ];

    /**
     * Put a message on the queue.
     *
     * @param array{recipient:string, body:string, event:string, audience?:string, reference?:?string} $message
     */
    public function queue(array $message): int
    {
        return $this->create([
            'recipient' => $message['recipient'],
            'body'      => $message['body'],
            'event'     => $message['event'],
            'audience'  => ($message['audience'] ?? 'client') === 'company' ? 'company' : 'client',
            'reference' => $message['reference'] ?? null,
            'status'    => 'queued',
            'due_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Write down a message that has already gone out, bypassing the queue.
     *
     * The test message on the admin screen is sent directly, because the
     * point of a test is an answer now rather than in a minute. It still
     * costs a unit and still belongs in the record: without this, the one
     * message somebody is most likely to want to point at later — "I sent
     * a test at four o'clock and nothing arrived" — would be the only one
     * missing from the log, and the day's spend would understate itself.
     *
     * @param array{recipient:string, body:string, event:string, audience?:string, reference?:?string} $message
     * @param array{ok:bool, id:?string, units:?float, error:?string}                                  $result
     */
    public function record(array $message, array $result): int
    {
        $now = self::now();

        return $this->create([
            'recipient'   => $message['recipient'],
            'body'        => $message['body'],
            'event'       => $message['event'],
            'audience'    => ($message['audience'] ?? 'client') === 'company' ? 'company' : 'client',
            'reference'   => $message['reference'] ?? null,
            'status'      => $result['ok'] ? 'sent' : 'failed',
            'attempts'    => 1,
            'due_at'      => $now,
            'sent_at'     => $result['ok'] ? $now : null,
            'provider_id' => $result['id'] ?? null,
            'units'       => $result['units'] ?? null,
            'last_error'  => $result['ok'] ? null : mb_substr((string) ($result['error'] ?? ''), 0, 255),
        ]);
    }

    /**
     * The messages that are ready to go, oldest first.
     *
     * The limit matters: Shanfix allows 60 sends a minute and the worker runs
     * every minute, so a batch is kept comfortably under that. A backlog
     * drains over several runs rather than being refused wholesale.
     */
    public function due(int $limit = 40): array
    {
        return $this->db()->all(
            'SELECT * FROM `sms_messages` WHERE ' . self::DUE . ' ORDER BY `id` ASC LIMIT ' . max(1, $limit),
            self::dueParams()
        );
    }

    public function countDue(): int
    {
        return $this->count(self::DUE, self::dueParams());
    }

    /**
     * How many seconds the longest-waiting due message has been waiting,
     * or null if nothing is due.
     *
     * This is how the admin screen tells whether the cron job is running.
     * Credentials can be perfect and messages still never arrive, because
     * nothing is draining the queue — and that failure is silent, since
     * there is no error anywhere: the rows simply sit there. A number that
     * keeps climbing says so plainly.
     */
    public function oldestDueAge(): ?int
    {
        $oldest = $this->db()->value(
            'SELECT MIN(`due_at`) FROM `sms_messages` WHERE ' . self::DUE,
            self::dueParams()
        );

        return $oldest === null ? null : max(0, time() - (int) strtotime((string) $oldest));
    }

    /** Mark a message as being sent right now, before the attempt is made. */
    public function claim(int $id): void
    {
        $this->db()->run(
            'UPDATE `sms_messages` SET `locked_at` = :now, `attempts` = `attempts` + 1 WHERE `id` = :id',
            ['now' => self::now(), 'id' => $id]
        );
    }

    /** @param array{id:?string, units:?float} $result */
    public function markSent(int $id, array $result): void
    {
        $this->updateById($id, [
            'status'      => 'sent',
            'sent_at'     => date('Y-m-d H:i:s'),
            'provider_id' => $result['id'] ?? null,
            'units'       => $result['units'] ?? null,
            'locked_at'   => null,
            'last_error'  => null,
        ]);
    }

    /**
     * Record a failed attempt, scheduling another if one could help.
     *
     * @return bool true if it will be tried again
     */
    public function markFailed(int $id, string $error, bool $retryable, int $attempts): bool
    {
        $again = $retryable && $attempts < self::MAX_ATTEMPTS;

        $this->updateById($id, [
            'status'     => $again ? 'queued' : 'failed',
            'due_at'     => $again
                ? date('Y-m-d H:i:s', time() + (self::BACKOFF[$attempts] ?? 120) * 60)
                : date('Y-m-d H:i:s'),
            'locked_at'  => null,
            'last_error' => mb_substr($error, 0, 255),
        ]);

        return $again;
    }

    /**
     * Free messages a worker claimed and never came back to — killed by a
     * script timeout, usually. Without this they would sit as queued with a
     * lock nobody holds.
     */
    public function releaseStale(): int
    {
        return $this->db()->run(
            "UPDATE `sms_messages`
                SET `locked_at` = NULL
              WHERE `status` = 'queued'
                AND `locked_at` IS NOT NULL
                AND `locked_at` < :stale_before",
            ['stale_before' => self::dueParams()['stale_before']]
        )->rowCount();
    }

    /** Put a failed or cancelled message back on the queue, by hand. */
    public function requeue(int $id): void
    {
        $this->updateById($id, [
            'status'     => 'queued',
            'attempts'   => 0,
            'due_at'     => date('Y-m-d H:i:s'),
            'locked_at'  => null,
            'last_error' => null,
        ]);
    }

    /** Stop trying to send something, without deleting the record of it. */
    public function cancel(int $id): void
    {
        $this->updateById($id, ['status' => 'cancelled', 'locked_at' => null]);
    }

    /** Newest first, optionally narrowed to one status, for the admin screen. */
    public function forAdmin(?string $status = null, int $limit = 200): array
    {
        $where  = '1';
        $params = [];

        if ($status !== null && array_key_exists($status, self::STATUSES)) {
            $where            = '`status` = :status';
            $params['status'] = $status;
        }

        return $this->db()->all(
            "SELECT * FROM `sms_messages` WHERE {$where} ORDER BY `id` DESC LIMIT " . max(1, $limit),
            $params
        );
    }

    /** Every message about one job, oldest first. */
    public function forReference(string $reference): array
    {
        return $this->db()->all(
            'SELECT * FROM `sms_messages` WHERE `reference` = :r ORDER BY `id` ASC',
            ['r' => $reference]
        );
    }

    /** @return array<string,int> counts by status, plus 'all' */
    public function counts(): array
    {
        $counts = ['all' => $this->count()];

        foreach (array_keys(self::STATUSES) as $status) {
            $counts[$status] = $this->count('`status` = :s', ['s' => $status]);
        }

        return $counts;
    }

    /** Units spent since midnight, for the admin screen. */
    public function unitsToday(): float
    {
        return (float) $this->db()->value(
            "SELECT COALESCE(SUM(`units`), 0) FROM `sms_messages`
              WHERE `status` = 'sent' AND `sent_at` >= CURDATE()"
        );
    }

    /**
     * Drop messages that were delivered long enough ago to be of no further
     * use, so the table does not grow without end. Failures are kept: they
     * are the ones somebody may still need to explain.
     */
    public function prune(int $days = 180): int
    {
        return $this->db()->run(
            "DELETE FROM `sms_messages`
              WHERE `status` = 'sent'
                AND `sent_at` < :before",
            ['before' => date('Y-m-d H:i:s', time() - max(1, $days) * 86400)]
        )->rowCount();
    }
}
