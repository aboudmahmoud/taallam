namespace Taallam.Desktop.Core.Api;

// Step 7 — grades and report cards (schemas Assessment, MarkSheet, MarkWrite, GradingPeriod, ReportCard of api/openapi/taallam.yaml).

public sealed record Assessment(
    Guid Id, Guid TeachingAssignmentId, string CategoryKey, Guid GradingPeriodId, LocalizedText Title, DateOnly? HeldOn, decimal MaxMarks,
    string? Source, string? BatchStatus, Guid? SubjectId, Guid? ClassSectionId);

public sealed record MarkRow(Guid? MarkId, StudentSummary Student, decimal? Value, string? Special, string? Comment, long? Version, string? Source);

public sealed record MarkStats(decimal? Average, decimal? Min, decimal? Max, decimal? PassRate);

public sealed record MarkSheet(Assessment Assessment, string Status, string? Etag, List<MarkRow> Rows, MarkStats? Stats);

/// <summary>One changed mark; <see cref="BaseVersion"/> is the version the teacher saw, so a concurrent change is refused (409).</summary>
public sealed record MarkWrite(Guid StudentId, decimal? Value, string? Special, string? Comment, long? BaseVersion);

public sealed record GradingPeriod(Guid Id, Guid? TermId, string Kind, LocalizedText Name, DateOnly StartsOn, DateOnly EndsOn);

public sealed record ReportCardRequest(Guid GradingPeriodId, List<Guid> ClassIds, string Locale, List<Guid>? StudentIds = null);

