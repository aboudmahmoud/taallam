package app.taallam.finance.internal

import app.taallam.kernel.LocalizedText
import app.taallam.tenancy.InstitutionSeeder
import org.springframework.stereotype.Component
import tools.jackson.databind.JsonNode
import java.util.UUID

/** Seeds the fee catalogue from a template (R33.1). Amounts are the institution's to set. */
@Component
class FinanceSeeder(private val fees: FeeService) : InstitutionSeeder {
    override val section = "finance"
    override val order = 30

    override fun seed(part: JsonNode, branchId: UUID) {
        val have = fees.listItems().map { it.code }.toSet()
        part.get("feeItems").values().filter { it.get("code").asString() !in have }.forEach { i ->
            val name = i.get("name")
            fees.createItem(
                FeeItemDto(
                    code = i.get("code").asString(), name = LocalizedText(name.get("ar").asString(), name.get("en")?.asString()),
                    kind = FeeKind.valueOf(i.get("kind").asString()), optional = i.get("optional")?.asBoolean(),
                ),
            )
        }
    }
}
