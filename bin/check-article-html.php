<?php
/**
 * Throw known XSS payloads at App\Core\HtmlSanitiser and check none survive,
 * then check ordinary article markup comes through intact.
 *
 * This matters more than most checks here: a blog post's body is the one
 * thing the site prints without escaping, so HtmlSanitiser is what stands
 * between an article and script running in a reader's browser. Anyone
 * widening its allowlist should run this first.
 *
 *   php bin/check-article-html.php
 *
 * Exits non-zero if anything is wrong, so it can gate a deploy.
 */

require __DIR__ . '/../app/bootstrap.php';

use App\Core\HtmlSanitiser;

// Anything executable left in the output is a failure.
$executable = '/<script|javascript:|vbscript:|data:text|onerror|onload|onclick|onmouse|onfocus|'
            . 'onbegin|<iframe|<object|<embed|<svg|<math|<form|<input|<style|<link|<meta|'
            . 'srcdoc|formaction|expression\(|<base/i';

$attacks = [
    'script tag'              => '<p>Hi</p><script>alert(1)</script>',
    'img onerror'             => '<img src=x onerror=alert(1)>',
    'img onerror, quoted'     => '<img src="/uploads/a.jpg" onerror="alert(1)">',
    'javascript href'         => '<a href="javascript:alert(1)">click</a>',
    'javascript href, case'   => '<a href="JaVaScRiPt:alert(1)">click</a>',
    'javascript, newline'     => "<a href=\"java\nscript:alert(1)\">click</a>",
    'javascript, entity'      => '<a href="&#106;avascript:alert(1)">click</a>',
    'javascript, tab'         => "<a href=\"java\tscript:alert(1)\">x</a>",
    'vbscript href'           => '<a href="vbscript:msgbox(1)">x</a>',
    'data: href'              => '<a href="data:text/html,<script>alert(1)</script>">x</a>',
    'data: img src'           => '<img src="data:image/svg+xml;base64,PHN2Zz4=">',
    'javascript img src'      => '<img src="javascript:alert(1)">',
    'svg onload'              => '<svg onload=alert(1)><circle/></svg>',
    'svg animate'             => '<svg><animate onbegin=alert(1) attributeName=x/></svg>',
    'iframe'                  => '<iframe src="https://evil.example"></iframe>',
    'iframe srcdoc'           => '<iframe srcdoc="<script>alert(1)</script>"></iframe>',
    'object'                  => '<object data="evil.swf"></object>',
    'embed'                   => '<embed src="evil.swf">',
    'form + button'           => '<form action="//evil"><button formaction="javascript:alert(1)">x</button></form>',
    'style tag'               => '<style>body{background:url(javascript:alert(1))}</style>',
    'style attribute'         => '<p style="background:url(javascript:alert(1))">x</p>',
    'css expression'          => '<p style="width:expression(alert(1))">x</p>',
    'onclick on p'            => '<p onclick="alert(1)">x</p>',
    'onmouseover on a'        => '<a href="/ok" onmouseover="alert(1)">x</a>',
    'meta refresh'            => '<meta http-equiv="refresh" content="0;url=javascript:alert(1)">',
    'base hijack'             => '<base href="https://evil.example/">',
    'link stylesheet'         => '<link rel="stylesheet" href="https://evil.example/x.css">',
    'math href'               => '<math><a xlink:href="javascript:alert(1)">x</a></math>',
    'protocol-relative'       => '<a href="//evil.example">x</a>',
    'unclosed script'         => '<p>ok<script>alert(1)',
    'nested script in div'    => '<div><p><script>alert(1)</script>text</p></div>',
    'comment smuggling'       => '<p>a<!--<script>alert(1)</script>-->b</p>',
    'noscript wrapper'        => '<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>',
    'template'                => '<template><script>alert(1)</script></template>',
    'input autofocus'         => '<input autofocus onfocus=alert(1)>',
    'details ontoggle'        => '<details open ontoggle=alert(1)><summary>x</summary></details>',
];

$failed = 0;
echo "\n  Attacks — none may survive\n  " . str_repeat('-', 60) . "\n";

foreach ($attacks as $name => $payload) {
    $out  = HtmlSanitiser::clean($payload);
    $bad  = preg_match($executable, $out);
    $failed += $bad ? 1 : 0;
    printf("  %-26s %s\n", $name, $bad ? "FAIL -> $out" : 'blocked');
}

// Ordinary content that must come through unchanged in substance.
$legit = [
    'paragraph + emphasis' => ['<p>A <strong>Bates</strong> saddle is <em>adjustable</em>.</p>',
                               ['<strong>Bates</strong>', '<em>adjustable</em>']],
    'b and i normalised'   => ['<p><b>bold</b> and <i>italic</i></p>',
                               ['<strong>bold</strong>', '<em>italic</em>']],
    'headings'             => ['<h2>Fitting</h2><h3>The gullet</h3>', ['<h2>Fitting</h2>', '<h3>The gullet</h3>']],
    'h1 demoted to h2'     => ['<h1>Title</h1>', ['<h2>Title</h2>']],
    'lists'                => ['<ul><li>One</li><li>Two</li></ul>', ['<ul>', '<li>One</li>']],
    'blockquote'           => ['<blockquote>Fit the horse.</blockquote>', ['<blockquote>Fit the horse.</blockquote>']],
    'internal link'        => ['<a href="/shop/saddles">saddles</a>', ['href="/shop/saddles"']],
    'external link'        => ['<a href="https://example.org">x</a>', ['target="_blank"', 'rel="noopener noreferrer"']],
    'mailto link'          => ['<a href="mailto:sales@tackrack.co.ke">mail</a>', ['href="mailto:sales@tackrack.co.ke"']],
    'uploaded image'       => ['<figure><img src="/uploads/blog/a.jpg" alt="A saddle"><figcaption>Caption</figcaption></figure>',
                               ['src="/uploads/blog/a.jpg"', 'alt="A saddle"', 'loading="lazy"', '<figcaption>Caption</figcaption>']],
    'div becomes p'        => ['<div>Editor wrote a div</div>', ['<p>Editor wrote a div</p>']],
    'span unwrapped'       => ['<p><span style="color:red">red</span> text</p>', ['<p>red text</p>']],
    'unicode intact'       => ['<p>Café — naïve “quotes” 🐴</p>', ['Café — naïve “quotes” 🐴']],
    'empty p dropped'      => ['<p>Keep</p><p><br></p><p>&nbsp;</p>', ['<p>Keep</p>']],
];

echo "\n  Legitimate content — must survive\n  " . str_repeat('-', 60) . "\n";

foreach ($legit as $name => [$input, $mustContain]) {
    $out     = HtmlSanitiser::clean($input);
    $missing = array_filter($mustContain, fn ($s) => !str_contains($out, $s));
    $failed += $missing ? 1 : 0;
    printf("  %-26s %s\n", $name, $missing ? 'FAIL -> ' . $out : 'kept');
}

// An article may only show pictures we host. One pointing elsewhere can change
// under us, spends another site's bandwidth on our pages, is usually their
// copyright, and tells a third party who is reading.
$foreign = [
    'remote https image'   => ['<img src="https://other.example/photo.jpg" alt="x">', 'other.example'],
    'host faking /uploads' => ['<img src="https://evil.example/uploads/a.jpg">', 'evil.example'],
    'protocol-relative'    => ['<img src="//evil.example/uploads/a.jpg">', 'evil.example'],
    'tracking pixel'       => ['<p>Words</p><img src="https://track.example/p.gif" width="1" height="1">', 'track.example'],
    'uppercase scheme'     => ['<img src="HTTPS://Other.Example/a.jpg">', 'ther.example'],
    'space-padded remote'  => ['<img src="  https://other.example/a.jpg  ">', 'other.example'],
];

echo PHP_EOL . '  Pictures hosted elsewhere - must not survive' . PHP_EOL
    . '  ' . str_repeat('-', 60) . PHP_EOL;

foreach ($foreign as $name => [$input, $mustNotContain]) {
    $out  = HtmlSanitiser::clean($input);
    $leak = str_contains($out, $mustNotContain);
    $failed += $leak ? 1 : 0;
    printf('  %-26s %s' . PHP_EOL, $name, $leak ? 'FAIL -> ' . $out : 'dropped');
}

echo "\n  " . ($failed === 0 ? 'ALL PASSED' : "$failed FAILED") . "\n\n";
exit($failed === 0 ? 0 : 1);
