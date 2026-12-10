using System.ComponentModel;
using System.Globalization;
using System.Resources;

namespace Taallam.Desktop.Core.Localization;

/// <summary>
/// ar/en strings from Strings.resx / Strings.ar.resx. Views bind to the indexer (<c>Localizer[Key]</c>); changing the
/// language raises PropertyChanged for "Item[]" so every bound text updates. Arabic is the default and is RTL.
/// </summary>
public sealed class Localizer : INotifyPropertyChanged
{
    private static readonly ResourceManager Resources = new("Taallam.Desktop.Core.Localization.Strings", typeof(Localizer).Assembly);
    private CultureInfo _culture = CultureInfo.GetCultureInfo("ar-EG");

    public event PropertyChangedEventHandler? PropertyChanged;

    public string Language => _culture.TwoLetterISOLanguageName;
    public bool IsRightToLeft => _culture.TextInfo.IsRightToLeft;
    public CultureInfo Culture => _culture;

    public string this[string key] => Resources.GetString(key, _culture) ?? key;

    public string Format(string key, params object[] args) => string.Format(_culture, this[key], args);

    /// <summary>Looks up <paramref name="key"/>; falls back to <paramref name="fallback"/> when the resource is missing.</summary>
    public string Get(string key, string fallback) => Resources.GetString(key, _culture) ?? fallback;

    public void SetLanguage(string language)
    {
        _culture = CultureInfo.GetCultureInfo(language == "en" ? "en-GB" : "ar-EG");
        PropertyChanged?.Invoke(this, new PropertyChangedEventArgs("Item[]"));
        PropertyChanged?.Invoke(this, new PropertyChangedEventArgs(nameof(Language)));
        PropertyChanged?.Invoke(this, new PropertyChangedEventArgs(nameof(IsRightToLeft)));
    }

    public void Toggle() => SetLanguage(Language == "ar" ? "en" : "ar");
}
