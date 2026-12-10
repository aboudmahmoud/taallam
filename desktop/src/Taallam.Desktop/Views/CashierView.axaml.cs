using Avalonia.Controls;
using Avalonia.Input;
using Taallam.Desktop.Core.Api;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Views;

/// <summary>
/// Keyboard flow for the counter: Enter in the search box searches (a scanned student code opens the student),
/// Enter on a result opens it and moves to the amount, F9 collects.
/// </summary>
public partial class CashierView : UserControl
{
    public CashierView()
    {
        InitializeComponent();
        Loaded += (_, _) => SearchBox.Focus();
        SearchBox.KeyDown += async (_, e) =>
        {
            if (e.Key != Key.Enter || DataContext is not CashierViewModel vm) return;
            e.Handled = true;
            await vm.SearchCommand.ExecuteAsync(null);
            if (vm.Student is not null) AmountBox.Focus();
            else if (vm.Results.Count > 0) ResultsList.Focus();
        };
        ResultsList.KeyDown += async (_, e) =>
        {
            if (e.Key != Key.Enter || DataContext is not CashierViewModel vm || ResultsList.SelectedItem is not StudentSummary s) return;
            e.Handled = true;
            await vm.SelectCommand.ExecuteAsync(s);
            AmountBox.Focus();
        };
        ResultsList.DoubleTapped += async (_, _) =>
        {
            if (DataContext is CashierViewModel vm && ResultsList.SelectedItem is StudentSummary s) await vm.SelectCommand.ExecuteAsync(s);
        };
        AmountBox.KeyDown += async (_, e) =>
        {
            if (e.Key != Key.Enter || DataContext is not CashierViewModel vm) return;
            e.Handled = true;
            await vm.CollectCommand.ExecuteAsync(null);
            SearchBox.Focus();
        };
    }
}
