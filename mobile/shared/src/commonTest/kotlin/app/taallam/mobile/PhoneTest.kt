package app.taallam.mobile

import app.taallam.mobile.util.Phone
import kotlin.test.Test
import kotlin.test.assertEquals
import kotlin.test.assertNull

class PhoneTest {
    @Test
    fun normalizesEgyptianFormats() {
        mapOf(
            "01012345678" to "+201012345678",
            "1012345678" to "+201012345678",
            "00201012345678" to "+201012345678",
            "+201012345678" to "+201012345678",
            "٠١٠١٢٣٤٥٦٧٨" to "+201012345678",
            "010 1234 5678" to "+201012345678",
            "+966501234567" to "+966501234567",
        ).forEach { (input, expected) -> assertEquals(expected, Phone.normalize(input), input) }
    }

    @Test
    fun rejectsInvalid() {
        listOf("", "0123", "01312345678", "abc").forEach { assertNull(Phone.normalize(it), it) }
    }
}
