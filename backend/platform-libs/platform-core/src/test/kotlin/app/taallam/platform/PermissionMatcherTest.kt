package app.taallam.platform

import app.taallam.platform.security.PermissionMatcher
import org.assertj.core.api.Assertions.assertThat
import org.junit.jupiter.params.ParameterizedTest
import org.junit.jupiter.params.provider.CsvSource

class PermissionMatcherTest {
    @ParameterizedTest
    @CsvSource(
        "*, finance:invoice:create, true",
        "finance:*, finance:invoice:create, true",
        "finance:invoice:*, finance:invoice:create, true",
        "finance:invoice:create, finance:invoice:create, true",
        "finance:invoice:view, finance:invoice:create, false",
        "grading:*, finance:invoice:create, false",
        "finance:invoice, finance:invoice:create, false",
        "academic:*:view, academic:year:view, true",
        "academic:*:view, academic:year:create, false",
        "academic:*:view, people:student:view, false",
        "finance:*, finance, false",
        "*, platform:tenant:view, false",
        "platform:*, platform:tenant:view, true",
    )
    fun matches(granted: String, required: String, expected: Boolean) {
        assertThat(PermissionMatcher.matches(granted, required)).isEqualTo(expected)
    }
}
