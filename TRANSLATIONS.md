# Find a Bible translation

Translations are separate from the plugin. Start with one of the first two downloads, or choose a language and edition from a catalog. Keep your source files and check the terms for your use and location.

## Quick start

| Where to look | What you’ll find | What to select |
| --- | --- | --- |
| [King James Version, 1769](editions/kjv-usfm.zip?raw=1) | A 66-book English reading edition with headings | Download the ZIP and import it intact. |
| [American Standard Version, 1901](editions/asv-usfm.zip?raw=1) | A second 66-book English reading edition | Download the ZIP and import it intact. |
| [eBible.org](https://ebible.org/find/) | A multilingual library with complete Bibles, partial translations and several editions of the same language | Open the edition details and choose **USFM**. Look for a file ending in _usfm.zip. |
| [Open.Bible](https://open.bible/) | Bibles and portions in many languages, including contemporary translations | Filter for text, open a Bible and choose **Paratext (USFM)** where offered. Check the specific publisher’s license. |
| [Berean Bible](https://berean.bible/downloads.htm) | English study and reading resources from the publisher | Choose **Berean Standard Bible – USFM** or **USJ**. |
| [Door43](https://git.door43.org/unfoldingWord/en_ult/releases) | Translation projects and versioned releases, including the unfoldingWord Literal Text | Look for an unaligned USFM download. A project source archive can include extra files and unsupported markup. |

Only the first two ZIPs have been prepared specifically for this plugin. Other catalogs may offer several formats, licenses and kinds of annotation. Some files need preparation before import.

## Import one edition

1. Save the original download and review the source and license. The plugin never fetches a translation automatically.
2. Open **Settings → Inline Bible Verses → Import translation** over HTTPS.
3. Select an edition ZIP, or select its UTF-8 book files together. Use either USFM (.usfm) or USJ (.usj) throughout. If a ZIP contains project settings or multiple folders, extract it first and select just the matching book files. A file extension alone cannot convert a different format.
4. Check the title, language, translation code and book list. When offered a plain reading copy, review excluded notes, styles and other material. Some advanced markers cannot be imported. Keep the original download for notes, formatting and attribution.
5. Choose **Stage translation**, then **Reload library** and select the staged edition. To make it the default, check the box for references without a code and choose **Activate and set as default**. To keep your current default, leave the box unchecked and choose the button with the edition’s code, such as **Activate KJV**.
6. Try a covered verse in a published post. For example, with KJV active and assigned the code KJV, use **John 3:16 (KJV)**. Clear page caches after changing editions.

Save your book files as UTF-8 text. A single book or a partial edition is welcome. The plugin preserves the supplied numbering and leaves unavailable passages plain. Use one edition per import. ZIPs must be unencrypted, Stored or Deflate, with books at the top level or inside one folder. The limits are 68 MiB for the archive, 64 MiB after opening, 8 MiB per book and 256 books.

## Language choices

The WordPress site or profile language controls the interface. The active Bible supplies the passage. **Reader settings → Default reference language** controls book names and examples. Use **Additional reference languages** for multilingual posts. English, Spanish, German, French, Italian, Simplified Chinese and Traditional Chinese have built-in dictionaries.

- Use digits 0–9. Colons work in `Jean 3:16` and `約翰福音3：16`. Separate a Chinese reference from surrounding words with a space. If the server lacks the PHP mbstring extension, use the exact case of non-ASCII letters.
- For `Johannes 3,16–4,2 (KJV)`, enable German and choose the comma or opt in to recognizing it. A code always requests its assigned edition.
- A colon lets you list verses as in `John 3:16,18`. With commas, write `Johannes 3,16` and `Johannes 3,18` separately. The ambiguous `Johannes 3,16,18` stays plain.
- **Book names** combines the books in all active translations. Partial editions contribute only the books they contain. Staged and deactivated editions stay out of the list.
- Select **Show all supported books** to see the full list and add names before importing a translation. With JavaScript off, choose **Apply filter**. The checkbox resets when you open the settings page again. It does not change the books readers can access.
- Choose a language and a book, then **Show names**. A title such as **6 Ezra · 6EZ** identifies a book in the list. Recognition uses the names shown below it. The **Built in** label means a spelling comes from the plugin’s dictionary.
- Check **Book names** for names that need review. For example, `Es` can mean Esther in English and Isaiah in French. Disable a meaning only if it is inappropriate across your site. Otherwise leave the abbreviation plain and use the full name.
- To add a name, enter a lowercase language tag such as `nl`, an identifier such as `JHN` and a literal name such as `Johannes`. Enable the language in **Reader settings**. Names may contain up to 80 characters. The site can store up to 512 local decisions. **Undo** reverses a decision.
- Book names can come from a USFM or USJ common name, formal title, abbreviation or header. Alternate-language names stay separate until you confirm them by adding the name with the appropriate language tag. Check the edition’s language before staging. Recognition depends on both the available labels and the supported reference syntax.

## Refresh names from an earlier import

An existing edition keeps its saved names. If a source abbreviation is missing, choose **Import translation** and select the original ZIP or the same books in their original order. Confirm the same edition details. Choose **Refresh book names only**, then **Refresh book names** and **Reload library**. Finish or discard a paused transfer first.

The plugin checks that the reading matches before adding missing source information. It leaves verses, activation and the default translation intact. An export keeps the edition’s own labels and omits local edits.

## Deactivate or delete a translation

Under **Manage translation**, **Deactivate** stops using the edition’s names and text, clears its code and default assignment, and keeps the books for export or reactivation. If it was the default, choose another default to resume previews for untagged references.

**Delete** removes all revisions of that edition. When the last stored source for an imported name is gone, the plugin removes any rule that disabled that name. Built-in names, names you added and names from other active editions still follow your language settings.

If another copy in the same language has damaged labels, the plugin keeps uncertain rules to protect your choices. Restore the affected labels and review the disabled names in **Book names**. If a removal is interrupted, finish it before importing the edition again.

## Sources and terms

The [King James Version source](https://ebible.org/details.php?id=eng-kjv) uses the standardized text of 1769. Our reading copy selects Genesis through Revelation from eBible’s larger collection, with headings and without notes or typesetting. The historic text is [public domain in the United States](https://ebible.org/eng-kjv/copyright.htm). [Crown rights apply in the United Kingdom](https://assets.cambridge.org/97805211/63347/copyright/9780521163347_copyright_info.pdf).

The [American Standard Version source](https://ebible.org/eng-asv/copyright.htm) is the public-domain 1901 text. This download also omits notes and typesetting.

GPLv3 covers the plugin software. It does not grant rights to other people’s translations. Free downloads can still have attribution, publication, modification or redistribution conditions. Review the terms for any edition you choose.
