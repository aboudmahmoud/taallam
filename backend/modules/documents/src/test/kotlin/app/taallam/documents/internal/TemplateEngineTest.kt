package app.taallam.documents.internal

import app.taallam.documents.DocumentKind
import app.taallam.documents.TrustedHtml
import app.taallam.kernel.DomainException
import app.taallam.kernel.LocalizedText
import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.assertThatThrownBy
import org.junit.jupiter.api.Test

class TemplateEngineTest {
    private fun render(t: String, vararg data: Pair<String, Any?>) = TemplateEngine.render(TemplateEngine.parse(t), mapOf(*data))

    @Test
    fun `values are escaped, lists repeat, empty values show the other part`() {
        assertThat(render("<p>{{ name }}</p>", "name" to "<script>alert(1)</script>")).isEqualTo("<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>")
        val table = "<table><tbody>{{#rows}}<tr><td>{{a}}</td><td>{{who}}</td></tr>{{/rows}}</tbody></table>{{^rows}}<p>none</p>{{/rows}}"
        assertThat(render(table, "rows" to listOf(mapOf("a" to 1), mapOf("a" to 2)), "who" to "x"))
            .isEqualTo("<table><tbody><tr><td>1</td><td>x</td></tr><tr><td>2</td><td>x</td></tr></tbody></table>")
        assertThat(render(table, "rows" to emptyList<Any>())).endsWith("<p>none</p>")
    }

    @Test
    fun `anything that could run or load is dropped`() {
        val html = render(
            """<p onclick="x()">a</p><script>x()</script><iframe src="https://evil.test"></iframe><img src="https://evil.test/a.png"><img src="file:///etc/passwd">
               <img src="data:text/html;base64,AAAA"><img src="{{photo}}" alt="p"><a href="https://evil.test">link</a><style>@import 'x'</style>
               <div style="background:url(https://evil.test)">b</div><div style="color:red">c</div><link rel="stylesheet" href="x"><svg onload="x()"></svg>""",
            "photo" to "data:image/png;base64,iVBORw0KGgo=",
        )
        assertThat(html).doesNotContain("evil", "script", "onclick", "onload", "iframe", "passwd", "import", "text/html", "<link", "svg", "href")
        assertThat(html).contains("data:image/png;base64,iVBORw0KGgo=", "<div style=\"color:red\">c</div>", "<div>b</div>", "link")
    }

    @Test
    fun `the system's own markup goes in whole and only where the template has text`() {
        val content = TrustedHtml("<table class=\"key\"><tr><td data-x=\"1\">{{school}}</td></tr></table>")
        assertThat(render("<div>{{{content}}}</div>", "content" to content, "school" to "S")).isEqualTo("<div>${content.html}</div>")
        assertThat(render("<p class=\"{{{content}}}\">x</p>", "content" to content)).isEqualTo("<p>x</p>")
    }

    @Test
    fun `broken templates and unknown fields are refused`() {
        listOf("{{#a}}x", "x{{/a}}", "{{#a}}{{/b}}", "{{a").forEach { t -> assertThatThrownBy { TemplateEngine.parse(t) }.describedAs(t).isInstanceOf(DomainException::class.java) }
        val fields = listOf(TemplateField("a", LocalizedText("a", null)), TemplateField("rows", LocalizedText("r", null), listOf(TemplateField("b", LocalizedText("b", null)))))
        TemplateEngine.check(TemplateEngine.parse("{{a}}{{#rows}}{{b}}{{a}}{{/rows}}"), fields)
        listOf("{{b}}", "{{rows}}", "{{#nope}}{{/nope}}").forEach { t -> assertThatThrownBy { TemplateEngine.check(TemplateEngine.parse(t), fields) }.describedAs(t).hasMessageContaining("no field") }
    }

    @Test
    fun `css cannot load, import or leave its element`() {
        assertThat(CssRules.checked("/* note */ p { color: red } @page { margin: 0 }")).doesNotContain("note")
        CssRules.checked("p { background: url(data:image/png;base64,AAAA) }")
        listOf(
            "p{background:url(https://evil.test)}", "p{background:URL( '//evil.test')}", "@import 'x';", "p{}</style><script>", "p{background:u\\72l(x)}", "p{background:image-set('x' 1x)}",
            "p{", "p}{", "p{content:'/*';background:url(https://evil.test);x:'*/'}/*", "p{background:url(data:text/html,x)}",
        ).forEach { css -> assertThatThrownBy { CssRules.checked(css) }.describedAs(css).isInstanceOf(DomainException::class.java) }
        // A comment hidden in strings takes the same text out of what is printed, so nothing is checked that is not printed.
        assertThat(CssRules.checked("p{content:'/*';background:url(https://evil.test);x:'*/'}")).doesNotContain("evil")
    }

    @Test
    fun `every kind is laid out or says why, and its starters are valid`() {
        assertThat(TemplateKinds.all.keys + TemplateKinds.unsupported.keys).containsExactlyInAnyOrderElementsOf(DocumentKind.entries)
        TemplateKinds.all.forEach { (kind, info) ->
            listOf(true, false).forEach { ar ->
                val nodes = TemplateEngine.parse(info.starterHtml(ar))
                TemplateEngine.check(nodes, info.fields)
                val sample = info.sample(ar)
                assertThat(info.fields.map { it.key } + "").describedAs("$kind sample").containsAll(sample.keys)
                assertThat(TemplateEngine.render(nodes, sample)).doesNotContain("{{", "slot")
            }
            assertThat(CssRules.checked(info.starterCss)).isEqualTo(info.starterCss)
        }
    }
}
