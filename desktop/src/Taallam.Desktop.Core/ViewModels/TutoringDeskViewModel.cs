using System.Collections.ObjectModel;
using System.Net.Http;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

public sealed record SessionChoice(Guid Id, string Label);

/// <summary>One learner on the session's list, with what the desk can do for them.</summary>
public sealed record SeatRow(Booking Booking, string Name, string Status, string Payment, bool CanCheckIn, bool CanCollect);

/// <summary>
/// The tutoring desk (R26.3): the scanner types the learner's booking code, or staff check a learner in from the list.
/// A seat that is not paid yet is sent to the cashier's counter. Check-in needs the server, which is what knows
/// whether the seat was paid, so nothing is queued while offline.
/// </summary>
public sealed partial class TutoringDeskViewModel(TaallamApi api, Localizer localizer, Func<Guid, string, Task>? collect = null) : ObservableObject
{
    public Localizer L { get; } = localizer;
    public ObservableCollection<SessionChoice> Sessions { get; } = [];
    public ObservableCollection<SeatRow> Seats { get; } = [];

    [ObservableProperty] private string _input = "";
    [ObservableProperty] private SessionChoice? _session;
    [ObservableProperty] private string? _status;
    [ObservableProperty] private string? _error;

    partial void OnSessionChanged(SessionChoice? value)
    {
        if (!_quiet) _ = LoadSeatsCommand.ExecuteAsync(null);
    }

    private bool _quiet;

    [RelayCommand]
    public Task LoadAsync() => GuardAsync(async () =>
    {
        var chosen = Session?.Id;
        var choices = (await api.GetTutoringOfferingsAsync())
            .SelectMany(o => (o.UpcomingSessions ?? []).Select(s => (s.StartsAt, Choice: new SessionChoice(s.Id, $"{o.Title.Resolve(L.Language)} — {s.StartsAt.ToLocalTime().ToString("g", L.Culture)}"))))
            .OrderBy(x => x.StartsAt).Select(x => x.Choice).ToList();
        _quiet = true;
        try
        {
            Sessions.Clear();
            foreach (var c in choices) Sessions.Add(c);
            Session = Sessions.FirstOrDefault(s => s.Id == chosen) ?? Sessions.FirstOrDefault();
        }
        finally
        {
            _quiet = false;
        }
        await FillSeatsAsync();
    });

    [RelayCommand]
    private Task LoadSeatsAsync() => GuardAsync(FillSeatsAsync);

    private async Task FillSeatsAsync()
    {
        if (Session is not { } session)
        {
            Seats.Clear();
            return;
        }
        var bookings = await api.GetSessionBookingsAsync(session.Id);
        // The desk may have moved to another session while this list was on its way.
        if (Session?.Id != session.Id) return;
        Seats.Clear();
        foreach (var b in bookings.Where(b => b.Status != "CANCELLED"))
        {
            var owes = !b.Paid && b.InvoiceId is not null && (b.Status is "HELD" or "CONFIRMED");
            Seats.Add(new SeatRow(
                b, b.LearnerName ?? "", L.Get($"Booking.{b.Status}", b.Status),
                b.Paid ? L["Tutoring.Paid"] : b.Price is { } p && owes ? L.Format("Tutoring.Owes", p.Display(L.Language)) : "",
                CanCheckIn: b.Status == "CONFIRMED" && !owes, CanCollect: owes && collect is not null));
        }
    }

    [RelayCommand]
    private Task ScanAsync()
    {
        var code = Input.Trim();
        Input = "";
        return code.Length == 0 ? Task.CompletedTask : CheckInAsync(new CheckInRequest(QrPayload: code));
    }

    [RelayCommand]
    private Task CheckInSeatAsync(SeatRow? row) => row is null ? Task.CompletedTask : CheckInAsync(new CheckInRequest(BookingId: row.Booking.Id));

    /// <summary>Opens the learner's account at the cashier's counter, where the shift, the receipt and the drawer are.</summary>
    [RelayCommand]
    private Task CollectAsync(SeatRow? row) => row is null || collect is null ? Task.CompletedTask : collect(row.Booking.LearnerId, row.Name);

    private Task CheckInAsync(CheckInRequest request) => GuardAsync(async () =>
    {
        var booking = await api.CheckInBookingAsync(request);
        Status = L.Format("Tutoring.CheckedIn", booking.LearnerName ?? "");
        if (Sessions.FirstOrDefault(s => s.Id == booking.SessionId) is { } session && session.Id != Session?.Id)
        {
            _quiet = true;
            Session = session;
            _quiet = false;
        }
        await FillSeatsAsync();
    });

    private async Task GuardAsync(Func<Task> action)
    {
        Error = null;
        Status = null;
        try
        {
            await action();
        }
        catch (ApiException e)
        {
            Error = L.Get($"Error.{e.Code}", e.Detail ?? L["Error.unknown"]);
        }
        catch (HttpRequestException)
        {
            Error = L["Error.network"];
        }
    }
}
