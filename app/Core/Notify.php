<?php
namespace App\Core;

use App\Models\Order;
use App\Models\SmsMessage;
use Throwable;

/**
 * Who gets told what, and in what words.
 *
 * Controllers call one method here when something happens — a quote was
 * requested, a repair is ready — and this class works out whether that
 * notification is switched on, who should receive it, and what the message
 * should say. It then puts the messages on the queue and returns. Nothing is
 * sent from here; bin/sms-worker.php does that under cron.
 *
 * Two rules hold throughout:
 *
 *   - Nothing here ever throws. These calls sit in the middle of a checkout
 *     or an enquiry form, and a mistyped telephone number must not be able
 *     to cost us the order it was attached to.
 *   - Copy is plain ASCII and written to fit 160 characters. A curly quote
 *     pasted into a template would drop every message carrying it to 70
 *     characters a segment and double the bill for no visible gain.
 *
 * Each event returns the number of messages queued, which is what the admin
 * screens use to say "and the customer has been texted".
 */
class Notify
{
    // =================================================================
    //  Quotes
    // =================================================================

    /** A customer has sent in a quote request. */
    public static function quoteRequested(array $quote, int $itemCount): int
    {
        $ref   = (string) ($quote['reference'] ?? '');
        $name  = (string) ($quote['customer_name'] ?? $quote['name'] ?? '');
        $phone = (string) ($quote['phone'] ?? '');
        $items = $itemCount === 1 ? '1 item' : $itemCount . ' items';

        $queued = self::toCompany('quote.requested', $ref, self::line([
            'New quote request ' . $ref . ' -',
            self::plain($name) . ',',
            self::readable($phone) . '.',
            $items . '.',
            self::clause($quote['location'] ?? null),
        ]));

        return $queued + self::toClient($phone, 'quote.requested', $ref, self::line([
            'Hi ' . self::firstName($name) . ',',
            self::brand() . ' has your quote request ' . $ref . ' for ' . $items . '.',
            'We will send you prices shortly.',
            self::callUs(),
        ]));
    }

    /** Somebody in the office has moved a quote along. */
    public static function quoteStatus(array $quote): int
    {
        $ref   = (string) ($quote['reference'] ?? '');
        $name  = self::firstName((string) ($quote['customer_name'] ?? $quote['name'] ?? ''));
        $brand = self::brand();

        $body = match ((string) ($quote['status'] ?? '')) {
            'in_review' => "Hi {$name}, we are pricing your {$brand} quote {$ref} now and will come back to you shortly.",
            'quoted'    => self::line([
                "Hi {$name}, your {$brand} quote {$ref} is ready and we have emailed you the prices.",
                self::callUs('to confirm or to ask us anything.'),
            ]),
            'won'       => "Hi {$name}, thank you for confirming quote {$ref}. We are preparing it now and will be in touch. {$brand}.",
            default     => null,   // 'new' and 'closed' are not worth a text
        };

        return $body === null ? 0 : self::toClient((string) ($quote['phone'] ?? ''), 'quote.' . $quote['status'], $ref, $body);
    }

    // =================================================================
    //  Contact enquiries
    // =================================================================

    /** Somebody has used the contact form. */
    public static function contactReceived(array $message): int
    {
        $name    = (string) ($message['name'] ?? '');
        $phone   = (string) ($message['phone'] ?? '');
        $subject = trim((string) ($message['subject'] ?? ''));

        // The enquiry has no reference of its own, so the company alert
        // carries whatever will help somebody ring back: a number if we were
        // given one, the email address otherwise.
        $reach = $phone !== '' ? self::readable($phone) : (string) ($message['email'] ?? '');

        $queued = self::toCompany('contact.received', null, self::line([
            'New enquiry -',
            self::plain($name) . ',',
            $reach . '.',
            $subject !== '' ? self::plain(excerpt($subject, 60)) : '',
        ]));

        return $queued + self::toClient($phone, 'contact.received', null, self::line([
            'Hi ' . self::firstName($name) . ',',
            'thank you for your message to ' . self::brand() . '.',
            'We have it and will reply shortly.',
            self::callUs('if it is urgent.'),
        ]));
    }

    // =================================================================
    //  Repairs
    // =================================================================

    public static function repairRequested(array $repair): int
    {
        $ref   = (string) ($repair['reference'] ?? '');
        $name  = (string) ($repair['name'] ?? '');
        $phone = (string) ($repair['phone'] ?? '');
        $item  = self::itemName($repair);

        $urgency = in_array((string) ($repair['urgency'] ?? ''), ['urgent', 'competition'], true)
            ? ucfirst((string) $repair['urgency']) . '.'
            : '';

        $queued = self::toCompany('repair.requested', $ref, self::line([
            'New repair request ' . $ref . ' -',
            self::plain($name) . ',',
            self::readable($phone) . '.',
            self::plain($item) . '.',
            $urgency,
        ]));

        return $queued + self::toClient($phone, 'repair.requested', $ref, self::line([
            'Hi ' . self::firstName($name) . ',',
            self::brand() . ' has your repair request ' . $ref . ' for your ' . $item . '.',
            'We will assess it and come back to you with a quote.',
        ]));
    }

    public static function repairStatus(array $repair): int
    {
        $ref   = (string) ($repair['reference'] ?? '');
        $name  = self::firstName((string) ($repair['name'] ?? ''));
        $item  = self::itemName($repair);
        $brand = self::brand();
        $ready = !empty($repair['estimated_ready']) ? pretty_date((string) $repair['estimated_ready']) : '';

        $body = match ((string) ($repair['status'] ?? '')) {
            'assessing'   => "Hi {$name}, we are assessing your {$item}, ref {$ref}, and will send you a quote shortly. {$brand}.",
            'quoted'      => self::line([
                "Hi {$name}, the quote for your {$item} is ready, ref {$ref}, and we have emailed it to you.",
                self::callUs('to approve it.'),
            ]),
            'approved'    => "Hi {$name}, thank you for approving the repair to your {$item}. It goes into the workshop now. Ref {$ref}.",
            'in_progress' => self::line([
                "Hi {$name}, work has started on your {$item}, ref {$ref}.",
                $ready !== '' ? "We expect it ready around {$ready}." : '',
            ]),
            'ready'       => self::line([
                "Hi {$name}, your {$item} is repaired and ready to collect from {$brand}. Ref {$ref}.",
                self::callUs(),
            ]),
            'cancelled'   => self::line([
                "Hi {$name}, your repair request {$ref} has been cancelled.",
                self::callUs('if that is not right.'),
            ]),
            // 'new' is covered by repairRequested, and nobody needs a text to
            // say they have collected the thing they are holding.
            default       => null,
        };

        return $body === null ? 0 : self::toClient((string) ($repair['phone'] ?? ''), 'repair.' . $repair['status'], $ref, $body);
    }

    // =================================================================
    //  Saddle fitting bookings
    // =================================================================

    public static function bookingRequested(array $booking): int
    {
        $ref   = (string) ($booking['reference'] ?? '');
        $name  = (string) ($booking['name'] ?? '');
        $phone = (string) ($booking['phone'] ?? '');

        $when = !empty($booking['preferred_date'])
            ? pretty_date((string) $booking['preferred_date'])
            : '';

        $where = (int) ($booking['at_yard'] ?? 0) === 1
            ? 'At the yard' . (!empty($booking['location']) ? ', ' . self::plain((string) $booking['location']) : '') . '.'
            : 'At the shop.';

        $queued = self::toCompany('booking.requested', $ref, self::line([
            'New fitting booking ' . $ref . ' -',
            self::plain($name) . ',',
            self::readable($phone) . '.',
            $when !== '' ? 'Wants ' . $when . '.' : '',
            $where,
        ]));

        return $queued + self::toClient($phone, 'booking.requested', $ref, self::line([
            'Hi ' . self::firstName($name) . ',',
            self::brand() . ' has your saddle fitting request ' . $ref . '.',
            'We will confirm the time with you shortly.',
        ]));
    }

    /**
     * A booking has been confirmed, scheduled or called off.
     *
     * $when is passed in rather than read from the row because the admin
     * screen has already worked out the sentence it is showing the customer
     * on screen, and the text should not disagree with the email.
     */
    public static function bookingStatus(array $booking, string $when = ''): int
    {
        $ref   = (string) ($booking['reference'] ?? '');
        $name  = self::firstName((string) ($booking['name'] ?? ''));
        $brand = self::brand();

        $where = (int) ($booking['at_yard'] ?? 0) === 1 && !empty($booking['location'])
            ? ' at ' . self::plain((string) $booking['location'])
            : ' at the shop';

        $body = match ((string) ($booking['status'] ?? '')) {
            'confirmed', 'scheduled' => self::line([
                "Hi {$name}, your {$brand} saddle fitting is confirmed for "
                    . ($when !== '' ? self::plain($when) : 'the time we agreed') . $where . '.',
                "Ref {$ref}.",
                self::callUs('to change it.'),
            ]),
            'cancelled' => self::line([
                "Hi {$name}, your saddle fitting {$ref} has been cancelled.",
                self::callUs('to rebook.'),
            ]),
            default     => null,
        };

        return $body === null ? 0 : self::toClient((string) ($booking['phone'] ?? ''), 'booking.' . $booking['status'], $ref, $body);
    }

    // =================================================================
    //  Orders and payments
    // =================================================================

    public static function orderPlaced(array $order): int
    {
        $ref   = (string) ($order['reference'] ?? '');
        $name  = (string) ($order['customer_name'] ?? $order['name'] ?? '');
        $phone = (string) ($order['phone'] ?? '');
        $total = money($order['total'] ?? 0);

        $queued = self::toCompany('order.placed', $ref, self::line([
            'New order ' . $ref . ' -',
            self::plain($name) . ',',
            self::readable($phone) . '.',
            $total . '.',
            self::deliveryWord($order) . '.',
            ucfirst((string) (Order::PAYMENT_STATUSES[$order['payment_status'] ?? ''] ?? 'Unpaid')) . '.',
        ]));

        $paid = (string) ($order['payment_status'] ?? '') === 'paid';

        return $queued + self::toClient($phone, 'order.placed', $ref, self::line([
            'Hi ' . self::firstName($name) . ',',
            'thank you for your ' . self::brand() . ' order ' . $ref . ', ' . $total . '.',
            $paid
                ? 'We are preparing it now.'
                : 'We will confirm it as soon as payment reaches us.',
        ]));
    }

    public static function orderStatus(array $order): int
    {
        $ref     = (string) ($order['reference'] ?? '');
        $name    = self::firstName((string) ($order['customer_name'] ?? $order['name'] ?? ''));
        $brand   = self::brand();
        $collect = (string) ($order['delivery_method'] ?? '') === 'collect';

        $body = match ((string) ($order['status'] ?? '')) {
            'confirmed'  => "Hi {$name}, your {$brand} order {$ref} is confirmed and we are preparing it now.",
            'processing' => "Hi {$name}, your {$brand} order {$ref} is being prepared.",
            'dispatched' => self::line([
                $collect
                    ? "Hi {$name}, your {$brand} order {$ref} is ready to collect from the shop."
                    : "Hi {$name}, your {$brand} order {$ref} is on its way by " . self::deliveryWord($order) . '.',
                self::callUs(),
            ]),
            'completed'  => "Hi {$name}, your {$brand} order {$ref} is complete. Thank you for your custom.",
            'cancelled'  => self::line([
                "Hi {$name}, your {$brand} order {$ref} has been cancelled.",
                self::callUs('if you have any question.'),
            ]),
            default      => null,   // 'pending' is the state orderPlaced already covered
        };

        return $body === null ? 0 : self::toClient((string) ($order['phone'] ?? ''), 'order.' . $order['status'], $ref, $body);
    }

    /** Money has arrived against an order — M-Pesa, or entered by hand. */
    public static function paymentReceived(array $order, float $amount): int
    {
        $ref     = (string) ($order['reference'] ?? '');
        $name    = (string) ($order['customer_name'] ?? $order['name'] ?? '');
        $phone   = (string) ($order['phone'] ?? '');
        $balance = max(0, (float) ($order['total'] ?? 0) - (float) ($order['amount_paid'] ?? $amount));

        $queued = self::toCompany('payment.received', $ref, self::line([
            'Payment ' . money($amount) . ' received for ' . $ref . ' -',
            self::plain($name) . '.',
            $balance > 0 ? 'Balance ' . money($balance) . '.' : 'Paid in full.',
        ]));

        return $queued + self::toClient($phone, 'payment.received', $ref, self::line([
            'Hi ' . self::firstName($name) . ',',
            'we have received ' . money($amount) . ' for order ' . $ref . '. Thank you.',
            $balance > 0
                ? 'Balance outstanding ' . money($balance) . '.'
                : 'Your order is paid in full and we are preparing it.',
        ]));
    }

    // =================================================================
    //  Dispatch
    // =================================================================

    /**
     * The numbers that should hear about a new enquiry.
     *
     * The shop's own published number is always included — it is the number
     * the business already answers on, and having to retype it in a second
     * place would be an odd thing to ask. Anything in `sms_notify_numbers`
     * is added to it, one per line, so a manager or a second branch can be
     * copied in without touching the public contact details.
     *
     * A number that is not a usable mobile — the landline, a typo — is
     * dropped rather than queued to fail.
     *
     * @return string[] in 2547XXXXXXXX form, without repeats
     */
    public static function companyNumbers(): array
    {
        $raw = array_merge(
            [(string) setting('contact_phone', '')],
            preg_split('/[\r\n,;]+/', (string) setting('sms_notify_numbers', '')) ?: []
        );

        $numbers = [];

        foreach ($raw as $candidate) {
            $candidate = trim($candidate);

            if ($candidate === '') {
                continue;
            }

            try {
                $numbers[] = Sms::normalisePhone($candidate);
            } catch (Throwable) {
                // Not a mobile number. The landline lives in contact_phone on
                // plenty of sites, so this is expected rather than an error.
            }
        }

        return array_values(array_unique($numbers));
    }

    /**
     * Queue an alert to the shop.
     *
     * One switch covers all of them. There were five — quotes, contact
     * enquiries, repairs, bookings, orders — and no shop wants to hear
     * about a quote request but not about a contact enquiry. The
     * distinction was easy to write rather than useful to have, and five
     * switches to read before trusting that an alert will arrive is worse
     * than one.
     */
    private static function toCompany(string $event, ?string $reference, string $body): int
    {
        // Switched off deliberately is a choice and says nothing. Not set up
        // is a fault, and counts: an enquiry arrived that nobody was told
        // about, and that must not pass without trace.
        if (!Sms::enabled()) {
            Sms::noteSkipped();
            return 0;
        }

        if (setting('sms_notify_us', '1') !== '1') {
            return 0;
        }

        $queued = 0;

        foreach (self::companyNumbers() as $number) {
            $queued += self::push($number, $event, $reference, $body, 'company');
        }

        return $queued;
    }

    /** Queue a message to the customer, if we have a mobile number for them. */
    private static function toClient(string $phone, string $event, ?string $reference, string $body): int
    {
        // As above: a customer who was never told their request arrived is
        // the same fault seen from the other side.
        if (!Sms::enabled()) {
            Sms::noteSkipped();
            return 0;
        }

        if (setting('sms_notify_customers', '1') !== '1') {
            return 0;
        }

        try {
            $number = Sms::normalisePhone($phone);
        } catch (Throwable) {
            // They gave us a landline or nothing at all. The email still goes.
            return 0;
        }

        return self::push($number, $event, $reference, $body, 'client');
    }

    /**
     * Write one row to the queue.
     *
     * Wrapped because this is the only part that touches the database, and a
     * notification failing is never a reason to fail the thing it was
     * notifying about.
     */
    private static function push(string $number, string $event, ?string $reference, string $body, string $audience): int
    {
        $body = Sms::fit($body);

        if ($body === '') {
            return 0;
        }

        try {
            (new SmsMessage())->queue([
                'recipient' => $number,
                'body'      => $body,
                'event'     => $event,
                'audience'  => $audience,
                'reference' => $reference,
            ]);

            return 1;
        } catch (Throwable $e) {
            Sms::log("Could not queue {$event} to {$number}: " . $e->getMessage());
            return 0;
        }
    }

    // =================================================================
    //  Wording
    // =================================================================

    /** Join the parts of a message, dropping any that came out empty. */
    private static function line(array $parts): string
    {
        return trim((string) preg_replace('/\s+/', ' ', implode(' ', array_filter($parts, static fn ($p) => trim((string) $p) !== ''))));
    }

    private static function brand(): string
    {
        return self::plain((string) setting('site_name', 'Tack Rack'));
    }

    /** "Call 0722 763 279." — omitted entirely if we have no number to give. */
    private static function callUs(string $tail = 'if you need us.'): string
    {
        $phone = trim((string) setting('contact_phone', ''));

        return $phone === '' ? '' : 'Call ' . self::readable($phone) . ' ' . $tail;
    }

    private static function firstName(string $name): string
    {
        $first = self::plain(trim(explode(' ', trim($name))[0] ?? ''));

        return $first === '' ? 'there' : $first;
    }

    /** What to call the thing being repaired. */
    private static function itemName(array $repair): string
    {
        $item = trim((string) ($repair['item_type'] ?? ''));

        return self::plain(strtolower($item) !== '' && strtolower($item) !== 'other' ? strtolower($item) : 'item');
    }

    private static function deliveryWord(array $order): string
    {
        return match ((string) ($order['delivery_method'] ?? '')) {
            'collect' => 'Collection',
            'nairobi' => 'Nairobi delivery',
            'courier' => 'courier',
            default   => 'Delivery',
        };
    }

    /**
     * A number as a person would read it out, not as the gateway wants it.
     * Staff alerts are read by people who will want to ring back, and
     * 254722123456 is harder to dial from a glance than 0722 123 456.
     */
    private static function readable(string $phone): string
    {
        try {
            $national = '0' . substr(Sms::normalisePhone($phone), 3);
        } catch (Throwable) {
            return self::plain($phone);
        }

        return trim(substr($national, 0, 4) . ' ' . substr($national, 4, 3) . ' ' . substr($national, 7));
    }

    /**
     * Reduce text to the plain ASCII that keeps a message at 160 characters
     * a segment rather than 70.
     *
     * Customers' own words reach these templates — a name with an accent, a
     * subject line pasted out of Word complete with curly quotes and an
     * em dash — and one such character would double the cost of the whole
     * message. The common offenders are replaced with their ASCII
     * equivalents and anything still outside the range is dropped.
     */
    private static function plain(string $text): string
    {
        $text = strtr($text, [
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'",
            "\u{201C}" => '"', "\u{201D}" => '"',
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{2212}" => '-',
            "\u{2026}" => '...', "\u{00A0}" => ' ', "\u{2022}" => '-',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'å' => 'a',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'ø' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ñ' => 'n', 'ç' => 'c', 'ß' => 'ss',
            'É' => 'E', 'Á' => 'A', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ñ' => 'N', 'Ç' => 'C',
        ]);

        return trim((string) preg_replace('/[^\x20-\x7E]/', '', $text));
    }

    /** A trailing optional clause: "Nairobi." or nothing at all. */
    private static function clause($value): string
    {
        $value = self::plain(trim((string) $value));

        return $value === '' ? '' : $value . '.';
    }
}
