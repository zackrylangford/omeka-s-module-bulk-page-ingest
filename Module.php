<?php
namespace BulkPageIngest;

use Laminas\EventManager\SharedEventManagerInterface;
use Laminas\Mvc\Controller\AbstractController;
use Laminas\View\Renderer\PhpRenderer;
use Omeka\Module\AbstractModule;

/**
 * Bulk Page Ingest — a scanned book's captures onto one item, in one action.
 *
 * A librarian uploads a book's page captures straight to an S3 inbox from the
 * browser, and this module's background job drains that inbox onto an item,
 * one capture at a time.
 *
 * **Why a background job rather than a request.** Measured on the dev box:
 * ingesting one 600 DPI capture costs ~3.1 s of ImageMagick (three thumbnails
 * off an 11,334 x 7,366 source) and ~750 MB peak, so ~5-8 s all in. nginx cuts
 * every request at 60 s by default, which is about ten captures. A 250-page
 * book is ~25 minutes of work and could never be a web request.
 *
 * **Why sequential.** That 750 MB peak against the ~1.18 GB available on the
 * 2 GB instance this was measured on leaves no room for a second concurrent
 * `convert`.
 *
 * **The SDK comes from the AmazonS3 module**, which vendors aws-sdk-php and
 * autoloads it at bootstrap. Any install that already stores media in S3 runs
 * it, so relying on it here adds no dependency such an install does not
 * already carry. The service factories check for the class and fail with a
 * clear message rather than a fatal error if it is ever disabled.
 *
 * The module deliberately registers no ACL rules and no custom media ingester:
 * ingest goes through core's `url` ingester (see the job for why), and jobs are
 * authorised by their owner's identity.
 */
class Module extends AbstractModule
{
    public function getConfig()
    {
        return include __DIR__ . '/config/module.config.php';
    }

    /**
     * Request option the ingest job sets on every medium it creates.
     *
     * Without it the listener below would fire once per capture — 250 PDF
     * builds for one ingest, each one immediately obsolete. The job rebuilds
     * once when it finishes instead.
     */
    public const INGEST_OPTION = 'bulk_page_ingest';

    /**
     * Where this install's inbox bucket and PDF builder are named.
     *
     * **Settings, not environment variables, and with no default.** Both values
     * were previously read from `getenv()` with a *dev* fallback, which meant a
     * production server that had never had those variables exported would send
     * librarians' uploads to the dev inbox and have the dev Lambda build their
     * PDFs — and would look like it was working. Server environment variables
     * are also precisely the thing nobody remembers during a migration.
     *
     * As settings they live in each install's own database, survive deploys,
     * need no shell access to change, and are visibly blank until somebody sets
     * them.
     */
    public const SETTING_BUCKET = 'bulk_page_ingest_bucket';
    public const SETTING_PDF_BUILDER = 'bulk_page_ingest_pdf_builder_function';
    public const SETTING_IIIF_BASE = 'bulk_page_ingest_iiif_base';

    /**
     * A sibling module's IIIF base setting, honoured when ours is blank.
     *
     * Only relevant on an install that also runs that module. It is checked
     * because both modules consume the same Image API endpoint, and two
     * settings that must agree are two chances to point half a site at the
     * wrong environment. Where it is absent this simply never matches, which
     * is the normal case.
     */
    private const SIBLING_IIIF_BASE = 'transcription_manager_iiif_base';

    /**
     * This install's ingest inbox bucket, or '' when unconfigured.
     *
     * Falls back to `bulkpageingest.bucket` in module config, which is empty by
     * default and exists only so a container-style deployment can inject one.
     */
    public static function inboxBucket($services): string
    {
        $fromSettings = trim((string) $services->get('Omeka\Settings')->get(self::SETTING_BUCKET, ''));
        if ($fromSettings !== '') {
            return $fromSettings;
        }

        return trim((string) ($services->get('Config')['bulkpageingest']['bucket'] ?? ''));
    }

    /**
     * The IIIF Image API base the PDF builder reads canvases from, or ''.
     *
     * Resolution order: this module's own setting, then a sibling module's if
     * one is installed and set, then module config for container deployments.
     */
    public static function iiifBase($services): string
    {
        $settings = $services->get('Omeka\Settings');

        foreach ([self::SETTING_IIIF_BASE, self::SIBLING_IIIF_BASE] as $key) {
            $value = trim((string) $settings->get($key, ''));
            if ($value !== '') {
                return rtrim($value, '/');
            }
        }

        return rtrim(trim((string) ($services->get('Config')['bulkpageingest']['iiif_base'] ?? '')), '/');
    }

    /** This install's whole-book PDF builder function, or '' when unconfigured. */
    public static function pdfBuilderFunction($services): string
    {
        $fromSettings = trim((string) $services->get('Omeka\Settings')->get(self::SETTING_PDF_BUILDER, ''));
        if ($fromSettings !== '') {
            return $fromSettings;
        }

        return trim((string) ($services->get('Config')['bulkpageingest']['pdf_builder_function'] ?? ''));
    }

    public function getConfigForm(PhpRenderer $renderer)
    {
        $services = $this->getServiceLocator();
        $bucket = $services->get('Omeka\Settings')->get(self::SETTING_BUCKET, '');
        $builder = $services->get('Omeka\Settings')->get(self::SETTING_PDF_BUILDER, '');
        $iiifBase = $services->get('Omeka\Settings')->get(self::SETTING_IIIF_BASE, '');

        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        $html = '<p class="explanation">'
            . 'These name the AWS resources this install uses. They are deliberately '
            . 'blank on a new install rather than defaulted, so a production server '
            . 'cannot quietly inherit development infrastructure. A CloudFormation '
            . 'template for the bucket ships with this module in <code>template.yaml</code>.'
            . '</p>';

        $html .= '<div class="field">';
        $html .= '<div class="field-meta"><label for="' . self::SETTING_BUCKET . '">Ingest inbox bucket</label></div>';
        $html .= '<div class="inputs"><input type="text" size="45" name="' . self::SETTING_BUCKET . '"'
            . ' id="' . self::SETTING_BUCKET . '" value="' . $e($bucket) . '"'
            . ' placeholder="my-omeka-ingest" /></div>';
        $html .= '<p class="explanation">The S3 bucket the browser uploads page captures into. '
            . 'Use a separate bucket per environment, and never share one between a '
            . 'staging and a production install. '
            . 'The bucket\'s CORS policy must allow this site\'s origin, or uploads fail in the browser.</p>';
        $html .= '</div>';

        $html .= '<div class="field">';
        $html .= '<div class="field-meta"><label for="' . self::SETTING_IIIF_BASE . '">IIIF Image API base URL</label></div>';
        $html .= '<div class="inputs"><input type="text" size="45" name="' . self::SETTING_IIIF_BASE . '"'
            . ' id="' . self::SETTING_IIIF_BASE . '" value="' . $e($iiifBase) . '"'
            . ' placeholder="https://iiif.example.org" /></div>';
        $html .= '<p class="explanation">Bare host, no path. Only used by the whole-book PDF builder, '
            . 'which reads canvas dimensions from it. Leave blank if you are not building PDFs.</p>';
        $html .= '</div>';

        $html .= '<div class="field">';
        $html .= '<div class="field-meta"><label for="' . self::SETTING_PDF_BUILDER . '">Whole-book PDF builder function</label></div>';
        $html .= '<div class="inputs"><input type="text" size="45" name="' . self::SETTING_PDF_BUILDER . '"'
            . ' id="' . self::SETTING_PDF_BUILDER . '" value="' . $e($builder) . '"'
            . ' placeholder="omeka-pdf-builder" /></div>';
        $html .= '<p class="explanation">The Lambda that assembles a page-image book into one downloadable PDF. '
            . 'Optional, and it needs a compatible IIIF pipeline — see the README for the invoke '
            . 'payload and canvas sidecar contract it expects. '
            . '<strong>Leave blank to skip PDF building entirely; ingest still works.</strong></p>';
        $html .= '</div>';

        return $html;
    }

    public function handleConfigForm(AbstractController $controller)
    {
        $settings = $this->getServiceLocator()->get('Omeka\Settings');
        $params = $controller->params()->fromPost();

        // Trimmed, because a trailing space in a bucket name produces an AWS
        // error several layers away from the field that caused it.
        $settings->set(self::SETTING_BUCKET, trim((string) ($params[self::SETTING_BUCKET] ?? '')));
        $settings->set(
            self::SETTING_IIIF_BASE,
            rtrim(trim((string) ($params[self::SETTING_IIIF_BASE] ?? '')), '/')
        );
        $settings->set(self::SETTING_PDF_BUILDER, trim((string) ($params[self::SETTING_PDF_BUILDER] ?? '')));

        return true;
    }

    public function attachListeners(SharedEventManagerInterface $sharedEventManager)
    {
        // The entry point lives where librarians already are: the item they just
        // created. A separate top-level admin page would mean creating an item,
        // navigating away, and finding it again by id.
        $sharedEventManager->attach(
            'Omeka\Controller\Admin\Item',
            'view.show.sidebar',
            [$this, 'addUploadLink']
        );

        // Keep the whole-book PDF honest.
        //
        // It is pre-generated, so it goes stale the moment an item's
        // pages change — and the failure is silent: the download still works and
        // simply omits, duplicates or misorders a page. Anything that edits media
        // outside the ingest job has to come through here.
        foreach ([
            'api.create.post',
            'api.update.post',
            'api.delete.post',
            // Deleting several media at once is one batch operation, not many
            // deletes, so it needs its own hook or it is missed entirely.
            'api.batch_delete.post',
        ] as $event) {
            $sharedEventManager->attach(
                \Omeka\Api\Adapter\MediaAdapter::class,
                $event,
                [$this, 'onMediaChanged']
            );
        }
    }

    /**
     * A medium changed — rebuild that item's book PDF.
     *
     * Fires on create as well as delete: a librarian adding one page through the
     * Omeka admin is exactly the case the ingest job's own hook does not cover.
     */
    public function onMediaChanged(\Laminas\EventManager\Event $event): void
    {
        $request = $event->getParam('request');
        if ($request && $request->getOption(self::INGEST_OPTION)) {
            // Mid-ingest. The job rebuilds once at the end rather than once per
            // capture — 250 builds for one upload, each immediately obsolete.
            return;
        }

        $services = $this->getServiceLocator();

        try {
            $itemIds = $this->itemIdsFromEvent($event);
            if ($itemIds === []) {
                return;
            }

            $api = $services->get('Omeka\ApiManager');
            $books = $services->get(Service\BookPdf::class);

            foreach (array_unique($itemIds) as $itemId) {
                $item = $api->read('items', $itemId)->getContent();
                $media = $item->media();
                if (!$books->isPageImageBook($media)) {
                    continue;
                }
                $pages = $books->pages($media);
                if ($pages !== []) {
                    $books->rebuild($itemId, $pages, $item->displayTitle());
                }
            }
        } catch (\Throwable $e) {
            // A stale PDF is bad; a media edit that fails because of a PDF is
            // worse. Never rethrow — but do not whisper either: an IAM denial
            // once looked exactly like nothing happening, and finding it meant
            // probing the role by hand. Non-fatal is not the same as invisible.
            $message = 'BulkPageIngest: could not refresh the book PDF — ' . $e->getMessage();
            error_log($message);
            try {
                $services->get('Omeka\Logger')->err($message);
            } catch (\Throwable $ignored) {
                // Logging must never be the thing that breaks a media edit.
            }
        }
    }

    /**
     * Which items this event touched.
     *
     * A delete response still carries the medium, and its item is still readable
     * at that point — the only reason an item id survives a deletion at all.
     *
     * **The response holds entities, not representations.** `Manager::finalize()`
     * fires these events *before* it transforms the response content, so this
     * receives `Omeka\Entity\Media` (`getItem()`), not `MediaRepresentation`
     * (`item()`). Checking only for `item()` matched nothing and returned an
     * empty list — the listener then did nothing at all, silently, which is a
     * very convincing impression of being wired up correctly.
     *
     * @return list<int>
     */
    private function itemIdsFromEvent(\Laminas\EventManager\Event $event): array
    {
        $response = $event->getParam('response');
        if (!$response) {
            return [];
        }

        $content = $response->getContent();
        $media = (is_array($content) || $content instanceof \Traversable) ? $content : [$content];

        $itemIds = [];
        foreach ($media as $medium) {
            if (!is_object($medium)) {
                continue;
            }
            try {
                // Entity first — that is what these events actually carry — but
                // accept a representation too, so this keeps working if the
                // event ever fires post-transform.
                if (method_exists($medium, 'getItem')) {
                    $item = $medium->getItem();
                    if ($item) {
                        $itemIds[] = (int) $item->getId();
                    }
                } elseif (method_exists($medium, 'item')) {
                    $item = $medium->item();
                    if ($item) {
                        $itemIds[] = (int) $item->id();
                    }
                }
            } catch (\Throwable $e) {
                // The item may be going away too — a whole-item delete cascades
                // to its media. Nothing to rebuild in that case.
                continue;
            }
        }

        return $itemIds;
    }

    public function addUploadLink($event): void
    {
        $view = $event->getTarget();
        $item = $view->resource;

        $url = $view->url(
            'admin/bulk-page-ingest',
            ['item-id' => $item->id()]
        );

        $configured = self::inboxBucket($this->getServiceLocator()) !== '';

        echo '<div class="meta-group">';
        echo '<h4>' . $view->translate('Page captures') . '</h4>';
        echo '<div class="value">';

        if ($configured) {
            echo '<a class="button" href="' . $view->escapeHtml($url) . '">';
            echo $view->translate('Upload page captures');
            echo '</a>';
            echo '<p style="margin:.5em 0 0;color:#666;font-size:.9em;">'
                . $view->translate('Drop a scanned book\'s pages here — any number, any size.')
                . '</p>';
        } else {
            // Offering a button that cannot work is worse than offering none:
            // the librarian would upload a ledger before finding out.
            echo '<p style="margin:0;color:#666;font-size:.9em;">'
                . $view->translate('Not configured yet — set the ingest inbox bucket in Modules → Bulk Page Ingest → Configure.')
                . '</p>';
        }

        echo '</div>';
        echo '</div>';
    }
}
