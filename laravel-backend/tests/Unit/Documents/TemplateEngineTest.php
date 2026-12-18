<?php

declare(strict_types=1);

use App\Modules\Documents\Api\DocumentKind;
use App\Modules\Documents\Api\TrustedHtml;
use App\Modules\Documents\Templates\CssRules;
use App\Modules\Documents\Templates\TemplateEngine;
use App\Modules\Documents\Templates\TemplateField;
use App\Modules\Documents\Templates\TemplateKinds;
use App\Platform\Http\Problems\DomainProblem;

/** Port of Kotlin TemplateEngineTest. */
function renderTemplate(string $t, array $data = []): string
{
    return TemplateEngine::render(TemplateEngine::parse($t), $data);
}

it('escapes values, repeats lists and shows the other part for empty values', function (): void {
    expect(renderTemplate('<p>{{ name }}</p>', ['name' => '<script>alert(1)</script>']))->toBe('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>');
    $table = '<table><tbody>{{#rows}}<tr><td>{{a}}</td><td>{{who}}</td></tr>{{/rows}}</tbody></table>{{^rows}}<p>none</p>{{/rows}}';
    expect(renderTemplate($table, ['rows' => [['a' => 1], ['a' => 2]], 'who' => 'x']))
        ->toBe('<table><tbody><tr><td>1</td><td>x</td></tr><tr><td>2</td><td>x</td></tr></tbody></table>')
        ->and(renderTemplate($table, ['rows' => []]))->toEndWith('<p>none</p>');
});

it('drops anything that could run or load', function (): void {
    $html = renderTemplate(
        '<p onclick="x()">a</p><script>x()</script><iframe src="https://evil.test"></iframe><img src="https://evil.test/a.png"><img src="file:///etc/passwd">
               <img src="data:text/html;base64,AAAA"><img src="{{photo}}" alt="p"><a href="https://evil.test">link</a><style>@import \'x\'</style>
               <div style="background:url(https://evil.test)">b</div><div style="color:red">c</div><link rel="stylesheet" href="x"><svg onload="x()"></svg>',
        ['photo' => 'data:image/png;base64,iVBORw0KGgo='],
    );
    foreach (['evil', 'script', 'onclick', 'onload', 'iframe', 'passwd', 'import', 'text/html', '<link', 'svg', 'href'] as $banned) {
        expect($html)->not->toContain($banned);
    }
    expect($html)->toContain('data:image/png;base64,iVBORw0KGgo=', '<div style="color:red">c</div>', '<div>b</div>', 'link');
});

it("puts the system's own markup in whole and only where the template has text", function (): void {
    $content = new TrustedHtml('<table class="key"><tr><td data-x="1">{{school}}</td></tr></table>');
    expect(renderTemplate('<div>{{{content}}}</div>', ['content' => $content, 'school' => 'S']))->toBe("<div>{$content->html}</div>")
        ->and(renderTemplate('<p class="{{{content}}}">x</p>', ['content' => $content]))->toBe('<p>x</p>');
});

it('refuses broken templates and unknown fields', function (): void {
    foreach (['{{#a}}x', 'x{{/a}}', '{{#a}}{{/b}}', '{{a'] as $t) {
        expect(fn (): array => TemplateEngine::parse($t))->toThrow(DomainProblem::class);
    }
    $fields = [new TemplateField('a', ['ar' => 'a', 'en' => null]), new TemplateField('rows', ['ar' => 'r', 'en' => null], [new TemplateField('b', ['ar' => 'b', 'en' => null])])];
    TemplateEngine::check(TemplateEngine::parse('{{a}}{{#rows}}{{b}}{{a}}{{/rows}}'), $fields);
    foreach (['{{b}}', '{{rows}}', '{{#nope}}{{/nope}}'] as $t) {
        expect(fn () => TemplateEngine::check(TemplateEngine::parse($t), $fields))->toThrow(DomainProblem::class, 'no field');
    }
});

it('does not let css load, import or leave its element', function (): void {
    expect(CssRules::checked('/* note */ p { color: red } @page { margin: 0 }'))->not->toContain('note');
    CssRules::checked('p { background: url(data:image/png;base64,AAAA) }');
    foreach ([
        'p{background:url(https://evil.test)}', "p{background:URL( '//evil.test')}", "@import 'x';", 'p{}</style><script>', 'p{background:u\\72l(x)}', "p{background:image-set('x' 1x)}",
        'p{', 'p}{', "p{content:'/*';background:url(https://evil.test);x:'*/'}/*", 'p{background:url(data:text/html,x)}',
    ] as $css) {
        expect(fn (): string => CssRules::checked($css))->toThrow(DomainProblem::class);
    }
    // A comment hidden in strings takes the same text out of what is printed, so nothing is checked that is not printed.
    expect(CssRules::checked("p{content:'/*';background:url(https://evil.test);x:'*/'}"))->not->toContain('evil');
});

it('lays out every kind or says why, with valid starters', function (): void {
    $kinds = [...array_keys(TemplateKinds::all()), ...array_keys(TemplateKinds::unsupported())];
    sort($kinds);
    $all = array_map(static fn (DocumentKind $k): string => $k->value, DocumentKind::cases());
    sort($all);
    expect($kinds)->toBe($all);
    foreach (TemplateKinds::all() as $kind => $info) {
        foreach ([true, false] as $ar) {
            $nodes = TemplateEngine::parse($info->starterHtml($ar));
            TemplateEngine::check($nodes, $info->fields);
            $sample = $info->sample($ar);
            $keys = array_map(static fn (TemplateField $f): string => $f->key, $info->fields);
            expect(array_diff(array_keys($sample), $keys))->toBe([], "{$kind} sample")
                ->and(TemplateEngine::render($nodes, $sample))->not->toContain('{{')->not->toContain('slot');
        }
        expect(CssRules::checked($info->starterCss))->toBe($info->starterCss);
    }
});
