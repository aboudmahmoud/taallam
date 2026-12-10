using System.Diagnostics;

namespace Taallam.Desktop.Core.Devices;

/// <summary>Hands a generated document (ID card, receipt) to the operating system for viewing and printing.</summary>
public interface IDocumentOpener
{
    Task OpenAsync(byte[] content, string fileName, CancellationToken ct = default);
}

/// <summary>
/// Writes the document to a private temporary folder and opens it with the system's default viewer, from which the
/// operator prints. Files older than a day are removed on the next use, so cards of minors do not pile up on shared PCs.
/// </summary>
public sealed class ShellDocumentOpener : IDocumentOpener
{
    private readonly string _folder = Path.Combine(Path.GetTempPath(), "taallam-print");

    public async Task OpenAsync(byte[] content, string fileName, CancellationToken ct = default)
    {
        Directory.CreateDirectory(_folder);
        foreach (var old in Directory.EnumerateFiles(_folder).Where(f => File.GetLastWriteTimeUtc(f) < DateTime.UtcNow.AddDays(-1)))
        {
            try { File.Delete(old); } catch (IOException) { /* still open in a viewer; removed next time */ }
        }
        var safe = string.Concat(fileName.Select(c => Path.GetInvalidFileNameChars().Contains(c) ? '_' : c));
        var path = Path.Combine(_folder, $"{Guid.NewGuid():N}-{safe}");
        await File.WriteAllBytesAsync(path, content, ct);
        Process.Start(new ProcessStartInfo(path) { UseShellExecute = true });
    }
}
