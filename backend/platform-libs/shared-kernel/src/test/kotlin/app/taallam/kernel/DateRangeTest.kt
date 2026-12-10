package app.taallam.kernel

import org.assertj.core.api.Assertions.assertThat
import org.assertj.core.api.Assertions.assertThatThrownBy
import org.junit.jupiter.api.Test
import java.time.LocalDate

class DateRangeTest {
    private fun d(s: String) = LocalDate.parse(s)

    @Test
    fun `contains is inclusive`() {
        val r = DateRange(d("2026-09-01"), d("2026-09-30"))
        assertThat(d("2026-09-01") in r).isTrue()
        assertThat(d("2026-09-30") in r).isTrue()
        assertThat(d("2026-10-01") in r).isFalse()
        assertThat(r.days).isEqualTo(30)
    }

    @Test
    fun `detects overlap`() {
        val a = DateRange(d("2026-09-01"), d("2026-09-30"))
        assertThat(a.overlaps(DateRange(d("2026-09-30"), d("2026-10-05")))).isTrue()
        assertThat(a.overlaps(DateRange(d("2026-10-01"), d("2026-10-05")))).isFalse()
    }

    @Test
    fun `rejects inverted range`() {
        assertThatThrownBy { DateRange(d("2026-09-02"), d("2026-09-01")) }.isInstanceOf(IllegalArgumentException::class.java)
    }

    @Test
    fun `ids are time ordered`() {
        val a = Ids.newId(); val b = Ids.newId()
        assertThat(a.version()).isEqualTo(7)
        assertThat(a.toString() < b.toString()).isTrue()
    }
}
