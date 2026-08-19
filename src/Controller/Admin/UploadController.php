<?php
namespace BulkPageIngest\Controller\Admin;

use BulkPageIngest\Job\IngestInboxPages;
use BulkPageIngest\Service\InboxClient;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;

/**
 * The librarian-facing half of the ingest flow.
 *
 * Three actions, one per stage: show the drop target, mint presigned PUTs, then
 * dispatch the job that drains the inbox onto the item.
 *
 * **The browser uploads straight to S3.** Nothing here proxies file bytes, which
 * is the entire point: a 250-page ledger is ~2.75 GB, and nginx caps a request
 * body at 100 MB and cuts every request at 60 s. Bytes that never reach PHP meet
 * no limit at all.
 *
 * **No AWS credentials reach the browser.** The presign is minted server-side
 * against the instance role and authorised by the librarian's existing Omeka
 * admin session; what crosses to the browser is a URL that can write one object,
 * for a few minutes.
 */
class UploadController extends AbstractActionController
{
    /** Extensions we will sign an upload for. Mirrors InboxClient. */
    private const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'tif', 'tiff', 'webp', 'avif'];

    /**
     * A generous per-file sanity bound, not a real limit.
     *
     * A 600 DPI capture is 3–30 MB. Half a gigabyte means someone has dropped
     * the wrong thing in — a video, a disk image — and it is kinder to say so
     * before uploading it than after.
     */
    private const MAX_FILE_BYTES = 512 * 1024 * 1024;

    public function indexAction()
    {
        $itemId = (int) $this->params()->fromRoute('item-id');
        if ($itemId < 1) {
            $this->messenger()->addError('Item ID is required.');
            return $this->redirect()->toRoute('admin');
        }

        try {
            $item = $this->api()->read('items', $itemId)->getContent();
        } catch (\Exception $e) {
            $this->messenger()->addError(sprintf('Item #%d not found.', $itemId));
            return $this->redirect()->toRoute('admin');
        }

        // An install that has never been configured should say so, not present a
        // working-looking uploader that fails at the first presign. The bucket is
        // deliberately unset on a new install (see Module::SETTING_BUCKET).
        $services = $this->getEvent()->getApplication()->getServiceManager();
        $bucket = \BulkPageIngest\Module::inboxBucket($services);

        $view = new ViewModel();
        $view->setVariable('configured', $bucket !== '');
        $view->setVariable('item', $item);
        $view->setVariable('itemId', $itemId);
        $view->setVariable('existingMediaCount', count($item->media()));
        $view->setVariable('csrfToken', $this->csrfToken());
        $view->setVariable('maxFileBytes', self::MAX_FILE_BYTES);
        $view->setVariable('allowedExtensions', self::ALLOWED_EXTENSIONS);
        return $view;
    }

    /**
     * Mint one presigned PUT per file.
     *
     * Signed in a batch because a 250-page ledger would otherwise be 250 round
     * trips before a single byte moves. They are short-lived and each one writes
     * exactly one key.
     */
    public function presignAction()
    {
        $itemId = (int) $this->params()->fromRoute('item-id');
        $data = json_decode((string) $this->getRequest()->getContent(), true);

        if (!is_array($data) || !$this->csrfValid($data['csrf'] ?? '')) {
            return $this->jsonError('Session expired — reload the page and try again.', 403);
        }
        if ($itemId < 1) {
            return $this->jsonError('Item ID is required.', 400);
        }

        $files = is_array($data['files'] ?? null) ? $data['files'] : [];
        if ($files === []) {
            return $this->jsonError('No files given.', 400);
        }

        /** @var InboxClient $inbox */
        $inbox = $this->getEvent()->getApplication()->getServiceManager()->get(InboxClient::class);

        $uploads = [];
        $rejected = [];

        foreach ($files as $file) {
            $name = $this->safeFilename((string) ($file['name'] ?? ''));
            $size = (int) ($file['size'] ?? 0);

            if ($name === '') {
                $rejected[] = ['name' => (string) ($file['name'] ?? '?'), 'reason' => 'unusable filename'];
                continue;
            }
            if (!$inbox->isCapture($name)) {
                $rejected[] = ['name' => $name, 'reason' => 'not an image we can turn into a page'];
                continue;
            }
            if ($size > self::MAX_FILE_BYTES) {
                $rejected[] = ['name' => $name, 'reason' => 'larger than 512 MB'];
                continue;
            }

            // The key is derived here, never taken from the client: a caller that
            // chose its own key could write anywhere in the bucket.
            $key = sprintf('item-%d/%s', $itemId, $name);
            $uploads[] = [
                'name' => $name,
                'key' => $key,
                'url' => $inbox->presignPut($key),
            ];
        }

        return $this->json(200, [
            'uploads' => $uploads,
            'rejected' => $rejected,
            'prefix' => sprintf('item-%d/', $itemId),
        ]);
    }

    /**
     * Dispatch the ingest job for everything now staged under this item's prefix.
     *
     * Background, not synchronous: ingest is ~5 s per capture and a web request
     * dies at 60 s. The librarian gets a job to watch, and can close the tab.
     */
    public function startAction()
    {
        $itemId = (int) $this->params()->fromRoute('item-id');
        $data = json_decode((string) $this->getRequest()->getContent(), true);

        if (!is_array($data) || !$this->csrfValid($data['csrf'] ?? '')) {
            return $this->jsonError('Session expired — reload the page and try again.', 403);
        }
        if ($itemId < 1) {
            return $this->jsonError('Item ID is required.', 400);
        }

        $services = $this->getEvent()->getApplication()->getServiceManager();

        try {
            $job = $services->get('Omeka\Job\Dispatcher')->dispatch(
                IngestInboxPages::class,
                [
                    'item_id' => $itemId,
                    'prefix' => sprintf('item-%d/', $itemId),
                    'delete_after' => true,
                ],
                $services->get('Omeka\Job\DispatchStrategy\PhpCli')
            );
        } catch (\Throwable $e) {
            return $this->jsonError('Could not start the ingest: ' . $e->getMessage(), 500);
        }

        return $this->json(200, [
            'job_id' => $job->getId(),
            'job_url' => $this->url()->fromRoute(
                'admin/id',
                ['controller' => 'job', 'action' => 'show', 'id' => $job->getId()]
            ),
            'item_url' => $this->url()->fromRoute(
                'admin/id',
                ['controller' => 'item', 'action' => 'show', 'id' => $itemId]
            ),
        ]);
    }

    /**
     * Live progress for a running ingest.
     *
     * Media count rather than anything the job reports: it is the thing the
     * librarian actually cares about ("how many pages are on my item yet"), it
     * needs no new bookkeeping, and it stays truthful if the job dies — the
     * pages that landed really did land.
     */
    public function statusAction()
    {
        $itemId = (int) $this->params()->fromRoute('item-id');
        $jobId = (int) $this->params()->fromQuery('job', 0);

        try {
            $item = $this->api()->read('items', $itemId)->getContent();
        } catch (\Exception $e) {
            return $this->jsonError('Item not found.', 404);
        }

        // No job id means "is anything running for this item?" — the question a
        // reloaded page asks. Ingest outlives the tab that started it, so
        // reopening this screen mid-run should rejoin the progress rather than
        // look like nothing is happening and invite a second upload.
        $job = null;
        if ($jobId > 0) {
            try {
                $job = $this->api()->read('jobs', $jobId)->getContent();
            } catch (\Exception $e) {
                $job = null;
            }
        } else {
            $job = $this->runningJobForItem($itemId);
        }

        $status = $job ? $job->status() : null;

        return $this->json(200, [
            'media_count' => count($item->media()),
            'job_id' => $job ? $job->id() : null,
            'job_status' => $status,
            // Omeka's terminal states. Anything else means still working.
            'finished' => $status === null
                || in_array($status, ['completed', 'stopped', 'error'], true),
        ]);
    }

    /**
     * The most recent unfinished ingest for this item, if there is one.
     *
     * Scanned rather than looked up: the job table has no item index, and
     * `item_id` lives inside the args blob. Bounded to the newest 25 of *this
     * job class*, which is plenty — a librarian rejoining a run is doing so
     * within minutes.
     */
    private function runningJobForItem(int $itemId)
    {
        try {
            $jobs = $this->api()->search('jobs', [
                'class' => IngestInboxPages::class,
                'sort_by' => 'id',
                'sort_order' => 'desc',
                'per_page' => 25,
                'page' => 1,
            ])->getContent();
        } catch (\Exception $e) {
            return null;
        }

        foreach ($jobs as $job) {
            $args = $job->args();
            if ((int) ($args['item_id'] ?? 0) !== $itemId) {
                continue;
            }
            if (in_array($job->status(), ['completed', 'stopped', 'error'], true)) {
                // Newest first, so the first match for this item settles it
                // either way — an older running job would be a stale row.
                return null;
            }
            return $job;
        }

        return null;
    }

    /**
     * Filenames already staged in the inbox for this item.
     *
     * What makes a large upload survivable. A 1,000-page book is hours of
     * transfer, and a laptop will sleep, a network will blip, a tab will be
     * closed. Without this, resuming means re-uploading 15 GB because the
     * browser has no idea which files already made it.
     *
     * Presence is sufficient proof: an S3 PUT is atomic, so a key exists only if
     * the whole object landed. There is no half-uploaded page to detect.
     */
    public function stagedAction()
    {
        $itemId = (int) $this->params()->fromRoute('item-id');
        if ($itemId < 1) {
            return $this->jsonError('Item ID is required.', 400);
        }

        /** @var InboxClient $inbox */
        $inbox = $this->getEvent()->getApplication()->getServiceManager()->get(InboxClient::class);

        $names = [];
        foreach ($inbox->listCaptures(sprintf('item-%d/', $itemId)) as $capture) {
            $names[] = $capture['filename'];
        }

        return $this->json(200, ['staged' => $names]);
    }

    // -----------------------------------------------------------------------

    /**
     * Reduce a browser-supplied name to something safe to use as an S3 key.
     *
     * `basename` first: a folder drop sends `subdir/page_0001.jpg`, and a
     * hostile caller sends `../../something`. Only the leaf is ever used, and
     * the key prefix is built server-side around it.
     *
     * The scanner's numbering is what orders the book, so the
     * surviving character set must keep digits, dots, dashes and underscores
     * intact — mangling `ledger_0012.jpg` would reorder the pages.
     */
    private function safeFilename(string $raw): string
    {
        $name = basename(trim($raw));
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?? '';
        $name = ltrim($name, '.');
        return strlen($name) > 200 ? '' : $name;
    }

    private function csrfToken(): string
    {
        return (new \Laminas\Validator\Csrf(['name' => 'bulkpageingest_csrf', 'timeout' => 7200]))
            ->getHash();
    }

    private function csrfValid(string $token): bool
    {
        return (new \Laminas\Validator\Csrf(['name' => 'bulkpageingest_csrf', 'timeout' => 7200]))
            ->isValid($token);
    }

    private function jsonError(string $message, int $status)
    {
        return $this->json($status, ['error' => $message]);
    }

    /**
     * A JSON response, written onto the Response object directly.
     *
     * Not `JsonModel`: Omeka registers no JSON view strategy, so returning one
     * sends the result to the PHTML renderer, which fails with
     * `Unable to render template "…/presign"` — a 500 that looks like a bug in
     * this controller rather than a missing strategy.
     */
    private function json(int $status, array $body)
    {
        $response = $this->getResponse();
        $response->setStatusCode($status);
        $response->getHeaders()->addHeaderLine('Content-Type', 'application/json');
        $response->setContent(json_encode($body));
        return $response;
    }
}
