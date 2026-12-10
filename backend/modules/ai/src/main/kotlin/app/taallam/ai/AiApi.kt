package app.taallam.ai

import app.taallam.kernel.DomainException

/** A request for text in a fixed JSON shape. [prompt] must hold teaching material only: never anything about a person (C6). */
data class AiRequest(
    /** What it is for, in the log: e.g. QUESTION_DRAFTS. */
    val purpose: String,
    val instructions: String,
    val prompt: String,
    /** JSON Schema of the answer: every object lists all its properties as required and has additionalProperties false. */
    val schema: Map<String, Any>,
)

/** [json] follows the request's schema. */
data class AiAnswer(val json: String, val model: String, val inputTokens: Long, val outputTokens: Long)

/**
 * Text generation for other modules. Nothing is sent unless the server has a provider, the institution accepted the data
 * processing terms, and the day's limit is not used up; phone numbers, e-mails and national IDs are removed first.
 */
interface AiApi {
    /** Throws ai-not-configured, ai-agreement-required or ai-daily-limit. Call inside a tenant transaction. */
    fun requireAvailable()

    /** Calls the model. Takes up to some minutes: call it from a job, outside any transaction, in the tenant's context. */
    fun generate(request: AiRequest): AiAnswer
}

/** The model behind [AiApi]. */
interface AiModel {
    fun generate(instructions: String, prompt: String, schema: Map<String, Any>): AiAnswer
}

/** The provider failed or could not be reached; trying later may work. */
class AiUnavailableException(message: String, cause: Throwable? = null) : RuntimeException(message, cause)

/** The model declined the request. */
class AiRefusedException : DomainException("ai-refused", "The AI service declined this request")
