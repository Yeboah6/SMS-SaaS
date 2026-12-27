# Exports

| Export | Route | Permission | Formats | Throttle |
|---|---|---|---|---|
| School report | `/school/reports/{report}/export` | the report's permissions + `reports.export` | PDF, CSV, XLSX | 20 / minute |
| Finance report | `/school/finance/reports/{report}/export` | `finance.reports.view` + `reports.export` | PDF, CSV, XLSX | 20 / minute |
| Inventory report | `/school/inventory/reports/{report}/export` | `inventory.reports.view` + `reports.export` | PDF, CSV, XLSX | 20 / minute |
| School activity log | `/school/audit/export` | `audit.view` + `audit.export` | CSV, XLSX | 10 / minute |
| Platform analytics report | `/platform/analytics/{report}/export` | the report's permissions + `platform.analytics.export` (Phase 14.1) | PDF, CSV, XLSX | 20 / minute |
| Platform activity log | `/platform/activity/export` | `platform.activity.view` + `platform.activity.export` | CSV, XLSX | 10 / minute |

## What an export contains

The export runs the **same report with the same validated filters** as the page (every row, not just the page on
screen), so its figures are the screen's figures.

- **Heading:** organisation (school name, or the platform name), report title and description.
- **Metadata:** period, scope ("Whole school", "Only the classes and streams you teach", "Every school on the
  platform"), filters in words (class names, not ids), currency, "Generated <date and time> by <name>".
  - **Period:** from Phase 14.1, a finance report filtered by term or year, with no date range of its own, names that
    term or year (for example "Billed for Term 2, 2026/27"). It no longer says "Not limited to a period". Invoice
    reports say "Billed for", because they follow the term an invoice was billed for, not dates.
- **Table:** the report's columns; numbers and money are written as numbers in XLSX (two decimals for money),
  percentages as numbers with "(%)" in the heading, dates as `YYYY-MM-DD`; text cells that start with `=`, `+`, `-` or `@` are
  neutralised (formula injection).
- **Summary** figures come before the table; **totals and notes** (definitions and caveats) follow it.
- **PDF:** A4 (landscape when the table has more than six columns), the school's colour as a brand bar, the column
  headings repeated on each new page, and a closing line "Generated … by … from the records held at that moment".
  Money is printed with two decimals; the currency is named in the metadata and the column heading (school reports) or
  in the currency column (platform reports).

## Limits and storage

- At most `reports.export_max_rows` rows (default **5,000**, `config/reports.php`). Above that the export is refused
  with a message to narrow the period or filters; nothing partial is produced.
- **Not queued**: exports are produced during the request. With the row limit they stay small; a queue would add
  stored files that must be secured and expired, which is not needed at this size.
- CSV and XLSX are written to a temporary file (`tempnam` in the system temp directory) and **deleted after sending**
  (`deleteFileAfterSend`); PDFs are built in memory. Nothing is kept on disk or in public storage, and there is no
  download link to share. Responses are sent with `Cache-Control: no-store, private`.
- Every export is recorded in the activity log with the report, format, row count and filters, but never the figures.
- Throttling limits repeated downloads per user.

## Integrity checks (Phase 14.1)

`tests/Feature/Reports/ExportIntegrityTest.php` checks each format as a file, not only as a response. It uses the
application's own `SpreadsheetReader` and a small structural PDF parser in the test. No package was added.

- **CSV and XLSX** are read back. The XLSX is also opened as a ZIP package with valid worksheet XML, and numbers are
  stored as numbers. The test checks:
  - the title;
  - the metadata (organisation, period, scope, filters, currency, "Generated … by …");
  - the summary;
  - that the data rows and totals are exactly the report the same user sees with the same filters;
  - that a narrower filter gives a narrower file.
- **PDF:** the parser checks:
  - the header and the end marker;
  - every cross-reference offset;
  - the trailer, the catalogue and the page tree;
  - each stream's declared length.

  The test then checks:
  - the school's name and brand colour;
  - the title, period, filters and summary;
  - every column heading, in order (a heading too wide for its column is shortened with "…");
  - every row and the totals as formatted on screen;
  - the closing "Generated" line;
  - landscape A4 for wide tables.
- **Isolation:**
  - another school's figures never appear;
  - another school's term, class or category ids are refused;
  - a member of another school gets 403;
  - each export is logged in the exporting school's own log, without figures.
- **Authorization:** a user without `reports.export` (Bursar, Admissions Officer, teacher), or without `audit.export`,
  is refused in every format, and nothing is logged.
- **Row limit:** a report of exactly the limit exports in all three formats. One row over the limit is refused with
  the message above, and so are finance and activity-log exports. The configured default is 5,000.
