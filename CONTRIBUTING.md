# Contributing to Inline Bible Verses

We welcome bug reports, code contributions and help translating the WordPress interface.

## Report a problem

[Search existing issues](https://github.com/jbeckman1974/inline-bible-verses/issues) before [opening a new one](https://github.com/jbeckman1974/inline-bible-verses/issues/new). Describe what you tried, the expected result and what you saw. For a wording correction, include the language, screen, current text and suggested replacement.

[Report suspected vulnerabilities privately](https://github.com/jbeckman1974/inline-bible-verses/security/advisories/new). Keep security details out of public issues and pull requests. Leave credentials, personal data, backups and private translation files out of reports and contributions.

## Submit a change

1. Fork and clone the repository, then create a branch for your change. The clone includes the translation sources and guides omitted from the plugin installer.
2. Keep the change focused. Use a local WordPress site with sample data or public domain texts. For code changes, keep compatibility with WordPress 6.7 and PHP 8.0 and follow the [WordPress coding standards](https://developer.wordpress.org/coding-standards/wordpress-coding-standards/).
3. Open a pull request describing the change and how you tested it. Link any related issue. Include only the files needed for your change.

## Help translate the interface

English is the source language. AI provided the first drafts for Spanish (Spain), German (Germany), French (France), Italian (Italy) and Simplified Chinese (China). Native speakers are encouraged to review these drafts. Additional languages are welcome.

To test the interface, use **Settings → General → Site Language**. Your WordPress profile can use a different language for administration. Check both the library and a published post.

The imported Bible supplies the passage text. In **Reader settings**, choose the languages the plugin uses to recognize book names and abbreviations. Seven reference languages have built-in names, and active editions can supply additional names. See [language choices](TRANSLATIONS.md#language-choices) for examples.

## Edit or add a language

1. Open the appropriate source file in [languages](languages/) with a gettext editor such as Poedit. For a new language, start from [the template](languages/inline-bible-verses.pot). Save as `inline-bible-verses-LOCALE.po` with the [WordPress locale](https://make.wordpress.org/polyglots/teams/) and plural rules. Existing locales are `es_ES`, `de_DE`, `fr_FR`, `it_IT` and `zh_CN`.
2. Edit the translated text. Keep the English source, format placeholders such as `%s`, `%1$d` and `%%`, and file formats such as USFM and USJ intact. Use natural word order and complete every plural form. Keep examples recognizable by the supported book-name settings.
3. Check how the wording fits on a narrow screen. Try both single and multiple books. Check whether import, activation, backup and deletion instructions still clearly describe what will happen.
4. Submit the edited PO file with a note about the screens and locale you reviewed. Maintainers can rebuild the generated files. Once the plugin is listed on WordPress.org, translators can also suggest strings through [Translate WordPress](https://translate.wordpress.org/).

## Rebuild the catalogs

From the plugin directory, run the [translation commands](https://developer.wordpress.org/cli/commands/i18n/) with WP-CLI 3.0 or later. String extraction needs PHP’s `mbstring` extension with `mb_ereg` available. When source strings change, update the template and merge it into the PO files.

```sh
wp i18n make-pot . languages/inline-bible-verses.pot --slug=inline-bible-verses --domain=inline-bible-verses --exclude=editions,languages
wp i18n update-po languages/inline-bible-verses.pot languages --no-purge
```

The [`--no-purge` option](https://developer.wordpress.org/cli/commands/i18n/update-po/) preserves translator comments and obsolete messages. Review new and changed strings, and remove entries that no longer appear in the template.

### Build the runtime files

Each language has one MO file for PHP and three JSON files for JavaScript. Each JSON filename ends with the name WordPress uses to register the script, called its *handle*. For example, the Italian library uses `inline-bible-verses-it_IT-ibverses-library.json`.

| Script | Filename ending | Interface |
| --- | --- | --- |
| `assets/editor.js` | `-ibverses-editor.json` | Scripture check |
| `assets/library.js` | `-ibverses-library.json` | Translation library |
| `assets/transfers.js` | `-ibverses-transfers.json` | Imports and exports |

After reviewing the PO files, run this block from the plugin directory in a POSIX shell. WP-CLI generates filenames from script paths. The final step checks each file’s source and renames it to match the registered handle. The contents stay the same.

```sh
(
set -e
wp i18n make-mo languages
wp i18n make-json languages
php <<'PHP'
<?php
$renames = [];
foreach (glob('languages/inline-bible-verses-*.po') as $po) {
    $base = substr($po, 0, -3);
    foreach (['editor', 'library', 'transfers'] as $script) {
        $source = "assets/$script.js";
        $file = $base . '-' . md5($source) . '.json';
        if (!is_file($file) || (json_decode(file_get_contents($file), true)['source'] ?? '') !== $source) {
            throw new RuntimeException("Check the generated catalog for $source in $po.");
        }
        $renames[$file] = $base . '-ibverses-' . $script . '.json';
    }
}
foreach ($renames as $from => $to) {
    if (!rename($from, $to)) {
        throw new RuntimeException("Could not update $to.");
    }
}
PHP
)
```

Keep the script list in sync with `wp_set_script_translations()`. Check that each locale has one JSON file per script and remove any obsolete generated copies. Test the translated screens with the plugin’s own language files on a clean site and after an upgrade.

Maintainers should commit the generated MO and per-script JSON files alongside the reviewed PO changes. Test the PHP interface, library, transfer messages and editor. Include only runtime catalogs in the plugin installer. The contribution must be compatible with the plugin’s [GPLv3 license](LICENSE.txt).
