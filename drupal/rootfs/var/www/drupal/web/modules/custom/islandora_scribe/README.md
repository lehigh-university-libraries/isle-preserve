# Islandora Scribe

A Drupal 10.3/11 module connecting hOCR derivatives to Scribe's full-page
editor and signed publication events. Enable `islandora_scribe` alongside
Islandora and `islandora_hocr`. The module installs the
`generate_hocr_from_an_image_scribe` action; the Tesseract action remains
available.

## Protected runtime settings

Set these values in deployment-owned `settings.php`, using a secret manager
or mounted files. They are deliberately absent from configuration sync:

```php
$settings['islandora_scribe'] = [
  'base_url' => 'https://scribe.example', // HTTPS origin, no path/query.
  'workspace_id' => 42, // PHP integer.
  'webhook_secret' => file_get_contents('/run/secrets/SCRIBE_WEBHOOK_SECRET'),
  'correlation_secret' => file_get_contents('/run/secrets/SCRIBE_CORRELATION_SECRET'),
  // A protected workspace key with items:read and annotations:read.
  'api_key' => trim(file_get_contents('/run/secrets/SCRIBE_READ_API_KEY')),
];
```

Provision independent random 32–1024 byte secrets before registering the
webhook or starting ingestion. Do not append a newline to the secret files.
The correlation secret is shared only with the Scyllaridae service; the
webhook secret is shared only with Scribe's webhook subscription.

Create a protected API key for Drupal in the configured Scribe
workspace, granting `items:read` and `annotations:read`. Drupal sends it server-side as
`X-Scribe-API-Key` with `X-Scribe-Workspace-ID` when exporting published hOCR.
Keep this key in protected settings or a mounted secret; it never goes into
configuration sync or editor links. Drupal does not require JWT issuance or
renewal to authenticate to Scribe.

Use a **write** key for Scyllaridae ingestion, granting `items:create`,
`items:read`, `items:write`, `transcription:read`, and `annotations:read`. Keep webhook
subscription administration in a separate workspace-admin identity.

Every editor needs an Islandora account with update access to the derivative
media, and separate Scribe workspace membership through Google OAuth.
The **Edit transcription** link contains only workspace/item/image IDs.

## ISLE and Scyllaridae deployment

Build the updated `buildkit/images/scyllaridae-scribe` image. The previous
hOCR-only service does **not** support this module's correlation contract.
Configure the service with:

```dotenv
SCRIBE_API_URL=https://scribe.example
SCRIBE_WORKSPACE_ID=42
SCRIBE_API_TOKEN=<write-api-key-from-secret-manager>
ISLANDORA_SCRIBE_CORRELATION_URL=https://repository.example/islandora-scribe/correlation
ISLANDORA_SCRIBE_CORRELATION_SECRET=<separate-secret-from-secret-manager>
```

The service uses its write API key through `SCRIBE_API_TOKEN`. Its optional
`SCRIBE_API_JWT_FILE` authentication mode remains available if operators choose
an external JWT issuer, but it is not required for this API-key setup.
Never place either credential in Drupal action arguments.

Scyllaridae's command configuration must pass `%source-mime-ext` then `%args`.
The Drupal action supplies a persisted operation ID and source media UUID.
The command reuses that operation as `StartUploadBatch.batchId`, supplies
`externalReferenceId`, and signs a callback carrying the returned item/image
IDs before returning hOCR. Retries must preserve the command arguments and
source bytes. A changed source file is rejected when an existing mapping is
reprocessed; investigate the replacement rather than creating another item.

Deploy the updated single-image worker before updating the Drupal module, then
run database updates through `islandora_scribe_update_10007`. Existing items
retain their mapping. A changed context reprocesses the same Scribe image with
a saved revision fence; the current context is a no-op. An older worker rejects
the reprocessing command rather than creating a duplicate item.

Alpaca already supports the following route in
`isle-preserve/conf/alpaca/alpaca.properties.tmpl`:

```properties
derivative.scribe.enabled=true
derivative.scribe.in.stream=queue:islandora-scribe-hocr
derivative.scribe.service.url=<internal Scyllaridae service URL>
```

Set `ALPACA_DERIVATIVE_SCRIBE_URL` to that internal URL. Keep the existing
Tesseract route. Add the callback URL and correlation secret to the service's
Compose environment or Kubernetes Secret references in
`isle-preserve/ci/k8s/scribe.yaml`, and its write API key. Roll out a
newly built immutable image digest; the existing pinned image lacks this
contract. The service's JWKS verification must trust Islandora's queue JWTs.

All Scribe actions target the node's existing hOCR media-use term,
`https://discoverygarden.ca/use#hocr`, using Original File media as the source.
They update that single derivative media, including an existing Tesseract hOCR.
The default upload destination is
`private://derivatives/hocr/[node:nid]/[node:nid]-scribe.hocr`; ensure the file
field allows `.hocr`. Replacement bytes are staged before the media reference
changes, so a failed write leaves the current transcription intact.

If a site already has an action named `generate_hocr_from_an_image_scribe`,
rename/remove the old action before module installation, or import the module's
action YAML after enabling. In configuration sync, change its plugin to
`generate_scribe_hocr_derivative`, its module dependency to `islandora_scribe`,
and its derivative term URI to `https://discoverygarden.ca/use#hocr`. Use the site's normal
config import; never export runtime secrets.

Register `https://repository.example/islandora-scribe/webhook` with
`WebhookService.CreateWebhook` using the separately provisioned workspace
administrator and webhook secret. Expose both POST endpoints directly over
HTTPS without redirects. Configure Drupal's trusted reverse proxies correctly
so `Request::isSecure()` sees HTTPS. The initial derivative PUT endpoint uses
Islandora's existing node-update plus create-media access check and JWT auth.
Apply ingress body limits of 64 KiB for the two signed JSON endpoints, and the
normal derivative upload limit for the PUT endpoint.

Webhooks attempt the import immediately; run Drupal cron or a supervised
`drush queue:run islandora_scribe_publication` worker. The publication queue
must use Drupal's reliable **database queue on the same database connection**;
the module rejects other backends because acceptance and enqueue must commit
atomically. Publication workers also lock the mapping row in the database, so
an expired Drupal lock lease cannot let an older revision replace a newer one. Queue items contain only event IDs. Failed exports/storage writes
remain queued. The lock lease is 180 seconds and export timeout is 100 seconds;
file storage must complete within the remaining lease. Event records are kept
for durable deduplication; plan database capacity for publication volume.

## Select processing contexts

The bundled image and paged-content transcription actions use context `0`,
which asks Scribe to classify each page and select its context. Catalog genre,
model, resource type and language are included when available. Configure the
Gemini workspace credential and Scribe's transcription providers first.

An action may still specify a positive context ID when an operator wants an
explicit context. Repeating an action whose current context matches is a no-op;
otherwise the existing Scribe item is reprocessed and its hOCR derivative is
updated. Run `drush updatedb` to replace the bundled model-specific actions.

For a direct service request, append the context ID to `X-Islandora-Args`:

```sh
-H "X-Islandora-Args: $OPERATION_ID $SOURCE_UUID 55"
```

The context must match the pending Drupal operation. Omitting it selects `0`.
On an existing module installation, run `drush updatedb` before using the new
context field, then rebuild Drupal's cache and deploy the updated service image.

## Recovery and health

Drupal's status report validates runtime configuration. It does not certify
remote connectivity, token scopes or editor membership.

Process one image, inspect `islandora_scribe_mapping`, verify the editor link,
then edit and publish. Confirm the mapping's `last_revision` advances and the
correct derivative points to a new managed file. Replay the same signed event
with a fresh timestamp, deliver an older revision, and simulate a storage
failure followed by retry before bulk ingestion.

The exact-revision export can return `aborted` if Scribe has already advanced
its canonical draft. The module never substitutes the current revision. Such
an event remains queued until its exact export succeeds or a later publication
advances the mapping, after which it is safely skipped. Draft saves alone do
not update Drupal. Signed transcription completion and publication events are
applied immediately when received; failures remain in the durable queue and
the webhook returns an error so Scribe can retry delivery.

To pull a node without waiting for an event or cron, run
`drush islandora-scribe:pull 453354 --uid=1` with the Drupal node ID and an active Drupal user allowed to create file media. This imports the
current canonical revision, including unpublished edits. By default, previously
imported nodes are skipped without checking Scribe. Add `--refresh` to check them
and import newer revisions; matching revisions do not rewrite the file. The command can recover
an incomplete or missing mapping by finding exactly one single-image Scribe item
with the source media UUID. If that item has multiple images, pass `--image=SCRIBE_IMAGE_ID`.
When the node is paged content, the command finds its child pages and imports
the pages with Scribe mappings or transcriptions in the parent Scribe item.
It reports individual page failures and continues with the other pages.
Omit the node ID to find mapped nodes and nodes whose source media UUID appears
in Scribe: `drush islandora-scribe:pull --uid=1`. The batch continues after a
node fails and reports an error status if any pull failed. It requires `items:read` and `annotations:read` on
the configured workspace key. Resolve ambiguous matches before importing.
Editors with update access can also use **Pull transcription from Scribe** for
already mapped pages.

Published updates stage a new managed `.hocr` file, save the media reference,
and advance the mapping in a database transaction. Old managed files remain
available for repository retention policy. A storage failure can leave an
unreferenced staged binary; retries reuse its deterministic destination.
Errors log only the operation ID; credentials and remote error bodies are
never logged. The module-owned tables are removed on uninstall; keep a backup
if reinstalling to preserve existing associations.

## Tests

Use a Drupal site's existing PHPUnit installation with SQLite enabled:

```sh
DRUPAL_ROOT=/path/to/drupal/web /path/to/drupal/vendor/bin/phpunit -c phpunit.xml.dist
```

Kernel tests exercise bounded signatures, resource checks, transactional
acceptance, replay, revision ordering, replacement and storage retry.

For installations configured with the former `token_provider` setting, replace
that entry with the protected read-only `api_key` setting above and rebuild
Drupal's cache. No database schema change is needed for this authentication change.

## Preserve Docker Compose secrets

Create these files on the Compose host, outside Git:

- `secrets/SCRIBE_READ_API_KEY`: a workspace key with `items:read` and `annotations:read`.
- `secrets/SCRIBE_WEBHOOK_SECRET`: the signing secret registered with Scribe.
- `secrets/SCRIBE_CORRELATION_SECRET`: the same correlation signing secret used by Scyllaridae.

Compose mounts them into Drupal and Drupal cron as `/run/secrets/SCRIBE_READ_API_KEY`,
`/run/secrets/SCRIBE_WEBHOOK_SECRET`, and `/run/secrets/SCRIBE_CORRELATION_SECRET`. Set
`SCRIBE_API_URL` and `SCRIBE_WORKSPACE_ID` in the deployment environment. The
site's scaffolded settings read these files into protected runtime settings.
Do not append newlines to either signing secret. Recreate Drupal and Drupal cron
containers when adding the mounts; rebuild Drupal's cache after configuration.

## Paged content and explicit PDF attachment

Drupal retains its existing **read-only** `SCRIBE_READ_API_KEY` with
`annotations:read`. Book imports, reprocessing, and PDF preparation run
in the Scyllaridae microservice, not in a Drupal cron worker.

Build and deploy `scyllaridae-scribe-book` from the BuildKit repository, then
apply `ci/k8s/scribe-book.yaml` and the `/scribe-book` ingress route. Its Scribe
key needs `items:create`, `items:write`, `items:read`, `transcription:read`,
and `annotations:read`; keep it in the microservice's Kubernetes secret.
Use the existing Scyllaridae JWT/JWKS authentication and correlation secret.
The service validates node URLs against its configured Islandora origin.

Run database updates through `islandora_scribe_update_10008` and rebuild
Drupal's cache. The update retires the former Drupal book queue. Both actions
now emit node events to `islandora-scribe-book`, following mergepdf. Alpaca
routes these to `ALPACA_DERIVATIVE_SCRIBE_BOOK_URL`. The event carries the
canonical node URL, operation ID and context, never Scribe credentials.

Both actions require paged content. The transcription action uses context 0
for automatic per-page selection; a positive context ID selects that context
for every page.

The transcription command fetches the public book manifest anonymously and
imports it with `ignoreExistingOcr`. It reuses the active Scribe item when the
painting and membership signature is unchanged. Reprocessing uses revisions
saved by the signed correlation callback before any processing request, so a
broker retry cannot transcribe a newer revision again. A changed painting or
membership signature is rejected for review. Drupal verifies every Canvas
belongs to a Service File on a page of this book before committing mappings.
A superseded operation cannot replace newer mappings.

Permanent errors such as a private manifest, invalid context or Canvas
mismatch are acknowledged and logged without broker retries. Transport, rate
limit and server failures return an error and use Alpaca's bounded redelivery
policy (the deployment sets one redelivery). Signed completion and publication
events still use Drupal's durable `islandora_scribe_publication` queue. The
microservice reconciles completions that raced ahead of correlation.

**Attach searchable PDF from Scribe** emits an explicit PDF request through
the same node-event queue. The PDF command obtains the complete revision
vector, prepares and downloads the export, then uploads it with
`SCYLLARIDAE_AUTH` to the book's document/Original File endpoint, following
mergepdf. The destination is `private://derivatives/YYYY/MM/pc/NID.pdf`.
A revision conflict or invalid export leaves the existing PDF untouched.
PDFs are never attached automatically.

## Searchable PDFs from uploaded documents

The **Generate searchable PDF using Scribe** node action preserves an existing
PDF Original File as a Preservation Master when one does not already exist.
The source remains an Original File while processing; after successful delivery
it becomes preservation-only and the new PDF becomes the Original File. It
uses an existing PDF Preservation Master when available. Scribe processes
the rendered pages as one ordered item using automatic context selection;
mergepdf assembles their hOCR and images into a new Original File. The
Preserve deployment then creates the optional cover-page Service File and
extracts text for search. Newly uploaded PDFs enter the same workflow.

Deploy the BuildKit `scyllaridae-scribe-pdf` image and mergepdf's assembly
image, configure the existing Scribe Kubernetes secret and apply the Preserve
`ci/k8s/scribe-pdf.yaml` resources. Import the Preserve configuration, run
database updates through `islandora_scribe_update_10009`, rebuild Drupal's
cache, and restart Alpaca with the `islandora-scribe-pdf` queue configured.
The Scribe key needs `items:create`, `items:write`, `items:read`,
`transcription:read`, and `annotations:read`. The private assembly endpoint
does not require a separate credential.

The current upload API limits a PDF to 1,000 pages and 2 GiB of rendered
images. The service retains its source and rendered pages on temporary disk
while the request runs. A retry resumes the existing Scribe batch; if the
source has changed, it fails safely rather than replacing an existing item.
An already-running PDF request can be superseded by a later action, and its
late result will not overwrite the newer Original File.
