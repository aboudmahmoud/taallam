package app.taallam.grading

import java.util.UUID

/** What other modules may ask the grading module. */
interface GradingApi {
    /**
     * The letter each percentage earns under the grading scheme of the student's current class (the most specific of
     * grade and subject). Subjects whose scheme has no letters are left out.
     */
    fun letters(studentId: UUID, percentBySubject: Map<UUID, Double>): Map<UUID, String>
}
