# Changelog

## 2.1.0 - 2026-12-30

### Added

- Export the columns you see now: a new choice in the Export menu of Craft's own element lists. It is there in every edition.
- Custom columns (Pro): a fixed text, or fields put together, such as `WEB-{id}`.
- Events for developers, to change which rows an export has, to change the values in a row, and to do something after a run.
- One row for each product in an order: a switch on the Data tab of order exports. It is off for the exports that you already have.
- Only new rows since the last run (Pro): a switch on the Filters tab. A row that was in an earlier successful run is left out.
- Delivery to an SFTP server (Pro), with a password or a private key.
- Your own file names (Pro), such as `ORD_{year}{month}{day}.csv`.

### Changed

- The plugin writes XLSX files itself and no longer needs openspout.
- The plugin needs phpseclib, for SFTP. Composer installs it.

### Fixed

- Money fields hold their amount and currency, such as `EUR 12.34`. They were exported as `[]`.
- Saving an export in Lite no longer clears the schedule, delivery and queue settings that were made with Pro.
- New installations work on PHP 8.2 again. Composer blocked them, because no openspout release for PHP 8.2 fixes security advisory GHSA-84qc-g7hh-cwgg.

## 2.0.1 - 2026-12-28

### Changed

- The handle of the Lite edition is now `lite`, as in the Plugin Store. It was `standard`. Sites that use Lite do not have to change anything. Code or Twig that checks for the `standard` edition of this plugin has to check for `lite`.

### Fixed

- When you buy Lite from the control panel, Craft asks the Plugin Store for the right edition.
- Craft shows its license notice when a site with a Lite license runs Pro. It could not tell before.

## 2.0.0 - 2026-12-28

A new version of the whole plugin: a new editor, a new export engine, and many fixes. Your exports, schedules and run history are kept.

### Check before you update

- Scheduled exports now start at their next moment after the update, not right away.
- An export stops with a message when a filter cannot work anymore, for example because its section was deleted. It used to ignore the filter and export everything.
- A condition with “is” now looks for exactly the text you typed. Before, `sales, support` meant “sales or support”, and `*` and `>` had a special meaning. Check conditions that use these.
- Entries inside a Matrix field are no longer exported as rows of their own. Their fields are still available as columns.
- A weekly schedule without a day used to run every day. It now runs on Monday.
- XLSX files hold real numbers and dates, where they used to hold text.
- The time in file names is in the time zone of your site. It used to be UTC.
- When delivery fails, the file is kept. The run is still marked as failed.
- Someone who may run or manage exports *and* download files can now download the files of every run. Before, that was limited to their own runs and exports. Someone with only the download permission still sees only their own.
- The accounting preset has four more columns, for refunds. Exports you already made do not change.

### Added

- A preview of the first rows, and the number of rows, while you set up an export.
- A start page with ready-made sets of columns.
- Periods that move along, such as “last month” and “this week”.
- Settings for each column: a date format, the number of decimals, a separator and a warning for empty values.
- More comparisons for conditions: “is not”, “is empty”, “is greater than”, “is less than”, and the same for dates.
- For CSV files: a choice of separator, and an option for opening them in Excel.
- Monthly schedules.
- An email when a scheduled export fails, and a notice when schedules do not run.
- A warning when the field behind a column no longer exists.
- Progress of a running export, in the list and in the editor.
- Environment variables for email addresses and webhook settings.
- Files can be deleted after any number of days.
- Tests against a real Craft installation.

### Changed

- The control panel screens are new. Drag columns, or move them with the keyboard. They also work on a phone.
- Large exports read rows in small groups and write them directly to the file, so they need little memory.
- Someone who may only run or download exports now sees the list and their files, without the settings.
- An imported export has its schedule off, and no delivery settings.
- “Try again” uses the period of the first run, and the delivery settings of today.
- When the delivery settings change while a run is waiting, its file is not sent. “Try again” sends it with the new settings.
- A failed run says what went wrong when you can do something about it. Other details are in Craft's log.
- The smaller edition is called Lite everywhere. Its handle is still `standard`.

### Fixed

- Two conditions on the same field now both count. Before, only the last one did.
- Conditions on an order number work with every comparison.
- An export that is deleted while it runs no longer leaves a file on the server.
- Large files have more time to reach a webhook.
- Saved exports in the Export menu of Craft's own element lists work again. They stopped with an error.
- A run that stopped halfway, for example because the server restarted, no longer stays on “Running” forever.
- Columns with the same name no longer overwrite each other in JSON and XML.
- Phone numbers that start with + stay usable in spreadsheets.
- An export without matching rows now gives a file with only the column names on a site without sections.
- The plugin icon shows in the control panel.

### Security

- Webhooks no longer reach shared private address ranges (100.64.0.0/10).
- The run history no longer keeps webhook secrets. The update removes the ones that were there.

## 1.4.4 — 2026-12-27

### Changed

- Allow openspout 5.16.1 and later next to openspout 4, so Composer can install the plugin again without ignoring security advisory GHSA-84qc-g7hh-cwgg. The advisory concerns reading spreadsheets; the plugin only writes them.
- New installations need PHP 8.4 or later, because no openspout release for PHP 8.2 or 8.3 contains the fix.

### Fixed

- A fresh installation now creates the database columns that export runs need. Without them, every export failed.

## 1.4.3 — 2026-07-09

### Added

- Per-run template snapshots and stable delivery keys for queued exports and retries
- Webhook signatures, idempotency headers, and public-destination validation

### Changed

- Plugin display name unified to "Export Builder" across the control panel, queue jobs, and documentation
- Repository links updated to the renamed GitHub repository
- Scheduler claiming is safer when multiple scheduler processes run concurrently
- Commerce accounting exports remain aligned with the 19-column v1 schema

### Fixed

- Spreadsheet exports now neutralize formula-like cell values
- Webhook redirects and other non-success responses now fail delivery explicitly

## 1.4.2 — 2026-07-07

### Added

- Refund amount, date, reference, and currency columns in the Commerce accounting export preset
- Field paths can now filter related objects by `type` and `status` (e.g. `transactions.refund.success.paymentAmount`)

### Changed

- Commerce order exports use the native `withLineItems`/`withTransactions` eager loading when available

## 1.4.1 — 2026-07-07

### Added

- Saved export templates can now run from Craft's native element index Export button

## 1.4.0 — 2026-07-07

### Added

- Template configuration import and export for moving saved templates between projects
- Export file retention cleanup for completed local export files

### Fixed

- Export direction icon alignment

## 1.3.1 — 2026-07-05

### Changed

- XML exports now match Craft's native XML structure

### Removed

- Custom XML root and row naming settings

## 1.3.0 — 2026-07-04

### Added

- Commerce accounting preset with 19 verified order columns (Pro)
- Commerce integration tests for CSV output, empty results, settings, and warnings

### Changed

- Order date filters now use `dateOrdered`

### Fixed

- Preset replacement now asks for confirmation when fields are already selected

## 1.2.0 — 2026-07-02

### Added

- XML exports with configurable root and row names (Pro)
- XML name validation and column-title previews

### Changed

- Centralized export format metadata and validation
- Unknown formats now fail instead of falling back to CSV
- Added `xml` as a webhook format
- Added the PHP `xmlwriter` requirement
- Empty runs now show "Completed, no matching rows"
- Updated Save Template button styling

### Fixed

- Email attachments now keep the export filename

## 1.1.0 — 2026-06-29

### Added

- Custom-field and relation filters
- Collapsible field groups with counts

### Changed

- Added a sticky Save bar to the export editor
- Moved the Pro upsell below the template list
- Reduced duplicate Pro labels

### Fixed

- Fixed field picker initialization for new templates
- Removed the unsupported asset `mimeType` filter
- Reset field groups when the element type changes

## 1.0.1 — 2026-06-29

- Switched to native Craft plugin editions
- Prepared the Plugin Store copy and commercial license
- Added edition and request-normalization tests
- Used the local PHPUnit binary in Composer scripts
- Corrected package URLs and metadata
- Added the Craft commercial license
- Made migrations work with MySQL, MariaDB, and PostgreSQL
- Declared `phpoffice/phpspreadsheet` for XLSX exports
- Removed duplicate migrations
- Documented data retention and manual QA
- Added CI for PHP 8.2–8.4

## 1.0.0 — 2026-03-16

- First release of Data builder
- CSV and JSON export templates
- Native, custom, relation, and Matrix fields
- Queued runs, download history, and permissions
