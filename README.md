# Bulk Page Ingest

Put a scanned book's page captures onto **one Omeka item, in one action** —
without meeting an upload limit.


## The problem this solves

A 600 DPI opening is ~11,334 × 7,366 px at 11–30 MB, so a 250-page ledger is
~2.75 GB in one sitting. Against that, the stock admin offers:

| Limit | Value | Effect |
|---|---|---|
| nginx `client_max_body_size` | 100M | rejects a large POST at the edge |
| nginx `fastcgi_read_timeout` | **60 s** (default, unset) | **the binding limit** |
| PHP `max_file_uploads` | **20** | a POST with more files **silently discards the rest** |

And ingest itself is not cheap: measured on a 2 GB instance, one capture costs
**~3.1 s of ImageMagick and ~750 MB peak** (three thumbnails off an 83 MP
source), so ~5–8 s all in. That is **~10 captures per web request**, and
**~25 minutes for a 250-page ledger**.

So: the bytes never go through the web server, and the ingest is never a
request.

## How it works

```
browser  ──presigned PUT──▶  S3 inbox  ──background job──▶  Omeka  ──▶  derivatives
         (no nginx, no PHP)   (transient)   (sequential)              (~12 s each)
```

1. The browser uploads each capture **straight to S3** with a presigned PUT.
   This bypasses nginx and PHP entirely, retiring the 100 MB cap, the 20-file
   cap and the 60 s ceiling at once — for every upload, not just ledgers.
2. A **background job** drains the inbox onto the item, one capture at a time.
   Omeka's job runner has no web timeout; runs of sixteen minutes and more are
   routine.
3. Omeka creates the media through core's `url` ingester, which stores the
   original and its thumbnails as it would for any upload. **Nothing downstream
   needs to know this module exists.**

Sequential by necessity: 750 MB peak against the ~1.18 GB available on the 2 GB
instance this was measured on leaves no room for a second concurrent `convert`.

## Usage

There are two ways in: the uploader UI on an item's page, and this CLI script.
Both dispatch the same job.

```bash
# on the Omeka host
cd /var/www/omeka-s/modules/BulkPageIngest/scripts

# stage captures (from anywhere with credentials)
aws s3 cp ./scans/ s3://my-omeka-ingest/item-42/ --recursive

# see exactly what would happen, in order — writes nothing
php ingest-inbox.php --item=42 --dry-run

# do it, and watch
php ingest-inbox.php --item=42

# or hand it off and walk away
php ingest-inbox.php --item=42 --background
```

| Option | Meaning |
|---|---|
| `--item=ID` | **required** — the item the captures become media of |
| `--prefix=P` | inbox key prefix. Default `item-<ID>/` |
| `--dry-run` | list captures in ingest order with sizes and a time estimate |
| `--background` | dispatch via PHP-CLI and return; default is synchronous |
| `--keep` | leave captures in the inbox (default deletes them — see below) |
| `--user=EMAIL` | identity that owns the job. Default: first global admin |

## Design notes worth knowing

**Ordering is set twice, deliberately.** `o:source` gets the scanner's
filename and `position` gets the sorted index. A IIIF manifest consumer orders
canvases by `o:source` with numeric collation; the Omeka admin orders media by
`position`. Both come from one natural sort, so the admin and the
manifest cannot disagree about what page 12 is.

**Resumability is the inbox.** A capture is deleted only after it is safely in
Omeka, so the inbox *is* the work queue: a run that dies at page 180 leaves the
outstanding 70 behind, and a re-run finishes them. A second guard covers
`--keep` — any capture whose filename already appears as an `o:source` on the
item is skipped rather than duplicated.

**One bad capture does not cost the other 249.** Failures are logged, left in
the inbox, and reported at the end; the job then exits with an error status,
meaning "finish the job", not "start over".

**It uses core's `url` ingester, not a custom one.** An earlier design proposed
downloading with the SDK and writing an ingester. Core's `Url`
ingester already downloads to a temp file, validates, stores original and
thumbnails, cleans up — and honours an explicit `o:source`, which its own
docblock describes as the way to keep a signed URL's secrets out of the
database. Presigned URLs are minted immediately before use, so the expiry
concern that made that design reject this never arises.

## Installation

1. Create the inbox bucket and IAM policy. `template.yaml` does both:

   ```bash
   aws cloudformation deploy \
     --stack-name omeka-ingest-inbox \
     --template-file template.yaml \
     --capabilities CAPABILITY_IAM \
     --parameter-overrides \
         BucketName=my-omeka-ingest \
         AdminOrigin=https://omeka.example.org
   ```

   Attach the output `IngestPolicyArn` to the IAM role your Omeka host runs as.
   If you would rather build the bucket by hand, the template is short enough to
   read as a specification: public access blocked, AES256, CORS allowing `PUT`,
   `GET` and `HEAD` from your admin origin with `ETag` exposed, and a lifecycle
   rule that expires un-ingested captures.

2. Copy the `BulkPageIngest` directory into your Omeka S `modules/` directory,
   then **Modules → Bulk Page Ingest → Install**.

3. **Configure** and set the inbox bucket name.

## Whole-book PDF (optional)

A book uploaded as one image per page has no single file to hand a patron, so
this module can ask a Lambda to assemble one at ingest — pre-built rather than
on demand, because a patron who clicks Download and waits a minute leaves.

**This part is not self-contained.** It needs a IIIF Image API endpoint that
also serves canvas sidecars, which is more than the module can create for you.
Leave the PDF builder setting blank and none of it runs; ingest is unaffected.
The contract is written down here so a different pipeline can satisfy it.

**Sidecars.** For each medium, the module fetches:

```
GET {iiif_base}/{namespace}/{storage_id}/canvases.json
```

`namespace` defaults to `omeka` and comes from `IIIF_NAMESPACE`. It expects:

```json
{ "canvases": [ { "id": "...", "width": 4000, "height": 6000 } ] }
```

Only the first canvas is read. Omeka records pixel dimensions nowhere, and the
builder needs them to size each PDF page and to request the right long edge —
without them a landscape spread is letterboxed onto a portrait sheet. A medium
whose sidecar is missing or non-200 is **skipped**, not guessed at, so an item
whose derivatives are still building produces no PDF rather than a wrong one.

**The builder invocation.** Asynchronous (`InvocationType: Event`) and
fire-and-forget — a 250-page book takes about 3.7 minutes to assemble, and the
artifact appearing is the completion signal:

```json
{
  "item_id": 42,
  "title": "optional item title",
  "pages": [ { "id": "...", "width": 4000, "height": 6000 } ]
}
```

`pages` is in reading order — sorted by `o:source` with natural collation, the
same key the Omeka admin and a IIIF manifest both order by, so the PDF cannot
disagree with a reader about what page 12 is.

**Where the result is expected.** `{iiif_base}/{namespace}/item-{id}.pdf`. The
module builds that URL but never fetches it; writing the object there is the
Lambda's job.

The module does not ship that Lambda. Writing one means reading the Image API at
the given dimensions and assembling a PDF — worth knowing before you enable the
setting.

## Dependencies

- **Omeka S ^4.0.0** (developed against 4.2.1)
- **AmazonS3 module** — vendors `aws-sdk-php` and autoloads it. Any install
  already storing media in S3 runs it. The service factories fail with a clear
  message if it is missing.
- **An instance role** with `s3:PutObject/GetObject/DeleteObject/ListBucket` on
  the inbox bucket. No access keys on disk.

## Configuration

**Admin → Modules → Bulk Page Ingest → Configure.** Both values are blank on a
new install and there is no default, deliberately: a default would have been
*somebody's* bucket, and an unconfigured server that quietly accepted uploads
into another environment's inbox would look like it was working.

| Setting | Meaning |
|---|---|
| Ingest inbox bucket | the S3 bucket the browser uploads captures into |
| IIIF Image API base URL | only used by the PDF builder; blank is fine without it |
| Whole-book PDF builder function | optional Lambda; blank skips PDF building |

If TranscriptionManager is installed and has its IIIF base set, that value is
used when this module's own is blank — one endpoint, one place to set it. On an
install without it the fallback never matches.

`config/module.config.php` also reads `BULK_INGEST_BUCKET`,
`BULK_PDF_BUILDER_FUNCTION`, `IIIF_BASE`, `AWS_REGION` and `IIIF_NAMESPACE` from
the environment, for container-style deployments. Settings win when both are set.

`presign_ttl` (900 s) is the lifetime of the signed GET the ingester downloads
through. URLs are minted immediately before each medium is created rather than
in a batch up front, so it only has to outlive one page.

## Permissions

No ACL rules are registered, so Omeka's defaults apply: reaching the uploader
needs permission to edit the item, and the configuration form is Global
Administrators only. Jobs run as the identity that dispatched them.

**No AWS credentials reach the browser.** Presigned URLs are minted server-side
and the upload key is derived from the item id, never taken from the client — a
caller that chose its own key could write anywhere in the bucket.

## Known limitations

Current characteristics, not bugs in disguise.

- **AWS only.** Presigned PUTs and the S3 list/delete calls are S3-specific.
  An S3-compatible endpoint would probably work and has not been tried.
- **The PDF builder is not included**, and the pipeline it expects is a real
  prerequisite rather than a detail. See above.
- **One item at a time.** The uploader is scoped to a single item by route, and
  the inbox prefix is derived from the item id.
- **Sequential ingest, by necessity.** ~5–8 s per capture with no parallelism,
  because a second concurrent ImageMagick does not fit in memory on a small
  instance. A larger host could go faster and there is no setting for it.
- **No progress bar for the ingest itself.** The upload half reports per-file
  progress; the job half is visible only in Omeka's job log.
- **A capture that fails ingest stays in the inbox** and is reported at the end.
  That is deliberate — the inbox is the work queue — but it does mean a
  repeatedly failing file needs removing by hand.
- **Filenames order the book.** `o:source` is the scanner's filename and the
  sort is natural collation, so `page_2` precedes `page_10`. Captures named
  without a consistent numbering will not order sensibly.

## Provenance

Extracted from a private monorepo where it has run in production against
Omeka S 4.x. Deployment-specific values were removed rather than parameterised,
and the history here starts at extraction.

## License

GPL-3.0-or-later, matching Omeka S itself — a module is a derivative work of the
application it extends. See [LICENSE](LICENSE).
