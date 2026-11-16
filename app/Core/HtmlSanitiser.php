<?php
namespace App\Core;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Reduces editor HTML to a known-safe subset before it is stored.
 *
 * Article bodies are rendered unescaped, so this is the security boundary
 * for anything written in the admin panel. It parses the markup into a DOM
 * and rebuilds it from an allowlist — of tags, of the attributes each tag
 * may carry, and of the URL schemes a link or image may point at — rather
 * than trying to pattern-match the bad parts out, which is the approach
 * that tends to miss something.
 *
 * Anything not on the list is handled one of three ways:
 *   - dangerous elements (script, iframe, form…) go, contents and all;
 *   - formatting the editor is not meant to produce (span, font…) is
 *     unwrapped, keeping the text inside it;
 *   - a few near-misses are renamed to their house equivalent, so a pasted
 *     <b> becomes <strong> and a stray <h1> does not compete with the
 *     article's own title.
 */
final class HtmlSanitiser
{
    /** Tag => the attributes it may keep. */
    private const ALLOWED = [
        'p'          => [],
        'br'         => [],
        'strong'     => [],
        'em'         => [],
        'u'          => [],
        's'          => [],
        'h2'         => [],
        'h3'         => [],
        'h4'         => [],
        'ul'         => [],
        'ol'         => [],
        'li'         => [],
        'blockquote' => [],
        'hr'         => [],
        'a'          => ['href', 'title'],
        'figure'     => [],
        'figcaption' => [],
        'img'        => ['src', 'alt', 'width', 'height'],
        'table'      => [],
        'thead'      => [],
        'tbody'      => [],
        'tr'         => [],
        'th'         => ['colspan', 'rowspan'],
        'td'         => ['colspan', 'rowspan'],
    ];

    /** Removed with everything inside them. */
    private const DANGEROUS = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
        'form', 'input', 'button', 'select', 'option', 'textarea', 'label',
        'svg', 'math', 'noscript', 'template', 'link', 'meta', 'base', 'title', 'head',
    ];

    /** Renamed to the tag the house style uses for the same thing. */
    private const RENAME = [
        'b'  => 'strong',
        'i'  => 'em',
        'h1' => 'h2',   // the article title is the page's only h1
        'h5' => 'h4',
        'h6' => 'h4',
        'strike' => 's',
        'del'    => 's',
    ];

    /** Block-level wrappers the editor or a paste may leave behind. */
    private const BLOCK_TO_PARAGRAPH = ['div', 'section', 'article', 'header', 'footer', 'main', 'aside'];

    public static function clean(string $html): string
    {
        $html = trim($html);

        if ($html === '') {
            return '';
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        // The XML prolog makes libxml read the input as UTF-8 rather than
        // Latin-1, which would otherwise mangle every accented character.
        $doc->loadHTML(
            '<?xml encoding="utf-8" ?><div id="__root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('__root');

        if (!$root instanceof DOMElement) {
            return '';
        }

        self::walk($root, $doc);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return self::tidy($out);
    }

    /** Clean every child of $node, depth first. */
    private static function walk(DOMNode $node, DOMDocument $doc): void
    {
        // Iterate over a copy: the loop removes and replaces nodes.
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $node->removeChild($child);
                continue;
            }

            if (!$child instanceof DOMElement) {
                continue; // text survives as text
            }

            $tag = strtolower($child->nodeName);

            if (in_array($tag, self::DANGEROUS, true)) {
                $node->removeChild($child);
                continue;
            }

            if (isset(self::RENAME[$tag])) {
                $child = self::rename($child, self::RENAME[$tag], $doc);
                $tag   = self::RENAME[$tag];
            } elseif (in_array($tag, self::BLOCK_TO_PARAGRAPH, true)) {
                // A div wrapping other blocks is just a container: unwrap it.
                // A div wrapping text is a paragraph the editor wrote as a div.
                if (self::holdsBlocks($child)) {
                    self::walk($child, $doc);
                    self::unwrap($child);
                    continue;
                }
                $child = self::rename($child, 'p', $doc);
                $tag   = 'p';
            }

            if (!isset(self::ALLOWED[$tag])) {
                // Formatting we do not keep: drop the tag, keep the words.
                self::walk($child, $doc);
                self::unwrap($child);
                continue;
            }

            self::scrubAttributes($child, $tag);

            if ($tag === 'img' && !$child->hasAttribute('src')) {
                $node->removeChild($child); // an image with no safe source is nothing
                continue;
            }

            self::walk($child, $doc);
        }
    }

    /** Keep only the attributes this tag is allowed, and only safe values. */
    private static function scrubAttributes(DOMElement $el, string $tag): void
    {
        $keep = self::ALLOWED[$tag];

        foreach (iterator_to_array($el->attributes) as $attr) {
            $name = strtolower($attr->nodeName);

            if (!in_array($name, $keep, true)) {
                $el->removeAttribute($attr->nodeName);
                continue;
            }

            $value = trim($attr->nodeValue ?? '');

            if ($name === 'href' && !self::safeHref($value)) {
                $el->removeAttribute('href');
            } elseif ($name === 'src' && !self::safeSrc($value)) {
                $el->removeAttribute('src');
            } elseif (in_array($name, ['width', 'height', 'colspan', 'rowspan'], true)
                      && !ctype_digit($value)) {
                $el->removeAttribute($attr->nodeName);
            }
        }

        if ($tag === 'a' && $el->hasAttribute('href')) {
            // Links that leave the site open in a new tab, and cannot reach
            // back into ours through window.opener.
            if (preg_match('#^https?://#i', $el->getAttribute('href'))
                && !self::isOwnHost($el->getAttribute('href'))) {
                $el->setAttribute('target', '_blank');
                $el->setAttribute('rel', 'noopener noreferrer');
            }
        }

        if ($tag === 'img') {
            $el->setAttribute('loading', 'lazy');
            $el->setAttribute('decoding', 'async');

            if (!$el->hasAttribute('alt')) {
                $el->setAttribute('alt', '');
            }
        }
    }

    /** Web, mail and phone links, site-relative paths and in-page anchors. */
    private static function safeHref(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return false;
        }

        // Normalise away whitespace and entities a browser would ignore,
        // so "java\nscript:" and "&#106;avascript:" are caught too.
        $probe = strtolower(preg_replace('/[\s\x00-\x20]+/', '', html_entity_decode($url)) ?? '');

        if (preg_match('#^(https?:|mailto:|tel:)#', $probe)) {
            return true;
        }

        // Relative to the site, or an anchor on the page — but not a
        // protocol-relative "//elsewhere" disguised as one.
        return (str_starts_with($probe, '/') && !str_starts_with($probe, '//'))
            || str_starts_with($probe, '#');
    }

    /**
     * Pictures we host, and nothing else.
     *
     * An article that points at another server is a liability: the picture
     * can change or vanish under us, it spends someone else's bandwidth on
     * our pages, it is usually their copyright, and it makes every reader's
     * browser announce itself to a third party. The editor's "Add picture"
     * button puts a copy in /uploads, which is what belongs in an article.
     */
    private static function safeSrc(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return false;
        }

        $probe = strtolower(preg_replace('/\s+/', '', html_entity_decode($url)) ?? '');

        // //host/uploads/… is somebody else's host wearing our path.
        if (str_starts_with($probe, '//')) {
            return false;
        }

        if (str_starts_with($probe, '/uploads/')) {
            return true;
        }

        return self::isOwnHost($probe)
            && (bool) preg_match('#^https?://[^/]+/uploads/#', $probe);
    }

    private static function isOwnHost(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        $own  = parse_url(url('/'), PHP_URL_HOST);

        return $host !== null && $own !== null && strcasecmp($host, $own) === 0;
    }

    /** Does this element contain block-level children (so it is a wrapper, not a paragraph)? */
    private static function holdsBlocks(DOMElement $el): bool
    {
        foreach ($el->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->nodeName), [
                'p', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote',
                'figure', 'table', 'hr', 'section', 'article',
            ], true)) {
                return true;
            }
        }
        return false;
    }

    /** Replace an element with a differently named one, keeping its children. */
    private static function rename(DOMElement $el, string $newTag, DOMDocument $doc): DOMElement
    {
        $replacement = $doc->createElement($newTag);

        while ($el->firstChild) {
            $replacement->appendChild($el->firstChild);
        }

        foreach (iterator_to_array($el->attributes) as $attr) {
            $replacement->setAttribute($attr->nodeName, $attr->nodeValue ?? '');
        }

        $el->parentNode?->replaceChild($replacement, $el);

        return $replacement;
    }

    /** Remove an element but keep everything it contained, in place. */
    private static function unwrap(DOMElement $el): void
    {
        $parent = $el->parentNode;

        if ($parent === null) {
            return;
        }

        while ($el->firstChild) {
            $parent->insertBefore($el->firstChild, $el);
        }

        $parent->removeChild($el);
    }

    /** Drop the empty paragraphs an editor leaves when you press return twice. */
    private static function tidy(string $html): string
    {
        $html = preg_replace('#<p>(\s|&nbsp;|<br\s*/?>)*</p>#i', '', $html) ?? $html;
        $html = preg_replace("/\n{3,}/", "\n\n", $html) ?? $html;

        return trim($html);
    }
}
