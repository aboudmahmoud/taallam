namespace Taallam.Desktop.Core.Api;

public sealed record TutoringSession(Guid Id, DateTimeOffset StartsAt, DateTimeOffset EndsAt, int? SeatsLeft = null, int? WaitlistCount = null);

public sealed record TutoringOffering(Guid Id, LocalizedText Title, string? TeacherName, List<TutoringSession>? UpcomingSessions);

public sealed record Booking(
    Guid Id, Guid SessionId, Guid LearnerId, string Status, string? LearnerName = null, Money? Price = null, bool Paid = false, Guid? InvoiceId = null);

public sealed record CheckInRequest(Guid? BookingId = null, string? QrPayload = null);
