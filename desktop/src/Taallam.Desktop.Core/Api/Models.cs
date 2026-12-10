namespace Taallam.Desktop.Core.Api;

// Shapes follow api/openapi/taallam.yaml (schemas Branding, OtpChallenge, TokenRequest, TokenResponse, Me, UserSession).

public sealed record LocalizedText(string Ar, string? En = null)
{
    public string Resolve(string language) => language == "en" && !string.IsNullOrEmpty(En) ? En : Ar;
}

public sealed record Branding(string TenantCode, LocalizedText Name, string? PrimaryColor, string? SecondaryColor, string? DefaultLocale, List<string>? LoginMethods);

public sealed record OtpRequest(string TenantCode, string Destination, string Channel, string Purpose, string Locale);

/// <summary>Code is given back only by a server outside production (ADR-0024), so the screen fills it in.</summary>
public sealed record OtpChallenge(Guid ChallengeId, DateTimeOffset ExpiresAt, int ResendAfterSeconds, string? Code = null);

/// <summary>How the server guards the sign-in: STAGE, BETA or PRODUCTION, and the accounts the stage mode opens without credentials.</summary>
public sealed record SignInMode(string Mode, List<QuickAccount> Accounts);

public sealed record QuickAccount(string TenantCode, LocalizedText TenantName, Guid UserId, string DisplayName, string RoleKey, LocalizedText RoleName);

public sealed record TokenRequest(
    string GrantType,
    string TenantCode,
    string? Login = null,
    string? Password = null,
    string? TotpCode = null,
    Guid? ChallengeId = null,
    string? Code = null,
    string? RefreshToken = null,
    string? DeviceId = null,
    string? DeviceName = null,
    Guid? UserId = null);

public sealed record TokenResponse(string AccessToken, string RefreshToken, int ExpiresIn, string TokenType, Guid? ActiveAssignmentId, bool MfaEnrollmentRequired);

public sealed record UserInfo(Guid Id, string DisplayName, string? Phone, string? Email, string Locale, string Status, bool MfaEnabled);

public sealed record MeTenant(string TenantCode, LocalizedText Name, string? PrimaryColor, string InstitutionType, string Currency, string TimeZone);

public sealed record RoleContext(Guid AssignmentId, string RoleKey, LocalizedText RoleName, string ScopeType, Guid? ScopeId);

public sealed record Me(UserInfo User, MeTenant Tenant, RoleContext? ActiveContext, List<RoleContext> Contexts, List<string> Permissions, Dictionary<string, bool> Features);

public sealed record UserSession(Guid Id, string? DeviceName, string? Ip, DateTimeOffset LastSeenAt, bool Current);

public sealed record Problem(int Status, string? Code, string? Detail);

// Step 2 — people, academic structure and admissions (schemas StudentSummary, Student, Branch, AcademicYear, ClassSection,
// StructureNode, AdmissionStage, ApplicationWrite, Application).

public sealed record Page<T>(List<T> Items, string? NextCursor);

public sealed record StudentSummary(Guid Id, string? StudentCode, LocalizedText FullName, Guid? ClassId, LocalizedText? ClassName, string? Status, bool HasMedicalAlert);

public sealed record Guardian(Guid? Id, LocalizedText FullName, string Phone, string? Email = null);

public sealed record GuardianLink(string Relation, bool IsPrimary, Guardian? Guardian);

public sealed record Enrollment(Guid? Id, Guid? AcademicYearId, Guid? ClassSectionId, string? Status, DateOnly? EnrolledOn, DateOnly? LeftOn);

public sealed record StudentDetail(
    Guid Id, Guid BranchId, string? StudentCode, LocalizedText FullName, DateOnly? BirthDate, string? Gender, string? Status, string? NationalIdMasked,
    Enrollment? CurrentEnrollment, List<GuardianLink>? Guardians, List<StudentSummary>? Siblings);

public sealed record Branch(Guid Id, string Code, LocalizedText Name);

public sealed record AcademicYear(Guid Id, Guid BranchId, LocalizedText Name, DateOnly StartsOn, DateOnly EndsOn, string Status);

public sealed record ClassSection(Guid Id, Guid GradeNodeId, Guid AcademicYearId, string Code, LocalizedText Name, int? Capacity, int EnrolledCount);

public sealed record StructureNode(Guid Id, string Code, LocalizedText Name, List<StructureNode>? Children);

public sealed record AdmissionStage(Guid Id, string Key, LocalizedText Name, int Ordinal, bool Terminal);

public sealed record Applicant(Guid BranchId, LocalizedText FullName, DateOnly BirthDate, string Gender, string? NationalId = null);

public sealed record ApplicationWrite(Guid BranchId, Guid AcademicYearId, Guid TargetGradeNodeId, Applicant Applicant, Guardian Guardian, string? PreviousSchool = null);

public sealed record AdmissionApplication(
    Guid Id, string Number, Guid BranchId, Guid AcademicYearId, Guid TargetGradeNodeId, Applicant Applicant, Guardian Guardian,
    Guid StageId, string Status, Guid? StudentId, DateTimeOffset SubmittedAt);

// Step 3 — gate scanning and staff attendance (statuses and directions as the contract's strings).

public sealed record ScanRequest(string QrPayload, DateTimeOffset ScannedAt, string? Direction);

public sealed record AttendanceRecord(Guid? Id, Guid StudentId, string Status, int? MinutesLate, string? Source, DateTimeOffset? TakenAt, long? Version);

public sealed record StaffCheckRequest(string Direction, Guid? StaffId = null);

public sealed record StaffAttendance(Guid Id, Guid StaffId, DateOnly OnDate, DateTimeOffset? CheckIn, DateTimeOffset? CheckOut, string Status);

public sealed record StaffMember(Guid Id, string? StaffCode, LocalizedText FullName);
