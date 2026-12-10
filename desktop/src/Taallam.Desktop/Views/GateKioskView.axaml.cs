using Avalonia.Controls;
using Avalonia.Interactivity;

namespace Taallam.Desktop.Views;

public partial class GateKioskView : UserControl
{
    public GateKioskView()
    {
        InitializeComponent();
        // A kiosk is driven by the scanner: keep the scan box focused when the view opens and after each scan.
        Loaded += (_, _) => ScanBox.Focus();
        ScanBox.KeyUp += (_, e) =>
        {
            if (e.Key == Avalonia.Input.Key.Enter) ScanBox.Focus();
        };
        AddHandler(Button.ClickEvent, (_, _) => ScanBox.Focus(), RoutingStrategies.Bubble);
    }
}
