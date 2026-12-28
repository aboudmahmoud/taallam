<?php

declare(strict_types=1);

use App\Modules\Documents\Templates\HtmlCleaner;

// The parser changed from PHP 8.4's Dom\HTMLDocument to masterminds/html5 (PHP 8.3): what reaches the PDF must stay the same.
it('keeps layout markup and its allowed attributes', function (): void {
    expect(HtmlCleaner::clean('<div class="a" dir="rtl"><p style="color:red">نص <b>عريض</b></p><table><tr><td colspan="2">x</td></tr></table></div>'))
        ->toContain('<div class="a" dir="rtl">')->toContain('<p style="color:red">نص <b>عريض</b></p>')->toContain('<td colspan="2">x</td>');
});

it('unwraps unknown elements and keeps their text', function (): void {
    expect(HtmlCleaner::clean('<p><a href="https://evil.test">رابط</a> <font color="red">نص</font></p>'))->toBe('<p>رابط نص</p>');
});

it('drops code, foreign markup and comments whole', function (string $html): void {
    $out = HtmlCleaner::clean('<p>a</p>'.$html.'<p>b</p>');
    expect($out)->toBe('<p>a</p><p>b</p>');
})->with([
    'script' => '<script>alert(1)</script>',
    'uppercase script' => '<SCRIPT>alert(1)</SCRIPT>',
    'style' => '<style>p{color:red}</style>',
    'comment' => '<!-- <img src=x onerror=alert(1)> -->',
    'svg' => '<svg><script>alert(1)</script></svg>',
    'math' => '<math><mi xlink:href="javascript:alert(1)">x</mi></math>',
    'iframe' => '<iframe srcdoc="<script>alert(1)</script>"></iframe>',
    'noscript trick' => '<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>',
    'template' => '<template><img src=x onerror=alert(1)></template>',
]);

it('removes event handlers and unsafe images in any letter case', function (): void {
    $out = HtmlCleaner::clean('<p ONCLICK="x()" OnMouseOver="y()">a</p><img src="javascript:alert(1)"><img src="x" onerror="alert(1)"><img src="data:image/png;base64,AAAA" alt="ok">');
    expect(strtolower($out))->not->toContain('onclick')->not->toContain('onmouseover')->not->toContain('onerror')->not->toContain('javascript')
        ->and($out)->toContain('<img src="data:image/png;base64,AAAA" alt="ok">');
});

it('escapes text so a cleaned page cannot open new markup', function (): void {
    expect(HtmlCleaner::clean('<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp; 5 &lt; 6</p>'))->toBe('<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp; 5 &lt; 6</p>')
        ->and(HtmlCleaner::clean('<p title="&quot;><script>x</script>">a</p>'))->not->toContain('<script');
});

it('closes unclosed elements', function (): void {
    expect(HtmlCleaner::clean('<div><p>a<p>b'))->toBe('<div><p>a</p><p>b</p></div>');
});

it('puts slot markup back only where text holds the marker, never from an attribute', function (): void {
    $marker = 'slot'.str_repeat('a', 32);
    expect(HtmlCleaner::clean("<p>{$marker}</p><p class=\"{$marker}\">x</p>", [$marker => '<img src="qr">']))
        ->toBe('<p><img src="qr"></p><p>x</p>');
});
