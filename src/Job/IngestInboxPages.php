<?php
namespace BulkPageIngest\Job;

use BulkPageIngest\Service\BookPdf;
use BulkPageIngest\Service\InboxClient;
use Omeka\Job\AbstractJob;

/**
 * Drain an S3 inbox prefix onto one item, one capture at a time.
 *
 * Arguments:
 *   item_id      (int, required)  the item the captures become media of
 *   prefix       (string)         inbox key prefix, e.g. "item-42/"
 *   delete_after (bool, true)     remove each capture once it is safely in Omeka
 *
 * ## Why this uses core's `url` ingester
 *
 * An earlier design proposed downloading each capture with the SDK and ingesting
 * it through a custom ingester. Reading core changed that: `Omeka\Media\Ingester\Url`
 * already downloads to a temp file, validates it, stores original + thumbnails
 * and cleans up — and it honours an explicit `o:source`, which its own docblock
 * describes as the way to keep a signed URL's secrets out of the database:
 *
 *   "some URLs contain sensitive data that should not be saved to the database,
 *    such as private keys. To preserve the URL, remove sensitive data from the
 *    URL and set it to o:source."
 *
 * That is exactly a presigned URL. So the job presigns, and core does the rest.
 * The expiry worry that made that design reject this is answered by minting each
 * URL immediately before use rather than batching them up front.
 *
 * ## Ordering is set twice, deliberately
 *
 * `o:source` carries the scanner's filename and `position` carries the sorted
 * index. A IIIF manifest consumer orders canvases by `o:source` with numeric
 * collation, while the Omeka admin orders media by `position`. Both
 * are set from the same natural sort so the admin and the manifest cannot
 * disagree about what page 12 is.
 *
 * ## Resumability
 *
 * Captures are deleted from the inbox only after a successful ingest, so the
 * inbox *is* the work queue: a run that dies at page 180 leaves the outstanding
 * 70 behind and a re-run finishes them. A second guard covers `delete_after`
 * being off — any capture whose filename already appears as an `o:source` on
 * the item is skipped rather than duplicated.
 */
class IngestInboxPages extends AbstractJob
{
    /**
     * Clear Doctrine every N captures to bound memory.
     *
     * Safe because `Synchronous::send()` re-merges the Job entity after
     * `perform()` returns, and `shouldStop()` re-queries by id rather than
     * holding a reference. Nothing below keeps an entity across an iteration.
     */
    private const CLEAR_EVERY = 10;

    public function perform()
    {
        $services = $this->getServiceLocator();
        $logger = $services->get('Omeka\Logger');
        $api = $services->get('Omeka\ApiManager');
        $entityManager = $services->get('Omeka\EntityManager');
        $inbox = $services->get(InboxClient::class);

        $itemId = (int) $this->getArg('item_id');
        $prefix = (string) $this->getArg('prefix', '');
        $deleteAfter = (bool) $this->getArg('delete_after', true);

        if ($itemId < 1) {
            throw new \RuntimeException('BulkPageIngest: item_id is required.');
        }

        // Read the item once, up front: a missing item should fail before we
        // start signing URLs, not on the first create.
        $item = $api->read('items', $itemId)->getContent();

        // Scalars only — these must survive an entity-manager clear.
        $existingSources = [];
        $mediaCount = 0;
        foreach ($item->media() as $medium) {
            $mediaCount++;
            $source = $medium->source();
            if ($source !== null && $source !== '') {
                $existingSources[$source] = true;
            }
        }
        unset($item);

        $captures = $inbox->listCaptures($prefix);
        $logger->info(sprintf(
            'BulkPageIngest: %d capture(s) under s3://%s/%s for item %d (item already has %d media).',
            count($captures),
            $inbox->bucket(),
            $prefix,
            $itemId,
            $mediaCount
        ));

        if (!$captures) {
            $logger->warn('BulkPageIngest: nothing to ingest — is the prefix right?');
            return;
        }

        $position = $mediaCount;
        $ingested = 0;
        $skipped = 0;
        $failures = [];

        foreach ($captures as $index => $capture) {
            if ($this->shouldStop()) {
                $logger->warn(sprintf(
                    'BulkPageIngest: stop requested — %d ingested, %d remaining in the inbox.',
                    $ingested,
                    count($captures) - $index
                ));
                break;
            }

            $filename = $capture['filename'];

            if (isset($existingSources[$filename])) {
                $skipped++;
                $logger->info(sprintf('BulkPageIngest: skipping %s — already on the item.', $filename));
                continue;
            }

            $position++;

            try {
                // Signed here, used immediately: the URL is alive for one page's
                // ingest, not for the whole run.
                $api->create(
                    'media',
                    [
                        'o:ingester' => 'url',
                        'ingest_url' => $inbox->presignGet($capture['key']),
                        'o:item' => ['o:id' => $itemId],
                        // Beats the ingester's own default of the signed URL,
                        // which would put credentials in the database and break
                        // ordering.
                        'o:source' => $filename,
                        'position' => $position,
                    ],
                    [],
                    // Tells the module's media-change listener to stand down:
                    // this job rebuilds the book PDF once at the end, rather
                    // than once per capture (Module::INGEST_OPTION).
                    [\BulkPageIngest\Module::INGEST_OPTION => true]
                );
            } catch (\Throwable $e) {
                // One bad capture must not cost the other 249. It stays in the
                // inbox, so a re-run retries exactly the failures.
                $failures[$filename] = $e->getMessage();
                $position--;
                $logger->err(sprintf('BulkPageIngest: %s failed — %s', $filename, $e->getMessage()));
                continue;
            }

            $existingSources[$filename] = true;
            $ingested++;

            if ($deleteAfter) {
                try {
                    $inbox->delete($capture['key']);
                } catch (\Throwable $e) {
                    // The media exists; a stranded inbox object is untidy, not
                    // broken, and the lifecycle rule will expire it. Do not
                    // fail the run over cleanup.
                    $logger->warn(sprintf(
                        'BulkPageIngest: ingested %s but could not remove it from the inbox — %s',
                        $filename,
                        $e->getMessage()
                    ));
                }
            }

            if ($ingested % self::CLEAR_EVERY === 0) {
                $entityManager->clear();
                $logger->info(sprintf(
                    'BulkPageIngest: %d/%d ingested.',
                    $ingested,
                    count($captures)
                ));
            }
        }

        if ($ingested > 0) {
            $this->renumberByFilename($itemId, $logger);
            $this->ensurePrimaryMedia($itemId, $logger);
            $this->rebuildBookPdf($itemId, $logger);
        }

        $logger->info(sprintf(
            'BulkPageIngest: done — %d ingested, %d skipped, %d failed, on item %d.',
            $ingested,
            $skipped,
            count($failures),
            $itemId
        ));

        // Fail loudly if anything did not land. The successful media are already
        // committed, and the failures are still in the inbox awaiting a re-run,
        // so an ERROR status here means "finish the job", not "start over".
        if ($failures) {
            throw new \RuntimeException(sprintf(
                'BulkPageIngest: %d capture(s) failed and remain in the inbox: %s',
                count($failures),
                implode(', ', array_keys($failures))
            ));
        }
    }

    /**
     * Point the item's thumbnail at page one.
     *
     * Omeka falls back to "the first medium" when no primary media is set, and
     * orders media by `position ASC` — where **NULL sorts first in MySQL**. A
     * transcription medium carries no position, so the moment an item is
     * transcribed it silently becomes the item's representative image, and the
     * browse card and search result show a generic file icon instead of the
     * scan. This medium has a habit of sorting ahead of real
     * content; this is the same hazard reaching the public site.
     *
     * Set only when nothing is set, so a librarian's deliberate choice of cover
     * image is never overwritten.
     */
    private function ensurePrimaryMedia(int $itemId, $logger): void
    {
        $services = $this->getServiceLocator();
        $api = $services->get('Omeka\ApiManager');
        $entityManager = $services->get('Omeka\EntityManager');

        try {
            $item = $entityManager->find(\Omeka\Entity\Item::class, $itemId);
            if (!$item || $item->getPrimaryMedia() !== null) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }

        // The first capture in reading order — position 1, which is what the
        // ingest above assigned from the filename sort.
        $first = null;
        foreach ($item->getMedia() as $medium) {
            $type = (string) $medium->getMediaType();
            if ($type === '' || strpos($type, 'image/') !== 0) {
                continue;
            }
            $position = $medium->getPosition();
            if ($first === null || ($position !== null && $position < $first->getPosition())) {
                $first = $medium;
            }
        }

        if ($first === null) {
            return;
        }

        try {
            $api->update(
                'items',
                $itemId,
                ['o:primary_media' => ['o:id' => $first->getId()]],
                [],
                ['isPartial' => true]
            );
            $logger->info(sprintf(
                'BulkPageIngest: set item %d thumbnail to page 1 (media %d).',
                $itemId,
                $first->getId()
            ));
        } catch (\Throwable $e) {
            // Cosmetic, not structural — never fail an ingest over a thumbnail.
            $logger->warn(sprintf(
                'BulkPageIngest: could not set the item thumbnail — %s',
                $e->getMessage()
            ));
        }
    }

    /**
     * Rebuild the whole-book PDF, now that the pages have changed.
     *
     * A page-image book has no single file to download until this exists
     *. It is pre-built rather than made on demand so the patron's
     * click is instant — which means **every path that changes an item's pages
     * must come through here**, or the download quietly serves a stale book.
     *
     * Fire and forget: a 250-page book takes minutes to assemble, and this job
     * has already done its own work. Failure is logged and never fails the
     * ingest — the pages are in, which is what the librarian asked for.
     */
    private function rebuildBookPdf(int $itemId, $logger): void
    {
        $services = $this->getServiceLocator();

        try {
            $api = $services->get('Omeka\ApiManager');
            $item = $api->read('items', $itemId)->getContent();
            $media = $item->media();

            /** @var BookPdf $books */
            $books = $services->get(BookPdf::class);

            if (!$books->isPageImageBook($media)) {
                // A book with a PDF medium already has a whole-book download.
                return;
            }

            $pages = $books->pages($media);
            if ($pages === []) {
                $logger->warn('BulkPageIngest: no pages with derivatives yet — PDF not built.');
                return;
            }

            $books->rebuild($itemId, $pages, $item->displayTitle());
            $logger->info(sprintf(
                'BulkPageIngest: requested a %d-page download PDF for item %d.',
                count($pages),
                $itemId
            ));
        } catch (\Throwable $e) {
            $logger->warn(sprintf(
                'BulkPageIngest: could not request the download PDF — %s',
                $e->getMessage()
            ));
        }
    }

    /**
     * Renumber the item's pages so `position` matches filename order.
     *
     * Ingest assigns positions by appending, which is right for a first upload
     * and wrong for every later one: adding a missing page 5, or replacing a bad
     * scan, lands it at the end. The reader still shows it correctly — the
     * a manifest consumer sorts canvases by `o:source` with numeric collation — so the
     * effect is that the **Omeka admin and the public reader disagree about what
     * page 5 is**, which is the kind of discrepancy that gets noticed late and
     * trusted wrongly.
     *
     * Filename is the authority, and not by preference: **`o:position` is not
     * exposed by the Omeka API** (verified against live data), so a consumer
     * cannot read it even if it wanted to. That also means dragging media into a
     * custom order in the admin has never affected the reader for these items —
     * this makes the admin honest about that rather than introducing it.
     *
     * Only image media are renumbered. A transcription medium carries no
     * position on purpose, and giving it one would put it in the page sequence —
     * the same NULL-sorts-first trap that made it the item's thumbnail.
     */
    private function renumberByFilename(int $itemId, $logger): void
    {
        $services = $this->getServiceLocator();

        try {
            $api = $services->get('Omeka\ApiManager');
            $entityManager = $services->get('Omeka\EntityManager');

            // Read through the entity, not the representation: `position` is on
            // neither `MediaRepresentation` nor the API's JSON. That absence is
            // the same fact that makes filename the ordering authority.
            //
            // **Queried, not walked from the item.** `$item->getMedia()` returns a
            // collection Doctrine loaded before this job created anything, so the
            // pages just ingested are missing from it — the renumber then finds
            // the *old* pages already in order, moves nothing, and reports
            // success. A direct query sees what is actually there.
            $media = $entityManager->getRepository(\Omeka\Entity\Media::class)
                ->findBy(['item' => $itemId]);

            $pages = [];
            foreach ($media as $medium) {
                if (strpos((string) $medium->getMediaType(), 'image/') !== 0) {
                    continue;
                }
                $pages[] = [
                    'id' => (int) $medium->getId(),
                    'source' => (string) ($medium->getSource() ?? ''),
                    'position' => $medium->getPosition(),
                ];
            }

            usort(
                $pages,
                static fn (array $a, array $b): int => strnatcasecmp($a['source'], $b['source'])
            );

            $moved = 0;
            foreach (array_values($pages) as $index => $page) {
                $wanted = $index + 1;
                if ((int) $page['position'] === $wanted) {
                    continue;
                }
                $api->update(
                    'media',
                    $page['id'],
                    ['position' => $wanted],
                    [],
                    // Partial, so nothing else on the medium is touched — and
                    // flagged as ingest work so the media-change listener does
                    // not fire a book-PDF rebuild per renumbered page.
                    ['isPartial' => true, \BulkPageIngest\Module::INGEST_OPTION => true]
                );
                $moved++;
            }

            if ($moved > 0) {
                $logger->info(sprintf(
                    'BulkPageIngest: renumbered %d page(s) so the admin order matches the reader.',
                    $moved
                ));
            }
        } catch (\Throwable $e) {
            // Ordering is cosmetic in the admin and correct in the reader either
            // way, so this must never fail an ingest that has already landed.
            $logger->warn(sprintf(
                'BulkPageIngest: could not renumber pages — %s',
                $e->getMessage()
            ));
        }
    }
}
