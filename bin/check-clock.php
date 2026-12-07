<?php
/**
 * Compare PHP's clock with the database's, and report anything the
 * difference is currently hiding.
 *
 *   php bin/check-clock.php
 *
 * Run this on the live server if something that was saved does not appear
 * when it should. Dates are written by PHP and, historically, judged by
 * MySQL; when the two disagree, a blog post published "now" sits invisible
 * for however long the disagreement lasts, a queued text message waits, and
 * a password reset link can be dead before it is clicked.
 *
 * The application no longer asks MySQL what time it is for any of those
 * decisions, so a difference reported here is no longer able to hide
 * anything. It is still worth knowing about: `created_at` columns default
 * to the database's clock, so timestamps on new records would be wrong by
 * the same amount.
 *
 * Exits non-zero if anything is actually hidden, so it can gate a deploy.
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Database;
use App\Models\BlogPost;

$db = Database::instance();

echo PHP_EOL . '  Tack Rack Kenya — clocks' . PHP_EOL;
echo '  ' . str_repeat('=', 58) . PHP_EOL . PHP_EOL;

$phpNow   = date('Y-m-d H:i:s');
$phpZone  = date_default_timezone_get();
$phpOff   = date('P');
$row      = $db->one('SELECT NOW() AS `now`, @@session.time_zone AS `session_tz`, @@global.time_zone AS `global_tz`');
$dbNow    = (string) ($row['now'] ?? '');
$drift    = strtotime($dbNow) - strtotime($phpNow);

printf('  %-22s %s  (%s, %s)' . PHP_EOL, 'PHP thinks it is', $phpNow, $phpZone, $phpOff);
printf('  %-22s %s  (session %s, global %s)' . PHP_EOL, 'MySQL thinks it is', $dbNow,
    (string) ($row['session_tz'] ?? '?'), (string) ($row['global_tz'] ?? '?'));
echo PHP_EOL;

if (abs($drift) <= 2) {
    printf('  %-22s agreed, within %d second(s)' . PHP_EOL, 'Difference', abs($drift));
} else {
    printf('  %-22s %s%d seconds (%s%.1f hours)' . PHP_EOL, 'Difference',
        $drift > 0 ? '+' : '-', abs($drift), $drift > 0 ? '+' : '-', abs($drift) / 3600);
    echo PHP_EOL;
    echo '  MySQL is ' . ($drift > 0 ? 'ahead of' : 'behind') . ' PHP. App\\Core\\Database::alignClock()' . PHP_EOL;
    echo '  tries to correct this with SET time_zone; if the session zone above is' . PHP_EOL;
    echo '  not ' . $phpOff . ' then the host refused it, which some do. Nothing on the site' . PHP_EOL;
    echo '  depends on MySQL\'s clock any more, but `created_at` defaults do, so' . PHP_EOL;
    echo '  new records will carry timestamps off by this much.' . PHP_EOL;
}

// ---------------------------------------------------------------------
//  What, if anything, is being hidden right now
// ---------------------------------------------------------------------
echo PHP_EOL . '  Published but not on the site' . PHP_EOL;
echo '  ' . str_repeat('-', 58) . PHP_EOL;

$hidden = 0;

// Anything the admin calls published whose date has passed by PHP's clock
// should be live. If it is missing from the site's own query, something is
// wrong with how "live" is decided.
$shouldBeLive = $db->all(
    "SELECT `id`, `title`, `published_at` FROM `blog_posts`
      WHERE `status` = 'published' AND `published_at` IS NOT NULL AND `published_at` <= :now
      ORDER BY `published_at` DESC",
    ['now' => $phpNow]
);

$liveIds = array_map('intval', array_column((new BlogPost())->published(1000), 'id'));

foreach ($shouldBeLive as $post) {
    if (!in_array((int) $post['id'], $liveIds, true)) {
        $hidden++;
        printf('  HIDDEN  #%d  %s  (dated %s)' . PHP_EOL, $post['id'], $post['title'], $post['published_at']);
    }
}

if ($shouldBeLive === []) {
    echo '  No published posts whose date has arrived.' . PHP_EOL;
} elseif ($hidden === 0) {
    echo '  All ' . count($shouldBeLive) . ' published post(s) are live. Nothing is being held back.' . PHP_EOL;
}

// Scheduled posts are *meant* to be hidden; list them so the difference
// between "scheduled" and "stuck" is visible at a glance.
$scheduled = $db->all(
    "SELECT `id`, `title`, `published_at` FROM `blog_posts`
      WHERE `status` = 'published' AND `published_at` > :now
      ORDER BY `published_at` ASC",
    ['now' => $phpNow]
);

if ($scheduled !== []) {
    echo PHP_EOL . '  Scheduled, correctly waiting' . PHP_EOL;
    echo '  ' . str_repeat('-', 58) . PHP_EOL;

    foreach ($scheduled as $post) {
        printf('  %s  %s' . PHP_EOL, pretty_date($post['published_at'], true), $post['title']);
    }
}

// ---------------------------------------------------------------------
//  The SMS queue, which judges `due_at` the same way
// ---------------------------------------------------------------------
$stuck = (int) $db->value(
    "SELECT COUNT(*) FROM `sms_messages` WHERE `status` = 'queued' AND `due_at` <= :now",
    ['now' => $phpNow]
);

echo PHP_EOL . '  SMS queue' . PHP_EOL;
echo '  ' . str_repeat('-', 58) . PHP_EOL;
echo '  ' . $stuck . ' message(s) due. If that number does not fall within a' . PHP_EOL;
echo '  minute or two, the cron job is not running — see the README.' . PHP_EOL;

echo PHP_EOL . '  ' . ($hidden === 0 ? 'NOTHING HIDDEN' : $hidden . ' POST(S) HIDDEN') . PHP_EOL . PHP_EOL;

exit($hidden === 0 ? 0 : 1);
