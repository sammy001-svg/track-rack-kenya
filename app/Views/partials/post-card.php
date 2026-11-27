<?php
/**
 * Article card.
 *
 * Expects:  $post       a row from App\Models\BlogPost
 * Optional: $postSizes  the sizes attribute for the cover
 *           $postEager  load the cover eagerly (above the fold)
 *           $postReveal set false to opt out of the scroll reveal
 *
 * Shared by the blog index and the home page so the two cannot drift apart.
 */
$sizes  = $postSizes  ?? '(min-width: 960px) 30vw, (min-width: 620px) 45vw, 100vw';
$eager  = $postEager  ?? false;
$reveal = $postReveal ?? true;
?>
<article class="post-card"<?= $reveal ? ' data-reveal' : '' ?>>
  <?php // The title below is the real link; this one is scenery, so it is
        // taken out of the tab order rather than read out twice. ?>
  <a class="post-card__media" href="<?= e(url('/blog/' . $post['slug'])) ?>" tabindex="-1" aria-hidden="true">
    <?= post_cover($post, $sizes, $eager) ?>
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

    <p class="post-meta"><?= post_meta($post) ?></p>
  </div>
</article>
