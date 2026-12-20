# Changelog

## 1.1.0 — 2026-12-20

PHP 8.2 to 8.6 compatibility; still `php >=8.2`. **1.1 is the last line**: no PHP 8.5 major is planned, fixes land on the `1.1` branch.

- A file that cannot be written stops the build with a `LessMakerException` (`File not written: <path>`). The failure was logged and the build went on, so a `theme.less` or `theme.css` left by the previous build passed the next check and a stale theme was compiled and shipped. The message for a theme folder that does not exist changes from `LESS file not created: …` to `File not written: …`.
- Generated `.less` / `.css` files are no longer `chmod 0777` (world-writable): they get the default permissions.
- The `VARIABLES_*.less` temporary file is gone: it was written to `tmp/` on every build and never merged (the variables reach the LESS through the merger), and a failed build left it behind.
- A YAML variables file that does not parse throws a `LessMakerException` with the file and the parser's message (it was skipped, and lessc then failed on undefined variables). A missing variables file is still skipped.
- A variable that is a map or a list throws a `LessMakerException` naming it (it was a `TypeError`). Numbers and booleans are written as before; a `null` value is written as `""` (it was a `TypeError`).
- `setProcessTimeout(?float)` / `getProcessTimeout()`: how long `lessc`, `postcss` and `minify` may each run, 60 seconds by default (Symfony's default, as before), `null` for no limit.
- `addLessFiles()` before `setBuildPaths()` works (it was a `TypeError` when the file was logged). `addFont()` before `setBuildPaths()` throws a `LessMakerException` (it copied the font files into the current directory).
- A temporary file that cannot be deleted is logged as an error (`unlink()` only warned, and the failure went unlogged).
- `cleanCss()` throws `File not read: <path>` when the compiled CSS cannot be read.
- The merger trims a form feed (`\f`) at the edges of each file on every PHP version, as PHP 8.6's `trim()` does by default.
- The default `Output` is silenced with `Verbosity::NONE`. composer.json: `jdz/output ^2.0` (the `Verbosity` enum; 1.x is dropped), `symfony/yaml ^7.4.23` (the release that fixes the YAML parse-time advisory), the npm scripts pin the tested majors (less 4, postcss 8, postcss-cli 11, autoprefixer 10, postcss-safe-parser 7, postcss-discard-comments 7, minify 14). PHPUnit fails on a deprecation.
- The example reads a missing `config.php` or key without a warning (`??`) and uses `Verbosity::ALL`.
- Docblocks on every class and method. README: the folders `setBuildPaths()` needs (they are not created), variables (one value each), the process timeout, the errors, the pinned tools; the changelog moved to this file.

## 1.0.4 — 2026-10-12

- `postcss()` applies its plugins: the arguments were out of order (`--config` swallowed `--no-map`, `postcss.json` was read as a second input) and postcss-cli 8+ never reads a `postcss.json`, so autoprefixer and postcss-discard-comments never ran. The plugins are now passed on the command line, postcss-safe-parser through a syntax wrapper (`resources/postcss-safe-syntax.cjs`), and the autoprefixer target is `setBrowserslist()` (default `> .5%, last 2 versions, not dead`), passed in `BROWSERSLIST`; `postcss.json` and `.browserslistrc` are gone. The unminified CSS loses its comments and the spaces before `{` and after `:`.
- A font file that `addFont()` cannot find or copy throws a `LessMakerException` with its path (it was logged and skipped, leaving an `@font-face` pointing at nothing).
- `jdz/output` ^1.0 || ^2.0.

## 1.0.3 — 2026-10-10

- The cleaner no longer strips `//` "comments": lessc already removes them, and the pattern cut every URL (`url(https://…)`, SVG data URIs) to the end of its line. Each `/* */` comment ends at its own close (`/**/` used to swallow the next rule); no-break spaces and non-UTF-8 bytes survive (`removeSpaces()` was a TypeError on Latin-1).
- `@font-face` lists woff2 before ttf. A second `process()` on one maker merges the font themes once; minify writes through a build path with spaces; a font without an id throws its own error.
- `trim()` replaces `mb_trim()` (PHP 8.4 only, under `php >=8.2`).

## 1.0.2 — 2026-06-03

- PHP >= 8.2, `jdz/data` ^2.0, Symfony ^7.4, PHPUnit 11; the cleaner also strips `//` single-line comments, and removes comments before collapsing whitespace.

## 1.0.1 — 2025-08-09

- Output goes through `jdz/output` (the bundled `Output` class is gone); test suite split per feature.

## 1.0.0 — 2025-08-03

- Initial release.
