<?php
/**
 * @var array   $post
 * @var string  $url
 * @var ?string $cover
 * @var array   $related
 */
$summary = (string) ($post['excerpt'] ?: excerpt($post['body'], 160));
$author  = $post['author_name'] ?: 'Tack Rack';
$title   = (string) $post['title'];
?>

<article class="post">

  <header class="post-head">
    <div class="shell shell--narrow">
      <ul class="crumbs">
        <li><a href="<?= e(url('/')) ?>">Home</a></li>
        <li><a href="<?= e(url('/blog')) ?>">Blog</a></li>
        <?php if (!empty($post['topic'])): ?>
          <li><a href="<?= e(url('/blog?topic=' . rawurlencode($post['topic']))) ?>"><?= e($post['topic']) ?></a></li>
        <?php endif; ?>
      </ul>

      <?php if (!empty($post['topic'])): ?>
        <a class="post-topic post-head__topic" href="<?= e(url('/blog?topic=' . rawurlencode($post['topic']))) ?>"><?= e($post['topic']) ?></a>
      <?php endif; ?>

      <h1 class="post-head__title"><?= e($title) ?></h1>

      <?php if (!empty($post['excerpt'])): ?>
        <p class="post-head__standfirst"><?= e($post['excerpt']) ?></p>
      <?php endif; ?>

      <div class="post-head__byline">
        <p class="post-meta">
          <span>By <strong><?= e($author) ?></strong></span>
          <span aria-hidden="true">&middot;</span>
          <time datetime="<?= e(date(DATE_ATOM, strtotime((string) $post['published_at']))) ?>">
            <?= e(pretty_date($post['published_at'])) ?>
          </time>
          <span aria-hidden="true">&middot;</span>
          <span><?= (int) $post['reading_minutes'] ?> min read</span>
        </p>

        <?php $variant = 'compact'; require APP_PATH . '/Views/partials/share.php'; ?>
      </div>
    </div>
  </header>

  <?php if ($cover !== null): ?>
    <figure class="post-cover">
      <?= picture($cover, (string) ($post['cover_alt'] ?? ''), [
          'fetchpriority' => 'high',
          'decoding'      => 'async',
          'width'         => 1600,
          'height'        => 900,
          'sizes'         => '(min-width: 1200px) 1100px, 100vw',
      ]) ?>
      <?php if (!empty($post['cover_alt'])): ?>
        <figcaption><?= e($post['cover_alt']) ?></figcaption>
      <?php endif; ?>
    </figure>
  <?php endif; ?>

  <div class="shell shell--narrow">
    <?php /* Cleaned by HtmlSanitiser when it was saved, so safe to print as-is. */ ?>
    <div class="prose post-body">
      <?= $post['body'] ?>
    </div>

    <footer class="post-foot">
      <?php $variant = 'full'; require APP_PATH . '/Views/partials/share.php'; ?>

      <aside class="post-ask">
        <p class="eyebrow">A question about your own horse?</p>
        <p class="post-ask__text">
          Articles can only say so much. Bring the saddle, the bridle or the problem into the shop off Ngong Road,
          or send us a message — the people who wrote this are the ones who will answer.
        </p>
        <div class="post-ask__actions">
          <a class="btn btn--sm" href="<?= e(url('/contact')) ?>">Ask us</a>
          <?php $wa = whatsapp_link('Hello, I have just read "' . $title . '" on your blog and have a question.'); ?>
          <?php if ($wa !== ''): ?>
            <a class="btn btn--sm btn--ghost" href="<?= e($wa) ?>" target="_blank" rel="noopener">WhatsApp</a>
          <?php endif; ?>
        </div>
      </aside>
    </footer>
  </div>
</article>

<?php if ($related !== []): ?>
  <section class="section post-related">
    <div class="shell">
      <div class="post-related__head">
        <h2>Keep reading</h2>
        <a class="post-more" href="<?= e(url('/blog')) ?>">
          All articles
          <svg width="14" height="10" viewBox="0 0 14 10" fill="none" aria-hidden="true"><path d="M9 1l4 4-4 4M13 5H1" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </a>
      </div>

      <div class="post-grid post-grid--n<?= min(3, count($related)) ?>">
        <?php // The same card as the index and the home page, so all three
              // stay in step. No excerpt: these sit under a finished article
              // and only need to offer somewhere to go next.
              //
              // The partial reads $post, which on this page is the article
              // being shown, so it is put back afterwards. ?>
        <?php
          $article     = $post;
          $postExcerpt = false;
          $postReveal  = false;
        ?>
        <?php foreach ($related as $post): ?>
          <?php require APP_PATH . '/Views/partials/post-card.php'; ?>
        <?php endforeach; ?>
        <?php $post = $article; ?>
      </div>
    </div>
  </section>
<?php endif; ?>
