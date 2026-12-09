<?php
namespace App\Core;

/**
 * Minimal rule-based validator.
 *
 *   $v = new Validator($_POST);
 *   $v->require('name', 'Full name')->max('name', 150)
 *     ->require('email', 'Email')->email('email');
 *   if ($v->fails()) { ... $v->errors() ... }
 */
class Validator
{
    /**
     * The honeypot input's name, shared by the views so the trap and the
     * check can never drift apart. Nothing about it may resemble a field
     * a browser knows how to fill: no "website", "url", "address",
     * "company", "email" or "code".
     */
    public const HONEYPOT = 'tr_leave_blank';

    private array $data;
    private array $errors = [];

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function value(string $field, $default = null)
    {
        $value = $this->data[$field] ?? $default;
        return is_string($value) ? trim($value) : $value;
    }

    private function addError(string $field, string $message): void
    {
        // Keep only the first error per field - the form shows one line.
        if (!isset($this->errors[$field])) {
            $this->errors[$field] = $message;
        }
    }

    private function isBlank(string $field): bool
    {
        $value = $this->value($field);
        return $value === null || $value === '' || (is_array($value) && $value === []);
    }

    public function require(string $field, string $label): self
    {
        if ($this->isBlank($field)) {
            $this->addError($field, "{$label} is required.");
        }
        return $this;
    }

    public function email(string $field, string $label = 'Email address'): self
    {
        if (!$this->isBlank($field) && !filter_var($this->value($field), FILTER_VALIDATE_EMAIL)) {
            $this->addError($field, "{$label} does not look like a valid email address.");
        }
        return $this;
    }

    public function phone(string $field, string $label = 'Phone number'): self
    {
        if (!$this->isBlank($field)) {
            $digits = preg_replace('/\D+/', '', (string) $this->value($field));
            if (strlen($digits) < 7) {
                $this->addError($field, "{$label} does not look like a valid number.");
            }
        }
        return $this;
    }

    public function min(string $field, int $length, string $label): self
    {
        if (!$this->isBlank($field) && mb_strlen((string) $this->value($field)) < $length) {
            $this->addError($field, "{$label} must be at least {$length} characters.");
        }
        return $this;
    }

    public function max(string $field, int $length, string $label): self
    {
        if (!$this->isBlank($field) && mb_strlen((string) $this->value($field)) > $length) {
            $this->addError($field, "{$label} must be {$length} characters or fewer.");
        }
        return $this;
    }

    public function numeric(string $field, string $label): self
    {
        if (!$this->isBlank($field) && !is_numeric($this->value($field))) {
            $this->addError($field, "{$label} must be a number.");
        }
        return $this;
    }

    public function in(string $field, array $allowed, string $label): self
    {
        if (!$this->isBlank($field) && !in_array($this->value($field), $allowed, true)) {
            $this->addError($field, "{$label} is not a valid choice.");
        }
        return $this;
    }

    public function matches(string $field, string $otherField, string $label): self
    {
        if ($this->value($field) !== $this->value($otherField)) {
            $this->addError($field, "{$label} do not match.");
        }
        return $this;
    }

    /**
     * Reject submissions where the hidden honeypot field was filled in.
     *
     * The field must be named something a browser cannot classify. This was
     * once called `website`, which Chrome's autofill and every password
     * manager recognise as a URL field and fill from the saved profile —
     * so real customers were silently rejected on a field they could not
     * see, could not clear, and were never told about. The default name is
     * now deliberately meaningless to autofill; see the `honeypot` partial.
     *
     * Rejections are logged, because a trap that catches customers is
     * otherwise completely silent: the enquiry simply never arrives, and
     * nobody on either side knows it was thrown away.
     */
    public function honeypot(string $field = self::HONEYPOT): self
    {
        if ($this->isBlank($field)) {
            return $this;
        }

        self::logTrap($field, (string) $this->value($field), $this->data);

        $this->addError(
            '_spam',
            'That looked like an automated submission, so it was not sent. Please reload '
            . 'the page and try again, or call the shop and we will take the details down '
            . 'for you.'
        );

        return $this;
    }

    /**
     * Record a honeypot rejection, so a trap that starts catching people is
     * visible rather than inferred from enquiries that stopped arriving.
     *
     * The contact details are written down deliberately: if this turns out
     * to be a customer rather than a bot, the office can still call them
     * back instead of having lost them for good.
     */
    private static function logTrap(string $field, string $caught, array $data): void
    {
        $file = dirname(__DIR__, 2) . '/storage/logs/spam.log';
        $dir  = dirname($file);

        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $who = [];
        foreach (['name', 'email', 'phone'] as $key) {
            $value = trim((string) ($data[$key] ?? ''));
            if ($value !== '') {
                $who[] = $key . '=' . mb_substr($value, 0, 80);
            }
        }

        @file_put_contents(
            $file,
            '[' . date('Y-m-d H:i:s') . '] '
            . ($_SERVER['REQUEST_URI'] ?? '?') . ' '
            . $field . '="' . mb_substr($caught, 0, 120) . '" '
            . ($who === [] ? 'no contact details' : implode(' ', $who))
            . PHP_EOL,
            FILE_APPEND
        );
    }

    /**
     * The first error that belongs to no input on the form.
     *
     * Keys beginning with an underscore are form-level: `_spam` has no box
     * on screen to highlight. Telling somebody to correct the highlighted
     * fields when nothing is highlighted leaves them resubmitting the same
     * form for ever, so controllers show this message instead.
     */
    public function formError(): ?string
    {
        foreach ($this->errors as $field => $message) {
            if (str_starts_with((string) $field, '_')) {
                return $message;
            }
        }
        return null;
    }

    public function addManualError(string $field, string $message): self
    {
        $this->addError($field, $message);
        return $this;
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    public function passes(): bool
    {
        return $this->errors === [];
    }

    public function errors(): array
    {
        return $this->errors;
    }

    public function firstError(): ?string
    {
        return $this->errors === [] ? null : reset($this->errors);
    }
}
