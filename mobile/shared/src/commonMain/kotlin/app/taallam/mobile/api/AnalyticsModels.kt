package app.taallam.mobile.api

import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

// Shapes follow api/openapi/taallam.yaml (Dashboard). Widget data is free-form per widget type.

@Serializable
data class DashboardWidget(val key: String, val type: String, val title: LocalizedText, val data: JsonObject = JsonObject(emptyMap()))

@Serializable
data class Dashboard(val kind: String, val generatedAt: String? = null, val widgets: List<DashboardWidget> = emptyList())
