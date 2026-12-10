using Taallam.Desktop.Core.Util;

namespace Taallam.Desktop.Core.Tests;

public sealed class PhoneTests
{
    [Theory]
    [InlineData("01012345678", "+201012345678")]
    [InlineData("1012345678", "+201012345678")]
    [InlineData("00201012345678", "+201012345678")]
    [InlineData("+201012345678", "+201012345678")]
    [InlineData("٠١٠١٢٣٤٥٦٧٨", "+201012345678")]
    [InlineData("010 1234 5678", "+201012345678")]
    [InlineData("+966501234567", "+966501234567")]
    public void Normalizes(string input, string expected) => Assert.Equal(expected, Phone.Normalize(input));

    [Theory]
    [InlineData("")]
    [InlineData("0123")]
    [InlineData("01312345678")]
    [InlineData("abc")]
    public void RejectsInvalid(string input) => Assert.Null(Phone.Normalize(input));
}
