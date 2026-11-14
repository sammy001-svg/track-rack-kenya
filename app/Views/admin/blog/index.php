<?php
/** @var array $posts @var ?string $status @var array $counts */

// What a reader sees: a draft is hidden, a published post dated ahead is
// scheduled, and anything else published is live.
$state = static function (array $post): array {
    if ($post['status'] === 'draft') {
        return ['draft', 'Draft'];
    }
    if ((int) $post['is_live'] === 1) {
        return ['live', 'Live'];
    }
    return ['quoted', 'Scheduled'];
};
?>

<section class="a-panel">
  <div class="a-panel__head">
    <div class="a-tabs">
      <a class="a-tab <?= $status === null ? 'is-active' : '' ?>" href="<?= e(url('/admin/blog')) ?>">All <span><?= (int) $counts['all'] ?></span></a>
      <a class="a-tab <?= $status === 'published' ? 'is-active' : '' ?>" href="<?= e(url('/admin/blog?status=published')) ?>">Published <span><?= (int) $counts['published'] ?></span></a>
      <a class="a-tab <?= $status === 'draft' ? 'is-active' : '' ?>" href="<?= e(url('/admin/blog?status=draft')) ?>">Drafts <span><?= (int) $counts['draft'] ?></span></a>
    </div>
    <a class="a-btn a-btn--sm" href="<?= e(url('/admin/blog/create')) ?>">+ New post</a>
  </div>

  <?php if ($posts === []): ?>
    <div class="a-empty">
      <svg width="34" height="34" viewBox="0 0 24 24" fill="none"><path d="M5 4h11l3 3v13H5V4z" stroke="currentColor" stroke-width="1.3" stroke-linejoin="round"/><path d="M8 10h8M8 14h8M8 18h5" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg>
      <?php if ($status === null): ?>
        <h3>No posts yet</h3>
        <p>Write about saddle fitting, horse care or what has just come in. The blog appears in the site menu once the first post is published.</p>
        <a class="a-btn" href="<?= e(url('/admin/blog/create')) ?>">Write the first post</a>
      <?php else: ?>
        <h3>Nothing here</h3>
        <p>There are no <?= $status === 'draft' ? 'drafts' : 'published posts' ?> at the moment.</p>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <div class="a-table-wrap">
      <table class="a-table">
        <thead>
          <tr>
            <th>Post</th>
            <th>Topic</th>
            <th>Date</th>
            <th class="a-table__num">Read</th>
            <th class="a-table__num">Views</th>
            <th>Status</th>
            <th class="a-table__actions">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($posts as $post): ?>
            <?php [$badge, $label] = $state($post); ?>
            <tr>
              <td>
                <div class="a-cell-media">
                  <?php if (!empty($post['cover_image'])): ?>
                    <img class="a-thumb" src="<?= e(image($post['cover_image'])) ?>" alt="" loading="lazy">
                  <?php else: ?>
                    <span class="a-thumb a-thumb--blank" aria-hidden="true"></span>
                  <?php endif; ?>
                  <div>
                    <a class="a-strong" href="<?= e(url('/admin/blog/' . $post['id'] . '/edit')) ?>"><?= e($post['title']) ?></a>
                    <div class="a-cell-media__meta">/blog/<?= e($post['slug']) ?></div>
                  </div>
                </div>
              </td>
              <td class="a-muted"><?= e($post['topic'] ?? '') ?: '—' ?></td>
              <td class="a-muted">
                <?= $post['published_at'] ? e(pretty_date($post['published_at'])) : '<span class="a-faint">Not set</span>' ?>
              </td>
              <td class="a-table__num a-faint"><?= (int) $post['reading_minutes'] ?> min</td>
              <td class="a-table__num"><?= number_format((int) $post['views']) ?></td>
              <td><span class="a-badge a-badge--<?= $badge ?>"><?= $label ?></span></td>
              <td class="a-table__actions">
                <div class="a-actions">
                  <?php if ($badge === 'live'): ?>
                    <a class="a-icon-btn" href="<?= e(url('/blog/' . $post['slug'])) ?>" target="_blank" rel="noopener" title="View on the site">
                      <svg width="13" height="13" viewBox="0 0 24 24" fill="none"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </a>
                  <?php endif; ?>
                  <a class="a-icon-btn" href="<?= e(url('/admin/blog/' . $post['id'] . '/edit')) ?>" title="Edit">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none"><path d="M15 4l5 5-11 11H4v-5L15 4z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
                  </a>
                  <form method="post" action="<?= e(url('/admin/blog/' . $post['id'] . '/delete')) ?>"
                        data-confirm="Delete &quot;<?= e($post['title']) ?>&quot;? This cannot be undone.">
                    <?= csrf_field() ?>
                    <button class="a-icon-btn a-icon-btn--danger" type="submit" title="Delete">
                      <svg width="13" height="13" viewBox="0 0 24 24" fill="none"><path d="M4 7h16M9 7V5h6v2M6 7l1 13h10l1-13" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
