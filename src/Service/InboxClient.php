<?php
namespace BulkPageIngest\Service;

use Aws\S3\S3Client;

/**
 * The S3 inbox, as the ingest job sees it: list, presign, delete.
 *
 * Credentials come from the instance role via IMDS — the box carries no keys
 * on disk, which is the same argument that produces an instance role rather
 * than an access key
 * in the first place. Verified end-to-end 2026-08-16.
 */
class InboxClient
{
    /**
     * Extensions we will turn into canvases.
     *
     * A file
     * this list accepts but the adapter rejects would ingest happily and then
     * never appear in a manifest, which is a confusing way to lose a page.
     */
    private const CAPTURE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'tif', 'tiff', 'webp', 'avif'];

    public function __construct(
        private readonly S3Client $client,
        private readonly string $bucket,
        private readonly int $presignTtl,
    ) {
    }

    public function bucket(): string
    {
        return $this->bucket;
    }

    /**
     * Every capture under a prefix, in reading order.
     *
     * Sorted with `strnatcasecmp` on the filename, so `page_2` precedes
     * `page_10` — the same numeric collation a IIIF manifest consumer applies to
     * `o:source`. The two must agree: this ordering sets `position` in Omeka,
     * and the adapter's sets canvas order in the manifest.
     *
     * Non-image keys and directory placeholders are skipped rather than
     * failing the run — a stray `.DS_Store` should not cost a ledger.
     *
     * @return list<array{key: string, filename: string, size: int}>
     */
    public function listCaptures(string $prefix): array
    {
        $captures = [];

        // Paginated: a 250-page ledger exceeds the 1000-key page only rarely,
        // but a silently truncated list would drop pages off the end of a book.
        $pages = $this->client->getPaginator('ListObjectsV2', [
            'Bucket' => $this->bucket,
            'Prefix' => $prefix,
        ]);

        foreach ($pages as $page) {
            foreach ($page['Contents'] ?? [] as $object) {
                $key = $object['Key'];
                if (str_ends_with($key, '/')) {
                    continue;
                }
                $filename = basename($key);
                if ($filename === '' || !$this->isCapture($filename)) {
                    continue;
                }
                $captures[] = [
                    'key' => $key,
                    'filename' => $filename,
                    'size' => (int) ($object['Size'] ?? 0),
                ];
            }
        }

        usort(
            $captures,
            static fn (array $a, array $b): int => strnatcasecmp($a['filename'], $b['filename'])
        );

        return $captures;
    }

    /** Keys we skip, and why, so a caller can report them instead of guessing. */
    public function isCapture(string $filename): bool
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return in_array($extension, self::CAPTURE_EXTENSIONS, true);
    }

    /**
     * A short-lived signed GET, minted immediately before the media is created.
     *
     * Just-in-time rather than in a batch up front: a 250-page ledger runs for
     * ~25 minutes, and URLs signed at minute zero would be a needless expiry
     * cliff partway through a long job.
     */
    public function presignGet(string $key): string
    {
        $command = $this->client->getCommand('GetObject', [
            'Bucket' => $this->bucket,
            'Key' => $key,
        ]);

        $request = $this->client->createPresignedRequest(
            $command,
            sprintf('+%d seconds', $this->presignTtl)
        );

        return (string) $request->getUri();
    }

    /**
     * A short-lived signed PUT for one key, for the browser to upload to.
     *
     * This is what keeps 2.75 GB out of nginx and PHP entirely. The
     * URL writes exactly one object and expires; the browser never sees a
     * credential.
     */
    public function presignPut(string $key): string
    {
        $command = $this->client->getCommand('PutObject', [
            'Bucket' => $this->bucket,
            'Key' => $key,
        ]);

        $request = $this->client->createPresignedRequest(
            $command,
            sprintf('+%d seconds', max($this->presignTtl, 3600))
        );

        return (string) $request->getUri();
    }

    /**
     * Drop a capture once it is safely in Omeka.
     *
     * This is also how the job resumes: the inbox *is* the work queue, so a run
     * that dies at page 180 leaves exactly the outstanding 70 behind.
     */
    public function delete(string $key): void
    {
        $this->client->deleteObject([
            'Bucket' => $this->bucket,
            'Key' => $key,
        ]);
    }
}
