<?php
namespace App\Core;

use App\Models\Setting;
use RuntimeException;

/**
 * Shanfix SMS — the gateway that carries our text messages.
 *
 * This class is only the wire. It knows how to hand one message to Shanfix
 * and how to read the answer; it has no opinion about when a message should
 * be sent or what it should say. App\Core\Notify decides that, and
 * bin/sms-worker.php is what actually calls send().
 *
 * Nothing here is called during a customer's request. Messages are queued to
 * `sms_messages` and sent by cron, so a gateway that is slow, out of credit
 * or unreachable cannot delay a form submission or lose an enquiry.
 *
 * Credentials live in Admin → Text messages.
 */
class Sms
{
    /** Shanfix refuses anything longer: six segments. */
    public const MAX_LENGTH = 918;

    private string $base;
    private string $clientId;
    private string $apiKey;
    private string $senderId;

    public function __construct()
    {
        $this->base     = self::baseUrl();
        $this->clientId = trim((string) Setting::get('sms_client_id', ''));
        $this->apiKey   = trim((string) Setting::get('sms_api_key', ''));
        $this->senderId = trim((string) Setting::get('sms_sender_id', ''));
    }

    /**
     * Where Shanfix lives, as the root of the installation.
     *
     * The setting is filled in by hand, so accept the obvious variations —
     * a trailing slash, or the API path already included — and reduce them
     * all to a bare origin.
     */
    public static function baseUrl(): string
    {
        $url = trim((string) Setting::get('sms_base_url', ''));

        if ($url === '') {
            return '';
        }

        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }

        $url = rtrim($url, '/');

        // "https://sms.example.com/api/v1" and ".../api/v1/sendsms.php" both
        // mean the same installation as "https://sms.example.com".
        $url = preg_replace('#/api/v1(/[a-z0-9_-]+\.php)?$#i', '', $url) ?? $url;

        return rtrim($url, '/');
    }

    /** True when there is enough in Settings to attempt a send. */
    public static function configured(): bool
    {
        return self::baseUrl() !== ''
            && trim((string) Setting::get('sms_client_id', '')) !== ''
            && trim((string) Setting::get('sms_api_key', '')) !== '';
    }

    /** True when SMS is both switched on and configured. */
    public static function enabled(): bool
    {
        return Setting::get('sms_enabled', '0') === '1' && self::configured();
    }

    /**
     * Normalise a Kenyan number to the 2547XXXXXXXX / 2541XXXXXXXX form.
     *
     * Shanfix normalises too, but we do it before storing so that the same
     * handset typed three different ways is one recipient in our records,
     * and so a number that could never work is rejected at the door rather
     * than after it has been queued.
     *
     * @throws RuntimeException when the number is not a usable mobile number
     */
    public static function normalisePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (str_starts_with($digits, '254')) {
            $national = substr($digits, 3);
        } elseif (str_starts_with($digits, '0')) {
            $national = substr($digits, 1);
        } elseif (strlen($digits) === 9) {
            $national = $digits;
        } else {
            throw new RuntimeException('That does not look like a Kenyan mobile number.');
        }

        if (preg_match('/^[71]\d{8}$/', $national) !== 1) {
            throw new RuntimeException('Enter a mobile number, for example 0722 123 456.');
        }

        return '254' . $national;
    }

    /**
     * How many segments a message will be charged as.
     *
     * A plain GSM message fits 160 characters, or 153 each once it has to be
     * split and carry a joining header. Anything outside that alphabet — a
     * curly quote or a dash pasted in from Word is the usual culprit — drops
     * the whole message to the 70/67 of UCS-2, which is why copy is written
     * in plain ASCII and why the admin screen shows this number.
     */
    public static function segments(string $message): int
    {
        $length  = mb_strlen($message);
        $unicode = preg_match('/^[\x20-\x7E\r\n]*$/', $message) !== 1;

        [$single, $multi] = $unicode ? [70, 67] : [160, 153];

        return $length <= $single ? max(1, (int) ceil($length / $single)) : (int) ceil($length / $multi);
    }

    /**
     * Trim a message to something the gateway will accept.
     *
     * Truncation is a last resort — every template is written to fit — but a
     * customer's own words can end up inside one (a long subject line, say),
     * and a refused message is worse than a shortened one.
     */
    public static function fit(string $message): string
    {
        $message = trim((string) preg_replace('/[ \t]+/', ' ', str_replace(["\r\n", "\r"], "\n", $message)));

        return mb_strlen($message) <= self::MAX_LENGTH
            ? $message
            : rtrim(mb_substr($message, 0, self::MAX_LENGTH - 1)) . '…';
    }

    /**
     * Send one message.
     *
     * Deliberately returns a result instead of throwing: the only caller is
     * the queue worker, and what it needs to know is not merely that a send
     * failed but whether trying again could ever help. A wrong number or a
     * rejected credential will fail identically forever; a rate limit, a
     * timeout or a gateway with no credit will not.
     *
     * @return array{ok:bool, id:?string, units:?float, balance:?float, error:?string, retryable:bool}
     */
    public function send(string $to, string $message): array
    {
        if (!self::enabled()) {
            return self::failure('SMS is switched off or not configured.', false);
        }

        $payload = ['to' => $to, 'message' => self::fit($message)];

        // Omitted, Shanfix falls back to the account's first approved
        // sender ID, which is the sensible default for a single-brand account.
        if ($this->senderId !== '') {
            $payload['sender_id'] = $this->senderId;
        }

        return $this->post('/api/v1/sendsms.php', $payload);
    }

    /**
     * What the account has left to spend, or null if it cannot be read.
     * Shown on the admin SMS screen so nobody discovers an empty account
     * by way of customers not being told their repair is ready.
     *
     * @return array{units:float, currency:string, client:string}|null
     */
    /**
     * Ask Shanfix who we are, keeping the reason when it says no.
     *
     * balance() answers "how much credit", and null covers every way that
     * can fail. The setup check needs the difference between "the server
     * could not be reached", "the credentials were refused" and "the
     * account is fine", because each has a different fix.
     *
     * @return array{ok:bool, id:?string, units:?float, balance:?float, error:?string, retryable:bool, raw:array}
     */
    public function probe(): array
    {
        if (!self::configured()) {
            return self::failure('The Shanfix address, client ID or API key is missing.', false);
        }

        return $this->post('/api/v1/balance.php', []);
    }

    public function balance(): ?array
    {
        if (!self::configured()) {
            return null;
        }

        $result = $this->post('/api/v1/balance.php', []);

        if (!$result['ok']) {
            return null;
        }

        return [
            'units'    => (float) ($result['raw']['sms_units'] ?? 0),
            'currency' => (string) ($result['raw']['currency'] ?? 'KES'),
            'client'   => (string) ($result['raw']['client_name'] ?? ''),
        ];
    }

    /**
     * POST to Shanfix and interpret the answer.
     *
     * @return array{ok:bool, id:?string, units:?float, balance:?float, error:?string, retryable:bool, raw:array}
     */
    private function post(string $path, array $payload): array
    {
        $ch = curl_init($this->base . $path);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Client-Id: ' . $this->clientId,
                'X-Api-Key: ' . $this->apiKey,
            ],
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $body   = curl_exec($ch);
        $errno  = curl_errno($ch);
        $error  = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        // Could not reach Shanfix at all. Always worth another attempt.
        if ($errno !== 0) {
            self::log("POST {$path} transport error: {$error}");
            return self::failure('Could not reach the SMS gateway: ' . $error, true);
        }

        $data = json_decode((string) $body, true);
        $data = is_array($data) ? $data : [];

        if (!empty($data['success'])) {
            self::log(sprintf(
                'POST %s -> ok%s',
                $path,
                isset($data['message_id']) ? ' id=' . $data['message_id'] : ''
            ));

            // Shanfix reports what is left on every successful call, so the
            // admin screen can show the credit without making its own
            // request and waiting on the network to draw a page.
            self::rememberBalance($data['remaining_units'] ?? $data['sms_units'] ?? null);

            // Something got through, so whatever was missed before is over.
            self::clearSkipped();

            return [
                'ok'        => true,
                'id'        => isset($data['message_id']) ? (string) $data['message_id'] : null,
                'units'     => isset($data['units_charged']) ? (float) $data['units_charged'] : null,
                'balance'   => isset($data['remaining_units']) ? (float) $data['remaining_units'] : null,
                'error'     => null,
                'retryable' => false,
                'raw'       => $data,
            ];
        }

        $message = (string) ($data['error'] ?? 'The SMS gateway refused the message.');

        // 429 is a rate limit and 5xx is the gateway having a bad moment:
        // both pass. A malformed body is likely a proxy or maintenance page
        // rather than Shanfix, so that passes too. 400 and 401 are our own
        // fault — a bad number, a bad key — and will fail the same way
        // forever, so they stop here rather than retrying for an hour.
        $retryable = $status === 429
            || $status >= 500
            || ($data === [] && $status !== 400 && $status !== 401);

        self::log("POST {$path} -> HTTP {$status} {$message}");

        return self::failure($message, $retryable, $status);
    }

    /** @return array{ok:bool, id:?string, units:?float, balance:?float, error:?string, retryable:bool, raw:array} */
    private static function failure(string $error, bool $retryable, int $status = 0): array
    {
        return [
            'ok'        => false,
            'id'        => null,
            'units'     => null,
            'balance'   => null,
            'error'     => $status > 0 ? "HTTP {$status}: {$error}" : $error,
            'retryable' => $retryable,
            'raw'       => [],
        ];
    }

    /**
     * Note the credit Shanfix last reported, and when.
     *
     * Kept so that the admin screen can show what is left without calling
     * out to Shanfix every time somebody opens it — a page that waits on
     * another server to render is a page that is sometimes broken. The
     * figure is refreshed by every message sent and by Check connection.
     */
    private static function rememberBalance($units): void
    {
        if ($units === null || !is_numeric($units)) {
            return;
        }

        try {
            Setting::put('sms_balance', (string) (float) $units);
            Setting::put('sms_balance_at', date('Y-m-d H:i:s'));
        } catch (\Throwable) {
            // Cosmetic. Never worth failing a send over.
        }
    }

    /**
     * Record that something wanted to send a text and could not, because
     * this was switched off or was never set up.
     *
     * Without this the failure is perfectly silent: an enquiry arrives, the
     * notification layer finds SMS disabled, returns 0, and nobody learns
     * anything. The first anyone knows is a customer asking why they never
     * heard back. A quote request that nobody was told about is exactly the
     * thing this system exists to prevent, so the near miss is counted and
     * shown on the Text messages screen.
     *
     * Deliberately not an exception and not a log file: it has to appear
     * where somebody is already looking.
     */
    public static function noteSkipped(): void
    {
        try {
            $count = (int) Setting::get('sms_skipped', '0');
            Setting::put('sms_skipped', (string) ($count + 1));
            Setting::put('sms_skipped_at', date('Y-m-d H:i:s'));
        } catch (\Throwable) {
            // Bookkeeping. Never worth failing an enquiry over.
        }
    }

    /**
     * How many notifications have gone unsent since this last worked.
     *
     * @return array{count:int, at:string}|null
     */
    public static function skipped(): ?array
    {
        $count = (int) Setting::get('sms_skipped', '0');
        $at    = (string) Setting::get('sms_skipped_at', '');

        return ($count < 1 || $at === '') ? null : ['count' => $count, 'at' => $at];
    }

    /**
     * Forget the near misses. Called when a message actually reaches
     * Shanfix, because that is the only proof the problem is over --
     * filling the credentials in is not, as a wrong key looks identical
     * until something is sent.
     */
    private static function clearSkipped(): void
    {
        try {
            if ((int) Setting::get('sms_skipped', '0') !== 0) {
                Setting::put('sms_skipped', '0');
                Setting::put('sms_skipped_at', '');
            }
        } catch (\Throwable) {
            // As above.
        }
    }

    /**
     * The last known credit, or null if we have never successfully spoken
     * to Shanfix.
     *
     * @return array{units:float, at:string}|null
     */
    public static function lastBalance(): ?array
    {
        $units = Setting::get('sms_balance', '');
        $at    = (string) Setting::get('sms_balance_at', '');

        return ($units === '' || $at === '')
            ? null
            : ['units' => (float) $units, 'at' => $at];
    }

    public static function log(string $line): void
    {
        $file = dirname(__DIR__, 2) . '/storage/logs/sms.log';
        $dir  = dirname($file);

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        @file_put_contents($file, '[' . date('Y-m-d H:i:s') . '] ' . $line . PHP_EOL, FILE_APPEND);
    }
}
