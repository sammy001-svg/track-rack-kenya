<?php
/**
 * @var ?array  $lead   the newest post, on the first unfiltered page
 * @var array   $posts
 * @var array   $topics
 * @var ?string $topic
 * @var int     $page, $pages, $total
 */

/** The cover, or a typographic panel when a post has none. */
$cover = static function (array $post, string $sizes, bool $eager = false): string {
    if (empty($post['cover_image'])) {
        return '<span class="post-card__blank" aria-hidden="true"><span>'
            . e(mb_substr((string) ($post['topic'] ?: 'Tack Rack'), 0, 1)) . '</span></span>';
    }

    return picture(image($post['cover_image']), (string) ($post['cover_alt'] ?? ''), [
        'loading'  => $eager ? 'eager' : 'lazy',
        'decoding' => 'async',
        'sizes'    => $sizes,
        'width'    => 1200,
        'height'   => 750,
    ]);
};

$meta = static fn (array $post): string =>
    '<time datetime="' . e(date('Y-m-d', strtotime((string) $post['published_at']))) . '">'
    . e(pretty_date($post['published_at'])) . '</time>'
    . '<span aria-hidden="true">&middot;</span>'
    . e((int) $post['reading_minutes']) . ' min read';
?>

<header class="page-head blog-head">
  <div class="shell">
    <ul class="crumbs">
      <li><a href="<?= e(url('/')) ?>">Home</a></li>
      <?php if ($topic !== null): ?>
        <li><a href="<?= e(url('/blog')) ?>">Blog</a></li>
        <li><?= e($topic) ?></li>
      <?php else: ?>
        <li>Blog</li>
      <?php endif; ?>
    </ul>

    <p class="eyebrow" style="margin-top:1.5rem">From the workshop</p>
    <h1><?= $topic !== null ? e($topic) : 'The Tack Rack Blog' ?></h1>
    <p class="lede">
      <?php if ($topic !== null): ?>
        <?= $total ?> <?= $total === 1 ? 'article' : 'articles' ?> on <?= e(mb_strtolower($topic)) ?>.
      <?php else: ?>
        Saddle fitting, horse care and kit worth knowing about — written by the people who fit it, mend it and stock it, since 1997.
      <?php endif; ?>
    </p>

    <?php if ($topics !== []): ?>
      <nav class="blog-topics" aria-label="Browse by topic">
        <a href="<?= e(url('/blog')) ?>" class="<?= $topic === null ? 'is-current' : '' ?>"
           <?= $topic === null ? 'aria-current="page"' : '' ?>>All</a>
        <?php foreach ($topics as $t): ?>
          <a href="<?= e(url('/blog?topic=' . rawurlencode($t['topic']))) ?>"
             class="<?= $topic === $t['topic'] ? 'is-current' : '' ?>"
             <?= $topic === $t['topic'] ? 'aria-current="page"' : '' ?>>
            <?= e($t['topic']) ?> <span><?= (int) $t['posts'] ?></span>
          </a>
        <?php endforeach; ?>
      </nav>
    <?php endif; ?>
  </div>
</header>

<section class="section blog-list">
  <div class="shell">

    <?php if ($lead === null && $posts === []): ?>
      <div class="blog-empty">
        <p class="eyebrow">Nothing here yet</p>
        <h2><?= $topic !== null ? 'No articles on this topic yet.' : 'The first articles are on their way.' ?></h2>
        <p>In the meantime, the people who would write them are in the shop off Ngong Road, and happy to answer the question directly.</p>
        <div class="blog-empty__actions">
          <?php if ($topic !== null): ?>
            <a class="btn btn--ghost" href="<?= e(url('/blog')) ?>">See all articles</a>
          <?php endif; ?>
          <a class="btn" href="<?= e(url('/contact')) ?>">Ask us</a>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($lead !== null): ?>
      <article class="post-lead" data-reveal>
        <a class="post-lead__media" href="<?= e(url('/blog/' . $lead['slug'])) ?>" tabindex="-1" aria-hidden="true">
          <?= $cover($lead, '(min-width: 960px) 58vw, 100vw', true) ?>
        </a>
        <div class="post-lead__body">
          <?php if (!empty($lead['topic'])): ?>
            <a class="post-topic" href="<?= e(url('/blog?topic=' . rawurlencode($lead['topic']))) ?>"><?= e($lead['topic']) ?></a>
          <?php endif; ?>
          <h2 class="post-lead__title">
            <a href="<?= e(url('/blog/' . $lead['slug'])) ?>"><?= e($lead['title']) ?></a>
          </h2>
          <?php if (!empty($lead['excerpt'])): ?>
            <p class="post-lead__excerpt"><?= e($lead['excerpt']) ?></p>
          <?php endif; ?>
          <p class="post-meta"><?= $meta($lead) ?></p>
          <a class="post-more" href="<?= e(url('/blog/' . $lead['slug'])) ?>">
            Read the article
            <svg width="14" height="10" viewBox="0 0 14 10" fill="none" aria-hidden="true"><path d="M9 1l4 4-4 4M13 5H1" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </a>
        </div>
      </article>
    <?php endif; ?>

    <?php if ($posts !== []): ?>
      <div class="post-grid">
        <?php foreach ($posts as $post): ?>
          <article class="post-card" data-reveal>
            <a class="post-card__media" href="<?= e(url('/blog/' . $post['slug'])) ?>" tabindex="-1" aria-hidden="true">
              <?= $cover($post, '(min-width: 960px) 30vw, (min-width: 620px) 45vw, 100vw') ?>
            </a>
            <div class="post-card__body">
              <?php if (!empty($post['topic'])): ?>
                <a class="post-topic" href="<?= e(url('/blog?topic=' . rawurlencode($post['topic']))) ?>"><?= e($post['topic']) ?></a>
              <?php endif; ?>
              <h3 class="post-card__title">
                <a href="<?= e(url('/blog/' . $post['slug'])) ?>"><?= e($post['title']) ?></a>
              </h3>
              <?php if (!empty($post['excerpt'])): ?>
                <p class="post-card__excerpt"><?= e(excerpt($post['excerpt'], 150)) ?></p>
              <?php endif; ?>
              <p class="post-meta"><?= $meta($post) ?></p>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if ($pages > 1): ?>
      <nav class="pagination blog-pagination" aria-label="Pagination">
        <?php
          $window = 2;
          $start  = max(1, $page - $window);
          $end    = min($pages, $page + $window);
        ?>
        <a class="<?= $page <= 1 ? 'is-disabled' : '' ?>" href="<?= e(query_string(['page' => $page - 1])) ?>" aria-label="Previous page">&larr;</a>

        <?php if ($start > 1): ?>
          <a href="<?= e(query_string(['page' => 1])) ?>">1</a>
          <?php if ($start > 2): ?><span>…</span><?php endif; ?>
        <?php endif; ?>

        <?php for ($i = $start; $i <= $end; $i++): ?>
          <?php if ($i === $page): ?>
            <span class="is-current" aria-current="page"><?= $i ?></span>
          <?php else: ?>
            <a href="<?= e(query_string(['page' => $i])) ?>"><?= $i ?></a>
          <?php endif; ?>
        <?php endfor; ?>

        <?php if ($end < $pages): ?>
          <?php if ($end < $pages - 1): ?><span>…</span><?php endif; ?>
          <a href="<?= e(query_string(['page' => $pages])) ?>"><?= $pages ?></a>
        <?php endif; ?>

        <a class="<?= $page >= $pages ? 'is-disabled' : '' ?>" href="<?= e(query_string(['page' => $page + 1])) ?>" aria-label="Next page">&rarr;</a>
      </nav>
    <?php endif; ?>

  </div>
</section>
