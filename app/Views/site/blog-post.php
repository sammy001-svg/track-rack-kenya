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

<article class="post" itemscope itemtype="https://schema.org/BlogPosting">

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

      <h1 class="post-head__title" itemprop="headline"><?= e($title) ?></h1>

      <?php if (!empty($post['excerpt'])): ?>
        <p class="post-head__standfirst" itemprop="description"><?= e($post['excerpt']) ?></p>
      <?php endif; ?>

      <div class="post-head__byline">
        <p class="post-meta">
          <span>By <strong itemprop="author"><?= e($author) ?></strong></span>
          <span aria-hidden="true">&middot;</span>
          <time datetime="<?= e(date(DATE_ATOM, strtotime((string) $post['published_at']))) ?>" itemprop="datePublished">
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
          'itemprop'      => 'image',
      ]) ?>
      <?php if (!empty($post['cover_alt'])): ?>
        <figcaption><?= e($post['cover_alt']) ?></figcaption>
      <?php endif; ?>
    </figure>
  <?php endif; ?>

  <div class="shell shell--narrow">
    <?php /* Cleaned by HtmlSanitiser when it was saved, so safe to print as-is. */ ?>
    <div class="prose post-body" itemprop="articleBody">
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
          <a class="btn btn--sm btn--ghost" href="<?= e(whatsapp_link('Hello, I have just read "' . $title . '" on your blog and have a question.')) ?>"
             target="_blank" rel="noopener">WhatsApp</a>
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

      <div class="post-grid">
        <?php foreach ($related as $r): ?>
          <article class="post-card">
            <a class="post-card__media" href="<?= e(url('/blog/' . $r['slug'])) ?>" tabindex="-1" aria-hidden="true">
              <?php if (!empty($r['cover_image'])): ?>
                <?= picture(image($r['cover_image']), (string) ($r['cover_alt'] ?? ''), [
                    'loading' => 'lazy', 'decoding' => 'async', 'width' => 1200, 'height' => 750,
                    'sizes' => '(min-width: 960px) 30vw, (min-width: 620px) 45vw, 100vw',
                ]) ?>
              <?php else: ?>
                <span class="post-card__blank" aria-hidden="true"><span><?= e(mb_substr((string) ($r['topic'] ?: 'Tack Rack'), 0, 1)) ?></span></span>
              <?php endif; ?>
            </a>
            <div class="post-card__body">
              <?php if (!empty($r['topic'])): ?>
                <a class="post-topic" href="<?= e(url('/blog?topic=' . rawurlencode($r['topic']))) ?>"><?= e($r['topic']) ?></a>
              <?php endif; ?>
              <h3 class="post-card__title"><a href="<?= e(url('/blog/' . $r['slug'])) ?>"><?= e($r['title']) ?></a></h3>
              <p class="post-meta">
                <time datetime="<?= e(date('Y-m-d', strtotime((string) $r['published_at']))) ?>"><?= e(pretty_date($r['published_at'])) ?></time>
                <span aria-hidden="true">&middot;</span><?= (int) $r['reading_minutes'] ?> min read
              </p>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
<?php endif; ?>
