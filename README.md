# ThumbnailFallback for FreshRSS

Fill empty article thumbnails without replacing existing ones. This user
extension looks for an article photo first and uses the website logo only as a
last resort.

## Requirements

- FreshRSS 1.31 or newer.
- PHP 8.4 or newer, including DOM and cURL.
- MySQL/MariaDB for automatic history backfill. Other FreshRSS databases can
  use thumbnail enrichment for incoming or updated entries, but history
  backfill is skipped.

Tested with FreshRSS 1.31, PHP 8.5 and MySQL/MariaDB.

## Installation

From your FreshRSS **extensions directory**, run:

```sh
git clone https://github.com/dankez/FreshRSS-ThumbnailFallback.git xExtension-ThumbnailFallback
```

Alternatively, download the installation ZIP from
[Releases](https://github.com/dankez/FreshRSS-ThumbnailFallback/releases).
Extract its `xExtension-ThumbnailFallback` directory into your FreshRSS
extensions directory.

In FreshRSS, open **Settings → Extensions**, enable **ThumbnailFallback**, and
open its configuration. Make sure your FreshRSS display preferences allow
article thumbnails, for example square thumbnails.

## Sources and settings

Every setting is enabled by default and can be switched off independently.
Missing thumbnails use the enabled sources in this order:

| Setting | What it does |
| --- | --- |
| Article content | Finds a suitable image already present in the entry's HTML, including lazy-loaded images and `srcset`. |
| Page metadata | Checks the original article page for `og:image` or `twitter:image`. |
| Article page images | Selects the first suitable image in the article's main content. |
| Website logo | Looks for an image identified as a logo by its URL or HTML attributes. Previously discovered logos are cached per website origin. |
| History backfill | Gradually processes older entries with missing thumbnails during FreshRSS user maintenance. |

Existing thumbnails, including those FreshRSS detects in entry content, are
always retained. Turning a source off affects future lookups; it does not remove
previously stored images. Saving changed settings restarts the history cursor so
missing thumbnails can be reconsidered with the new source selection.

Tiny images and obvious avatars, tracking pixels, placeholders and advertising
images are excluded from photo selection. Logos are considered only after the
enabled photo sources fail. Some pages contain neither a usable photo nor a logo;
those entries remain without a thumbnail.

## How it runs

Enrichment runs when entries are inserted or updated, not when a reader opens
the article list. History backfill examines at most 100 entries per maintenance
batch. It is intentionally gradual and respects the same request limits.

- At most 3 article-page requests per process and per 60-second shared budget.
- At least 30 seconds between requests to the same host, including across budget resets.
- A 4-second request timeout, one redirect and a 2 MiB HTML response limit.
- Seven-day caching of successful page lookups, including pages without a suitable image.
- Failed requests are retried after a five-minute cooldown, rather than marked complete.
  FreshRSS's HTTP client also enforces its own `Retry-After` handling for rate limits.
- Separate seven-day website-logo caching.
- Maintenance gradually removes cache files older than seven days, examining up to
  100 directory entries per pass. Settings, locks and backup files are not removed.
- TLS verification and FreshRSS's protected HTTP client remain enabled.

When an image offers responsive variants, the extension prefers the smallest
variant at least 160 pixels wide (suitable for an 80-pixel thumbnail at 2x density).
If all variants are smaller, it uses the largest available variant.
Existing thumbnails are not resized or replaced.

The extension stores image URLs, not image files. Readers' browsers load images
from the source websites. Existing broken or expired thumbnails are not repaired.
For example, an expired Facebook image is still an existing thumbnail.

## Updates and removal

To update a Git installation, run `git pull --ff-only` in the extension directory.
For ZIP installations, replace the extension directory with the new release.
User settings and caches are kept separately by FreshRSS.

Disable the extension in FreshRSS to stop further enrichment and history
backfill. Already stored thumbnail attributes remain on their entries.

## Regression checks

With the extension installed, run this from its directory, substituting an
existing FreshRSS username:

```sh
php tests/images.php your_username
```

Standalone request, cache and responsive-image regression checks do not require
a FreshRSS installation:

```sh
php tests/runtime.php
```

The checks cover source priority and switches, logo caching, both entry hooks,
preservation of existing thumbnails and source identity, and deferred lookups.
They do not fetch external pages or write articles or user settings. Temporary
test cache files are removed afterwards. Hook execution is isolated from other
extensions in the test process.

## License

Copyright (C) 2026 dankez.

Licensed under the GNU Affero General Public License, version 3
(`AGPL-3.0-only`). See LICENSE.
