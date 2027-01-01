# Inline Bible Verses

Type a Bible reference in a WordPress post and readers can hover, tap or use the keyboard to read the passage. Existing posts work without editing them. You can also enable previews on Pages.

[Latest public release](https://github.com/jbeckman1974/inline-bible-verses/releases/latest) · [Installation](#get-started) · [Support and security](#support-and-security)

## Translation resources

The plugin installs without Bible texts. [Find a translation by language and see import instructions](TRANSLATIONS.md).

| Quick start | What to download |
| --- | --- |
| [King James Version, 1769](editions/kjv-usfm.zip?raw=1) | English USFM ZIP, 66 books. Public domain in the U.S. [UK Crown rights apply](https://assets.cambridge.org/97805211/63347/copyright/9780521163347_copyright_info.pdf). |
| [American Standard Version, 1901](editions/asv-usfm.zip?raw=1) | English USFM ZIP, 66 books. [Public domain](https://ebible.org/eng-asv/copyright.htm). |
| [eBible.org](https://ebible.org/find/) and [Open.Bible](https://open.bible/) | Search by language. Choose USFM or a supported USJ edition. Review the publisher’s terms. |
| [Berean Bible](https://berean.bible/downloads.htm) and [Door43](https://git.door43.org/unfoldingWord/en_ult/releases) | Look for USFM or USJ book files. Project archives may need extraction. |

## Examples

| In your post | What the reader gets |
| --- | --- |
| `John 4:3` | A verse from your default translation |
| `Luke 3:16 (KJV)` | The King James Version if it is active and assigned the code KJV |
| `John 4:3–13` | A range of verses |
| `John 4:3–5:10` | A passage spanning two chapters |
| `Johannes 3,16–18` | John 3:16–18 with German names and commas enabled |
| `約翰福音3：16` | John 3:16 with Traditional Chinese names enabled |

An invalid reference, missing passage or unavailable translation stays plain. The plugin never substitutes another translation for an explicit request.

## Get started

Use WordPress 6.7 or later and PHP 8.0 or later. Imports and exports require HTTPS, a modern browser with JavaScript and access to the WordPress REST API.

### Install the plugin

In your WordPress dashboard, go to **Plugins → Add New Plugin** (called **Add Plugin** in some versions).

- **WordPress.org** — Search for **Inline Bible Verses** by **Joseph Beckman**. Choose **Install Now**, then **Activate**.
- **GitHub ZIP** — If the plugin isn’t listed yet, open the [latest GitHub release](https://github.com/jbeckman1974/inline-bible-verses/releases/latest). Under **Assets**, download the plugin ZIP (for example, `inline-bible-verses-1.1.0.zip`). In WordPress, choose **Upload Plugin**, select the ZIP, then choose **Install Now** and **Activate Plugin**.
(Note:  Plugin has been submitted to WordPress for review.  Once the plugin is approved and added to the plugin repository the corresponding .zip file release will be added to this repository.  It is intentionally omitted as there are a couple small things that will need to be changed even if the package is approved as-is, such as the plugin slug which is to be provided by WordPress).

### Import your first translation

1. Open **Settings → Inline Bible Verses** and choose **Import translation**. Select a Bible ZIP from the [translation guide](TRANSLATIONS.md) or your own USFM or USJ book files. Review the edition, language and book list.
2. Choose **Stage translation**, then **Reload library**. Select the staged revision. Check the box for references without a code and choose **Activate and set as default**.
3. Open a published post containing a reference such as **John 3:16**. To include pages, select **Show scripture previews on Pages** in **Reader settings** and save.

For additional translations, activate each edition and check its code in **Reader settings**. If references stay plain, check the active edition, default and codes, then clear the page cache.

### Update an existing 1.1.x installation

Back up your site. When WordPress offers an update, choose **Update now** under **Plugins → Installed Plugins**.

If you installed the original GitHub 1.1.0 ZIP, switch to WordPress updates once the plugin is listed. Download the plugin ZIP from WordPress.org and choose **Plugins → Add New Plugin → Upload Plugin**. Select the ZIP, choose **Install Now**, check the versions and select **Replace current with uploaded**. Keep the plugin installed during the switch. Deleting it removes your translations and settings.

## Support and security

- **Setup and troubleshooting** — Open **Settings → Inline Bible Verses** and select **Help** at the top of the screen. The [FAQ in the plugin readme](readme.txt) covers imports, missing previews and storage checks.
- **Questions and bugs** — [Search GitHub Issues](https://github.com/jbeckman1974/inline-bible-verses/issues) or [open an issue](https://github.com/jbeckman1974/inline-bible-verses/issues/new). Include the steps to reproduce the problem, what you expected and what happened. A sample reference and your language settings can help explain a missing preview.
- **Security concerns** — [Report a vulnerability privately](https://github.com/jbeckman1974/inline-bible-verses/security/advisories/new). Keep security details out of public issues and pull requests.

Omit passwords, access tokens, personal data, database backups and private Bible files from reports.

## Help translate the interface

English is the source language. AI provided the first drafts in Spanish, German, French, Italian and Simplified Chinese. Native speakers are invited to review the wording, suggest corrections or submit a pull request. Additional languages are welcome. See the [translator and contributor guide](CONTRIBUTING.md).

## Reference languages

Choose a default reference language in **Reader settings** and enable up to 11 others. English, Spanish, German, French, Italian, Simplified Chinese and Traditional Chinese have built-in book names. For other languages, recognition depends on the names supplied by active USFM or USJ editions or added under **Book names**. The Bible, reference and WordPress interface languages are independent.

**Example in a post** shows how your choices work together. Try a different name, separator or translation, then choose **Preview changes** to check an actual passage. Commas are optional. Colons always work. The plugin preserves the punctuation you wrote.

**Book names** lists each book in your active translations once. Choose **Show all supported books** to review other titles, including books outside your library. You can check conflicting meanings, disable one or add your own name. See the [guide to names and punctuation](TRANSLATIONS.md#language-choices) for supported formats and instructions for recovering missing abbreviations.

## Reading and writing

- Type a reference in a paragraph or list, such as **Psalm 69:4** or **Psalms Chapter 19:1**. A colon can introduce a quotation after a reference. Simple notes such as **[the people]** can share the paragraph. Keep WordPress shortcodes on separate lines.
- Readers can also open previews in plain image captions. Links, interactive figures and quote credits stay unchanged.
- Hover or focus for a preview. Click, tap or press Enter to keep it open. Choose **Read full passage** for a longer range. Press Escape to return to the reference.
- In the block or Classic editor, select a match in **Scripture check** or put the cursor inside a reference and press **Alt+Shift+V**. Choose **Keep as plain text** to exclude that occurrence, or choose a translation.
- Under **Reader settings**, choose full or abbreviated book names, adjust the colors and spacing or follow your site theme. Previews adapt to the visible screen when readers zoom in or turn their phones. Existing links and code stay unchanged.

## Import, export and removal

Use one UTF-8 `.usfm` or `.usj` file per book. Select the files together or use an unencrypted Stored or Deflate ZIP with all books at the top level or in one folder. Keep one edition, language and format per import. Partial editions and additional books are supported. Review any excluded material before accepting a plain reading copy from annotated USFM.

You can import up to 256 books in a single translation. Each book can be up to 8 MiB, with a combined limit of 64 MiB after opening. A ZIP can be up to 68 MiB.

The browser opens the ZIP and sends reading text to your WordPress database. The plugin needs no external Bible service. Keep your original files. Imports omit annotations and page layout, so exports cannot restore them.

After an interruption, retry with the same files and details. To cancel an unfinished job, reload the library, confirm its code and choose **Import translation → Discard unfinished import**. If another administrator has replaced the job, reload and review it again.

Select a revision in the library to **Export USFM** or **Export USJ**. To save all revisions, use **Prepare for uninstall**. If the backup exceeds 128 MiB, export revisions individually. Extract a multi-edition backup before restoring each revision separately. Back up site settings separately.

In **Manage translation**, **Deactivate** returns the edition to **Staged**. Its books stay available for export. Its citation code and default assignment are cleared. Reactivate it to resume previews and check those assignments. **Delete** removes all revisions of the edition and any abbreviations unique to them. Built-in names, your own aliases and names supplied by another active edition remain available.

Deactivating the plugin keeps the library and settings. **Delete** in WordPress removes verified tables and settings. If a restore lost a table’s ownership information, removal stops. Check the library warning and restore the matching registry and table metadata from a trusted backup before retrying. Clear page caches after changing editions or deactivating.

## Checking library storage

In **Settings → Inline Bible Verses**, choose **Inspect storage** below the translation library. The report compares the database tables with the library records, checks ownership labels and compares row counts for tables confirmed to belong to the plugin. It leaves your translations and reader settings unchanged. Matching row counts alone cannot tell you whether the wording of a verse is correct.

If a table needs attention, back up the database and follow the recommended action for that row. Keep any table whose origin is unclear. For an unfinished import, resume it with the same files or discard it from the library.

**Optional checks are off by default.** Choose **Enable checks during Site Health maintenance** to run the same checks during WordPress’s existing Site Health schedule. Use **Disable checks during Site Health maintenance** to stop them. The plugin adds no scheduled task. A site with its own maintenance routine can also call the WordPress action `ibverses_inspect_storage`.

When a maintenance check finds a problem, the plugin saves a single notice flag without edition, table or user details. Only users with `manage_options` can see the notice or request a report. After correcting the problem, choose **Recheck and clear notice if resolved**. A clean maintenance check also clears the notice.

## License

The [plugin code is licensed under GPL version 3](LICENSE.txt). Translation rights are separate. See the [sources and terms](TRANSLATIONS.md#sources-and-terms) for each download.
