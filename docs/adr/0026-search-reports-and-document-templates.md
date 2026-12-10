# ADR-0026 Global search, the report builder and document templates

- Status: Accepted · 2026-12-11
- Context: Search, general export, saved reports, document templates and question pools were in the contract without an implementation. Search and reports read data that belongs to many modules, and templates let an institution's own HTML reach the PDF renderer.
- Decision:
  - **Modules answer for their own data.** `platform-core` defines two small interfaces: `SearchProvider` (hits of one or more record types) and `Dataset` (fields and rows of one list). Each module implements them over its own tables with the same access rules as its screens. The new `reporting` module only gathers the answers, so it has no access to other modules' tables and no rule of its own that could differ.
  - **Permission and scope are those of whoever runs a report, every time.** Sharing a report with a role hands over its layout only. A source the reader may not open is not listed, and a saved report on it is not shown.
  - **Search is PostgreSQL full text over normalized Arabic**, with no search engine. `platform.search_text` folds alef, hamza, ta marbuta, diacritics and Arabic digits; `platform.search_words` also drops the article "ال" on both sides, so "رياض" finds "الرياضيات".
  - **Reports are computed in the application** from at most a fixed number of rows per source. A report that would read more is refused with `report-too-large` and a hint to shorten the period; it is never silently cut. Money is summed in minor units. Files (Excel, CSV, PDF) are background jobs, and every export is written to the audit log.
  - **Templates are a small closed language** (Mustache-like fields, sections and inverted sections) over a fixed list of fields per document. There are no expressions and no access to anything outside that list. Unknown fields are refused when saving, so a printed paper never has a silent gap.
  - **Template HTML and CSS are treated as untrusted.** jsoup keeps an allow list of elements and attributes, CSS may not load anything (`@import`, `url(...)` other than `data:image`), and the page carries a content security policy that blocks scripts and the network in the renderer.
  - **A document without a template prints in the built-in layout.** One default template per kind and language; the built-in layout is also the text a new template starts from.
  - Bubble sheets, invoices, account statements and payslips have no templates: the first must keep the geometry that the scanner marks rely on, the others are not printed by the server. The app answers `template-unsupported` with the reason. The digital ID card image also stays built-in; the printed card follows the template.
- Consequences:
  - A new module joins search or reports by adding a provider; nothing changes in `reporting`.
  - Very large institutions will meet the row limit in yearly attendance reports. The next step would be running the aggregation in SQL per dataset.
  - Reports cannot join two sources.
