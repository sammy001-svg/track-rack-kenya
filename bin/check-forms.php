<?php
/**
 * Check that the public forms accept real customers.
 *
 *   php bin/check-forms.php
 *
 * The bug this exists to prevent: the spam trap was a text input named
 * `website`, parked off-screen at left:-9999px. Chrome's autofill and
 * every password manager classify `website` as a URL field and fill it
 * from the saved profile — and a field at left:-9999px is still laid out,
 * so it is a candidate for filling like any other.
 *
 * The result was that customers with autofill switched on were refused on
 * every one of the six public forms: quote requests, contact, saddle
 * fittings, workshop repairs, checkout and registration. They were told
 * to "correct the highlighted fields" when nothing was highlighted,
 * because the error belonged to a field they could not see and the form
 * never rendered it. There was no log, so the enquiries did not go
 * anywhere or leave a trace. They were simply gone.
 *
 * Two invariants keep that shut, and both are checked here:
 *
 *   1. The trap's name is one no browser can classify, it is hidden with
 *      display:none, and every form gets it from the one shared partial.
 *   2. No validation error can be invisible. An error key beginning with
 *      an underscore belongs to no input, so controllers must surface it
 *      through formError() rather than the generic "highlighted fields"
 *      line — otherwise the customer is back in the same dead end.
 *
 * Nothing is written to the database and nothing is sent.
 *
 * Exits non-zero if anything is wrong, so it can gate a deploy.
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Validator;

$failed = 0;
$root   = dirname(__DIR__);

function heading(string $title): void
{
    echo PHP_EOL . '  ' . $title . PHP_EOL . '  ' . str_repeat('-', 62) . PHP_EOL;
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failed;
    $failed += $ok ? 0 : 1;
    printf('  %-46s %s' . PHP_EOL, $name, $ok ? 'ok' : 'FAIL  ' . $detail);
}

/** The six public forms, and the view that draws each one. */
const FORMS = [
    'quote request'  => 'quote-form.php',
    'contact'        => 'contact.php',
    'saddle fitting' => 'service-fitting.php',
    'repairs'        => 'service-repairs.php',
    'checkout'       => 'checkout.php',
    'registration'   => 'account-register.php',
];

/**
 * Field names a browser knows how to fill. Chrome fills a field when it
 * can classify the name into an address-profile, card or password type;
 * an unrecognised name is left alone. The honeypot's name must appear
 * nowhere in here, as a whole word or as a part.
 */
const AUTOFILLABLE = [
    'website', 'url', 'homepage', 'site', 'link',
    'name', 'email', 'mail', 'phone', 'tel', 'mobile',
    'address', 'street', 'city', 'town', 'state', 'region', 'zip', 'postcode', 'postal',
    'country', 'company', 'organisation', 'organization', 'title',
    'card', 'cc', 'cvv', 'cvc', 'expiry', 'password', 'passwd', 'pwd',
    'user', 'username', 'login', 'code', 'otp', 'birthday', 'dob',
];

// ---------------------------------------------------------------------
heading('The trap is invisible to autofill');
// ---------------------------------------------------------------------

$trap = Validator::HONEYPOT;
check('the honeypot has a name', $trap !== '', 'Validator::HONEYPOT is empty');

$matched = [];
foreach (AUTOFILLABLE as $token) {
    if (str_contains(strtolower($trap), $token)) {
        $matched[] = $token;
    }
}
check(
    'its name is not one autofill classifies',
    $matched === [],
    "'{$trap}' contains " . implode(', ', $matched) . ' — browsers will fill it'
);

$css = (string) @file_get_contents($root . '/public/assets/css/main.css');
preg_match('/\.honeypot\s*\{([^}]*)\}/', $css, $rule);
$body = $rule[1] ?? '';

check('.honeypot has a rule in main.css', $body !== '', 'no .honeypot rule found');
check(
    '.honeypot hides with display:none',
    (bool) preg_match('/display\s*:\s*none/i', $body),
    'found: ' . trim(preg_replace('/\s+/', ' ', $body))
);
check(
    '.honeypot is not merely parked off-screen',
    !preg_match('/-9999|-999em|-100vw/i', $body),
    'an off-screen field is still laid out, and still gets autofilled'
);

// ---------------------------------------------------------------------
heading('Every form gets the trap from one place');
// ---------------------------------------------------------------------

$partial = (string) @file_get_contents($root . '/app/Views/partials/honeypot.php');

check(
    'the shared partial exists',
    $partial !== '',
    'app/Views/partials/honeypot.php is missing'
);
check(
    'the partial emits Validator::HONEYPOT',
    str_contains($partial, 'Validator::HONEYPOT'),
    'hard-coding the name lets the trap and the check drift apart'
);

foreach (FORMS as $label => $file) {
    $view = (string) @file_get_contents($root . '/app/Views/site/' . $file);

    check(
        "{$label}: uses the shared partial",
        str_contains($view, "partials/honeypot.php"),
        "{$file} draws its own honeypot"
    );
    check(
        "{$label}: no hard-coded trap name",
        !preg_match('/name="(website|url|homepage)"/i', $view),
        "{$file} still has an autofillable honeypot inline"
    );
}

// ---------------------------------------------------------------------
heading('The trap catches bots and lets people through');
// ---------------------------------------------------------------------

$blank = new Validator(['name' => 'Jane Wanjiru', $trap => '']);
$blank->honeypot();
check('a blank trap passes', $blank->passes(), implode(' / ', $blank->errors()));

$absent = new Validator(['name' => 'Jane Wanjiru']);
$absent->honeypot();
check('an absent trap passes', $absent->passes(), implode(' / ', $absent->errors()));

$filled = new Validator(['name' => 'cheap meds', $trap => 'http://spam.example']);
$filled->honeypot();
check('a filled trap is refused', $filled->fails(), 'a bot would get through');

// The name customers were being caught on must now be ordinary input.
$old = new Validator(['name' => 'Jane Wanjiru', 'website' => 'janestables.co.ke']);
$old->honeypot();
check(
    'autofilling a field named "website" is harmless',
    $old->passes(),
    'the trap is still watching a name browsers fill'
);

// ---------------------------------------------------------------------
heading('No validation error can be invisible');
// ---------------------------------------------------------------------

check(
    'a tripped trap produces a form-level error',
    $filled->formError() !== null,
    'formError() returned null, so nothing would be shown'
);
check(
    'that message tells the customer what to do',
    str_contains(strtolower((string) $filled->formError()), 'call'),
    'a message with no way forward is still a dead end'
);

$fieldOnly = new Validator([]);
$fieldOnly->require('name', 'Your name');
check(
    'ordinary field errors stay on their fields',
    $fieldOnly->formError() === null,
    'formError() hijacked a message the form already shows'
);

// An empty quote list is the other thing no field can fix. It was keyed
// `items`, so a customer who reached the form without adding anything
// filled it in, pressed Send, and was told to correct highlighted fields
// that did not exist -- the honeypot's dead end, in a second place.
$quote = (string) @file_get_contents($root . '/app/Controllers/QuoteController.php');

check(
    'an empty quote list is a form-level error',
    str_contains($quote, "addManualError(\n                '_items'")
        || str_contains($quote, "addManualError('_items'"),
    "still keyed 'items', so the flash falls back to the generic line"
);

$form = (string) @file_get_contents($root . '/app/Views/site/quote-form.php');

check(
    'the form says so before the first question',
    str_contains($form, 'quote-empty'),
    'the empty list is only mentioned beside or below the form'
);
check(
    'Send is not offered when it cannot work',
    str_contains($form, "\$items === [] ? 'disabled' : ''"),
    'a button certain to be refused invites the whole form to be filled in'
);

// ---------------------------------------------------------------------
heading('No controller leaves the customer at a dead end');
// ---------------------------------------------------------------------

// Any controller that can produce a form-level error must show it. The
// generic line on its own is what sent people round the loop for ever.
$controllers = glob($root . '/app/Controllers/*.php') ?: [];

foreach ($controllers as $path) {
    $source = (string) @file_get_contents($path);

    if (!str_contains($source, '->honeypot(')) {
        continue;
    }

    $name  = basename($path);
    $traps = substr_count($source, '->honeypot(');
    $shown = substr_count($source, '->formError()');

    check(
        "{$name}: shows the form-level error",
        $shown >= $traps,
        "{$traps} honeypot(s) but formError() used {$shown} time(s)"
    );
}

// ---------------------------------------------------------------------
heading('A rejection leaves a trace');
// ---------------------------------------------------------------------

// A trap that quietly swallows customers is the thing that made this
// expensive: there was no way to tell it was happening.
$log = $root . '/storage/logs/spam.log';
$before = is_file($log) ? (int) filesize($log) : 0;

$logged = new Validator([
    'name'  => 'Jane Wanjiru',
    'email' => 'jane@example.com',
    'phone' => '0722123456',
    $trap   => 'http://spam.example',
]);
$logged->honeypot();

clearstatcache(true, $log);
$after = is_file($log) ? (int) filesize($log) : 0;
$tail  = $after > $before ? substr((string) file_get_contents($log), $before) : '';

check('the rejection is written to spam.log', $after > $before, 'nothing was logged');
check(
    'the log keeps the contact details',
    str_contains($tail, 'jane@example.com') && str_contains($tail, '0722123456'),
    'a wrongly-caught customer could not be called back'
);

// ---------------------------------------------------------------------
echo PHP_EOL;
echo $failed === 0
    ? '  ALL PASSED' . PHP_EOL
    : '  ' . $failed . ' CHECK(S) FAILED' . PHP_EOL;
echo PHP_EOL;

exit($failed === 0 ? 0 : 1);
