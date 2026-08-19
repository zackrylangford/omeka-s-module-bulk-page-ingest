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
   Omeka's job runner has no web timeout (a 16-minute job is already on record
   on this box).
3. The existing derivative pipeline turns each new original into a pyramid and
   a canvas sidecar in ~12 s, unattended. **No pipeline change.**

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
| Whole-book PDF builder function | optional Lambda; blank skips PDF building |

`config/module.config.php` also reads `BULK_INGEST_BUCKET`,
`BULK_PDF_BUILDER_FUNCTION`, `AWS_REGION` and `IIIF_NAMESPACE` from the
environment, for container-style deployments. Settings win when both are set.
