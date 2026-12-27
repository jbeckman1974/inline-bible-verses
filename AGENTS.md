# Inline Bible Verses

Keep the repository limited to the WordPress plugin, the readmes, translation and contributor guides, license, interface catalogs, these conventions and reviewed USFM downloads. Keep personal data, work records, site configuration, credentials and test outputs out of Git and release packages. Ask before changing storage, adding dependencies or publishing.

- Use WordPress APIs and small PHP modules. Keep the PHP 8.0 baseline. Require WordPress 6.7 and later. Gate previews and editor guidance on the supported HTML processor.
- Validate data by type and purpose, check capabilities and nonces on each administrative action, prepare database queries and escape output for its destination. Preserve exact translation choices and never rewrite stored posts during display.
- Accept only USFM and USJ reading books, individually or in a single-edition ZIP. Keep transfers bounded and resumable. Verify a staged revision before activation. Preserve existing identifiers and ownership checks. Never delete tables by name alone.
- Update both readmes and in-product help with user-visible changes. Use synthetic or reviewed public texts for tests. Verify keyboard, touch, zoom, editor controls, failure recovery, access restrictions, upgrade, uninstall and caching with and without a persistent object cache in a disposable site.
- Before release, run PHP and JavaScript checks and WordPress Plugin Check on the actual installer. Review any findings. Ship only assets/, includes/, compiled languages/*.mo and script translation JSON, inline-bible-verses.php, uninstall.php, readme.txt and LICENSE.txt inside inline-bible-verses/. Keep edition downloads separate. Omit the independent Update URI from the WordPress.org build. Match the header, asset version, readme stable tag and release tag.

- Keep the book data separate from interface localization. Use WordPress gettext and wp.i18n. Rebuild catalogs whenever strings move or change. Check placeholders and test both PHP and JavaScript in a second locale.
- Test interrupted import, cancel, restore and uninstall with missing, blank and different ownership markers. Never infer ownership from a name. Release packaging must exclude the development history. Check the public guide and the KJV download before enabling public links.
