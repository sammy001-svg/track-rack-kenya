<?php
/**
 * Check that publishing is immediate, and that scheduling still holds a post
 * back.
 *
 *   php bin/check-publishing.php
 *
 * The bug this exists to prevent: `published_at` is stamped by PHP but was
 * once compared against MySQL's NOW(). Two clocks either side of that
 * question meant an article published this second did not appear for
 * however long the two disagreed — three hours, where PHP runs on
 * Africa/Nairobi and the host's MySQL runs on UTC. It looked like the site
 * was slow to update. It was not; it was asking the wrong clock.
 *
 * So the last group of checks deliberately shoves the database's clock
 * three hours either way and insists the answers do not change. If somebody
 * puts NOW() back into BlogPost::LIVE, those checks fail.
 *
 * Posts written here are deleted again at the end, even if the script fails
 * part way through.
 *
 * Exits non-zero if anything is wrong, so it can gate a deploy.
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\Database;
use App\Models\BlogPost;

$failed = 0;
$db     = Database::instance();
$model  = new BlogPost();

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

// Clean up whatever we add, and put the session clock back, come what may.
$highWater = (int) $db->value('SELECT COALESCE(MAX(`id`), 0) FROM `blog_posts`');
$ownZone   = (new DateTimeImmutable())->format('P');

register_shutdown_function(static function () use ($db, $highWater, $ownZone): void {
    try {
        $db->pdo()->exec("SET time_zone = '{$ownZone}'");
    } catch (Throwable) {
        // Nothing depends on it; the next request sets it again anyway.
    }

    $removed = $db->run('DELETE FROM `blog_posts` WHERE `id` > :since', ['since' => $highWater])->rowCount();
    echo PHP_EOL . '  Removed ' . $removed . ' test post(s).' . PHP_EOL . PHP_EOL;
});

/** Add a post straight to the table, dated relative to PHP's clock. */
$make = static function (string $title, string $status, ?int $offsetSeconds) use ($model): int {
    return $model->create([
        'title'           => $title,
        'slug'            => $model->uniqueSlug($title),
        'body'            => '<p>A test article, removed when this check finishes.</p>',
        'status'          => $status,
        'published_at'    => $offsetSeconds === null ? null : date('Y-m-d H:i:s', time() + $offsetSeconds),
        'reading_minutes' => 1,
        'topic'           => 'Check',
    ]);
};

/** Is this post among the ones the site would show? */
$isLive = static function (int $id) use ($model): bool {
    return in_array($id, array_map('intval', array_column($model->published(1000), 'id')), true);
};

$now       = $make('Check published this second', 'published', 0);
$earlier   = $make('Check published an hour ago', 'published', -3600);
$future    = $make('Check scheduled an hour ahead', 'published', 3600);
$tomorrow  = $make('Check scheduled for tomorrow', 'published', 86400);
$draft     = $make('Check saved as a draft', 'draft', null);
$dateless  = $make('Check published with no date', 'published', null);

// =====================================================================
heading('Publishing is immediate');

check('a post published this second is live',  $isLive($now));
check('and is found by its address',            $model->liveBySlug((string) $model->find($now)['slug']) !== null);
check('a post published an hour ago is live',   $isLive($earlier));
check('it reaches the sitemap too',
    in_array($model->find($now)['slug'], array_column($model->liveForSitemap(), 'slug'), true));
check('it is counted',                          $model->countPublished() >= 2);
check('its topic appears',
    in_array('Check', array_column($model->topics(), 'topic'), true));
check('the blog has something to show',         $model->hasLive());

// =====================================================================
heading('Scheduling still holds a post back');

check('a post dated an hour ahead is not live', !$isLive($future));
check('nor is one dated tomorrow',              !$isLive($tomorrow));
check('and its address 404s',                   $model->liveBySlug((string) $model->find($future)['slug']) === null);
check('a draft is not live',                    !$isLive($draft));
check('published with no date is not live',     !$isLive($dateless));
check('the admin list sees the live ones',      (static function () use ($model, $now, $future): bool {
    $rows = array_column($model->forAdmin(), 'is_live', 'id');
    return (int) ($rows[$now] ?? 0) === 1 && (int) ($rows[$future] ?? 1) === 0;
})());

// =====================================================================
//  The point of the whole exercise.
// =====================================================================
heading('The answer must not depend on the database\'s clock');

foreach (['+00:00' => 'three hours behind', '+06:00' => 'three hours ahead'] as $zone => $describe) {
    try {
        $db->pdo()->exec("SET time_zone = '{$zone}'");
    } catch (Throwable $e) {
        printf('  %-46s %s' . PHP_EOL, 'could not move the clock to ' . $zone, 'skipped');
        continue;
    }

    $mysqlNow = (string) $db->value('SELECT NOW()');

    check('with MySQL ' . $describe . ', fresh post still live', $isLive($now), 'MySQL says ' . $mysqlNow);
    check('with MySQL ' . $describe . ', scheduled still hidden', !$isLive($future), 'MySQL says ' . $mysqlNow);
}

$db->pdo()->exec("SET time_zone = '{$ownZone}'");

// A last sanity check that the clock really did move, so the two checks
// above were not passing because SET time_zone quietly did nothing.
$db->pdo()->exec("SET time_zone = '+00:00'");
$moved = abs(strtotime((string) $db->value('SELECT NOW()')) - time()) > 3600;
$db->pdo()->exec("SET time_zone = '{$ownZone}'");

check('the clock really was moved for those', $moved,
    'SET time_zone did nothing, so those two checks proved nothing');

echo PHP_EOL . '  ' . ($failed === 0 ? 'ALL PASSED' : $failed . ' FAILED') . PHP_EOL;

exit($failed === 0 ? 0 : 1);
