<!--
The Plugin Store listing. Copy it by hand into Craft Console; nothing syncs it.
It describes version 2.0.0, so publish it together with that release.

Name: Export Builder

Short description:
Exports you set up once: pick fields, see a preview, and let Craft send the file on a schedule.

Images, in this order: screenshots/1-exports.png to 5-history.png
Icon: src/icon.svg
Edition names in Craft Console: Lite (handle: lite) and Pro (handle: pro)

The long description starts below this comment.
-->

Does someone ask you for the same export every month? With **Export Builder** you set it up once. After that, anyone with permission runs it with one click, or it arrives by email on its own.

Craft's own export button is fine for a quick list. Export Builder is for the exports that come back: orders for the bookkeeper, form submissions for sales, a product feed for another system, a content overview before a migration.

## How it works

1. **Choose what to export.** Start with a ready-made set of columns, or choose every column yourself.
2. **Pick your fields.** Tick them in a list, including custom fields, related entries and fields inside Matrix. Give columns your own names and drag them into order.
3. **Check the preview.** You see the first rows and the number of rows before you run anything.
4. **Run it.** Download the file, or let a schedule and a delivery address do the work.

## In every edition

- Export entries, users, categories, tags and assets
- CSV and JSON
- Filter by section, site, status, search words, related elements and field values
- Periods that move along, such as “last month” or “this week”
- A date format, number of decimals and separator for each column
- CSV files that open properly in Excel, with the separator you choose
- A history with every run, its result and its file
- Files deleted after a number of days, if you want that
- Your saved exports in the Export menu of Craft's own element lists
- Export exactly the columns you see in such a list, without setting anything up
- Events for developers, to change rows and values or to do something after a run
- Copy an export to another site as a settings file
- Separate permissions for setting up, running and downloading

## Pro

- **Craft Commerce** orders, products and variants
- **One row for each product** in an order, or one row for each order
- **An accounting export** with one row per order: totals, discounts, shipping, tax, line items and refunds
- **Form submissions** from Formie and Wheel Form
- **XLSX** with real numbers and dates, and **XML**
- **Custom columns** with a fixed text, or with fields put together
- **Schedules**: every hour, day, week or month
- **Only new rows** since the last run, so that another system does not get a row twice
- **Delivery** by email, to a webhook, into an asset volume or to an SFTP server
- **Your own file names**, with the date, the time or the number of the run
- An email when a scheduled export fails

## Made for large sites

Small exports are ready right away. Larger ones run in Craft's queue, with a progress bar. Rows are read in small groups, so a large export does not fill the server's memory. In our test, 12,000 rows with 30 columns took about three seconds.

## Careful with your data

- An export stops with a clear message when a filter no longer works, for example because its section is gone. You do not get a file with the wrong rows.
- When the field behind a column is gone, the run tells you which column is empty.
- When delivery fails, the file is kept, and you can try again with one click.
- Text that a spreadsheet could read as a formula is made harmless.
- Webhooks only go to public HTTPS addresses, and can be signed with a secret.

The accounting export shows the amounts that Commerce recorded. It does not calculate tax.

## Requirements

- Craft CMS 5
- PHP 8.2 or later
- A cron job on the server for schedules
- Craft Commerce, Formie or Wheel Form, if you want to export their data

You can try every Pro feature for free on a development domain.

Found a bug? [Report it on GitHub](https://github.com/LuremoDigital/Export-builder/issues).
