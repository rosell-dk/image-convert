# AGENT.md

Guidance for AI agents and contributors working in this repository.

## What this project is

`rosell-dk/image-convert` is a PHP library for converting images between formats and
optionally serving converted images. It is the generalized fork/successor of `webp-convert`:
the architecture and much of the code originated there, but this project is being extended
from "JPEG/PNG to WebP" into multi-format image conversion (WebP, PNG, JPEG, AVIF).

- Package: `rosell-dk/image-convert`
- Namespace: `ImageConvert\` (`src/`)
- Test namespace: `ImageConvert\Tests\` (`tests/`)
- Public entry point: `ImageConvert\ImageConvert`
- License: MIT
- Declared PHP requirement: `^5.6 | ^7.0 | ^8.0`

The README is intentionally short. `docs/development.md` is inherited from the WebPConvert
era and is partly stale (it still says "WebPConvert", mentions phpdox/builds, etc.). The
code and tests are the source of truth.

## Relationship to `../webp-convert`

`webp-convert` is the mature, WebP-only sibling project. This repository was copied
from it (initial commit: "Copied from webp-convert, but changed namespace") and is the
fork where multi-format support is being added. The canonical local checkout is the one at
`../webp-convert`; ignore duplicate clones elsewhere. Read its `AGENT.md` before making
broad architectural changes.

- Shared concepts are intentionally similar: converters, `Stack`, `AbstractConverter`,
  options, loggers, exceptions, and serving.
- Shared areas that usually need mirroring include `AbstractConverter`, `BaseTraits/`,
  `ConverterTraits/`, most individual converters and `ConverterFactory`, the exception
  hierarchies, `Helpers/`, `Options/`, `Loggers/`, relevant parts of `Serve/`, and the
  corresponding tests.
- Prefer keeping inherited behavior aligned with `webp-convert`. If a bug or behavior is
  fixed there, check whether the same fix applies here; if fixed here, consider whether it
  belongs upstream. Run the relevant tests in both repositories after porting shared code.
- When porting code, rename `WebPConvert\` ↔ `ImageConvert\`, `WebPConvert` ↔
  `ImageConvert`, and `WebPConvertException` ↔ `ImageConvertException`. Environment and
  constant prefixes differ: `WEBPCONVERT_*` in the sibling versus `IMAGECONVERT_*` here.
- Do **not** blindly copy WebP-only restrictions. This project intentionally accepts more
  source and destination formats. Bugs in genuinely WebP-only behavior (`.webp` destination
  enforcement, WebP encoding options, WebP serving) may not apply here at all.
- Chief differences from the sibling: `InputValidator` accepts JPEG, PNG, WebP, and AVIF
  sources; `PathChecker` accepts `.webp`, `.png`, `.jpeg`, `.jpg`, and `.avif` destinations;
  `AbstractConverter` tracks `$sourceType` / `$destinationType` and passes both to
  `checkConvertability()`; `QuickCheck` rejects unsupported converter/format combinations;
  options are split into format-specific `StandardOptions/` classes; and tests include AVIF
  fixtures.
- Compatibility with the old library still exists in places. For example, Ewww accepts
  `WEBPCONVERT_EWWW_API_KEY` as a fallback, and tests still use `WEBPCONVERT_*`
  environment variables. Do not remove these without an explicit migration decision.
- WebP-specific names remain in the public API (`ServeConvertedWebP`, `X-WebP-Convert-Log`,
  docs links). Keep them unless a deliberate API rename is requested; changing them is a
  breaking change.

## Useful commands

Install dependencies:

```text
composer install
```

Run the full test suite without coverage (fastest local feedback):

```text
vendor/bin/phpunit --no-coverage
```

Run a single test file:

```text
vendor/bin/phpunit tests/Convert/Converters/CwebpTest.php
```

Run with coverage (configured by `composer test`):

```text
composer test
```

Coding style / static analysis:

```text
composer phpcs-all
composer cs-fix-all
composer phpstan
vendor/bin/phpstan analyse src --level=4 --memory-limit=512M
composer validate --no-check-all --strict
```

`composer ci` is the intended aggregate command, but its `phpstan-global` step expects a
globally installed PHPStan. On a normal Composer checkout, prefer the local commands above.
There are currently no GitHub Actions workflows in this repository.

## Working on issues

Work is issue-driven for changes that matter to users and belong in a release message; minor
internal changes do not need an issue. If there is no GitHub issue for such a change, create
one first — it gives people a place to comment and makes the change easy to link from release
notes.

While image-convert is pre-production, do not create a duplicate issue here when one already
exists in `../webp-convert` for the same problem (for example an inherited bug being ported);
link the webp-convert issue instead. Once image-convert is production-ready, every
user-relevant change should have its own issue here as well.

Work through an issue one step at a time:

1. **Analyse first.** Read the issue and any linked issues. Locate the failing code, check
   when it was introduced (`git log` / `git blame`), and reproduce the problem where
   possible. Determine the blast radius and whether the same bug exists in `../webp-convert`.
2. **Comment the findings on the issue.** Post a concise analysis covering the root cause,
   relevant files and lines, verification performed, user-facing impact, and proposed fix
   direction.
3. **Add a regression test first if appropriate.** Run it and confirm it fails for the right
   reason before changing the code. If the bug cannot be reproduced on the test runtime, add
   a source-level guard instead.
4. **Fix the code.** Make the smallest change that addresses the root cause, preserve
   existing behaviour, keep `src/` PHP 5.6-compatible, and follow the surrounding style.
5. **Verify.** Run the focused test file plus `composer phpcs-all`. Run the full suite when
   the change is broader, remembering that converter integration tests depend on installed
   extensions and binaries.
6. **Stage, do not commit.** Stage only the relevant files and propose a compact commit
   message. Do not create the commit unless explicitly asked.
7. **Mirror when needed.** If the affected code is shared with `../webp-convert`, apply the
   corresponding fix there as a separate change.

Commit messages are deliberately compact: a short imperative subject, a brief body only when
it adds context, and an issue reference, for example `Closes #123` (or a cross-repository
reference such as `rosell-dk/webp-convert#351` when porting a fix).

```bash
# Create an issue when none exists, and comment findings on it (requires auth)
gh issue create --repo rosell-dk/image-convert --title "..." --body-file <file>
gh issue comment <number> --repo rosell-dk/image-convert --body-file <file>
```

## Architecture

### Main flow

```text
ImageConvert::convert()
  -> if "converter" option set: ConverterFactory::makeConverter(...)->doConvert()
  -> otherwise: Stack::convert()
       -> iterate converters in priority order
       -> QuickCheck::check() skips obviously unusable converters
       -> ConverterFactory::makeConverter(...)
       -> AbstractConverter::doConvert()
            -> install warning handler
            -> checkOptions()
            -> checkOperationality()
            -> checkConvertability(sourceType, destinationType)
            -> create destination folder / check writability
            -> remove existing destination
            -> runActualConvert()
                 -> EncodingAutoTrait may convert lossy + lossless and keep the smaller
                 -> doActualConvert() in the concrete converter
            -> verify destination exists and is non-empty
```

Source MIME type is detected leniently via `rosell-dk/image-mime-type-guesser`; destination
type is inferred from the filename via `ImageMimeTypeGuesser\MimeMap`. Input paths and
destination extensions are validated by `InputValidator` / `PathChecker` before conversion.

### Directory map

| Path | Purpose |
| --- | --- |
| `src/ImageConvert.php` | Public facade: convert, serve, list converters, expose option definitions |
| `src/Convert/Converters/` | One class per conversion method, plus `Stack` and `AbstractConverter` |
| `src/Convert/Converters/BaseTraits/` | Shared behavior: options, logging, auto quality, destination prep, warnings |
| `src/Convert/Converters/ConverterTraits/` | Traits for specific converter families: exec, cloud, curl, encoding auto |
| `src/Convert/Converters/Binaries/` | Bundled cwebp binaries |
| `src/Convert/ConverterFactory.php` | Maps converter ids/class names to instances |
| `src/Convert/QuickCheck.php` | Cheap pre-flight checks used by the stack |
| `src/Options/` | Option objects, collections, factories, validation exceptions |
| `src/StandardOptions/` | General option definitions, split by destination format |
| `src/Serve/` | Serving/conversion-on-demand and HTTP response helpers |
| `src/Helpers/` | MIME detection, path validation, JPEG quality detection, ini sizes |
| `src/Loggers/` | Base, buffer, and echo loggers |
| `src/Exceptions/` | Base library exceptions |
| `tests/` | PHPUnit tests, fixtures, exposers, and fake converters |

### Converters and current format support

`Stack::getAvailableConverters()` defines the default priority order:

```text
cwebp, vips, imagick, gmagick, imagemagick, graphicsmagick, wpc, ffmpeg, ewww, gd
```

| Converter | Destination support | Notes |
| --- | --- | --- |
| `cwebp` | WebP | Bundled/located binary |
| `vips` | WebP, PNG, JPEG, AVIF | PHP Vips extension |
| `imagick` | WebP, PNG, JPEG, AVIF | Imagick extension, depends on its compiled delegates |
| `gmagick` | WebP | Gmagick extension |
| `imagemagick` | WebP, PNG, JPEG, AVIF | `convert`/`magick` binary |
| `graphicsmagick` | WebP | `gm` binary |
| `wpc` | WebP | WebP Convert Cloud Service |
| `ffmpeg` | WebP | `ffmpeg` binary |
| `ewww` | WebP | Ewww cloud service |
| `gd` | WebP, PNG, JPEG, AVIF | AVIF requires PHP 8.1+ and a Gd build with AVIF support |

The generalization is in progress. Some inherited converters still explicitly reject
non-WebP destinations; their `checkConvertability()` is the authoritative capability check.

### Options model

- General options live in `StandardOptions/`: `GlobalStandardOptions` plus a
  destination-specific class (`WebPStandardOptions`, `PNGStandardOptions`,
  `AvifStandardOptions`).
- Converter-specific options are returned by `getUniqueOptions($imageType)` and are exposed
  in definitions with the converter id as prefix (for example `cwebp-quality`).
- `getUnsupportedDefaultOptions()` / `getUnsupportedGeneralOptions()` declare general
  options a converter cannot honor.
- `'jpeg' => [...]` and `'png' => [...]` option sub-arrays are merged only when the source
  MIME type matches.
- Prefixed options such as `cwebp-quality` are merged down to `quality` for that converter.
- Unknown supplied options become `GhostOption`s and are tolerated/logged rather than
  rejected. This is deliberate; converters ignore options they do not use.
- Option defaults can depend on source type. For example, WebP `quality` defaults to 75 for
  JPEG and 85 for PNG.
- Use `OptionFactory::createOptions()` rather than constructing option objects by hand.
  Provide `title`, `description`, `default`, and `ui` metadata; add `enum`, `minimum`,
  `maximum`, `sensitive`, or `deprecated` where appropriate.

## Working on the code

### Adding or changing a converter

1. Add/extend a class in `src/Convert/Converters/` extending `AbstractConverter`.
2. Implement `doActualConvert()`. Never call it directly from tests or callers; use the
   static `convert()` method or `createInstance()` + `doConvert()`.
3. Implement `checkOperationality()` for general system requirements (extension, binary,
   API credentials) and `checkConvertability($sourceType, $destinationType)` for format or
   file-specific support.
4. Declare converter-specific options with `getUniqueOptions()` and unsupported general
   options with `getUnsupportedDefaultOptions()`.
5. Reuse existing traits where appropriate: `ExecTrait`, `EncodingAutoTrait`,
   `CloudConverterTrait`, `CurlTrait`.
6. Add the id to `Stack::getAvailableConverters()` if it should be part of the default stack,
   and update `ConverterFactory::converterIdToClassname()` only if the class name cannot be
   derived by `ucfirst($id)`.
7. Update `QuickCheck::check()` for cheap pre-flight skips (format support, missing binary,
   disabled `exec()`). Keep it in sync with `checkConvertability()`.
8. Add tests under `tests/Convert/Converters/`. Use `ConverterTestHelper::runAllConvertTests()`
   for the common conversion/target-not-found/bad-destination cases, and add an exposer under
   `tests/Convert/Exposers/` if private/protected internals need testing.

### Adding or changing an option

1. Decide whether it is global, destination-specific, or converter-specific.
2. Add it in the appropriate `StandardOptions/*.php` class or in the converter's
   `getUniqueOptions()` using `OptionFactory`.
3. Add it to `getUnsupportedDefaultOptions()` for each converter that cannot honor it.
4. Check interactions with JPEG/PNG sub-options and converter-prefixed options.
5. Cover validation and behavior with tests.

### Error handling and logging

- Throw specific exceptions from the hierarchy rooted at
  `ImageConvert\Exceptions\ImageConvertException`.
- Use `ConverterNotOperationalException` / `SystemRequirementsNotMetException` when a
  converter cannot run on the system, `ConversionSkippedException` for intentional skips,
  and filesystem/input exceptions for bad paths or unsupported source types.
- Use `log()` / `logLn()` (optionally with `'bold'` or `'italic'`) rather than `echo` in
  library code. Respect the supplied logger.
- On failure, do not leave a destination file behind. The base class already checks that the
  destination exists and is non-empty after conversion.

### Coding style

- Follow PSR-2 (`phpcs-ruleset.xml`) and PSR-4 autoloading. Line ending style is left to Git.
- Match surrounding code: old-style PHP, explicit docblocks, exceptions with short/detailed
  messages, and minimal abstraction.
- `composer.json` still declares PHP 5.6 support. A few PHP 7 constructs already exist
  (typed parameters, `Throwable`), but do not expand that divergence casually: keep new
  `src/` code in the same conservative dialect and avoid PHP 7+/8-only syntax unless the
  project requirement is deliberately being raised.
- Keep `ImageConvert\` namespacing consistent. A common porting mistake is leaving
  `WebPConvert\` imports or class names behind.
- Do not commit generated conversion outputs. Converter tests write generated files to
  `sys_get_temp_dir()` via `ConverterTestHelper::getTempDestination()`, so they no longer
  overwrite tracked fixtures in `tests/images/`. Root-level `test.png.jpg`, `test.png.webp`,
  etc. are historical artifacts; leave them alone.

## Testing notes

- Unit tests use PHPUnit 9.6 and `phpunit.xml.dist`; bootstrap is `vendor/autoload.php`.
- Many converter tests are integration tests. They require the relevant PHP extension or
  binary (`gd`, `imagick`, `vips`, ImageMagick, GraphicsMagick, FFmpeg, cwebp) or cloud
  credentials. In a minimal environment, converter tests will report not-operational
  notices or errors; that is not necessarily caused by your change.
- Cloud tests use legacy `WEBPCONVERT_*` environment variables:
  `WEBPCONVERT_WPC_API_URL`, `WEBPCONVERT_WPC_API_KEY`,
  `WEBPCONVERT_WPC_API_URL_API0`, and `WEBPCONVERT_EWWW_API_KEY`.
- Library runtime configuration uses `IMAGECONVERT_*` constants/env vars:
  `IMAGECONVERT_CWEBP_PATH`, `IMAGECONVERT_FFMPEG_PATH`, `IMAGECONVERT_IMAGEMAGICK_PATH`,
  `IMAGECONVERT_GRAPHICSMAGICK_PATH`, `IMAGECONVERT_WPC_API_URL`,
  `IMAGECONVERT_WPC_API_KEY`, and `IMAGECONVERT_EWWW_API_KEY`.
- `tests/CompatibleTestCase.php` contains helpers for PHPUnit-version compatibility
  (`assertMatchesRegularExpression2`, etc.). Use them when touching inherited tests.
- Exposers (`tests/BaseExposer.php`) use bound closures to call private methods. Prefer
  adding an exposer method over widening production visibility.

## Known rough edges

These are current characteristics, not necessarily things to fix in unrelated changes:

- The library is explicitly a work in progress and is not yet production-ready.
- Multi-format support is partial; only some converters handle non-WebP destinations.
- `QuickCheck::check()` and converter capability checks can drift. It currently has
  hard-coded format skips for `cwebp`, `ewww`, and `ffmpeg`; verify routing changes against
  both it and each converter's `checkConvertability()`.
- Inherited WebP naming and documentation links remain throughout the codebase.
- `Ewww` and `Wpc` still reference `CURLOPT_BINARYTRANSFER`, which is deprecated on recent
  PHP 8 versions.
- Some inherited tests contain empty test bodies, commented-out assertions, and
  environment-dependent paths. Improve them when touching that area rather than adding more
  of the same.
