using Avalonia.Controls;

namespace Taallam.Desktop.Views;

public partial class TutoringDeskView : UserControl
{
    public TutoringDeskView()
    {
        InitializeComponent();
        // Driven by the scanner: the scan box has focus when the view opens and after each scan.
        Loaded += (_, _) => ScanBox.Focus();
        ScanBox.KeyUp += (_, e) =>
        {
            if (e.Key == Avalonia.Input.Key.Enter) ScanBox.Focus();
        };
    }
}
