<?php
/**
 * Share an article: social networks, email, the phone's own share sheet,
 * and copy-the-link. Plain links rather than the networks' own widgets, so
 * no third-party script loads and nobody is tracked for reading the page.
 *
 * @var string $url     the article's canonical address
 * @var string $title
 * @var string $summary one line, for email and the native share sheet
 * @var string $variant 'compact' (icons) or 'full' (labelled)
 */
$variant = $variant ?? 'full';
$u = rawurlencode($url);
$t = rawurlencode($title);

$links = [
    'whatsapp' => [
        'label' => 'WhatsApp',
        'href'  => 'https://wa.me/?text=' . rawurlencode($title . ' — ' . $url),
        'icon'  => '<path d="M12 3a9 9 0 0 0-7.8 13.5L3 21l4.6-1.2A9 9 0 1 0 12 3z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="M8.6 8.4c.2-.4.4-.4.7-.4h.5c.2 0 .4 0 .5.4l.7 1.7c.1.2 0 .4-.1.6l-.5.6c-.1.1-.2.3 0 .5.4.7 1 1.4 1.7 1.9.4.3.8.5 1.2.6.2.1.4 0 .5-.1l.6-.7c.1-.2.3-.2.5-.1l1.6.8c.2.1.4.2.4.4 0 .3-.1 1.1-.7 1.5-.5.4-1.2.6-1.8.5a8 8 0 0 1-4.2-2.2A8.7 8.7 0 0 1 8.5 11c-.3-.8-.3-1.7.1-2.6z" fill="currentColor"/>',
    ],
    'facebook' => [
        'label' => 'Facebook',
        'href'  => 'https://www.facebook.com/sharer/sharer.php?u=' . $u,
        'icon'  => '<path d="M14 8h2.5V4.5H14c-2.2 0-4 1.8-4 4V11H7.5v3.5H10V21h3.5v-6.5H16l.5-3.5h-3V8.5c0-.3.2-.5.5-.5z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/>',
    ],
    'x' => [
        'label' => 'X',
        'href'  => 'https://twitter.com/intent/tweet?url=' . $u . '&text=' . $t,
        'icon'  => '<path d="M4 4l7.2 9.6L4.4 20h1.8l5.8-5.4 4.2 5.4H20l-7.5-10L19 4h-1.8l-5.4 5-3.8-5H4z" fill="currentColor"/>',
    ],
    'linkedin' => [
        'label' => 'LinkedIn',
        'href'  => 'https://www.linkedin.com/sharing/share-offsite/?url=' . $u,
        'icon'  => '<rect x="3.5" y="3.5" width="17" height="17" rx="2.5" stroke="currentColor" stroke-width="1.4"/><path d="M8 10.5V16M8 8v.01M11.5 16v-3.2c0-1.3.8-2.3 2-2.3s1.9.9 1.9 2.3V16M11.5 10.5V16" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>',
    ],
    'email' => [
        'label' => 'Email',
        'href'  => 'mailto:?subject=' . $t . '&body=' . rawurlencode(($summary !== '' ? $summary . "\n\n" : '') . $url),
        'icon'  => '<rect x="3" y="5" width="18" height="14" rx="2" stroke="currentColor" stroke-width="1.5"/><path d="M3.5 6.5l8.5 6 8.5-6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>',
    ],
];
?>
<div class="share share--<?= e($variant) ?>" data-share
     data-share-url="<?= e($url) ?>" data-share-title="<?= e($title) ?>" data-share-text="<?= e($summary) ?>">

  <?php if ($variant === 'full'): ?>
    <p class="share__label">Share this article</p>
  <?php endif; ?>

  <ul class="share__list">
    <?php // The phone's own share sheet; revealed by script only where the browser has one. ?>
    <li class="share__native" hidden>
      <button type="button" class="share__btn" data-share-native aria-label="Share">
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 15V3m0 0L7.5 7.5M12 3l4.5 4.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 12v7a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-7" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
        <?php if ($variant === 'full'): ?><span>Share</span><?php endif; ?>
      </button>
    </li>

    <?php foreach ($links as $key => $link): ?>
      <li>
        <a class="share__btn share__btn--<?= e($key) ?>" href="<?= e($link['href']) ?>"
           <?= $key === 'email' ? '' : 'target="_blank" rel="noopener noreferrer"' ?>
           aria-label="Share on <?= e($link['label']) ?>" title="Share on <?= e($link['label']) ?>">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" aria-hidden="true"><?= $link['icon'] ?></svg>
          <?php if ($variant === 'full'): ?><span><?= e($link['label']) ?></span><?php endif; ?>
        </a>
      </li>
    <?php endforeach; ?>

    <li>
      <button type="button" class="share__btn share__btn--copy" data-share-copy
              aria-label="Copy the link to this article" title="Copy link">
        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 14a4 4 0 0 0 5.66 0l3-3a4 4 0 0 0-5.66-5.66l-1 1M14 10a4 4 0 0 0-5.66 0l-3 3a4 4 0 0 0 5.66 5.66l1-1" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
        <span class="share__copy-text"><?= $variant === 'full' ? 'Copy link' : '' ?></span>
      </button>
    </li>
  </ul>

  <span class="share__status" role="status" aria-live="polite"></span>
</div>
