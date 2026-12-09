<?php
namespace App\Core;

use App\Models\SmsMessage;
use Throwable;

/**
 * Takes due messages off the queue and sends them.
 *
 * This used to live inside bin/sms-worker.php, which was fine while cron
 * was the only thing that ever drained the queue. The admin screen now has
 * a Send now button as well, and two copies of "claim it, send it, record
 * what happened, decide whether to retry" would drift apart within a month
 * -- and the copy that drifted would be the one nobody tested, because it
 * only runs at 3am.
 *
 * The named lock is the important part. Cron runs every minute and somebody
 * can press Send now in the middle of one, so both go through the same
 * lock, and whichever arrives second stands down rather than sending the
 * same message twice. GET_LOCK with a timeout of 0 means stand down
 * immediately: waiting would just mean sending everything twice, later.
 */
final class SmsRunner
{
    /** How many to take in one pass. Well inside Shanfix's 60 a minute. */
    public const BATCH = 40;

    /**
     * Shared with bin/sms-worker.php. Changing it here without changing it
     * there would let cron and the button send the same message twice.
     */
    public const LOCK = 'tackrack_sms_worker';

    /**
     * Drain the queue.
     *
     * @param int           $limit      most messages to attempt
     * @param callable|null $onEach     fn(string $outcome, array $message, ?string $error)
     * @param int           $maxSeconds stop after this long; 0 for no limit.
     *                                  A web request cannot sit there for
     *                                  forty gateway timeouts, so the button
     *                                  passes a budget and the rest waits
     *                                  for the next pass.
     *
     * @return array{ran:bool, sent:int, failed:int, retrying:int, freed:int, pruned:int, error:?string}
     */
    public static function drain(
        int $limit = self::BATCH,
        ?callable $onEach = null,
        int $maxSeconds = 0
    ): array {
        $out = [
            'ran'      => false,
            'sent'     => 0,
            'failed'   => 0,
            'retrying' => 0,
            'freed'    => 0,
            'pruned'   => 0,
            'error'    => null,
        ];

        $pdo   = Database::instance()->pdo();
        $queue = new SmsMessage();

        if ((int) $pdo->query("SELECT GET_LOCK('" . self::LOCK . "', 0)")->fetchColumn() !== 1) {
            return $out;
        }

        $out['ran'] = true;
        $started    = time();

        try {
            // A run killed mid-flight leaves messages claimed. Freeing them
            // here is what stops one crash stalling the queue for ever.
            $out['freed'] = $queue->releaseStale();

            $gateway = new Sms();

            foreach ($queue->due($limit) as $message) {
                if ($maxSeconds > 0 && time() - $started >= $maxSeconds) {
                    break;
                }

                $id       = (int) $message['id'];
                $attempts = (int) $message['attempts'] + 1;

                // Claimed before the attempt, so a message that kills the
                // process shows as in-flight rather than being retried for
                // ever against a gateway that may already have accepted it.
                $queue->claim($id);

                $result = $gateway->send((string) $message['recipient'], (string) $message['body']);

                if ($result['ok']) {
                    $queue->markSent($id, $result);
                    $out['sent']++;
                    $onEach && $onEach('sent', $message, null);
                    continue;
                }

                $again = $queue->markFailed(
                    $id,
                    (string) $result['error'],
                    (bool) $result['retryable'],
                    $attempts
                );

                if ($again) {
                    $out['retrying']++;
                    $onEach && $onEach('retry', $message, (string) $result['error']);
                } else {
                    $out['failed']++;
                    $onEach && $onEach('failed', $message, (string) $result['error']);
                }
            }

            if ($out['sent'] > 0) {
                $out['pruned'] = $queue->prune();
            }
        } catch (Throwable $e) {
            Sms::log('Runner error: ' . $e->getMessage());
            $out['error'] = $e->getMessage();
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('" . self::LOCK . "')");
        }

        return $out;
    }
}
