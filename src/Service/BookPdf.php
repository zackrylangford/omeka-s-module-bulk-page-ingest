<?php
namespace BulkPageIngest\Service;

use Aws\Lambda\LambdaClient;

/**
 * The whole-book PDF for a page-image book.
 *
 * A book uploaded as one image per page has no single file to hand a patron.
 * A PDF-sourced book does — its original upload — so this exists only for the
 * books this module creates, which is why it lives here rather than in the
 * derivative pipeline.
 *
 * **Pre-generated, not built on demand.** A patron who clicks Download and
 * waits a minute leaves, and unlike a librarian they never learn the second
 * click is fast. Building at ingest costs pennies of storage — a reading-quality
 * 250-page book is ~46 MB, measured — and makes the download instant forever.
 * The cost of that choice is staleness, which is why every path that changes an
 * item's pages has to call `rebuild()`.
 */
class BookPdf
{
    public function __construct(
        private readonly LambdaClient $lambda,
        private readonly string $functionName,
        private readonly string $iiifBase,
        private readonly string $namespace,
    ) {
    }

    /** Where the built PDF is served from, once it exists. */
    public function url(int $itemId): string
    {
        return sprintf('%s/%s/item-%d.pdf', rtrim($this->iiifBase, '/'), $this->namespace, $itemId);
    }

    /**
     * True when this item is the kind that needs a built PDF.
     *
     * A book with a PDF medium already has a whole-book download; building a
     * second one would be a worse copy of a file we already hold.
     */
    public function isPageImageBook(iterable $media): bool
    {
        $images = 0;
        foreach ($media as $medium) {
            $type = (string) $medium->mediaType();
            if ($type === 'application/pdf') {
                return false;
            }
            if (preg_match('#^image/(jpeg|png|tiff?|webp|avif)$#i', $type) === 1
                && $medium->displayTitle() !== 'featured-image'
            ) {
                $images++;
            }
        }
        return $images > 1;
    }

    /**
     * The item's pages, in reading order, with the dimensions the builder needs.
     *
     * Ordered by `o:source` with natural collation — the same key the ingest job
     * and the public manifest use, so the PDF cannot disagree with the reader
     * about what page 12 is.
     *
     * Dimensions come from the canvas sidecars. The builder needs them to size
     * each PDF page and to ask the Image API for the right long edge; without
     * them a landscape spread would be letterboxed onto a portrait sheet.
     *
     * @return list<array{id: string, width: int, height: int}>
     */
    public function pages(iterable $media): array
    {
        $captures = [];
        foreach ($media as $medium) {
            $type = (string) $medium->mediaType();
            if (preg_match('#^image/(jpeg|png|tiff?|webp|avif)$#i', $type) !== 1) {
                continue;
            }
            if ($medium->displayTitle() === 'featured-image') {
                continue;
            }
            $storageId = (string) $medium->storageId();
            if ($storageId === '') {
                continue;
            }
            $captures[] = [
                'storage_id' => $storageId,
                'source' => (string) ($medium->source() ?? $storageId),
            ];
        }

        usort(
            $captures,
            static fn (array $a, array $b): int => strnatcasecmp($a['source'], $b['source'])
        );

        $pages = [];
        foreach ($captures as $capture) {
            $sidecar = Sidecar::fetch($this->iiifBase, $capture['storage_id'], $this->namespace);
            $canvas = $sidecar['canvases'][0] ?? null;
            if (!$canvas) {
                // No derivative yet: skip rather than guess a size. The builder
                // would otherwise letterbox this page onto a default sheet.
                continue;
            }
            $pages[] = [
                'id' => (string) $canvas['id'],
                'width' => (int) ($canvas['width'] ?? 0),
                'height' => (int) ($canvas['height'] ?? 0),
            ];
        }

        return $pages;
    }

    /**
     * Ask the builder for this item's PDF.
     *
     * **Fire and forget.** A 250-page book takes ~3.7 minutes to assemble, so
     * waiting would block whatever called this — an ingest job, or worse a web
     * request. The artifact appearing is the completion signal; nothing depends
     * on knowing exactly when.
     *
     * @return bool whether the invocation was accepted
     */
    public function rebuild(int $itemId, array $pages, ?string $title = null): bool
    {
        if ($pages === []) {
            return false;
        }

        $payload = [
            'item_id' => $itemId,
            'pages' => $pages,
        ];
        if ($title !== null && $title !== '') {
            $payload['title'] = $title;
        }

        $this->lambda->invoke([
            'FunctionName' => $this->functionName,
            'InvocationType' => 'Event',
            'Payload' => json_encode($payload),
        ]);

        return true;
    }
}
