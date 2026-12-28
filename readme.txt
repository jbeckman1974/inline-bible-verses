=== Inline Bible Verses ===
Contributors: jbeckman1974
Tags: bible, scripture, verses, tooltips
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.1.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Show Bible passages when readers hover over, focus on or tap a reference in a post or page. Import translations in USFM or USJ.

== Description ==

Inline Bible Verses lets readers preview Bible passages without leaving your post or page. A tooltip displays the passage when readers hover over a reference, tap it, or focus on it with the keyboard.

The block editor recognizes Scripture references as you type. **Romans 7:21** uses your default translation. **Gen. 1:31-2:3 (KJV)** requests a passage spanning two chapters in the King James Version. If the requested translation or passage is unavailable, the reference stays plain text.

Previews work automatically on new and existing posts without changing the saved text. You can also enable them on pages. To keep an individual reference as plain text, use **Scripture check** in the block editor or Classic Editor.

Choose how book names appear. Use your theme’s default styles or customize the colors, preview width and spacing.

Recognize book names in more than one language. For example, **Johannes 3,16** can show John 3:16 from your English Bible when German names and commas are enabled.

Import individual USFM or USJ book files or upload an entire translation in a single ZIP file. WordPress stores the passages in your site’s database, so no third-party Bible API is required.

Translations are available separately, including many free public domain editions. [Find translations and import instructions](https://github.com/jbeckman1974/inline-bible-verses/blob/main/TRANSLATIONS.md).

== Installation ==

Use WordPress 6.7 or later and PHP 8.0 or later. Imports and exports need HTTPS, a modern browser with JavaScript enabled, and access to the WordPress REST API.

**Using 1.0.x?** Version 1.1.0 requires a fresh installation. Back up your site and export your translations before removing 1.0.x. You’ll need to reimport them and reapply your settings and any **Keep as plain text** choices.

**Install the plugin**

1. In your WordPress dashboard, go to **Plugins → Add New Plugin** (called **Add Plugin** in some versions).
2. Search for **Inline Bible Verses** by **Joseph Beckman**. Choose **Install Now**, then **Activate**.

If you already have the plugin ZIP, choose **Upload Plugin** on the same screen, select the ZIP, then choose **Install Now** and **Activate Plugin**.

**Import your first translation**

1. Open **Settings → Inline Bible Verses** and choose **Import translation**.
2. Select a Bible ZIP or all the USFM or USJ book files for one edition. Use your own files or [find a translation](https://github.com/jbeckman1974/inline-bible-verses/blob/main/TRANSLATIONS.md).
3. Check the language, translation details and book list. Choose **Stage translation**, then **Reload library**.
4. Select the staged edition. Check the box for references without a code and choose **Activate and set as default**.
5. Open a published post containing a reference such as **John 3:16**. To include pages, enable **Show scripture previews on Pages** in **Reader settings** and save.

For additional translations, activate each edition and check its code in **Reader settings**.

== Frequently Asked Questions ==

= What files can I import? =

Select individual `.usfm` or `.usj` book files, or a single ZIP containing the books in one format. Use an unencrypted ZIP with Stored or Deflate compression. Partial editions are welcome. A reference that crosses a gap stays plain.

You can import up to 256 books per translation. Each book can be up to 8 MiB, with a combined limit of 64 MiB after opening. A ZIP can be up to 68 MiB.

For some annotated USFM editions, the plugin can prepare a plain reading copy. Review the excluded material before importing. Keep your originals because exports cannot restore notes or typesetting.

= Which languages and reference formats work? =

Under **Reader settings**, choose a default reference language and up to 11 additional languages. Built-in names cover English, Spanish, German, French, Italian and both Simplified and Traditional Chinese. Active editions can supply more names. The language of the reference is independent of the Bible translation and the WordPress interface.

Use digits 0–9. Colons work by default, including the full-width colon in **約翰福音3：16**. Enable commas for **Johannes 3,16–18**. Choosing the comma keeps colons available. **John 3:16,18** means two verses. With a comma between chapter and verse, write separate references such as **Johannes 3,16** and **Johannes 3,18**.

= What if two books share an abbreviation? =

The reference stays plain. Review the possible meanings under **Book names** in the translation library. The list shows books in active translations. Select **Show all supported books** to review other titles. Disable an unwanted meaning or add a distinctive name. **Undo** reverses a local change. Your settings leave the original book labels intact for export.

= What if an import stops? =

Choose the same files and details to resume. To discard a partial upload, reload the library, check its translation code and choose **Import translation**, then **Discard unfinished import**. The site stores the importing account ID until completion or discard. A stale confirmation cannot cancel a replacement upload.

= Can I help translate the plugin? =

Yes. The interface is written in English. AI-assisted translations are available in Spanish, German, French, Italian and Simplified Chinese. Native speakers can [review strings or suggest corrections](https://github.com/jbeckman1974/inline-bible-verses/blob/main/CONTRIBUTING.md).  We welcome additional translations.

= Why is a reference still plain? =

Check that the book name is enabled and that the active edition covers the passage. Set a default for untagged references and verify the code for tagged ones. Open the individual published post or enabled page, then clear any page cache. The plugin skips existing links and code.

= How can I back up my translations? =

Select a revision in the library and choose **Export USFM** or **Export USJ**. A single book downloads directly and multiple books download as a ZIP. Use **Prepare for uninstall** for a combined backup up to 128 MiB. For larger libraries, export each revision separately. Extract a multi-edition backup before restoring one revision at a time. Back up your site separately to preserve settings.

= How do I check the library tables? =

Choose **Inspect storage** below the translation library. The report checks table records, ownership labels and row counts. It leaves your translations and reader settings unchanged. It does not check the wording of verses. If you see a warning, back up the database and follow the recommended action. Keep any table whose origin is unclear.

Optional checks are off by default. Choose **Enable checks during Site Health maintenance** to use WordPress’s existing schedule. No extra scheduled task is created and this is usually unnecessary. If a problem is found, only a notice flag is stored. Site administrators can choose **Review storage**, then **Inspect storage** to get a fresh report. After resolving the issue, choose **Recheck and clear notice if resolved**.

= Can I stop using a translation without deleting it? =

Yes. Choose **Deactivate** under **Manage translation**. The edition returns to **Staged** and remains available for export. Its citation code and default assignment are cleared. If you deactivate the default, references without a code stay plain until you choose another default. Without a default, no scripture will be displayed that doesn't have a translation reference such as (KJV). To use the edition again, activate it and check its code and default status.

= What happens if I deactivate or delete the plugin? =

Deactivation keeps your library and settings. Clear page caches to see the saved references as ordinary text.

Before deleting the plugin, export any translations you wish to keep. Deleting the plugin also removes its translation tables and settings.

== Screenshots ==

1. Read a verse without leaving the post.
2. Expand a longer passage in place.
3. Select a translation to view its details and manage its books.
4. Try a reference in another language and see which translation supplies the passage.
5. Check a reference in the block editor.

== Changelog ==

= 1.1.0 =
* Standardize script names, translation filenames and settings under the Inline Bible Verses name.
* Link the author’s name on the Installed Plugins screen to the public GitHub repository.
* Require a fresh installation for sites running 1.0.x. See Installation before removing the old version.

= 1.0.1 =
* Keep previews on screen when readers zoom or rotate their phones.
* Recognize more references near notes and quotations, in plain image captions and in forms such as Psalms Chapter 19:1.
* Use readable filenames for JavaScript translations.

= 1.0.0 =
* Initial public release.
