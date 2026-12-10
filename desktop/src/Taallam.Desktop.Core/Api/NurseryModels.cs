namespace Taallam.Desktop.Core.Api;

// Nursery pickup (M31), schemas PickupAuthorization and Pickup.

public sealed record PickupAuthorization(Guid Id, Guid StudentId, string FullName, string? Relation, string Phone, Guid? PhotoFileId, DateOnly? ValidTo, string? Source);

public sealed record PickupWrite(Guid StudentId, Guid AuthorizationId, string Method, string? Code);

public sealed record Pickup(Guid Id, Guid StudentId, string PersonName, string Method, DateTimeOffset At);
