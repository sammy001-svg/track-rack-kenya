/* =====================================================================
   TACK RACK KENYA — admin console behaviour
   ===================================================================== */
(function () {
  'use strict';

  const $  = (s, c = document) => c.querySelector(s);
  const $$ = (s, c = document) => Array.from(c.querySelectorAll(s));

  /* --- Sidebar (mobile) --- */
  function initSidebar() {
    const burger = $('#a-burger');
    const scrim  = $('#a-scrim');

    const toggle = (force) => {
      const open = typeof force === 'boolean' ? force : !document.body.classList.contains('a-nav-open');
      document.body.classList.toggle('a-nav-open', open);
    };

    if (burger) burger.addEventListener('click', () => toggle());
    if (scrim)  scrim.addEventListener('click', () => toggle(false));

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') toggle(false);
    });
  }

  /* --- Flash dismissal --- */
  function initFlashes() {
    $$('.a-flash').forEach((flash) => {
      const close = $('button', flash);
      if (close) close.addEventListener('click', () => flash.remove());
      window.setTimeout(() => flash.remove(), 7000);
    });
  }

  /* --- Confirm destructive actions --- */
  function initConfirm() {
    document.addEventListener('submit', (e) => {
      const form = e.target;
      const message = form.dataset.confirm;
      if (message && !window.confirm(message)) e.preventDefault();
    });
  }

  /* --- Auto-slug from a name field --- */
  function slugify(text) {
    return text.toLowerCase()
      .normalize('NFD').replace(/[̀-ͯ]/g, '')
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '');
  }

  function initSlug() {
    const source = $('[data-slug-source]');
    const target = $('[data-slug-target]');
    if (!source || !target) return;

    // Only track the name while the slug has not been hand-edited.
    let linked = target.value.trim() === '' || target.dataset.linked === '1';

    target.addEventListener('input', () => { linked = false; });

    source.addEventListener('input', () => {
      if (linked) target.value = slugify(source.value);
    });
  }

  /* --- Filter bar: submit on change --- */
  function initFilters() {
    $$('form[data-auto-submit]').forEach((form) => {
      $$('select', form).forEach((select) => {
        select.addEventListener('change', () => {
          const page = $('input[name="page"]', form);
          if (page) page.value = '1';
          form.submit();
        });
      });

      const search = $('input[type="search"]', form);
      if (search) {
        let timer = null;
        search.addEventListener('input', () => {
          window.clearTimeout(timer);
          timer = window.setTimeout(() => form.submit(), 550);
        });
      }
    });
  }

  /* --- File drop zone --- */
  function initDropzones() {
    $$('.a-drop').forEach((zone) => {
      const input = $('input[type="file"]', zone);
      const list  = $('.a-drop__list', zone);
      if (!input) return;

      const describe = (files) => {
        if (!list) return;
        if (!files || !files.length) { list.textContent = ''; return; }
        list.textContent = files.length === 1
          ? files[0].name
          : files.length + ' files selected';
      };

      zone.addEventListener('click', (e) => {
        if (e.target !== input) input.click();
      });

      input.addEventListener('change', () => describe(input.files));

      ['dragenter', 'dragover'].forEach((type) => {
        zone.addEventListener(type, (e) => {
          e.preventDefault();
          zone.classList.add('is-over');
        });
      });

      ['dragleave', 'drop'].forEach((type) => {
        zone.addEventListener(type, (e) => {
          e.preventDefault();
          zone.classList.remove('is-over');
        });
      });

      zone.addEventListener('drop', (e) => {
        if (!e.dataTransfer || !e.dataTransfer.files.length) return;
        input.files = e.dataTransfer.files;
        describe(input.files);
      });
    });
  }

  /* --- Variant repeater --- */
  function initRepeater() {
    const wrap = $('#variant-rows');
    const add  = $('#variant-add');
    if (!wrap || !add) return;

    const buildRow = () => {
      const row = document.createElement('div');
      row.className = 'a-repeat-row';
      row.innerHTML =
        '<input class="a-input" type="text" name="variant_label[]" placeholder="Size" maxlength="80">' +
        '<input class="a-input" type="text" name="variant_value[]" placeholder="17.5 in" maxlength="120">' +
        '<button class="a-icon-btn a-icon-btn--danger" type="button" data-remove-row aria-label="Remove">' +
          '<svg width="13" height="13" viewBox="0 0 24 24" fill="none"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>' +
        '</button>';
      return row;
    };

    add.addEventListener('click', () => {
      const row = buildRow();
      wrap.appendChild(row);
      const first = $('input', row);
      if (first) first.focus();
    });

    wrap.addEventListener('click', (e) => {
      const button = e.target.closest('[data-remove-row]');
      if (button) button.closest('.a-repeat-row').remove();
    });
  }

  /* --- Warn before leaving a form with unsaved edits --- */
  function initDirtyGuard() {
    const form = $('form[data-dirty-guard]');
    if (!form) return;

    let dirty = false;

    form.addEventListener('input', () => { dirty = true; });
    form.addEventListener('change', () => { dirty = true; });
    form.addEventListener('submit', () => { dirty = false; });

    window.addEventListener('beforeunload', (e) => {
      if (!dirty) return;
      e.preventDefault();
      e.returnValue = '';
    });
  }

  /* --- Live Google-result preview on the SEO panel --- */
  function initSerpPreview() {
    const panel = $('#seo-panel');
    if (!panel) return;

    const titleField = $('[data-seo-title]', panel);
    const descField  = $('[data-seo-desc]', panel);
    const nameField  = $('[data-slug-source]');
    const slugField  = $('[data-slug-target]');

    const outTitle = $('[data-serp-title]', panel);
    const outDesc  = $('[data-serp-desc]', panel);
    const outUrl   = $('[data-serp-url]', panel);

    const suffix  = panel.dataset.seoSuffix || '';
    const host    = panel.dataset.seoHost || '';
    // Products and blog posts share this panel; the section names the
    // path segment ("product", "blog") the preview URL is built from.
    const section = panel.dataset.seoSection || 'product';

    // A description can fall back to another field as it is typed — the
    // blog's summary — rather than only to a value fixed at page load.
    const fallbackFrom = descField && descField.dataset.seoFallbackFrom
      ? $(descField.dataset.seoFallbackFrom)
      : null;

    // Google truncates around these lengths.
    const TITLE_MAX = 60;
    const DESC_MAX  = 158;
    const DESC_MIN  = 70;

    function meter(field, length, max, min) {
      const wrap = field.closest('.a-field');
      if (!wrap) return;

      const bar   = $('.a-serp__bar', wrap);
      const fill  = bar ? $('i', bar) : null;
      const count = $('[data-seo-title-count], [data-seo-desc-count]', wrap);

      if (fill) fill.style.width = Math.min(100, (length / max) * 100) + '%';

      if (bar) {
        bar.classList.toggle('is-over', length > max);
        bar.classList.toggle('is-short', min !== undefined && length > 0 && length < min);
      }

      if (count) {
        count.textContent = length + ' / ' + max
          + (length > max ? ' — will be cut off' : '');
      }
    }

    function update() {
      const rawTitle = (titleField.value.trim())
        || (nameField ? nameField.value.trim() : '')
        || titleField.dataset.seoFallback
        || 'Product name';

      const full = suffix && rawTitle !== suffix ? rawTitle + ' | ' + suffix : rawTitle;

      const rawDesc = (descField.value.trim())
        || (fallbackFrom ? fallbackFrom.value.trim() : '')
        || descField.dataset.seoFallback
        || 'A short description helps this ' + section + ' earn clicks from search results.';

      if (outTitle) outTitle.textContent = full;
      if (outDesc)  outDesc.textContent  = rawDesc;

      if (outUrl) {
        const slug = slugField && slugField.value.trim()
          ? slugField.value.trim()
          : (panel.dataset.seoPath || '').replace('/' + section + '/', '');
        outUrl.textContent = host + ' › ' + section + ' › ' + slug;
      }

      meter(titleField, full.length, TITLE_MAX);
      meter(descField, rawDesc.length, DESC_MAX, DESC_MIN);
    }

    [titleField, descField, nameField, slugField, fallbackFrom].forEach((field) => {
      if (field) field.addEventListener('input', update);
    });

    update();
  }

  /* --- Blog: the article editor ---
   *
   * A contenteditable surface with a toolbar, kept in step with the hidden
   * <textarea name="body"> the form actually submits. Pictures go up to the
   * server as they are added — by button, by dragging in, or by pasting —
   * so the body only ever holds the path, never the image itself.
   *
   * Pasted markup is cleaned to the same short list of tags the server
   * allows, so what you see while writing is what will be published. The
   * server still cleans everything again on save: this is for honesty in
   * the editor, not for security.
   */
  function initBlogEditor() {
    const root = $('[data-blog-editor]');
    if (!root) return;

    const surface   = $('[data-surface]', root);
    const source    = $('[data-source]', root);
    const blockPick = $('[data-block]', root);
    const fileInput = $('[data-image-input]', root);
    const words     = $('[data-words]', root);
    const uploading = $('[data-uploading]', root);
    const srcButton = $('[data-action="source"]', root);
    const form      = root.closest('form');
    const csrf      = form ? ($('input[name="csrf_token"]', form) || {}).value : '';
    const uploadUrl = root.dataset.uploadUrl;

    const ALLOWED = ['p', 'br', 'strong', 'em', 'u', 's', 'h2', 'h3', 'h4', 'ul', 'ol', 'li',
                     'blockquote', 'hr', 'a', 'figure', 'figcaption', 'img',
                     'table', 'thead', 'tbody', 'tr', 'th', 'td'];
    const RENAME  = { b: 'strong', i: 'em', h1: 'h2', h5: 'h4', h6: 'h4', strike: 's', del: 's', div: 'p' };
    const DROP    = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button',
                     'select', 'textarea', 'svg', 'math', 'noscript', 'template', 'meta', 'link', 'head', 'title'];

    // Enter makes a paragraph, not a <div>.
    try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) { /* older browsers */ }

    /* -- keep the submitted field in step ------------------------------ */
    let inSource = false;

    function sync() {
      if (!inSource) source.value = surface.innerHTML.trim();
      const text  = (inSource ? source.value.replace(/<[^>]+>/g, ' ') : surface.innerText) || '';
      const count = (text.trim().match(/\S+/g) || []).length;
      words.textContent = count.toLocaleString() + (count === 1 ? ' word' : ' words')
        + (count > 0 ? ' · about ' + Math.max(1, Math.round(count / 200)) + ' min read' : '');
    }

    surface.addEventListener('input', sync);
    if (form) form.addEventListener('submit', () => {
      if (inSource) surface.innerHTML = source.value;
      inSource = false;
      sync();
    });

    /* -- toolbar --------------------------------------------------------- */
    function run(cmd, value) {
      surface.focus();
      document.execCommand(cmd, false, value);
      sync();
      reflect();
    }

    $$('[data-cmd]', root).forEach((btn) => {
      // mousedown, not click: a click would take focus, and the selection with it.
      btn.addEventListener('mousedown', (e) => e.preventDefault());
      btn.addEventListener('click', () => run(btn.dataset.cmd));
    });

    blockPick.addEventListener('change', () => {
      run('formatBlock', '<' + blockPick.value + '>');
    });

    $('[data-action="link"]', root).addEventListener('mousedown', (e) => e.preventDefault());
    $('[data-action="link"]', root).addEventListener('click', addLink);

    $('[data-action="image"]', root).addEventListener('mousedown', (e) => e.preventDefault());
    $('[data-action="image"]', root).addEventListener('click', () => {
      saveSelection();
      fileInput.click();
    });

    fileInput.addEventListener('change', () => {
      Array.from(fileInput.files || []).forEach(uploadImage);
      fileInput.value = '';
    });

    surface.addEventListener('keydown', (e) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        addLink();
      }
    });

    // Light up the buttons that describe where the cursor is.
    function reflect() {
      if (inSource) return;
      ['bold', 'italic', 'underline', 'insertUnorderedList', 'insertOrderedList'].forEach((cmd) => {
        const btn = $('[data-cmd="' + cmd + '"]', root);
        if (btn) {
          let on = false;
          try { on = document.queryCommandState(cmd); } catch (e) { /* ignore */ }
          btn.classList.toggle('is-active', on);
        }
      });

      const sel = window.getSelection();
      let node = sel && sel.anchorNode;
      while (node && node !== surface) {
        if (node.nodeType === 1 && /^(P|H2|H3|BLOCKQUOTE)$/.test(node.nodeName)) {
          blockPick.value = node.nodeName.toLowerCase();
          return;
        }
        node = node.parentNode;
      }
      blockPick.value = 'p';
    }

    document.addEventListener('selectionchange', () => {
      if (document.activeElement === surface) reflect();
    });

    /* -- links ------------------------------------------------------------ */
    function addLink() {
      const sel  = window.getSelection();
      const text = sel ? sel.toString() : '';
      let url = window.prompt('Link address — a web page, or an email like name@example.com', 'https://');

      if (url === null) return;
      url = url.trim();
      if (url === '' || url === 'https://') return;

      // An email address on its own becomes a mailto: link.
      if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(url)) url = 'mailto:' + url;
      // A bare domain gets https:// in front.
      if (!/^(https?:|mailto:|tel:|\/|#)/i.test(url)) url = 'https://' + url;

      if (/^\s*(javascript|data|vbscript):/i.test(url)) {
        window.alert('That kind of link is not allowed.');
        return;
      }

      surface.focus();
      if (text === '') {
        // Nothing selected: put the address in as its own link text.
        const a = document.createElement('a');
        a.href = url;
        a.textContent = url.replace(/^mailto:/, '');
        insertNode(a);
      } else {
        document.execCommand('createLink', false, url);
      }
      sync();
    }

    /* -- pictures --------------------------------------------------------- */
    let saved = null;

    function saveSelection() {
      const sel = window.getSelection();
      if (sel && sel.rangeCount && surface.contains(sel.anchorNode)) saved = sel.getRangeAt(0).cloneRange();
    }

    function insertNode(node) {
      const sel = window.getSelection();
      let range = saved;
      saved = null;

      if (!range) {
        range = sel && sel.rangeCount && surface.contains(sel.anchorNode) ? sel.getRangeAt(0) : null;
      }

      if (!range) {
        surface.appendChild(node);
      } else {
        range.deleteContents();
        range.insertNode(node);
        range.setStartAfter(node);
        range.collapse(true);
        sel.removeAllRanges();
        sel.addRange(range);
      }
    }

    /** Insert a figure where the cursor is, and leave a paragraph after it to keep typing in. */
    function placeFigure(figure) {
      surface.focus();
      const sel = window.getSelection();
      let range = saved || (sel && sel.rangeCount && surface.contains(sel.anchorNode) ? sel.getRangeAt(0) : null);
      saved = null;

      // A figure is a block: put it after the block the cursor is in, not inside it.
      let block = range ? range.startContainer : null;
      while (block && block.parentNode !== surface) block = block.parentNode;

      const after = document.createElement('p');
      after.appendChild(document.createElement('br'));

      if (block && block.parentNode === surface) {
        surface.insertBefore(figure, block.nextSibling);
      } else {
        surface.appendChild(figure);
      }
      surface.insertBefore(after, figure.nextSibling);

      const r = document.createRange();
      r.setStart(after, 0);
      r.collapse(true);
      sel.removeAllRanges();
      sel.addRange(r);
    }

    let pending = 0;

    function uploadImage(file) {
      if (!file || !/^image\/(jpeg|png|webp|gif)$/.test(file.type)) {
        window.alert('Pictures must be JPG, PNG, WebP or GIF.');
        return;
      }
      if (file.size > 5 * 1024 * 1024) {
        window.alert('That picture is over 5 MB. Please use a smaller one.');
        return;
      }

      // Show it straight away, faded, while it uploads.
      const figure  = document.createElement('figure');
      const img     = document.createElement('img');
      const caption = document.createElement('figcaption');
      img.alt = '';
      img.src = URL.createObjectURL(file);
      figure.className = 'is-uploading';
      figure.appendChild(img);
      figure.appendChild(caption);
      placeFigure(figure);

      pending++;
      uploading.hidden = false;

      const data = new FormData();
      data.append('image', file);
      data.append('csrf_token', csrf);

      fetch(uploadUrl, {
        method: 'POST',
        body: data,
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
      })
        .then((res) => res.json().then((json) => ({ ok: res.ok, json })))
        .then(({ ok, json }) => {
          if (!ok || !json.ok) throw new Error(json.error || 'The picture could not be uploaded.');
          URL.revokeObjectURL(img.src);
          // Store the path, not the full address, so the post survives a change of domain.
          img.src = json.path;
          figure.classList.remove('is-uploading');
          if (!figure.className) figure.removeAttribute('class');
          sync();
        })
        .catch((err) => {
          figure.remove();
          window.alert(err.message || 'The picture could not be uploaded.');
          sync();
        })
        .finally(() => {
          pending = Math.max(0, pending - 1);
          uploading.hidden = pending === 0;
        });
    }

    // A form submitted mid-upload would save a temporary blob: address.
    if (form) form.addEventListener('submit', (e) => {
      if (pending > 0) {
        e.preventDefault();
        window.alert('A picture is still uploading. Please wait a moment and try again.');
      }
    });

    /* -- drag and drop --------------------------------------------------- */
    ['dragenter', 'dragover'].forEach((type) => surface.addEventListener(type, (e) => {
      if (e.dataTransfer && Array.from(e.dataTransfer.types).includes('Files')) {
        e.preventDefault();
        root.classList.add('is-dragover');
      }
    }));
    ['dragleave', 'drop'].forEach((type) => surface.addEventListener(type, () => root.classList.remove('is-dragover')));

    surface.addEventListener('drop', (e) => {
      const files = Array.from((e.dataTransfer && e.dataTransfer.files) || []).filter((f) => f.type.startsWith('image/'));
      if (files.length === 0) return;
      e.preventDefault();

      // Drop where the pointer is, where the browser can tell us.
      if (document.caretRangeFromPoint) {
        const r = document.caretRangeFromPoint(e.clientX, e.clientY);
        if (r) saved = r;
      }
      files.forEach(uploadImage);
    });

    /* -- paste ------------------------------------------------------------ */
    surface.addEventListener('paste', (e) => {
      const data = e.clipboardData;
      if (!data) return;

      const images = Array.from(data.files || []).filter((f) => f.type.startsWith('image/'));
      if (images.length > 0 && !data.getData('text/html')) {
        e.preventDefault();
        saveSelection();
        images.forEach(uploadImage);
        return;
      }

      const html = data.getData('text/html');
      e.preventDefault();

      if (html) {
        const result = clean(html);
        document.execCommand('insertHTML', false, result.html);
        if (result.remoteImages > 0) {
          window.alert(
            result.remoteImages === 1
              ? 'One picture came from another website and was left out. Use Add picture to upload your own copy.'
              : result.remoteImages + ' pictures came from other websites and were left out. Use Add picture to upload your own copies.'
          );
        }
      } else {
        const text = data.getData('text/plain');
        // Keep paragraph breaks from plain text.
        const paras = text.split(/\r?\n\s*\r?\n/).map((p) =>
          '<p>' + p.replace(/[&<>]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[c])).replace(/\r?\n/g, '<br>') + '</p>'
        ).join('');
        document.execCommand('insertHTML', false, paras);
      }
      sync();
    });

    /**
     * Reduce pasted markup to the tags the site keeps.
     *
     * Returns the markup and a count of the pictures that were hosted
     * elsewhere, so the author can be told why they are missing.
     */
    function clean(html) {
      // Park every picture source before parsing. Chrome fetches the images
      // in a parsed fragment even though it is never displayed, so markup
      // pasted from a web page or an email would quietly call home — a
      // tracking pixel included. Parked sources are restored below, but only
      // for pictures we host. This is not the security boundary: anything the
      // expression misses is still handled by the walk, and by the sanitiser
      // on the server. It is only here to keep the paste from making requests.
      html = html.replace(/\s(src|srcset)\s*=/gi, ' data-parked-$1=');

      const doc = new DOMParser().parseFromString(html, 'text/html');
      let remoteImages = 0;

      (function walk(node) {
        Array.from(node.childNodes).forEach((child) => {
          if (child.nodeType === 8) { child.remove(); return; }       // comments
          if (child.nodeType !== 1) return;                            // text stays

          let tag = child.nodeName.toLowerCase();

          if (DROP.includes(tag)) { child.remove(); return; }

          if (RENAME[tag]) {
            const el = doc.createElement(RENAME[tag]);
            while (child.firstChild) el.appendChild(child.firstChild);
            Array.from(child.attributes).forEach((a) => el.setAttribute(a.name, a.value));
            child.replaceWith(el);
            child = el;
            tag = RENAME[tag];
          }

          if (!ALLOWED.includes(tag)) {
            walk(child);
            child.replaceWith(...child.childNodes);
            return;
          }

          if (tag === 'img') {
            const parked = child.getAttribute('data-parked-src') || '';
            if (ourUpload(parked)) {
              child.setAttribute('src', parked);
            } else {
              // A picture with no source at all is not worth mentioning;
              // one pointing somewhere else is, so the author can upload it.
              if (parked.trim() !== '') remoteImages += 1;
              child.remove();
              return;
            }
          }

          Array.from(child.attributes).forEach((a) => {
            const keep = (tag === 'a' && a.name === 'href') || (tag === 'img' && (a.name === 'src' || a.name === 'alt'));
            if (!keep || /^\s*(javascript|data|vbscript):/i.test(a.value)) child.removeAttribute(a.name);
          });

          walk(child);
        });
      })(doc.body);

      return { html: doc.body.innerHTML, remoteImages };
    }

    /** Mirror of the server's rule: a picture we host, or none at all. */
    function ourUpload(url) {
      const probe = url.replace(/\s+/g, '').toLowerCase();

      if (probe === '' || probe.startsWith('//')) return false;
      if (probe.startsWith('/uploads/')) return true;

      try {
        const parsed = new URL(probe, window.location.origin);
        return parsed.origin === window.location.origin
          && parsed.pathname.startsWith('/uploads/');
      } catch {
        return false;
      }
    }

    /* -- raw HTML view ---------------------------------------------------- */
    srcButton.addEventListener('click', () => {
      inSource = !inSource;

      if (inSource) {
        source.value = surface.innerHTML.trim();
        source.hidden = false;
        root.classList.add('is-source');
        source.focus();
      } else {
        surface.innerHTML = source.value;
        source.hidden = true;
        root.classList.remove('is-source');
        surface.focus();
      }

      srcButton.setAttribute('aria-pressed', inSource ? 'true' : 'false');
      sync();
    });

    source.addEventListener('input', sync);

    sync();
  }

  /**
   * The topic field takes anything typed into it. These chips are only a
   * shortcut to the headings already in use, so an article joins the ones
   * it belongs with instead of starting a shelf of its own.
   */
  function initTopicChips() {
    const chips = $('[data-topic-chips]');
    const input = $('[data-topic-input]');
    if (!chips || !input) return;

    const mark = () => {
      const current = input.value.trim().toLowerCase();
      $$('.a-topic', chips).forEach((chip) => {
        chip.classList.toggle('is-on', chip.dataset.topic.toLowerCase() === current);
      });
    };

    chips.addEventListener('click', (e) => {
      const chip = e.target.closest('.a-topic');
      if (!chip) return;

      // Clicking the topic already in the field clears it, so a chip can be
      // taken back off without reaching for the keyboard.
      const same = input.value.trim().toLowerCase() === chip.dataset.topic.toLowerCase();
      input.value = same ? '' : chip.dataset.topic;
      input.dispatchEvent(new Event('input', { bubbles: true }));
      mark();
    });

    input.addEventListener('input', mark);
    mark();
  }

  /**
   * Publishing is immediate. The date field only appears once scheduling is
   * asked for, so a date left over from an earlier visit cannot quietly
   * hold an article back.
   */
  function initSchedule() {
    const toggle = $('[data-schedule-toggle]');
    const panel  = $('[data-schedule-panel]');
    if (!toggle || !panel) return;

    const off   = $('[data-schedule-off]');
    const field = $('input[type="datetime-local"]', panel);
    const btn   = $('[data-publish-btn]');

    const sync = () => {
      panel.hidden = !toggle.checked;
      if (off) off.hidden = toggle.checked;

      if (btn) {
        btn.textContent = toggle.checked
          ? 'Schedule'
          : (btn.dataset.live === '1' ? 'Update' : 'Publish');
      }

      // Ticking the box with nothing in the field would only earn a
      // validation error, so offer an hour from now to adjust.
      if (toggle.checked && field && !field.value) {
        const when = new Date(Date.now() + 60 * 60 * 1000);
        when.setMinutes(when.getMinutes() - when.getTimezoneOffset());
        field.value = when.toISOString().slice(0, 16);
      }
    };

    toggle.addEventListener('change', sync);
    sync();
  }

  function boot() {
    initSidebar();
    initFlashes();
    initConfirm();
    initSlug();
    initFilters();
    initDropzones();
    initRepeater();
    initDirtyGuard();
    initSerpPreview();
    initBlogEditor();
    initTopicChips();
    initSchedule();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
