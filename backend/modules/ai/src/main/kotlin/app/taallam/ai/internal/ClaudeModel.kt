package app.taallam.ai.internal

import app.taallam.ai.AiAnswer
import app.taallam.ai.AiModel
import app.taallam.ai.AiRefusedException
import app.taallam.ai.AiUnavailableException
import com.anthropic.client.AnthropicClient
import com.anthropic.client.okhttp.AnthropicOkHttpClient
import com.anthropic.core.JsonValue
import com.anthropic.errors.AnthropicException
import com.anthropic.models.beta.AnthropicBeta
import com.anthropic.models.beta.messages.BetaJsonOutputFormat
import com.anthropic.models.beta.messages.BetaOutputConfig
import com.anthropic.models.beta.messages.BetaStopReason
import com.anthropic.models.beta.messages.MessageCreateParams
import org.springframework.beans.factory.ObjectProvider
import org.springframework.beans.factory.annotation.Value
import org.springframework.context.annotation.Bean
import org.springframework.context.annotation.Configuration
import java.time.Duration

/** Claude through Anthropic's SDK, with the answer constrained to the caller's JSON schema. */
class ClaudeModel(private val client: AnthropicClient, private val model: String) : AiModel {
    override fun generate(instructions: String, prompt: String, schema: Map<String, Any>): AiAnswer {
        val format = BetaJsonOutputFormat.Schema.builder().also { b -> schema.forEach { (k, v) -> b.putAdditionalProperty(k, JsonValue.from(v)) } }.build()
        val params = MessageCreateParams.builder()
            .model(model).maxTokens(16_000L).system(instructions).addUserMessage(prompt)
            .outputConfig(BetaOutputConfig.builder().effort(BetaOutputConfig.Effort.HIGH).format(BetaJsonOutputFormat.builder().schema(format).build()).build())
            // If the model declines a harmless request, the API retries it on another model by itself.
            .addBeta(AnthropicBeta.SERVER_SIDE_FALLBACK_2026_07_01).fallbacksDefault()
            .build()
        val message = try {
            client.beta().messages().create(params)
        } catch (e: AnthropicException) {
            throw AiUnavailableException("The AI service failed", e)
        }
        val stop = message.stopReason().orElse(null)
        if (stop == BetaStopReason.REFUSAL) throw AiRefusedException()
        if (stop == BetaStopReason.MAX_TOKENS) throw AiUnavailableException("The answer was cut short")
        val text = message.content().mapNotNull { it.text().orElse(null)?.text() }.joinToString("")
        return AiAnswer(text, message.model().asString(), message.usage().inputTokens(), message.usage().outputTokens())
    }
}

/** The configured model, or none. */
class AiModelHolder(val model: AiModel?)

@Configuration(proxyBeanMethods = false)
class AiConfig {
    /**
     * The key comes from the environment (TAALLAM_AI_API_KEY in deployments). On a developer's machine,
     * `taallam.ai.use-environment=true` takes whatever the SDK finds there, such as an `ant auth login` sign-in.
     */
    @Bean
    fun aiModelHolder(
        @Value("\${taallam.ai.api-key:}") apiKey: String,
        @Value("\${taallam.ai.use-environment:false}") useEnvironment: Boolean,
        @Value("\${taallam.ai.model:claude-opus-5-5}") model: String,
        other: ObjectProvider<AiModel>,
    ): AiModelHolder = AiModelHolder(
        other.ifAvailable ?: when {
            apiKey.isNotBlank() -> AnthropicOkHttpClient.builder().apiKey(apiKey)
            useEnvironment -> AnthropicOkHttpClient.builder().fromEnv()
            else -> null
        }?.timeout(Duration.ofMinutes(8))?.build()?.let { ClaudeModel(it, model) },
    )
}
