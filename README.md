<p align="center">
  <img src="src/icon.svg" width="120" alt="Export Builder icon">
</p>

<h1 align="center">Export Builder</h1>

<p align="center">
  Exports for Craft CMS that you set up once: pick fields, see a preview, and let Craft send the file on a schedule.
</p>

<p align="center">
  <a href="https://plugins.craftcms.com/data-export-builder"><img src="https://img.shields.io/badge/Craft%20Plugin%20Store-data--export--builder-E5422B.svg" alt="Craft Plugin Store"></a>
  <img src="https://img.shields.io/badge/Craft%20CMS-5.x-E5422B.svg" alt="Craft CMS 5.x">
  <img src="https://img.shields.io/badge/PHP-8.2%2B-777BB4.svg" alt="PHP 8.2+">
  <img src="https://img.shields.io/badge/license-Commercial-0F172A.svg" alt="Commercial license">
</p>

---

Craft's own export button is fine for a quick list. Export Builder is for the exports that come back: orders for the bookkeeper, form submissions for sales, a product feed for another system, a content overview before a migration. You set an export up once. After that, anyone with permission runs it with one click, or it arrives by email on its own.

<p align="center"><img src="docs/plugin-store/screenshots/1-exports.png" alt="The list of saved exports, with their last result and next run" width="800"></p>

## Install

Install Export Builder from the Plugin Store, or with Composer:

```bash
composer require luremo/craft-data-export-builder
php craft plugin/install data-export-builder
```

You need Craft CMS 5 and PHP 8.2 or later.

Then give the right user groups their permissions under **Settings → Users**. See [Permissions](#permissions).

## Make your first export

1. Go to **Exports → New export**.
2. Choose a ready-made set of columns, or **Choose columns yourself**.
3. On the **Data** tab, tick the fields you want. Rename columns, and drag them into order. The preview below shows the first rows of the file.
4. On the **Filters** tab, choose which rows you need, for example *Last month*.
5. On the **File and delivery** tab, choose the file format.
6. Click **Save and run**. The file appears on the **History** tab.

<p align="center"><img src="docs/plugin-store/screenshots/2-preview.png" alt="Choosing columns, with a preview of the file" width="800"></p>

## Editions

| | Lite | Pro |
| --- | :---: | :---: |
| Price, with a year of updates | $19.99 | $49.99 |
| Updates after the first year, per year | $9.99 | $19.99 |
| Entries, users, categories, tags and assets | ✓ | ✓ |
| CSV and JSON | ✓ | ✓ |
| Filters, preview, history and automatic cleanup | ✓ | ✓ |
| Copy an export to another site | ✓ | ✓ |
| Export the columns you see in an element list | ✓ | ✓ |
| Events for developers | ✓ | ✓ |
| [Craft Commerce](https://plugins.craftcms.com/commerce) orders, products and variants | | ✓ |
| [Formie](https://plugins.craftcms.com/formie) and [Wheel Form](https://plugins.craftcms.com/wheelform) submissions | | ✓ |
| XLSX and XML | | ✓ |
| Schedules | | ✓ |
| Custom columns | | ✓ |
| Only new rows since the last run | | ✓ |
| Delivery by email, webhook, volume or SFTP, with your own file names | | ✓ |
| Choose when an export goes to the queue | | ✓ |

You can try every Pro feature for free on a development domain. In project config, the handles of the editions are `lite` and `pro`. Before 2.0.1, Lite was `standard`. Craft reads that as Lite, so you do not have to change it.

When a site goes back to Lite, exports keep their Pro settings, also when you change and save them. The settings work again with Pro.

## Columns

The list of fields holds Craft's own attributes, your custom fields, fields of related elements and fields inside Matrix. Use the gear next to a column for its settings: the date format, the number of decimals, the separator between several values, and a warning when a value is empty.

How values look in the file:

| Value | CSV and XML | JSON | XLSX |
| --- | --- | --- | --- |
| Dates | `2026-12-28 09:30:00`, or the format you choose | the same | a real date, shown in the format you choose |
| Numbers | as text | a number | a number |
| Money fields | `EUR 12.34` | `{"amount": "12.34", "currency": "EUR"}` | `EUR 12.34`, as text |
| Related elements | their titles, separated by a comma | a list | their titles, separated by a comma |

Each entry is one row for each site. An order is one row, with its products together in one cell. Turn on **One row for each product in an order** on the **Data** tab to give every product its own row. The columns of the order itself, such as its total, are then the same on each of those rows, so do not add those up. An order without products keeps one row.

Text in a CSV file that a spreadsheet could read as a formula gets a `'` in front of it. XLSX files hold it as plain text.

When the field of a column was renamed or deleted, the column stays empty and the run says so.

### Custom columns (Pro)

Choose **Add a custom column** on the **Data** tab for a column that is not one field:

| Text | In the file |
| --- | --- |
| `webshop` | the same text in every row |
| `{author.fullName} <{author.email}>` | `Mila Jansen <mila@example.com>` |
| `WEB-{id}` | `WEB-147` |
| nothing | an empty column, for a system that expects one |

**Add a field…** puts a field in the text for you. The date format, decimals and separator of the column count for every field in it. A custom column is always text, also in JSON and XLSX. For calculations or conditions, use [an event](#events-for-developers).

## Only new rows (Pro)

Turn on **Only new rows since the last run** on the **Filters** tab when another system reads the files, and may not get a row twice.

- The first run holds every row that matches your filters. After that, a row is left out once a run with it has succeeded. Runs that you start by hand count too.
- The plugin remembers the rows themselves, not a date. An order that was made last week and is paid today is new for an export of paid orders.
- A row that changes later does not come back. When you export orders, turn on **Completed orders only**, or a cart counts as exported before it is an order.
- The rows of a failed run come again with the next one. If you use more than one way of delivery, a receiver that did get the failed file gets those rows twice.
- When nothing is new, the file has no rows, but it is still delivered.
- To start over, duplicate the export. The copy has not exported anything yet.

## Schedules (Pro)

Turn on **Run on a schedule** on the **Schedule** tab, and choose how often. Then add one cron job to your server. It takes care of every export:

```cron
*/5 * * * * php /path/to/craft data-export-builder/scheduler/run
```

The command puts the exports that are due in Craft's queue, and deletes files that are past their date. Times are in the time zone of your site. Fill in **Email when a scheduled run fails** to hear about problems.

A new schedule starts at its next moment, not right away. If the cron job was off for a while, an export that was missed runs once.

## Delivery (Pro)

You can choose more than one way. When one fails, the others still happen, the run is marked as failed, and the file stays available. **Try again** repeats the export for the same period.

When the delivery settings change while a run is waiting, its file is not sent, because the new recipients may not be meant to see it. **Try again** sends it with the new settings.

- **Email** sends the file as an attachment, up to 15 MB.
- **Volume** copies the file to one of your asset volumes.
- **Webhook** sends a `POST` request to a public HTTPS address.
- **SFTP** puts the file on a server of someone else, such as a warehouse or an accounting system.

Addresses, the webhook URL and secret, and the SFTP settings (except the port) can be environment variables. When one is missing on the server, the run is marked as failed.

### File name

Every way of delivery uses the name that you fill in at **File name**, and so does the download. These words are replaced: `{handle}`, `{year}`, `{month}`, `{day}`, `{hour}`, `{minute}`, `{second}` and `{run}` (the number of the run). `ORD_{year}{month}{day}` becomes `ORD_20261229.csv`. The extension always fits the file format.

### SFTP

Only an admin can set up or change the SFTP server, because its password goes to whatever server is filled in. Others can still change the rest of the export.

- **Fingerprint.** The plugin only logs in to a server that it knows. If you leave the fingerprint empty, the first run stops and shows it. Check it with the owner of the server, fill it in, and choose **Try again**. It is the SHA256 fingerprint, as `ssh-keygen -l` shows it.
- **Private key.** Fill in the path of a key file on your server, outside the web root. If the key has a password, fill that in at **Password**.
- **Folder.** It has to exist. The file gets a temporary name that ends in `.part` until it is complete, so the user also needs the right to rename files.
- **The same name again.** A file with the same name is replaced, once the new one is complete. With **Only new rows** it is not: the run fails, and its rows come with the next one. Use the date and time in the name to prevent that.

### Webhook

The request is `multipart/form-data` with two parts: `payload` (JSON with `templateId`, `templateName`, `templateHandle`, `runId`, `format`, `rowCount` and `fileName`) and `file`.

| Header | Value |
| --- | --- |
| `X-Data-Export-Builder-Timestamp` | Unix time of the request |
| `X-Data-Export-Builder-Idempotency-Key` | The same for every attempt of one run, so that you can skip a file you already have. With **Only new rows**, each attempt has its own, because the file can hold more rows |
| `X-Data-Export-Builder-Signature` | Only with a secret, see below |

Check the signature like this:

```php
$expected = 'v1=' . hash_hmac('sha256', $timestamp . '.' . $payload . '.' . hash_file('sha256', $file), $secret);
$valid = hash_equals($expected, $signature);
```

Redirects and addresses in a private network are refused.

## Large exports

An export of up to 1,000 rows is made right away. A larger one goes to Craft's queue, and shows its progress in the list. In Pro you can change that number for each export, under **File and delivery → Advanced**.

## Export from an element list

Choose **Export Builder: the columns you see now** in the **Export** menu of a list to get the columns that the list shows at that moment, in the same order. Change them with **View** first, if you like. You do not have to set up an export for this. The file holds complete values: every related element where the list shows “+2”, and full dates and numbers.

Saved exports also appear in the **Export** menu of Craft's own element lists. That way you export exactly the elements you filtered or selected there, with the columns of the saved export.

## Move an export to another site

Choose **Export settings** in the menu of an export, and **Import settings** in the other site. The schedule arrives switched off, and delivery addresses and secrets are left out.

## Events for developers

These work in every edition. Put the code in a module or plugin of your site.

| Event | When | What you can do |
| --- | --- | --- |
| `QueryService::EVENT_DEFINE_QUERY` | The rows are selected, also for the preview and the number of rows | Change `$event->query`, also with a limit |
| `ExportService::EVENT_DEFINE_ROW` | A row is made, also for the preview | Change `$event->values`, with the column names as keys |
| `ExportService::EVENT_AFTER_RUN` | A run is completed or has failed | Read `$event->run`, for example its `status` and `filePath` |

This fills a column called “Weight in kg” in one export of variants. Add it as a custom column without a text first. An event cannot add a column itself. What you put in a custom column becomes text, also in JSON and XLSX.

```php
use Luremo\DataExportBuilder\events\ExportRowEvent;
use Luremo\DataExportBuilder\services\ExportService;
use yii\base\Event;

Event::on(ExportService::class, ExportService::EVENT_DEFINE_ROW, function(ExportRowEvent $event) {
    if ($event->template->handle === 'warehouse') {
        $event->values['Weight in kg'] = $event->element->weight / 1000;
    }
});
```

- `$event->template` is the export, and `$event->element` is the element of the row. With one row for each product in an order, `$event->lineItem` is that product.
- In the **Export** menu of an element list, Craft selects the rows. There, only the row event counts, and only for saved exports.
- An error in the first two events stops the export. An error in `EVENT_AFTER_RUN` is only logged.

## Permissions

| Permission | What it allows |
| --- | --- |
| Manage export templates | Create, change, copy and delete exports |
| Run exports | Run exports and try them again |
| Download export files | Download files, and see rows in the preview |

Someone with only the download permission sees the files of their own runs and of exports they made.

Exports can hold personal data. Give **Download export files** only to people who may see that data, and use **Delete files after (days)** under **File and delivery → Advanced** to clean up. Craft's garbage collection and the cron job above delete the files. Copies in a volume are not deleted for you.

## Support

- Bugs: [GitHub Issues](https://github.com/LuremoDigital/Export-builder/issues)
- Changes: [CHANGELOG.md](CHANGELOG.md)

## License

Commercial, see [LICENSE.md](LICENSE.md). Licenses are sold in the [Craft Plugin Store](https://plugins.craftcms.com/data-export-builder).
