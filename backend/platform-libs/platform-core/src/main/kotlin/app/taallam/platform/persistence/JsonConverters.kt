package app.taallam.platform.persistence

import app.taallam.kernel.LocalizedText
import jakarta.persistence.AttributeConverter
import jakarta.persistence.Converter
import tools.jackson.databind.json.JsonMapper
import tools.jackson.module.kotlin.KotlinModule
import tools.jackson.module.kotlin.readValue

val dbJson: JsonMapper = JsonMapper.builder().addModule(KotlinModule.Builder().build()).build()

/** Maps [LocalizedText] to a jsonb column. Columns using it declare `@ColumnTransformer(write = "?::jsonb")`. */
@Converter
class LocalizedTextConverter : AttributeConverter<LocalizedText?, String?> {
    override fun convertToDatabaseColumn(attribute: LocalizedText?): String? = attribute?.let { dbJson.writeValueAsString(it.toMap()) }

    override fun convertToEntityAttribute(dbData: String?): LocalizedText? =
        dbData?.let { LocalizedText.fromMap(dbJson.readValue<Map<String, String?>>(it)) }
}

/** Maps a generic JSON object to a jsonb column. */
@Converter
class JsonMapConverter : AttributeConverter<Map<String, Any?>?, String?> {
    override fun convertToDatabaseColumn(attribute: Map<String, Any?>?): String? = attribute?.let { dbJson.writeValueAsString(it) }

    override fun convertToEntityAttribute(dbData: String?): Map<String, Any?>? = dbData?.let { dbJson.readValue<Map<String, Any?>>(it) }
}

/** Maps a list of strings to a jsonb array. */
@Converter
class StringListConverter : AttributeConverter<List<String>?, String?> {
    override fun convertToDatabaseColumn(attribute: List<String>?): String? = attribute?.let { dbJson.writeValueAsString(it) }

    override fun convertToEntityAttribute(dbData: String?): List<String>? = dbData?.let { dbJson.readValue<List<String>>(it) }
}

/** Maps a list of UUIDs to a jsonb array. */
@Converter
class UuidListConverter : AttributeConverter<List<java.util.UUID>?, String?> {
    override fun convertToDatabaseColumn(attribute: List<java.util.UUID>?): String? = attribute?.let { l -> dbJson.writeValueAsString(l.map { it.toString() }) }

    override fun convertToEntityAttribute(dbData: String?): List<java.util.UUID>? =
        dbData?.let { d -> dbJson.readValue<List<String>>(d).map(java.util.UUID::fromString) }
}

/** Maps any JSON-serializable list of objects (e.g. emergency contacts) to jsonb. */
@Converter
class JsonListConverter : AttributeConverter<List<Map<String, Any?>>?, String?> {
    override fun convertToDatabaseColumn(attribute: List<Map<String, Any?>>?): String? = attribute?.let { dbJson.writeValueAsString(it) }

    override fun convertToEntityAttribute(dbData: String?): List<Map<String, Any?>>? = dbData?.let { dbJson.readValue<List<Map<String, Any?>>>(it) }
}
