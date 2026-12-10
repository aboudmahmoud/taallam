package app.taallam.content.internal

import app.taallam.kernel.RichDocs
import app.taallam.academic.AcademicApi
import app.taallam.curriculum.CurriculumApi
import app.taallam.files.FileAccessResolver
import app.taallam.files.FilePurpose
import app.taallam.files.FilesApi
import app.taallam.kernel.ConflictException
import app.taallam.kernel.DomainEvent
import app.taallam.kernel.DomainException
import app.taallam.kernel.Ids
import app.taallam.kernel.LocalizedText
import app.taallam.kernel.NotFoundException
import app.taallam.people.PeopleApi
import app.taallam.platform.audit.AuditTrail
import app.taallam.platform.context.TaallamContext
import app.taallam.platform.outbox.OutboxWriter
import app.taallam.platform.persistence.JsonMapConverter
import app.taallam.platform.persistence.LocalizedTextConverter
import app.taallam.platform.persistence.TenantEntity
import app.taallam.platform.persistence.UuidListConverter
import app.taallam.platform.persistence.Versioning
import app.taallam.platform.search.SearchText
import app.taallam.platform.web.Page
import jakarta.persistence.Column
import jakarta.persistence.Convert
import jakarta.persistence.Entity
import jakarta.persistence.EnumType
import jakarta.persistence.Enumerated
import jakarta.persistence.Table
import org.hibernate.annotations.ColumnTransformer
import org.springframework.data.jpa.repository.JpaRepository
import org.springframework.jdbc.core.JdbcTemplate
import org.springframework.stereotype.Component
import org.springframework.stereotype.Service
import org.springframework.transaction.annotation.Transactional
import java.net.URI
import java.time.Instant
import java.util.UUID

// ───────────────────────── model ─────────────────────────

enum class ContentKind { DOC, PDF, VIDEO_LINK, FILE }
enum class ShareMode { VIEW, COPY }

@Entity
@Table(name = "item", schema = "content")
class ContentItem(
    @Column(name = "owner_teacher_id", nullable = false, updatable = false) val ownerTeacherId: UUID,
    @Column(name = "branch_id", nullable = false, updatable = false) val branchId: UUID,
    @Column(name = "subject_id", nullable = false) var subjectId: UUID,
    @Column(name = "unit_id") var unitId: UUID?,
    @Column(name = "lesson_id") var lessonId: UUID?,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var kind: ContentKind,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, columnDefinition = "jsonb")
    var title: LocalizedText,
    @Convert(converter = JsonMapConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(columnDefinition = "jsonb")
    var body: Map<String, Any?>?,
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "file_ids", nullable = false, columnDefinition = "jsonb")
    var fileIds: List<UUID>,
    @Column(name = "video_url") var videoUrl: String?,
    @Column(name = "copied_from", updatable = false) val copiedFrom: UUID? = null,
) : TenantEntity() {
    @Column(name = "published_version") var publishedVersion: Int? = null
    @Column(name = "draft_changed", nullable = false) var draftChanged: Boolean = true

    /** The number the draft has: the published one, or the next when the draft has unpublished changes. */
    val currentVersion: Int get() = (publishedVersion ?: 0) + if (draftChanged || publishedVersion == null) 1 else 0
}

@Entity
@Table(name = "item_version", schema = "content")
class ContentVersion(
    @Column(name = "item_id", nullable = false, updatable = false) val itemId: UUID,
    @Column(nullable = false, updatable = false) val number: Int,
    @Enumerated(EnumType.STRING) @Column(nullable = false, updatable = false) val kind: ContentKind,
    @Convert(converter = LocalizedTextConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(nullable = false, updatable = false, columnDefinition = "jsonb")
    val title: LocalizedText,
    @Convert(converter = JsonMapConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(updatable = false, columnDefinition = "jsonb")
    val body: Map<String, Any?>?,
    @Convert(converter = UuidListConverter::class) @ColumnTransformer(write = "?::jsonb") @Column(name = "file_ids", nullable = false, updatable = false, columnDefinition = "jsonb")
    val fileIds: List<UUID>,
    @Column(name = "video_url", updatable = false) val videoUrl: String?,
    @Column(name = "published_at", nullable = false, updatable = false) val publishedAt: Instant,
    @Column(name = "published_by", updatable = false) val publishedBy: UUID?,
) : TenantEntity()

@Entity
@Table(name = "publication", schema = "content")
class Publication(
    @Column(name = "item_id", nullable = false, updatable = false) val itemId: UUID,
    @Column(name = "class_section_id", nullable = false, updatable = false) val classSectionId: UUID,
    @Column(name = "visible_from", nullable = false) var visibleFrom: Instant,
) : TenantEntity()

@Entity
@Table(name = "share", schema = "content")
class Share(
    @Column(name = "item_id", nullable = false, updatable = false) val itemId: UUID,
    @Column(name = "teacher_id", nullable = false, updatable = false) val teacherId: UUID,
    @Enumerated(EnumType.STRING) @Column(nullable = false) var mode: ShareMode,
) : TenantEntity()

interface ContentItemRepository : JpaRepository<ContentItem, UUID> {
    fun findAllByDeletedAtIsNull(): List<ContentItem>
}

interface ContentVersionRepository : JpaRepository<ContentVersion, UUID> {
    fun findByItemIdAndNumber(itemId: UUID, number: Int): ContentVersion?
}

interface PublicationRepository : JpaRepository<Publication, UUID> {
    fun findAllByItemIdAndDeletedAtIsNull(itemId: UUID): List<Publication>
    fun findAllByItemIdInAndDeletedAtIsNull(itemIds: Collection<UUID>): List<Publication>
    fun findAllByClassSectionIdInAndDeletedAtIsNull(classIds: Collection<UUID>): List<Publication>
}

interface ShareRepository : JpaRepository<Share, UUID> {
    fun findAllByItemIdAndDeletedAtIsNull(itemId: UUID): List<Share>
    fun findAllByTeacherIdAndDeletedAtIsNull(teacherId: UUID): List<Share>
    fun findByItemIdAndTeacherIdAndDeletedAtIsNull(itemId: UUID, teacherId: UUID): Share?
}

// ───────────────────────── DTOs ─────────────────────────

data class ContentWriteDto(
    val title: LocalizedText,
    val kind: ContentKind,
    val subjectId: UUID,
    val unitId: UUID? = null,
    val lessonId: UUID? = null,
    val body: Map<String, Any?>? = null,
    val fileIds: List<UUID> = emptyList(),
    val videoUrl: String? = null,
)

data class AttachmentDto(val fileId: UUID, val fileName: String, val mime: String, val size: Long?, val url: String?)

data class ShareDto(val teacherId: UUID, val mode: ShareMode)

data class ContentItemDto(
    val id: UUID,
    val title: LocalizedText,
    val kind: ContentKind,
    val subjectId: UUID,
    val unitId: UUID?,
    val lessonId: UUID?,
    val body: Map<String, Any?>?,
    val fileIds: List<UUID>,
    val videoUrl: String?,
    val ownerTeacherId: UUID,
    val currentVersion: Int,
    val publishedVersion: Int?,
    val shownVersion: Int?,
    val publishedTo: List<UUID>,
    val visibleFrom: Instant?,
    val shares: List<ShareDto>?,
    val attachments: List<AttachmentDto>?,
    val canEdit: Boolean,
    val version: Long,
)

data class PublishDto(val classIds: List<UUID>, val visibleFrom: Instant? = null)

data class OfflineAssetDto(val fileId: UUID, val fileName: String, val mime: String, val url: String, val sha256: String?, val size: Long?)
data class OfflinePackageDto(
    val contentId: UUID,
    val version: Int,
    val title: LocalizedText,
    val kind: ContentKind,
    val body: Map<String, Any?>?,
    val videoUrl: String?,
    val assets: List<OfflineAssetDto>,
    val expiresAt: Instant?,
)

/** Published when a new version reaches classes; the notification module tells the students (R6.2). */
data class ContentPublished(
    override val tenantId: UUID,
    val contentId: UUID,
    val versionNumber: Int,
    val classIds: List<UUID>,
    val title: LocalizedText,
    val visibleFrom: Instant,
    override val eventId: UUID = Ids.newId(),
    override val occurredAt: Instant = Instant.now(),
) : DomainEvent {
    override val aggregateType = "ContentItem"
    override val aggregateId = contentId
    override val eventType = "content.published"
}

// ───────────────────────── service ─────────────────────────

/**
 * R6.1–R6.3. Teachers own their items; office roles see their branches' items. Students and parents only ever see the
 * published version of items published to their class, from the publication's visible time.
 */
@Service
@Transactional
class ContentService(
    private val items: ContentItemRepository,
    private val versions: ContentVersionRepository,
    private val publications: PublicationRepository,
    private val shares: ShareRepository,
    private val access: ContentAccess,
    private val academic: AcademicApi,
    private val people: PeopleApi,
    private val curriculum: CurriculumApi,
    private val files: FilesApi,
    private val outbox: OutboxWriter,
    private val audit: AuditTrail,
) {
    private sealed interface View {
        /** Owner, a teacher it is shared with, or the office: sees the draft. */
        data class Staff(val canEdit: Boolean, val share: ShareMode?) : View

        /** Student or parent: the published version only. */
        data class Learner(val visibleFrom: Instant) : View
    }

    private fun studentClasses(): Set<UUID> = access.callerStudents()?.let { people.currentClasses(it).values.toSet() } ?: emptySet()

    /** How the caller may see [item], or null when they may not. */
    private fun viewOf(item: ContentItem, pubs: List<Publication>? = null): View? {
        val students = access.callerStudents()
        if (students != null) {
            if (item.publishedVersion == null) return null
            val classes = studentClasses()
            val now = access.now()
            val visible = (pubs ?: publications.findAllByItemIdAndDeletedAtIsNull(item.id)).filter { it.classSectionId in classes && !it.visibleFrom.isAfter(now) }
            return visible.minByOrNull { it.visibleFrom }?.let { View.Learner(it.visibleFrom) }
        }
        val me = access.callerTeacherId()
        if (me != null && me == item.ownerTeacherId) return View.Staff(true, null)
        if (access.isOffice() && access.officeSees(item.branchId, item.subjectId)) return View.Staff(true, null)
        if (me != null) {
            shares.findByItemIdAndTeacherIdAndDeletedAtIsNull(item.id, me)?.let { return View.Staff(false, it.mode) }
            // Teachers of a class also see what is published to it (a co-teacher or substitute).
            if (item.publishedVersion != null) {
                val mine = curriculum.activeAssignments(access.today(), me).mapNotNull { it.classSectionId }.toSet()
                if ((pubs ?: publications.findAllByItemIdAndDeletedAtIsNull(item.id)).any { it.classSectionId in mine }) return View.Staff(false, ShareMode.VIEW)
            }
        }
        return null
    }

    private fun load(id: UUID): ContentItem = items.findById(id).orElse(null)?.takeIf { !it.isDeleted } ?: throw NotFoundException("ContentItem", id)

    private fun loadEditable(id: UUID): ContentItem {
        val item = load(id)
        val v = viewOf(item) as? View.Staff ?: throw NotFoundException("ContentItem", id)
        if (!v.canEdit) throw DomainException("content-read-only", "This item is shared with you to view or copy, not to edit")
        return item
    }

    @Transactional(readOnly = true)
    fun list(subjectId: UUID?, lessonId: UUID?, q: String?, cursor: String?, limit: Int?): Page<ContentItemDto> {
        val size = (limit ?: 50).coerceIn(1, 200)
        val after = cursor?.let { runCatching { UUID.fromString(it) }.getOrElse { throw DomainException("invalid-cursor", "Malformed cursor") } }
        val students = access.callerStudents()
        val candidates: List<ContentItem> = if (students != null) {
            val pubs = publications.findAllByClassSectionIdInAndDeletedAtIsNull(studentClasses())
            items.findAllById(pubs.map { it.itemId }.toSet()).filter { !it.isDeleted }
        } else {
            items.findAllByDeletedAtIsNull()
        }
        val pubsByItem = publications.findAllByItemIdInAndDeletedAtIsNull(candidates.map { it.id }).groupBy { it.itemId }
        val needle = q?.let(SearchText::normalize)?.takeIf { it.isNotEmpty() }
        val visible = candidates.asSequence()
            .filter { (subjectId == null || it.subjectId == subjectId) && (lessonId == null || it.lessonId == lessonId) }
            .mapNotNull { item -> viewOf(item, pubsByItem[item.id] ?: emptyList())?.let { item to it } }
            .filter { (item, view) ->
                needle == null || run {
                    val shown = shownContent(item, view)
                    SearchText.normalize("${shown.title.ar} ${shown.title.en ?: ""}").contains(needle)
                }
            }
            .sortedWith(compareByDescending<Pair<ContentItem, View>> { it.first.updatedAt }.thenBy { it.first.id })
            .toList()
        val start = after?.let { a -> visible.indexOfFirst { it.first.id == a } + 1 } ?: 0
        val page = visible.drop(start).take(size + 1)
        val shown = page.take(size)
        return Page(shown.map { (item, view) -> dto(item, view, pubsByItem[item.id] ?: emptyList(), withBody = false) }, if (page.size > size) shown.last().first.id.toString() else null)
    }

    @Transactional(readOnly = true)
    fun get(id: UUID, versionNumber: Int?): ContentItemDto {
        val item = load(id)
        val pubs = publications.findAllByItemIdAndDeletedAtIsNull(item.id)
        val view = viewOf(item, pubs) ?: throw NotFoundException("ContentItem", id)
        if (versionNumber != null) {
            if (view is View.Learner && versionNumber != item.publishedVersion) throw NotFoundException("ContentVersion", id)
            val v = versions.findByItemIdAndNumber(item.id, versionNumber) ?: throw NotFoundException("ContentVersion", id)
            return dto(item, view, pubs, withBody = true, version = v)
        }
        return dto(item, view, pubs, withBody = true)
    }

    fun create(b: ContentWriteDto): ContentItemDto {
        val teacher = access.callerTeacherId() ?: throw DomainException("teacher-required", "Only staff members can author content")
        val branch = people.staff(listOf(teacher))[teacher]?.branchId ?: throw DomainException("teacher-required", "Only staff members can author content")
        validate(b, emptySet())
        if (!access.isOffice()) requireTeachesSubject(teacher, b.subjectId)
        val item = items.save(ContentItem(teacher, branch, b.subjectId, b.unitId, b.lessonId, b.kind, b.title, b.body, b.fileIds.distinct(), b.videoUrl?.trim()))
        audit.record("content.item.create", "ContentItem", item.id)
        return dto(item, View.Staff(true, null), emptyList(), withBody = true)
    }

    fun saveDraft(id: UUID, b: ContentWriteDto, ifMatch: String?): ContentItemDto {
        val item = loadEditable(id)
        Versioning.check(item, ifMatch)
        validate(b, item.fileIds.toSet() + RichDocs.fileIds(item.body))
        item.subjectId = b.subjectId; item.unitId = b.unitId; item.lessonId = b.lessonId; item.kind = b.kind
        item.title = b.title; item.body = b.body; item.fileIds = b.fileIds.distinct(); item.videoUrl = b.videoUrl?.trim()
        item.draftChanged = true
        items.saveAndFlush(item)
        return dto(item, View.Staff(true, null), publications.findAllByItemIdAndDeletedAtIsNull(item.id), withBody = true)
    }

    /** Snapshots the draft as a new immutable version (unless unchanged) and publishes it to exactly [b].classIds. */
    fun publish(id: UUID, b: PublishDto): ContentItemDto {
        val item = loadEditable(id)
        if (b.classIds.isEmpty()) throw DomainException("classes-required", "Choose at least one class")
        val teacher = access.callerTeacherId()
        val classes = academic.classes(b.classIds.toSet())
        b.classIds.forEach { c -> classes[c] ?: throw NotFoundException("ClassSection", c) }
        if (access.isOffice()) {
            classes.values.forEach { if (!access.officeSees(it.branchId, item.subjectId)) throw NotFoundException("ClassSection", it.id) }
        } else {
            val mine = curriculum.activeAssignments(access.today(), teacher).filter { it.subjectId == item.subjectId }.mapNotNull { it.classSectionId }.toSet()
            b.classIds.forEach { if (it !in mine) throw DomainException("class-not-taught", "You do not teach this subject in one of the classes", mapOf("classId" to it)) }
        }
        validate(ContentWriteDto(item.title, item.kind, item.subjectId, item.unitId, item.lessonId, item.body, item.fileIds, item.videoUrl), item.fileIds.toSet() + RichDocs.fileIds(item.body))
        if (item.draftChanged || item.publishedVersion == null) {
            val next = (item.publishedVersion ?: 0) + 1
            versions.save(ContentVersion(item.id, next, item.kind, item.title, item.body, item.fileIds, item.videoUrl, access.now(), TaallamContext.require().userId))
            item.publishedVersion = next
            item.draftChanged = false
        }
        val visibleFrom = b.visibleFrom ?: access.now()
        val existing = publications.findAllByItemIdAndDeletedAtIsNull(item.id).associateBy { it.classSectionId }
        val wanted = b.classIds.toSet()
        existing.filterKeys { it !in wanted }.values.forEach { it.softDelete() }
        wanted.forEach { c -> existing[c]?.apply { this.visibleFrom = visibleFrom } ?: publications.save(Publication(item.id, c, visibleFrom)) }
        item.onUpdate()
        items.saveAndFlush(item)
        outbox.append(ContentPublished(TaallamContext.require().requireTenant(), item.id, item.publishedVersion!!, wanted.toList(), item.title, visibleFrom))
        audit.record("content.item.publish", "ContentItem", item.id, after = mapOf("version" to item.publishedVersion, "classIds" to wanted))
        publications.flush()
        return dto(item, View.Staff(true, null), publications.findAllByItemIdAndDeletedAtIsNull(item.id), withBody = true)
    }

    fun unpublish(id: UUID) {
        val item = loadEditable(id)
        publications.findAllByItemIdAndDeletedAtIsNull(item.id).forEach { it.softDelete() }
        audit.record("content.item.unpublish", "ContentItem", item.id)
    }

    fun share(id: UUID, b: ShareDto) {
        val item = loadEditable(id)
        if (b.teacherId == item.ownerTeacherId) throw DomainException("share-self", "The owner already has the item")
        val staff = people.staff(listOf(b.teacherId))[b.teacherId] ?: throw NotFoundException("Staff", b.teacherId)
        if (staff.branchId != item.branchId && !access.officeSees(staff.branchId, item.subjectId) && access.callerTeacherId() != item.ownerTeacherId) {
            throw NotFoundException("Staff", b.teacherId)
        }
        shares.findByItemIdAndTeacherIdAndDeletedAtIsNull(item.id, b.teacherId)?.apply { mode = b.mode } ?: shares.save(Share(item.id, b.teacherId, b.mode))
        audit.record("content.item.share", "ContentItem", item.id, after = mapOf("teacherId" to b.teacherId, "mode" to b.mode))
    }

    fun unshare(id: UUID, teacherId: UUID) {
        val item = loadEditable(id)
        shares.findByItemIdAndTeacherIdAndDeletedAtIsNull(item.id, teacherId)?.softDelete() ?: throw NotFoundException("Share", teacherId)
    }

    /** A teacher holding a COPY share (or the owner) takes their own draft copy. */
    fun copy(id: UUID): ContentItemDto {
        val item = load(id)
        val view = viewOf(item) as? View.Staff ?: throw NotFoundException("ContentItem", id)
        if (!view.canEdit && view.share != ShareMode.COPY) throw DomainException("copy-not-allowed", "This item is shared to view only")
        val teacher = access.callerTeacherId() ?: throw DomainException("teacher-required", "Only staff members can copy content")
        val branch = people.staff(listOf(teacher))[teacher]?.branchId ?: throw DomainException("teacher-required", "Only staff members can copy content")
        val copy = items.save(ContentItem(teacher, branch, item.subjectId, item.unitId, item.lessonId, item.kind, item.title, item.body, item.fileIds, item.videoUrl, copiedFrom = item.id))
        audit.record("content.item.copy", "ContentItem", copy.id, after = mapOf("from" to item.id))
        return dto(copy, View.Staff(true, null), emptyList(), withBody = true)
    }

    fun delete(id: UUID) {
        val item = loadEditable(id)
        publications.findAllByItemIdAndDeletedAtIsNull(item.id).forEach { it.softDelete() }
        shares.findAllByItemIdAndDeletedAtIsNull(item.id).forEach { it.softDelete() }
        item.softDelete()
        audit.record("content.item.delete", "ContentItem", item.id)
    }

    /** R6.3: what a phone needs to read the published version offline, with short-lived download links. */
    @Transactional(readOnly = true)
    fun offlinePackage(id: UUID): OfflinePackageDto {
        val item = load(id)
        viewOf(item) ?: throw NotFoundException("ContentItem", id)
        val number = item.publishedVersion ?: throw DomainException("not-published", "Only published content can be downloaded")
        val v = versions.findByItemIdAndNumber(item.id, number) ?: throw NotFoundException("ContentVersion", id)
        val ids = (v.fileIds + RichDocs.fileIds(v.body)).distinct()
        val infos = files.infos(ids)
        var expires: Instant? = null
        val assets = ids.mapNotNull { fid ->
            val info = infos[fid] ?: return@mapNotNull null
            val link = files.signedLink(fid) ?: return@mapNotNull null
            expires = expires?.let { minOf(it, link.expiresAt) } ?: link.expiresAt
            OfflineAssetDto(fid, info.fileName, info.mime, link.url, info.sha256, info.size)
        }
        return OfflinePackageDto(item.id, number, v.title, v.kind, v.body, v.videoUrl, assets, expires)
    }

    /** Called by the file access resolver: may the caller read a file attached to some item? Null when no item uses it. */
    @Transactional(readOnly = true)
    fun canReadFile(fileId: UUID, itemIds: Collection<UUID>): Boolean? {
        if (itemIds.isEmpty()) return null
        return items.findAllById(itemIds.toSet()).any { !it.isDeleted && viewOf(it) != null }
    }

    private data class Shown(val title: LocalizedText, val kind: ContentKind, val body: Map<String, Any?>?, val fileIds: List<UUID>, val videoUrl: String?, val number: Int?)

    private fun shownContent(item: ContentItem, view: View, version: ContentVersion? = null): Shown {
        if (version != null) return Shown(version.title, version.kind, version.body, version.fileIds, version.videoUrl, version.number)
        if (view is View.Learner || (view is View.Staff && !view.canEdit && item.publishedVersion != null)) {
            val v = versions.findByItemIdAndNumber(item.id, item.publishedVersion!!)!!
            return Shown(v.title, v.kind, v.body, v.fileIds, v.videoUrl, v.number)
        }
        return Shown(item.title, item.kind, item.body, item.fileIds, item.videoUrl, null)
    }

    private fun dto(item: ContentItem, view: View, pubs: List<Publication>, withBody: Boolean, version: ContentVersion? = null): ContentItemDto {
        val shown = shownContent(item, view, version)
        val staff = view as? View.Staff
        val attachments = if (withBody) {
            val ids = (shown.fileIds + RichDocs.fileIds(shown.body)).distinct()
            val infos = files.infos(ids)
            ids.mapNotNull { fid -> infos[fid]?.let { AttachmentDto(fid, it.fileName, it.mime, it.size, files.signedUrl(fid)) } }
        } else {
            null
        }
        return ContentItemDto(
            item.id, shown.title, shown.kind, item.subjectId, item.unitId, item.lessonId, if (withBody) shown.body else null, shown.fileIds, shown.videoUrl,
            item.ownerTeacherId,
            if (view is View.Learner) item.publishedVersion!! else item.currentVersion, item.publishedVersion, shown.number,
            if (view is View.Learner) emptyList() else pubs.map { it.classSectionId },
            when (view) {
                is View.Learner -> view.visibleFrom
                else -> pubs.minOfOrNull { it.visibleFrom }
            },
            if (staff?.canEdit == true) shares.findAllByItemIdAndDeletedAtIsNull(item.id).map { ShareDto(it.teacherId, it.mode) } else null,
            attachments,
            staff?.canEdit == true,
            item.version,
        )
    }

    private fun requireTeachesSubject(teacher: UUID, subjectId: UUID) {
        if (curriculum.activeAssignments(access.today(), teacher).none { it.subjectId == subjectId }) {
            throw DomainException("subject-not-taught", "You can author content only for subjects you teach")
        }
    }

    /** [known] are files the item already used (a copy keeps the original author's files); new ones must be the caller's uploads. */
    private fun validate(b: ContentWriteDto, known: Set<UUID>) {
        if (b.title.ar.isBlank()) throw DomainException("title-required", "The Arabic title is required")
        if (b.title.ar.length > 200 || (b.title.en?.length ?: 0) > 200) throw DomainException("title-too-long", "Titles are at most 200 characters")
        academic.subject(b.subjectId) ?: throw NotFoundException("Subject", b.subjectId)
        b.unitId?.let { u ->
            val unit = curriculum.units(listOf(u))[u] ?: throw NotFoundException("Unit", u)
            if (unit.subjectId != b.subjectId) throw DomainException("unit-subject-mismatch", "The unit belongs to another subject")
        }
        b.lessonId?.let { l ->
            val lesson = curriculum.lessons(listOf(l))[l] ?: throw NotFoundException("Lesson", l)
            if (lesson.subjectId != b.subjectId) throw DomainException("lesson-subject-mismatch", "The lesson belongs to another subject")
            if (b.unitId != null && lesson.unitId != b.unitId) throw DomainException("lesson-unit-mismatch", "The lesson is not in the unit")
        }
        RichDocs.validate(b.body)
        if (b.fileIds.size > 20) throw DomainException("too-many-files", "At most 20 attachments")
        val newFiles = (b.fileIds + RichDocs.fileIds(b.body)).toSet() - known
        val stored = newFiles.associateWith { files.requireOwnReadyFile(it, FilePurpose.CONTENT) }
        val all = files.infos(b.fileIds)
        when (b.kind) {
            ContentKind.DOC -> if (b.body == null) throw DomainException("body-required", "A document needs a body")
            ContentKind.PDF -> if (b.fileIds.isEmpty() || b.fileIds.any { (all[it] ?: stored[it])?.mime != "application/pdf" }) throw DomainException("pdf-required", "Attach the PDF file")
            ContentKind.FILE -> if (b.fileIds.isEmpty()) throw DomainException("file-required", "Attach at least one file")
            ContentKind.VIDEO_LINK -> {
                val url = b.videoUrl?.trim()
                val ok = url != null && url.length <= 2000 && runCatching { URI(url).let { it.scheme == "https" && !it.host.isNullOrBlank() } }.getOrDefault(false)
                if (!ok) throw DomainException("invalid-video-url", "Use an https video link")
            }
        }
    }
}

/** Grants downloads of files attached to content the caller may see. */
@Component
class ContentFileAccess(private val content: ContentService, private val homework: HomeworkService, private val jdbc: JdbcTemplate) : FileAccessResolver {
    override fun canRead(fileId: UUID): Boolean? {
        val id = fileId.toString()
        val itemIds = jdbc.queryForList(
            """select id from content.item where deleted_at is null and (file_ids @> jsonb_build_array(?::text) or body::text like ?)
               union select item_id from content.item_version where file_ids @> jsonb_build_array(?::text) or body::text like ?""",
            UUID::class.java, id, "%$id%", id, "%$id%",
        ).filterNotNull()
        val fromContent = content.canReadFile(fileId, itemIds)
        if (fromContent == true) return true
        val fromHomework = homework.canReadFile(fileId)
        return when {
            fromHomework == true -> true
            fromContent == false || fromHomework == false -> false
            else -> null
        }
    }
}
