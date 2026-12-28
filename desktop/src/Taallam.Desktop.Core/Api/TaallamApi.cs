using System.Net;
using System.Net.Http.Headers;
using System.Net.Http.Json;
using System.Text.Json;
using Taallam.Desktop.Core.Auth;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.Api;

/// <summary>Typed client for the endpoints the desktop shell uses. Adds bearer token and language; refreshes once on 401.</summary>
public sealed class TaallamApi(HttpClient http, TokenStore tokens, Localizer localizer)
{
    private static readonly JsonSerializerOptions Json = new(JsonSerializerDefaults.Web);

    /// <summary>Dates in query strings are ISO and culture-independent (an Arabic UI culture may use another calendar).</summary>
    private static string Iso(DateOnly day) => day.ToString("yyyy-MM-dd", System.Globalization.CultureInfo.InvariantCulture);

    public Task<SignInMode> GetSignInModeAsync(CancellationToken ct = default) =>
        SendAsync<SignInMode>(HttpMethod.Get, "api/v1/public/sign-in-mode", null, authenticated: false, ct);

    /// <summary>A code to a phone, before the institution is known (ADR-0025).</summary>
    public Task<OtpChallenge> RequestPhoneCodeAsync(string phone, CancellationToken ct = default) =>
        SendAsync<OtpChallenge>(HttpMethod.Post, "api/v1/auth/phone/request", new { phone, locale = localizer.Language }, authenticated: false, ct);

    public Task<PhoneAccounts> ListPhoneAccountsAsync(Guid challengeId, string code, CancellationToken ct = default) =>
        SendAsync<PhoneAccounts>(HttpMethod.Post, "api/v1/auth/phone/accounts", new { challengeId, code }, authenticated: false, ct);

    public Task<TokenResponse> TokenAsync(TokenRequest request, CancellationToken ct = default) =>
        SendAsync<TokenResponse>(HttpMethod.Post, "api/v1/auth/token", request, authenticated: false, ct);

    public Task<Me> GetMeAsync(CancellationToken ct = default) => SendAsync<Me>(HttpMethod.Get, "api/v1/auth/me", null, true, ct);

    public Task<List<UserSession>> GetSessionsAsync(CancellationToken ct = default) =>
        SendAsync<List<UserSession>>(HttpMethod.Get, "api/v1/auth/sessions", null, true, ct);

    public Task RevokeSessionAsync(Guid id, CancellationToken ct = default) =>
        SendAsync<object>(HttpMethod.Delete, $"api/v1/auth/sessions/{id}", null, true, ct);

    public Task<TokenResponse> SwitchContextAsync(Guid assignmentId, CancellationToken ct = default) =>
        SendAsync<TokenResponse>(HttpMethod.Post, "api/v1/auth/context", new { assignmentId }, true, ct);

    // ── Step 2: people, structure, admissions

    public Task<Page<StudentSummary>> SearchStudentsAsync(string? query, int limit = 50, CancellationToken ct = default) =>
        SendAsync<Page<StudentSummary>>(HttpMethod.Get, $"api/v1/students?limit={limit}" + (string.IsNullOrWhiteSpace(query) ? "" : $"&q={Uri.EscapeDataString(query.Trim())}"), null, true, ct);

    public Task<StudentDetail> GetStudentAsync(Guid id, CancellationToken ct = default) =>
        SendAsync<StudentDetail>(HttpMethod.Get, $"api/v1/students/{id}", null, true, ct);

    /// <summary>The printable CR80 card (PDF) with the signed QR code.</summary>
    public Task<byte[]> GetIdCardPdfAsync(Guid id, CancellationToken ct = default) =>
        SendAsync<byte[]>(HttpMethod.Get, $"api/v1/students/{id}/id-card?format=PDF&locale={localizer.Language}", null, true, ct);

    public Task<List<Branch>> GetBranchesAsync(CancellationToken ct = default) => SendAsync<List<Branch>>(HttpMethod.Get, "api/v1/branches", null, true, ct);

    public Task<List<AcademicYear>> GetYearsAsync(Guid branchId, CancellationToken ct = default) =>
        SendAsync<List<AcademicYear>>(HttpMethod.Get, $"api/v1/academic-years?branchId={branchId}", null, true, ct);

    public Task<List<ClassSection>> GetClassesAsync(Guid academicYearId, CancellationToken ct = default) =>
        SendAsync<List<ClassSection>>(HttpMethod.Get, $"api/v1/classes?academicYearId={academicYearId}", null, true, ct);

    public Task<List<StructureNode>> GetStructureAsync(Guid branchId, CancellationToken ct = default) =>
        SendAsync<List<StructureNode>>(HttpMethod.Get, $"api/v1/structure/nodes?branchId={branchId}", null, true, ct);

    public Task<List<AdmissionStage>> GetAdmissionStagesAsync(CancellationToken ct = default) =>
        SendAsync<List<AdmissionStage>>(HttpMethod.Get, "api/v1/admissions/stages", null, true, ct);

    public Task<Page<AdmissionApplication>> GetApplicationsAsync(Guid? stageId, CancellationToken ct = default) =>
        SendAsync<Page<AdmissionApplication>>(HttpMethod.Get, "api/v1/admissions/applications?limit=200" + (stageId is null ? "" : $"&stageId={stageId}"), null, true, ct);

    public Task<AdmissionApplication> SubmitApplicationAsync(ApplicationWrite application, CancellationToken ct = default) =>
        SendAsync<AdmissionApplication>(HttpMethod.Post, "api/v1/admissions/applications", application, true, ct);

    public Task<AdmissionApplication> TransitionApplicationAsync(Guid id, Guid toStageId, string? note, CancellationToken ct = default) =>
        SendAsync<AdmissionApplication>(HttpMethod.Post, $"api/v1/admissions/applications/{id}/transition", new { toStageId, note }, true, ct);

    public Task<StudentDetail> EnrollApplicationAsync(Guid id, Guid classSectionId, CancellationToken ct = default) =>
        SendAsync<StudentDetail>(HttpMethod.Post, $"api/v1/admissions/applications/{id}/enroll", new { classSectionId }, true, ct);

    /// <summary>A gate scan of a student's signed card: arrival (or departure) at the time it was scanned.</summary>
    public Task<AttendanceRecord> ScanAsync(ScanRequest scan, CancellationToken ct = default) =>
        SendAsync<AttendanceRecord>(HttpMethod.Post, "api/v1/attendance/scan", scan, true, ct);

    /// <summary>Checks the signed-in staff member in or out (or, for the office, <see cref="StaffCheckRequest.StaffId"/>).</summary>
    public Task<StaffAttendance> CheckStaffAsync(StaffCheckRequest request, CancellationToken ct = default) =>
        SendAsync<StaffAttendance>(HttpMethod.Post, "api/v1/staff-attendance", request, true, ct);

    public Task<List<StaffAttendance>> GetStaffAttendanceAsync(DateOnly day, CancellationToken ct = default) =>
        SendAsync<List<StaffAttendance>>(HttpMethod.Get, "api/v1/staff-attendance?from=" + Iso(day) + "&to=" + Iso(day), null, true, ct);

    public Task<Page<StaffMember>> GetStaffAsync(CancellationToken ct = default) =>
        SendAsync<Page<StaffMember>>(HttpMethod.Get, "api/v1/staff?limit=200", null, true, ct);

    // ---- finance (M20) ----

    public Task<List<CashierShift>> GetShiftsAsync(Guid branchId, DateOnly day, CancellationToken ct = default) =>
        SendAsync<List<CashierShift>>(HttpMethod.Get, $"api/v1/cashier-shifts?branchId={branchId}&from={Iso(day)}&to={Iso(day)}", null, true, ct);

    public Task<CashierShift> OpenShiftAsync(OpenShiftRequest request, CancellationToken ct = default) =>
        SendAsync<CashierShift>(HttpMethod.Post, "api/v1/cashier-shifts", request, true, ct);

    public Task<CashierShift> CloseShiftAsync(Guid id, CloseShiftRequest request, CancellationToken ct = default) =>
        SendAsync<CashierShift>(HttpMethod.Post, $"api/v1/cashier-shifts/{id}/close", request, true, ct);

    public Task<StudentLedger> GetLedgerAsync(Guid studentId, CancellationToken ct = default) =>
        SendAsync<StudentLedger>(HttpMethod.Get, $"api/v1/students/{studentId}/ledger", null, true, ct);

    public Task<Page<Invoice>> GetInvoicesAsync(Guid studentId, CancellationToken ct = default) =>
        SendAsync<Page<Invoice>>(HttpMethod.Get, $"api/v1/invoices?studentId={studentId}&limit=200", null, true, ct);

    /// <summary>Records a payment. A retry with the same <paramref name="idempotencyKey"/> returns the first result, never a second receipt.</summary>
    public Task<Payment> RecordPaymentAsync(PaymentWrite payment, string idempotencyKey, CancellationToken ct = default) =>
        SendAsync<Payment>(HttpMethod.Post, "api/v1/payments", payment, true, ct, idempotencyKey);

    public Task<ReceiptBlock> ReserveReceiptBlockAsync(ReceiptBlockRequest request, CancellationToken ct = default) =>
        SendAsync<ReceiptBlock>(HttpMethod.Post, "api/v1/receipt-blocks", request, true, ct);

    /// <summary>The receipt as an A4 PDF or an 80 mm PNG (576 px wide, Arabic already shaped by the server).</summary>
    public Task<byte[]> GetReceiptAsync(Guid receiptId, bool thermal, CancellationToken ct = default) =>
        SendAsync<byte[]>(HttpMethod.Get, $"api/v1/receipts/{receiptId}?layout={(thermal ? "THERMAL_80MM" : "A4")}", null, true, ct);

    // ---- tutoring (M26) ----

    public Task<List<TutoringOffering>> GetTutoringOfferingsAsync(CancellationToken ct = default) =>
        SendAsync<List<TutoringOffering>>(HttpMethod.Get, "api/v1/tutoring/offerings", null, true, ct);

    public Task<List<Booking>> GetSessionBookingsAsync(Guid sessionId, CancellationToken ct = default) =>
        SendAsync<List<Booking>>(HttpMethod.Get, $"api/v1/tutoring/bookings?sessionId={sessionId}", null, true, ct);

    /// <summary>Checks a learner in by the code on their phone or by the booking; repeating it changes nothing.</summary>
    public Task<Booking> CheckInBookingAsync(CheckInRequest request, CancellationToken ct = default) =>
        SendAsync<Booking>(HttpMethod.Post, "api/v1/tutoring/check-ins", request, true, ct);

    // ---- nursery pickup (M31) ----

    /// <summary>What the school store sells, or the canteen.</summary>
    public Task<List<Product>> GetProductsAsync(bool canteen, CancellationToken ct = default) =>
        SendAsync<List<Product>>(HttpMethod.Get, canteen ? "api/v1/addons/canteen/products" : "api/v1/addons/inventory/products", null, true, ct);

    public Task<PosSale> SellAsync(PosSaleWrite sale, string idempotencyKey, CancellationToken ct = default) =>
        SendAsync<PosSale>(HttpMethod.Post, "api/v1/addons/pos/sales", sale, true, ct, idempotencyKey);

    /// <summary>The wallet behind a scanned student card: balance, limit and allergies.</summary>
    public Task<CanteenWallet> ReadCanteenCardAsync(string studentQr, CancellationToken ct = default) =>
        SendAsync<CanteenWallet>(HttpMethod.Post, "api/v1/addons/canteen/card", new { studentQr }, true, ct);

    public Task<CanteenPurchase> BuyFromCanteenAsync(CanteenPurchaseWrite purchase, string idempotencyKey, CancellationToken ct = default) =>
        SendAsync<CanteenPurchase>(HttpMethod.Post, "api/v1/addons/canteen/purchases", purchase, true, ct, idempotencyKey);

    public Task VoidSaleAsync(bool canteen, Guid saleId, string reason, CancellationToken ct = default) =>
        SendAsync<object>(HttpMethod.Post, $"api/v1/addons/{(canteen ? "canteen/purchases" : "pos/sales")}/{saleId}/void", new { reason }, true, ct);

    public Task<List<PickupAuthorization>> GetPickupAuthorizationsAsync(Guid studentId, CancellationToken ct = default) =>
        SendAsync<List<PickupAuthorization>>(HttpMethod.Get, $"api/v1/nursery/pickup-authorizations?studentId={studentId}", null, true, ct);

    /// <summary>Sends a one-time code to the authorized person's own phone; staff are not shown it.</summary>
    public Task SendPickupCodeAsync(Guid authorizationId, Guid studentId, CancellationToken ct = default) =>
        SendAsync<object>(HttpMethod.Post, $"api/v1/nursery/pickup-authorizations/{authorizationId}/code", new { studentId }, true, ct);

    public Task<Pickup> VerifyPickupAsync(PickupWrite pickup, CancellationToken ct = default) =>
        SendAsync<Pickup>(HttpMethod.Post, "api/v1/nursery/pickups", pickup, true, ct);

    public Task<List<Pickup>> GetPickupsAsync(DateOnly day, CancellationToken ct = default) =>
        SendAsync<List<Pickup>>(HttpMethod.Get, "api/v1/nursery/pickups?day=" + Iso(day), null, true, ct);

    // ---- exams on paper (M12/M13) ----

    public Task<Page<ExamSummary>> GetExamsAsync(string status, CancellationToken ct = default) =>
        SendAsync<Page<ExamSummary>>(HttpMethod.Get, $"api/v1/exams?status={Uri.EscapeDataString(status)}&limit=200", null, true, ct);

    public Task<List<Room>> GetRoomsAsync(Guid branchId, CancellationToken ct = default) =>
        SendAsync<List<Room>>(HttpMethod.Get, $"api/v1/rooms?branchId={branchId}", null, true, ct);

    /// <summary>Starts rendering one exam document; poll <see cref="GetJobAsync"/> until it finishes.</summary>
    public Task<Job> PrintExamAsync(Guid examId, ExamPrintRequest request, CancellationToken ct = default) =>
        SendAsync<Job>(HttpMethod.Post, $"api/v1/exams/{examId}/print", request, true, ct);

    public Task<Job> GetJobAsync(Guid id, CancellationToken ct = default) => SendAsync<Job>(HttpMethod.Get, $"api/v1/jobs/{id}", null, true, ct);

    public Task<StoredFile> GetFileAsync(Guid id, CancellationToken ct = default) => SendAsync<StoredFile>(HttpMethod.Get, $"api/v1/files/{id}", null, true, ct);

    // ---- grades and report cards (M15–M17) ----

    public Task<List<Assessment>> GetAssessmentsAsync(string? status = null, CancellationToken ct = default) =>
        SendAsync<List<Assessment>>(HttpMethod.Get, "api/v1/assessments" + (status is null ? "" : $"?status={Uri.EscapeDataString(status)}"), null, true, ct);

    public Task<MarkSheet> GetMarkSheetAsync(Guid assessmentId, CancellationToken ct = default) =>
        SendAsync<MarkSheet>(HttpMethod.Get, $"api/v1/assessments/{assessmentId}/marks", null, true, ct);

    /// <summary>Saves changed marks only if the sheet is still at <paramref name="etag"/>; otherwise the server refuses and nothing is written.</summary>
    public Task<MarkSheet> SaveMarksAsync(Guid assessmentId, IReadOnlyList<MarkWrite> marks, string etag, CancellationToken ct = default) =>
        SendAsync<MarkSheet>(HttpMethod.Put, $"api/v1/assessments/{assessmentId}/marks", marks, true, ct, headers: new() { ["If-Match"] = etag });

    public Task WorkflowAsync(Guid assessmentId, string action, string? comment = null, CancellationToken ct = default) =>
        SendAsync<object>(HttpMethod.Post, $"api/v1/assessments/{assessmentId}/workflow", new { action, comment }, true, ct);

    public Task<List<GradingPeriod>> GetGradingPeriodsAsync(Guid academicYearId, CancellationToken ct = default) =>
        SendAsync<List<GradingPeriod>>(HttpMethod.Get, $"api/v1/academic-years/{academicYearId}/grading-periods", null, true, ct);

    /// <summary>Issues report cards for whole classes in the background; poll <see cref="GetJobAsync"/>.</summary>
    public Task<Job> GenerateReportCardsAsync(ReportCardRequest request, CancellationToken ct = default) =>
        SendAsync<Job>(HttpMethod.Post, "api/v1/report-cards", request, true, ct);

    /// <summary>The latest report card of every student of a class for a period, as one PDF ready to print.</summary>
    public Task<byte[]> GetClassReportCardsPdfAsync(Guid gradingPeriodId, Guid classId, CancellationToken ct = default) =>
        SendAsync<byte[]>(HttpMethod.Get, $"api/v1/report-cards/print?gradingPeriodId={gradingPeriodId}&classId={classId}", null, true, ct);

    /// <summary>Downloads a file through its signed link (as returned in <see cref="StoredFile.DownloadUrl"/>).</summary>
    public Task<byte[]> DownloadAsync(string signedUrl, CancellationToken ct = default)
    {
        // Only links to this API are followed, so a tampered response cannot send the token elsewhere.
        var url = new Uri(signedUrl, UriKind.RelativeOrAbsolute);
        var path = url.IsAbsoluteUri ? url.PathAndQuery.TrimStart('/') : signedUrl.TrimStart('/');
        return SendAsync<byte[]>(HttpMethod.Get, path, null, true, ct);
    }

    public async Task LogoutAsync(CancellationToken ct = default)
    {
        try
        {
            await SendAsync<object>(HttpMethod.Post, "api/v1/auth/logout", null, true, ct);
        }
        catch (Exception e) when (e is ApiException or HttpRequestException)
        {
            // The local session ends regardless; the server session expires on its own.
        }
        tokens.Clear();
    }

    private async Task<TokenResponse?> RefreshAsync(string tenantCode, string refreshToken)
    {
        try
        {
            return await TokenAsync(new TokenRequest("refresh_token", tenantCode, RefreshToken: refreshToken));
        }
        catch (ApiException)
        {
            return null;
        }
    }

    private async Task<T> SendAsync<T>(HttpMethod method, string path, object? body, bool authenticated, CancellationToken ct, string? idempotencyKey = null, Dictionary<string, string>? headers = null)
    {
        string? token = null;
        if (authenticated)
        {
            token = await tokens.GetAccessTokenAsync(RefreshAsync) ?? throw new ApiException(HttpStatusCode.Unauthorized, "unauthenticated", null);
        }
        using var response = await http.SendAsync(Build(method, path, body, token, idempotencyKey, headers), ct);
        if (response.StatusCode == HttpStatusCode.Unauthorized && authenticated)
        {
            if (!await tokens.RefreshAsync(RefreshAsync, token)) throw new ApiException(HttpStatusCode.Unauthorized, "unauthenticated", null);
            using var retry = await http.SendAsync(Build(method, path, body, await tokens.GetAccessTokenAsync(RefreshAsync), idempotencyKey, headers), ct);
            return await ReadAsync<T>(retry, ct);
        }
        return await ReadAsync<T>(response, ct);
    }

    private HttpRequestMessage Build(HttpMethod method, string path, object? body, string? token, string? idempotencyKey = null, Dictionary<string, string>? headers = null)
    {
        var request = new HttpRequestMessage(method, path);
        foreach (var (k, v) in headers ?? []) request.Headers.TryAddWithoutValidation(k, v);
        if (idempotencyKey is not null) request.Headers.Add("Idempotency-Key", idempotencyKey);
        request.Headers.AcceptLanguage.Add(new StringWithQualityHeaderValue(localizer.Language));
        if (token is not null) request.Headers.Authorization = new AuthenticationHeaderValue("Bearer", token);
        if (body is not null) request.Content = JsonContent.Create(body, body.GetType(), options: Json);
        return request;
    }

    private static async Task<T> ReadAsync<T>(HttpResponseMessage response, CancellationToken ct)
    {
        if (!response.IsSuccessStatusCode)
        {
            Problem? problem = null;
            try
            {
                problem = await response.Content.ReadFromJsonAsync<Problem>(Json, ct);
            }
            catch (JsonException)
            {
                // Not a problem document (e.g. a proxy error page).
            }
            var code = problem?.Code ?? (response.StatusCode == HttpStatusCode.NotFound ? "not-found" : "unknown");
            throw new ApiException(response.StatusCode, code, problem?.Detail);
        }
        if (response.StatusCode == HttpStatusCode.NoContent || typeof(T) == typeof(object)) return default!;
        if (typeof(T) == typeof(byte[])) return (T)(object)await response.Content.ReadAsByteArrayAsync(ct);
        return (await response.Content.ReadFromJsonAsync<T>(Json, ct))!;
    }
}
