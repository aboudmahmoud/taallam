# ADR-0009 HTML-to-PDF via headless Chromium (Gotenberg)

- Status: Accepted · 2026-12-09
- Decision: Documents are HTML/CSS templates rendered by Gotenberg (Chromium). Chromium's HarfBuzz shaping and bidi handle Arabic correctly; math is pre-rendered to HTML with KaTeX. Alternatives: OpenPDF/iText (weak Arabic shaping or AGPL licensing), wkhtmltopdf (unmaintained). Fonts (Noto Naskh Arabic, Cairo, Noto Sans) are embedded in the image.
