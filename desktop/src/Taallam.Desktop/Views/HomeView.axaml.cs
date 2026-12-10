using Avalonia.Controls;
using Avalonia.Interactivity;

namespace Taallam.Desktop.Views;

public sealed partial class HomeView : UserControl
{
    public HomeView() => InitializeComponent();

    /// <summary>A tile of the first page opens the section it names in its Tag.</summary>
    private void OpenSection(object? sender, RoutedEventArgs e)
    {
        if (sender is Button { Tag: TabItem section }) section.IsSelected = true;
    }
}
