using System.Text.Json;

namespace Taallam.Desktop.Core.Api;

// Step 6 — exams on paper (schemas Exam, Room, ExamPrintRequest, Job, FileInfo of api/openapi/taallam.yaml).

public sealed record ExamSummary(
    Guid Id, LocalizedText Title, Guid SubjectId, Guid GradeNodeId, string Status, int VariantCount, int QuestionCount, decimal TotalMarks, DateOnly? HeldOn);

public sealed record Room(Guid Id, Guid BranchId, string Code, LocalizedText Name, int? Capacity);

/// <summary>One document to render. Classes and rooms apply to bubble sheets, seating plans and hall lists.</summary>
public sealed record ExamPrintRequest(
    string Document, string Format = "PDF", List<string>? Variants = null, List<Guid>? ClassIds = null, List<Guid>? RoomIds = null,
    bool MixClasses = false, int BlankSheets = 0);

public sealed record Job(Guid Id, string Kind, string Status, int Progress, Guid? ResultFileId, Dictionary<string, JsonElement>? Error)
{
    public bool IsFinished => Status is "SUCCEEDED" or "FAILED" or "CANCELLED";

    /// <summary>The problem code of a failed job (e.g. renderer-unavailable), or "unknown".</summary>
    public string ErrorCode => Error is not null && Error.TryGetValue("code", out var c) && c.ValueKind == JsonValueKind.String ? c.GetString()! : "unknown";
}

public sealed record StoredFile(Guid Id, string FileName, string? Mime, string? Status, string? DownloadUrl);
