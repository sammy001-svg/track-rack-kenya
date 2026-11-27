<?php
/** @var ?array $post @var array $topics @var array $errors */
use App\Core\HtmlSanitiser;

$editing = $post !== null;
$err = static fn (string $f): string => $errors[$f] ?? '';
$val = static function (string $field, $default = '') use ($post) {
    $old = old($field, null);
    return $old !== null ? $old : ($post[$field] ?? $default);
};

$action = $editing
    ? url('/admin/blog/' . $post['id'] . '/update')
    : url('/admin/blog/store');

// A redisplayed body comes from the raw submission, not the cleaned copy in
// the database, so it is cleaned again before it goes back into the editor.
$body = HtmlSanitiser::clean((string) $val('body'));

$isLive      = $editing && $post['status'] === 'published' && $post['published_at'] && strtotime($post['published_at']) <= time();
$isScheduled = $editing && $post['status'] === 'published' && $post['published_at'] && strtotime($post['published_at']) > time();

$publishAt = (string) $val('published_at');
$publishAt = $publishAt !== '' && strtotime($publishAt) ? date('Y-m-d\TH:i', strtotime($publishAt)) : '';

// Scheduling is off unless this post really is scheduled. After a failed
// submission, honour what was sent instead — but an unticked box sends
// nothing at all, so a redisplay is detected from a field that always does.
$redisplayed = old('title', null) !== null;
$scheduleOn  = $redisplayed ? (old('schedule', '') !== '') : $isScheduled;
?>

<div class="a-spread a-mb">
  <a class="a-btn a-btn--ghost a-btn--sm" href="<?= e(url('/admin/blog')) ?>">&larr; All posts</a>
  <?php if ($isLive): ?>
    <a class="a-btn a-btn--ghost a-btn--sm" href="<?= e(url('/blog/' . $post['slug'])) ?>" target="_blank" rel="noopener">View on the site</a>
  <?php endif; ?>
</div>

<form method="post" action="<?= e($action) ?>" enctype="multipart/form-data" data-dirty-guard data-blog-form>
  <?= csrf_field() ?>

  <div class="a-split">
    <!-- ================= The article ================= -->
    <section class="a-panel">
      <div class="a-panel__head"><h2>Article</h2></div>
      <div class="a-panel__body">
        <div class="a-form-grid">

          <label class="a-field a-col-full <?= $err('title') ? 'has-error' : '' ?>">
            <span class="a-label">Title <span class="req">*</span></span>
            <input class="a-input a-input--lg" type="text" name="title" value="<?= e($val('title')) ?>"
                   maxlength="200" required data-slug-source placeholder="How to tell whether a saddle fits">
            <?php if ($err('title')): ?><span class="a-error"><?= e($err('title')) ?></span><?php endif; ?>
          </label>

          <label class="a-field a-col-full">
            <span class="a-label">Web address</span>
            <div class="a-prefix">
              <span class="a-prefix__text"><?= e(rtrim(url('/blog'), '/')) ?>/</span>
              <input class="a-input" type="text" name="slug" value="<?= e($val('slug')) ?>" maxlength="200"
                     data-slug-target placeholder="made from the title">
            </div>
            <span class="a-hint">
              <?php if ($isLive): ?>
                Changing this once a post is out breaks links already shared. Leave it unless you must.
              <?php else: ?>
                Leave blank and it is made from the title.
              <?php endif; ?>
            </span>
          </label>

          <label class="a-field a-col-full <?= $err('excerpt') ? 'has-error' : '' ?>">
            <span class="a-label">Summary</span>
            <textarea class="a-textarea" name="excerpt" rows="2" maxlength="500" data-blog-excerpt
                      placeholder="One or two sentences. Shown on the blog page under the title, and used in search results if you leave the meta description blank."><?= e($val('excerpt')) ?></textarea>
            <?php if ($err('excerpt')): ?><span class="a-error"><?= e($err('excerpt')) ?></span><?php endif; ?>
          </label>

          <div class="a-field a-col-full <?= $err('body') ? 'has-error' : '' ?>">
            <span class="a-label">Article <span class="req">*</span></span>

            <div class="blog-editor" data-blog-editor
                 data-upload-url="<?= e(url('/admin/blog/upload-image')) ?>">
              <div class="blog-editor__toolbar" role="toolbar" aria-label="Formatting">
                <select class="blog-editor__block" data-block aria-label="Paragraph style">
                  <option value="p">Paragraph</option>
                  <option value="h2">Heading</option>
                  <option value="h3">Subheading</option>
                  <option value="blockquote">Quote</option>
                </select>

                <span class="blog-editor__sep" aria-hidden="true"></span>

                <button type="button" data-cmd="bold" title="Bold (Ctrl+B)" aria-label="Bold"><strong>B</strong></button>
                <button type="button" data-cmd="italic" title="Italic (Ctrl+I)" aria-label="Italic"><em>I</em></button>
                <button type="button" data-cmd="underline" title="Underline (Ctrl+U)" aria-label="Underline"><u>U</u></button>

                <span class="blog-editor__sep" aria-hidden="true"></span>

                <button type="button" data-cmd="insertUnorderedList" title="Bulleted list" aria-label="Bulleted list">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M9 6h11M9 12h11M9 18h11" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><circle cx="4.5" cy="6" r="1.4" fill="currentColor"/><circle cx="4.5" cy="12" r="1.4" fill="currentColor"/><circle cx="4.5" cy="18" r="1.4" fill="currentColor"/></svg>
                </button>
                <button type="button" data-cmd="insertOrderedList" title="Numbered list" aria-label="Numbered list">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M10 6h10M10 12h10M10 18h10" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><path d="M4 4.5h1.5V9M3.6 9h3.4M3.6 14.5c.3-.9 1.1-1.3 1.9-1.1.9.2 1.3 1.2.7 2L3.6 19h3.6" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>

                <span class="blog-editor__sep" aria-hidden="true"></span>

                <button type="button" data-action="link" title="Add a link (Ctrl+K)" aria-label="Add a link">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M10 14a4 4 0 0 0 5.66 0l3-3a4 4 0 0 0-5.66-5.66l-1 1M14 10a4 4 0 0 0-5.66 0l-3 3a4 4 0 0 0 5.66 5.66l1-1" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                </button>
                <button type="button" data-action="image" title="Insert a picture" aria-label="Insert a picture">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.7"/><circle cx="8.5" cy="9.5" r="1.8" stroke="currentColor" stroke-width="1.5"/><path d="M21 16l-5-5-9 9" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/></svg>
                </button>
                <button type="button" data-cmd="insertHorizontalRule" title="Divider" aria-label="Divider">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M3 12h18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </button>

                <span class="blog-editor__sep" aria-hidden="true"></span>

                <button type="button" data-cmd="undo" title="Undo (Ctrl+Z)" aria-label="Undo">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M9 14L4 9l5-5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M4 9h10a6 6 0 0 1 0 12h-3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </button>
                <button type="button" data-cmd="redo" title="Redo" aria-label="Redo">
                  <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M15 14l5-5-5-5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M20 9H10a6 6 0 0 0 0 12h3" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </button>

                <button type="button" class="blog-editor__source" data-action="source" title="Edit the HTML directly" aria-pressed="false">HTML</button>
              </div>

              <div class="blog-editor__surface" contenteditable="true" data-surface
                   data-placeholder="Start writing. Paste from Word or Google Docs and the formatting is tidied for you."
                   aria-label="Article text" role="textbox" aria-multiline="true"><?= $body ?></div>

              <textarea class="blog-editor__html" name="body" data-source spellcheck="false" hidden><?= e($body) ?></textarea>

              <div class="blog-editor__status">
                <span data-words>0 words</span>
                <span data-uploading hidden>Uploading picture…</span>
              </div>

              <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" data-image-input hidden>
            </div>

            <?php if ($err('body')): ?><span class="a-error"><?= e($err('body')) ?></span><?php endif; ?>
            <span class="a-hint">Pictures can be inserted with the button, dragged in, or pasted. Each is uploaded and resized for you.</span>
          </div>

        </div>
      </div>
    </section>

    <!-- ================= Side panels ================= -->
    <div class="a-stack">

      <section class="a-panel">
        <div class="a-panel__head"><h2>Publishing</h2></div>
        <div class="a-panel__body a-stack">
          <div class="blog-state blog-state--<?= $isLive ? 'live' : ($isScheduled ? 'scheduled' : 'draft') ?>">
            <?php if ($isLive): ?>
              <strong>Live</strong> since <?= e(pretty_date($post['published_at'], true)) ?>
            <?php elseif ($isScheduled): ?>
              <strong>Scheduled</strong> for <?= e(pretty_date($post['published_at'], true)) ?>
            <?php else: ?>
              <strong>Draft</strong> — not on the website
            <?php endif; ?>
          </div>

          <div class="a-field <?= $err('published_at') ? 'has-error' : '' ?>">
            <label class="a-switch">
              <input type="checkbox" name="schedule" value="1" data-schedule-toggle
                     <?= $scheduleOn ? 'checked' : '' ?>>
              <span class="a-switch__text">Schedule for later</span>
            </label>

            <span class="a-hint" data-schedule-off <?= $scheduleOn ? 'hidden' : '' ?>>
              Publishing puts the article on the website straight away.
            </span>

            <div class="a-schedule" data-schedule-panel <?= $scheduleOn ? '' : 'hidden' ?>>
              <label class="a-label" for="post-published-at">Go live at</label>
              <input id="post-published-at" class="a-input" type="datetime-local"
                     name="published_at" value="<?= e($publishAt) ?>">
              <span class="a-hint">The article stays off the website until this time.</span>
            </div>

            <?php if ($err('published_at')): ?><span class="a-error"><?= e($err('published_at')) ?></span><?php endif; ?>
          </div>

          <?php if ($editing): ?>
            <dl class="a-def">
              <div><dt>Reading time</dt><dd><?= (int) $post['reading_minutes'] ?> min</dd></div>
              <div><dt>Views</dt><dd><?= number_format((int) $post['views']) ?></dd></div>
              <div><dt>Last saved</dt><dd><?= e(pretty_date($post['updated_at'], true)) ?></dd></div>
            </dl>
          <?php endif; ?>
        </div>
        <div class="a-panel__foot blog-actions">
          <button class="a-btn a-btn--ghost" type="submit" name="action" value="draft">
            <?= $isLive ? 'Unpublish to draft' : 'Save draft' ?>
          </button>
          <?php // The label follows the switch, so it cannot promise to
                // schedule an article that is about to go out immediately. ?>
          <button class="a-btn" type="submit" name="action" value="publish"
                  data-publish-btn data-live="<?= $isLive ? '1' : '0' ?>">
            <?= $isLive ? 'Update' : ($scheduleOn ? 'Schedule' : 'Publish') ?>
          </button>
        </div>
      </section>

      <section class="a-panel">
        <div class="a-panel__head"><h2>Cover image</h2></div>
        <div class="a-panel__body a-stack">
          <?php if ($editing && !empty($post['cover_image'])): ?>
            <figure class="blog-cover-current">
              <img src="<?= e(image($post['cover_image'])) ?>" alt="">
            </figure>
            <label class="a-switch">
              <input type="checkbox" name="remove_cover" value="1">
              <span class="a-switch__text">Remove this image</span>
            </label>
          <?php endif; ?>

          <label class="a-drop">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none"><path d="M12 16V4m0 0L7.5 8.5M12 4l4.5 4.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
            <p><strong><?= $editing && !empty($post['cover_image']) ? 'Replace the image' : 'Choose an image' ?></strong> or drop it here</p>
            <input type="file" name="cover" accept="image/jpeg,image/png,image/webp,image/gif" data-cover-input>
            <span class="a-drop__list"></span>
          </label>

          <label class="a-field <?= $err('cover_alt') ? 'has-error' : '' ?>">
            <span class="a-label">Describe the picture</span>
            <input class="a-input" type="text" name="cover_alt" value="<?= e($val('cover_alt')) ?>" maxlength="200"
                   placeholder="A Bates saddle fitted on a bay horse">
            <span class="a-hint">Read aloud to blind visitors, and shown when the post is shared. Landscape, at least 1200px wide, works best.</span>
          </label>
        </div>
      </section>

      <section class="a-panel">
        <div class="a-panel__head"><h2>Organisation</h2></div>
        <div class="a-panel__body a-stack">
          <?php // A div rather than a label, because the chips below are
                // buttons and a label must not wrap them. ?>
          <div class="a-field">
            <label class="a-label" for="post-topic">Topic</label>
            <input id="post-topic" class="a-input" type="text" name="topic" value="<?= e($val('topic')) ?>"
                   maxlength="80" list="blog-topics" placeholder="Saddle fitting" autocomplete="off"
                   data-topic-input>
            <datalist id="blog-topics">
              <?php foreach (array_unique(array_merge($topics, ['Saddle fitting', 'Horse care', 'Rider kit', 'Yard & stable', 'News'])) as $t): ?>
                <option value="<?= e($t) ?>">
              <?php endforeach; ?>
            </datalist>
            <span class="a-hint">
              Type any topic you like &mdash; one you have not used before is created when you save.
              Readers browse the blog by topic, so reusing a heading keeps those articles together.
              Leave it empty and the article simply sits under &ldquo;All&rdquo;.
            </span>

            <?php if ($topics !== []): ?>
              <div class="a-topics" data-topic-chips role="group" aria-label="Topics already in use">
                <span class="a-topics__lead">In use:</span>
                <?php foreach ($topics as $t): ?>
                  <button class="a-topic" type="button" data-topic="<?= e($t) ?>"><?= e($t) ?></button>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>

          <label class="a-field">
            <span class="a-label">Author</span>
            <input class="a-input" type="text" name="author_name" value="<?= e($val('author_name')) ?>" maxlength="120"
                   placeholder="Tack Rack">
            <span class="a-hint">Leave blank to credit Tack Rack.</span>
          </label>
        </div>
      </section>

      <section class="a-panel" id="seo-panel"
               data-seo-suffix="<?= e(setting('seo_title_suffix', 'Tack Rack Kenya')) ?>"
               data-seo-host="<?= e(preg_replace('#^https?://#', '', rtrim(BASE_URL, '/'))) ?>"
               data-seo-section="blog"
               data-seo-path="/blog/<?= e($val('slug') ?: 'your-post') ?>">
        <div class="a-panel__head">
          <h2>Search &amp; sharing</h2>
          <p>How the post appears in Google and when shared. Leave these blank and the title and summary are used.</p>
        </div>
        <div class="a-panel__body a-stack">
          <div class="a-serp">
            <div class="a-serp__crumb">
              <span class="a-serp__favicon">TR</span>
              <span class="a-serp__site">
                <strong><?= e(setting('site_name', 'Tack Rack')) ?></strong>
                <span data-serp-url></span>
              </span>
            </div>
            <div class="a-serp__title" data-serp-title></div>
            <div class="a-serp__desc" data-serp-desc></div>
          </div>

          <label class="a-field <?= $err('meta_title') ? 'has-error' : '' ?>">
            <span class="a-label">Meta title</span>
            <input class="a-input" type="text" name="meta_title" value="<?= e($val('meta_title')) ?>" maxlength="190"
                   placeholder="Defaults to the post title"
                   data-seo-title data-seo-fallback="<?= e($val('title')) ?>">
            <span class="a-serp__meter">
              <span class="a-serp__bar"><i></i></span>
              <span data-seo-title-count></span>
            </span>
          </label>

          <label class="a-field <?= $err('meta_desc') ? 'has-error' : '' ?>">
            <span class="a-label">Meta description</span>
            <textarea class="a-textarea" name="meta_desc" rows="3" maxlength="300"
                      placeholder="Defaults to the summary"
                      data-seo-desc data-seo-fallback-from="[data-blog-excerpt]"><?= e($val('meta_desc')) ?></textarea>
            <span class="a-serp__meter">
              <span class="a-serp__bar"><i></i></span>
              <span data-seo-desc-count></span>
            </span>
          </label>
        </div>
      </section>

    </div>
  </div>
</form>

<?php if ($editing): ?>
  <form method="post" action="<?= e(url('/admin/blog/' . $post['id'] . '/delete')) ?>" class="a-danger-zone"
        data-confirm="Delete &quot;<?= e($post['title']) ?>&quot;? This cannot be undone.">
    <?= csrf_field() ?>
    <div>
      <strong>Delete this post</strong>
      <p>It is removed from the website at once, and its address stops working.</p>
    </div>
    <button class="a-btn a-btn--danger a-btn--sm" type="submit">Delete post</button>
  </form>
<?php endif; ?>
