using Avalonia.Controls;
using Avalonia.Input;
using Avalonia.VisualTree;
using Taallam.Desktop.Core.ViewModels;

namespace Taallam.Desktop.Views;

/// <summary>Enter and the arrow keys move between marks, as in a spreadsheet; Tab skips the comments.</summary>
public partial class GradeEntryView : UserControl
{
    public GradeEntryView() => InitializeComponent();

    private void OnMarkKeyDown(object? sender, KeyEventArgs e)
    {
        var step = e.Key switch
        {
            Key.Enter or Key.Down => 1,
            Key.Up => -1,
            _ => 0,
        };
        if (step == 0 || sender is not TextBox box) return;
        var marks = this.GetVisualDescendants().OfType<TextBox>().Where(t => t.Classes.Contains("mark")).ToList();
        var next = marks.IndexOf(box) + step;
        if (next < 0 || next >= marks.Count) return;
        marks[next].Focus(NavigationMethod.Directional, KeyModifiers.None);
        marks[next].SelectAll();
        e.Handled = true;
    }

    private void OnMarkFocused(object? sender, FocusChangedEventArgs e)
    {
        if (sender is TextBox { DataContext: MarkCell cell } && DataContext is GradeEntryViewModel vm) vm.SelectedCell = cell;
    }
}
