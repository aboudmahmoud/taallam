using System.Collections.ObjectModel;
using CommunityToolkit.Mvvm.ComponentModel;
using CommunityToolkit.Mvvm.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.Localization;

namespace Taallam.Desktop.Core.ViewModels;

public sealed record StaffDayRow(string Name, string CheckIn, string CheckOut, string Status);

/// <summary>Staff check-in and check-out at the front desk (R9.5), and, for the office, today's list.</summary>
public sealed partial class StaffAttendanceViewModel(TaallamApi api, Localizer localizer, TimeProvider clock, bool canCheck, bool canViewAll) : ObservableObject
{
    public Localizer L { get; } = localizer;
    public bool CanCheck { get; } = canCheck;
    public bool CanViewAll { get; } = canViewAll;
    public ObservableCollection<StaffDayRow> Today { get; } = [];

    [ObservableProperty] private string? _status;
    [ObservableProperty] private string? _error;
    [ObservableProperty] private bool _busy;

    [RelayCommand]
    private Task CheckInAsync() => CheckAsync("IN");

    [RelayCommand]
    private Task CheckOutAsync() => CheckAsync("OUT");

    private async Task CheckAsync(string direction)
    {
        Busy = true;
        Status = null;
        Error = await Guard.RunAsync(L, async () =>
        {
            var r = await api.CheckStaffAsync(new StaffCheckRequest(direction));
            var at = direction == "IN" ? r.CheckIn : r.CheckOut;
            Status = L.Format(direction == "IN" ? "Staff.CheckedIn" : "Staff.CheckedOut", Time(at));
            if (CanViewAll) await LoadAsync();
        });
        Busy = false;
    }

    [RelayCommand]
    public async Task LoadAsync()
    {
        if (!CanViewAll) return;
        Error = await Guard.RunAsync(L, async () =>
        {
            var day = DateOnly.FromDateTime(clock.GetLocalNow().DateTime);
            var rows = await api.GetStaffAttendanceAsync(day);
            var names = (await api.GetStaffAsync()).Items.ToDictionary(s => s.Id, s => s.FullName.Resolve(L.Language));
            Today.Clear();
            foreach (var r in rows.OrderBy(r => r.CheckIn))
            {
                Today.Add(new StaffDayRow(names.GetValueOrDefault(r.StaffId, "—"), Time(r.CheckIn), Time(r.CheckOut), L.Get($"Staff.Status.{r.Status}", r.Status)));
            }
        });
    }

    private string Time(DateTimeOffset? at) => at is null ? "—" : at.Value.ToLocalTime().ToString("HH:mm", L.Culture);
}
