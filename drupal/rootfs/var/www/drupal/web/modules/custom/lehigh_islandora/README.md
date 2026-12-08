# Lehigh Islandora

## Collection browsing interfaces

The Pfaffs browser is available at `/pfaffs`. It uses the shared source-browser controller, builder, repository, and template in this module. Collections with the **Journal Browser** display hint appear in its source selector; the current implementation does not restrict that selector to a Pfaffs-specific group.

A future interface for a different set of collections, such as a particular journal, can use its own route and reuse or adapt these browser components. To keep the interfaces' collection choices separate, add an explicit way to assign collections to an interface and apply that grouping when resolving the default source, validating requested sources, building the selector, and finding subject matches across collections. Give each interface its own generated links and test access and navigation for both interfaces. No such grouping is configured yet.

Issue lists, ordered page/entry IDs, page labels, and subject-index letters are stored in
`lehigh_source_browser_cache`, created by `lehigh_islandora_update_100104`.
Deploy and seed the shared metadata before testing the browser:

```sh
drush updb -y
drush cr
drush source-browser:cache-warm --rebuild
```

Omit the source argument to process every published collection with the
**Journal Browser** display hint, or pass a collection node ID:

```sh
drush source-browser:cache-warm 123 --rebuild
drush source-browser:cache-warm 123
drush source-browser:cache-clear 123
drush source-browser:cache-clear
```

`cache-warm` reuses valid rows unless `--rebuild` is supplied. It seeds the
issue list, all issue item-ID lists and page labels, and every index letter. It prints issue,
subject and reference counts, serialized size, and elapsed seconds per source.
It does not load files, create thumbnails, or build viewers. Run it again after
large imports to move rebuild work out of reader requests. `cache-clear` also
invalidates rendered browser responses; prefer it to truncating the table.
`drush cr` alone leaves the shared rows intact.

Adding/deleting nodes or changing browser fields (title, status, membership,
model, weight, part detail, dates, display hints, subjects) clears affected
sources and issues. Unrelated ingest saves preserve their rows. Curated index
edits clear both the old and new source; term renames, publication changes and
deletions clear all sources. Generation markers in the same table prevent a
concurrent rebuild from making pre-edit data valid again. Old-format cache
rows rebuild automatically.

The Pages tab renders 25 page rows, thumbnails and download lists at a time,
with links to the next/previous batch. The full page selector uses cached
labels, so any page is still reachable. Crossing a batch boundary refreshes
that batch; image navigation within it keeps the viewer mounted. The HTML
Index, About and Transcription tabs load only the selected page entity rather
than the complete volume. The JSON endpoint retains its full item list.

After an issue opens, JavaScript GETs the existing Index, Transcription and
About links in the background, one at a time. Clicking a fetched tab reuses
its HTML for up to 30 seconds. Changing source, issue, page or search clears
those responses and cancels obsolete requests. Failed background requests
fall back to normal navigation, and links still work without JavaScript.
These GETs warm Drupal's response cache. The existing canonical disk-cache
subscriber excludes authenticated requests and `/pfaffs`; it is not used here.
Public browser routes also bypass Internal Page Cache because it ignores the
campus context and embargo max-age. Dynamic Page Cache retains the full
access contexts and expiry for anonymous and signed-in responses.

Pages, thumbnails, downloads, embargoes, transcriptions and viewers retain
per-request access checks. The Pages tab still queries the manifest View for
canvas mapping, so actual Gunn latency must be measured on staging after
warming the metadata rows.

Subjects with the same normalized label merge into one book-style entry with
`[volume] page, page; [volume] …` references. Distinct page nodes retain their
links even when their printed numbers match; curated ranges take precedence
on the same page. The Transcription tab shows curated transcriptions only
(media use 20). TXT attachments display escaped text with preserved line
breaks; PDF attachments reuse the site's `pdfjs` media view mode and include a
download link. Neither format
includes the Mirador image viewer. OCR remains indexed for search.

A transcription tab with an unavailable-file message means the managed file
record exists but its contents could not be read. Restore the private files
or rerun the idempotent Gunn import on that environment (from the Drupal
project directory):

```sh
drush source-browser:import-transcriptions 21 scripts/migration/source-browser/gunn.csv --apply
drush cr
```

The importer recreates missing managed TXT files from its download cache or
the validated original Gunn URLs. Metadata cache warming cannot restore file
contents. Unavailable TXT responses are uncacheable so a filesystem repair
can become visible without a node edit.

Local cache/index regressions run without connecting to a deployed site:

```sh
vendor/bin/phpunit --bootstrap web/core/tests/bootstrap.php \
  web/modules/custom/lehigh_islandora/tests/src/Unit/SourceBrowserCacheTest.php \
  web/modules/custom/lehigh_islandora/tests/src/Unit/SourceBrowserTranscriptionTest.php
node --test web/modules/custom/lehigh_islandora/tests/Browser/tabs.test.cjs
```

For source-browser data preparation and imports, see [the migration README](../../../../scripts/migration/source-browser/README.md).

## Collection links and existing article zoom links

Pfaffs node redirects are off by default. Enable or disable them with:

```sh
drush config:set lehigh_islandora.journal_browser redirect_nodes 1 -y
drush config:set lehigh_islandora.journal_browser redirect_nodes 0 -y
```

Export the enabled value or use a settings.php configuration override to keep it
enabled across configuration imports.

Existing collection browse redirects remain active; `/pfaffs` remains directly accessible.

Once enabled, canonical node GET requests for collections with the **Journal Browser** display
hint, and their issue/page descendants, redirect to `/pfaffs` with the source,
issue and page selected. Other collections retain the existing browse redirect.
Non-GET and `_format` requests retain their original behavior.

Legacy CONTENTdm redirects retain `pageNumber` and `#cdmzoom:ZOOM/X/Y`.
Browsers preserve the incoming fragment across the node redirect. The browser
maps one-based `pageNumber` or `#page/N` positions to the manifest canvas and
page node, then reuses the theme's zoom conversion once that canvas and its
OpenSeadragon image are ready. Invalid positions or zooms leave normal navigation
available.

Run local regressions with `node --test web/modules/custom/lehigh_islandora/tests/Browser/*.test.cjs`.
Before deployment, compare actual shared newspaper links against the old viewer
on staging, including direct entry, reload, history navigation, anonymous and
signed-in access, and desktop/mobile viewports.
