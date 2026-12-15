---
authors: Joe Corall
state: draft
---

# RFD 0000 — Making handwritten and printed collections searchable with Scribe

**Required approvers** — Special Collections and Library Technology

## Decision requested

Should The Preserve use Scribe by default for eligible images and paged
content, as it does for eligible PDF uploads? We propose starting with
collections approved for external processing and comparing the results with
our existing derivatives before expanding automatic ingest.

The integration described below is implemented. This proposal concerns where
to enable it by default, how to evaluate it, and when to require human review.

## What researchers can try

We have begun sending batches of handwritten images from The Preserve to
Scribe. Two examples show what changes for readers.

### Find a phrase in a handwritten letter

In a test with a [1927 letter from the I Remain collection](https://preserve.lehigh.edu/digital-special-collections/i-remain/letter-1927-november-19-hampstead-sir-michael-stellar/thos-j?search_api_fulltext=%22Will%2Byou%2Bforgive%22),
searching The Preserve for **“Will you forgive”** returned the letter and
led the reader to the phrase in the document. A reader who remembered those
words could find the letter without knowing its title or author.

We also used Scribe's hOCR to generate a [searchable PDF of the letter](https://preserve.lehigh.edu/_flysystem/fedora/2023-11/digitalcollectionsi-remain_542.pdf).
Open the PDF and search for the same phrase. The handwriting remains visible
while the text layer lets readers find and select words in the scan.

### Search a handwritten thesis from 1890

We processed [Discussion of Efficiency of 6-Inch Eureka Turbine in Hydraulic Laboratory, Lehigh University](https://preserve.lehigh.edu/lehigh-scholarship/graduate-publications-theses-dissertations/theses-dissertations/discussion-0)
as a proof of concept for adding OCR to a handwritten thesis already stored
as a PDF. This was also the test that exposed the page 39 failure described
below.

These examples demonstrate discovery and text selection. OCR errors can
still hide a name or change its spelling. A searchable text layer alone
does not establish correct reading order or PDF accessibility conformance.

## Why make the decision per page?

The original proposal used Resource Type to decide whether to send a whole
item for handwritten text recognition (HTR). Consider a bound volume with a
printed title page, handwritten letters and a printed form completed by hand.
One catalog value cannot describe all three pages. Asking catalogers to add a
“Perform HTR” flag would leave them with the same problem.

Keep Resource Type, genre and language descriptive. Use them as evidence for
routing, alongside what Scribe sees on each page. A prediction never changes
the catalog record. Staff can override the choice in Scribe.

## What staff can do today

| Source in The Preserve | Drupal action | Result |
| --- | --- | --- |
| Single image | Image - Generate hOCR (scribe/complex) | Scribe reads the Service File. Drupal attaches hOCR to the image node. |
| Paged content | Paged Content - add hOCR for all children using Scribe | One Scribe item represents the book. Each IIIF canvas maps back to a child page in manifest order. |
| Scanned PDF | Digital Document - Add OCR to PDF (scribe/complex) | Scribe processes the pages of one document. The Preserve receives one searchable PDF. |

These actions let staff choose the task without choosing a model. The current
[image](../../drupal/rootfs/var/www/drupal/config/sync/context.context.image_original_file.yml)
and [page](../../drupal/rootfs/var/www/drupal/config/sync/context.context.pages.yml)
ingest rules still use the existing OCR paths. Running a Scribe action on a
book does not change those rules. The book integration currently needs a
publicly readable IIIF manifest.

## How Scribe chooses a context

A context specifies how to locate text and which recognizer and instructions
to use. With automatic selection (context ID zero), Gemini Flash-Lite
classifies the page's material, layout and language. Drupal supplies available
catalog language, genre identifiers such as Getty AAT URIs, Islandora model
and Resource Type. Catalog language takes precedence over a language guess.

```mermaid
flowchart TD
    A[One page] --> B{Explicit context?}
    B -->|Yes| F[Use selected context]
    B -->|No| C[Classify material, layout and language]
    C --> D{Workspace rule matches page and catalog data?}
    D -->|Yes| F
    D -->|No| E[Use built-in routing or workspace default]
    E --> F
    F --> G[Recognize text and record its position]
    G --> H[IIIF AnnotationPage in Scribe]
    H --> I[Review and publish corrections]
    H --> J[Export hOCR for discovery or PDF assembly]
```

When no workspace rule matches, the current choices are:

| Page evidence | Recognition path |
| --- | --- |
| Printed, including multi-column print | Tesseract with the applicable language pack |
| Handwritten in the Latin language | LightOnOCR |
| Other handwriting | Gemini Pro |
| Mixed, typewritten, no text or uncertain | Workspace default, currently Letters + GLM-OCR in The Preserve |

“Latin” here means language code `lat`. An English letter written in the
Latin alphabet follows the other-handwriting path. “Letters” in a context
name does not mean the classifier identified the document as a letter.

Scribe pins the selected context before transcription so retries reuse the
decision. The IIIF AnnotationPage is the editable record. Scribe treats the
classifier's output as input to transcription and records the model, prompt
and decision in the page's provenance. The hOCR export carries that evidence
using TPME element names. See [Scribe's context documentation](https://github.com/lehigh-university-libraries/scribe/blob/main/docs/concepts/contexts.md#page-classification-and-automatic-context-selection).

## Why split an existing PDF?

Splitting lets a reviewer inspect or retry one page, and gives each word a
position on a particular scan. It also lets a printed page and a handwritten
page in the same PDF use different recognizers. The PDF stays a single
repository object. Drupal does not need a child node for each page.

1. On eligible Digital Document ingest, or when staff run the action on an
   older ETD, The Preserve retains the uploaded PDF as the Preservation Master.
   The current Original File stays available while processing runs. If the
   master is a Word document, its converted PDF supplies the pages.
2. The [PDF processor](../../ci/k8s/scribe-pdf.yaml) renders pages at 300 DPI
   and uploads them in order. Scribe produces hOCR, which pairs recognized
   words with their locations on each page.
3. [mergepdf](https://github.com/lehigh-university-libraries/mergepdf) takes
   the ordered JPEG and hOCR pairs and places invisible, selectable text over
   the scans. The rebuilt PDF does not preserve source bookmarks, links or
   form fields. The preservation copy remains available for those features.
4. Drupal saves the searchable PDF as the Original File. If a cover page is
   enabled, Drupal creates the Service File from that result. Text extraction
   uses the covered PDF when present and the searchable Original otherwise.

The current PDF path accepts up to 1,000 pages, a 1 GiB input PDF and 2 GiB
of rendered images, with a separate 2 GiB assembly archive limit. Larger
volumes need a batching plan before a collection-wide run.

## Corrections, discovery and recovery

For images and books, staff review the page against the scan in Scribe and
publish corrections. Drupal uses signed notifications and revision checks to
update the mapped hOCR. Replaying an older notification cannot overwrite a
newer correction. Repeating an unchanged single-image request with the same
context is a no-op. A changed context can reprocess the existing image.
Changed book membership or canvas sources require review.

The [discovery processor](../../drupal/rootfs/var/www/drupal/web/modules/custom/lehigh_islandora/src/Plugin/search_api/processor/OcrText.php)
combines transcription text with hOCR from the object and eligible child
pages. Legacy OCR remains a fallback. A hit on a child page can therefore
lead to the parent book. Updating hOCR schedules reindexing and can separately
queue a new aggregate PDF. Discovery does not wait for PDF assembly.
The book PDF follows IIIF manifest order and uses Tesseract for pages without
linked hOCR.

The 1890 thesis illustrates why the review queue matters. On page 39 of
[the thesis](https://preserve.lehigh.edu/node/452010), the classifier
reported mixed material, simple layout and English. GLM-OCR returned a
different number of lines than the segmenter expected. The original job
failed even though the rest of the document had completed.

Scribe now keeps GLM text with unique, known line IDs. Missing or ambiguous
IDs leave the corresponding lines unchanged. If a page still fails, the PDF
processor can include its image without searchable text. A document where
every page fails is withheld. For a partial result, review the failed page,
reprocess it in Scribe, and rerun the PDF action to pick up the replacement
job. A successfully assembled PDF alone does not establish complete OCR.

See the [Drupal integration guide](../../drupal/rootfs/var/www/drupal/web/modules/custom/islandora_scribe/README.md)
for publication, recovery commands and revision handling.

## Proposed evaluation before expanding automatic ingest

**Special Collections** would select representative pages and independently
check the reference labels and transcriptions. Include newspapers, typescripts,
handwritten letters, Latin manuscripts, mixed forms, marginalia, blank pages
and pages with illustrations. Include difficult scans and sample by collection.
Keep entire volumes out of the tuning set for the final evaluation.

**Library Technology** would run the same pages through the existing workflow,
automatic routing and a staff-selected context. Use the
[HTR classification harness](https://github.com/lehigh-university-libraries/htr/tree/main/fixtures/classification)
to compare material, layout and language predictions with reviewed labels.
The example predictions are provisional. They cannot establish accuracy.

| Question | What to measure |
| --- | --- |
| Did the right pages reach the right recognizer? | Report routing accuracy and fallback rate by material and language. Inspect every page with text classified as blank. |
| Can researchers find the content? | Compare character and word error rates against human transcriptions. Search for known names and dates and verify the correct parent item and page. |
| Can staff trust the derivative? | Check page count and order, selection alignment, missing text, failed lines and image-only pages. Publish a correction and verify it in discovery and the regenerated PDF. |
| What does it cost? | Record classification and recognition costs, processing time, retries and staff review time per page, broken down by collection. |

Even pages routed to local Tesseract are sent to Gemini for automatic
classification. Before enabling a collection, confirm that its access and
rights conditions permit this transfer. Keep the existing local workflow
for material that cannot be sent externally.

## Questions for review

- Which collections can participate, and which must remain local?
- What error rates and review workload are acceptable for discovery text?
  Should mixed pages receive additional review even when recognition succeeds?
- Should a partially searchable PDF be published immediately or held until
  staff have checked the missing pages? Who follows up on failed pages?
- What cost per page and improvement over the existing workflow would justify
  enabling Scribe automatically for images and paged content?
