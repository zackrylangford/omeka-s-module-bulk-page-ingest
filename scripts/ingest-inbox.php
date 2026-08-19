<?php
/**
 * Drive a bulk page ingest from the command line.
 *
 * A CLI trigger for the same job the uploader UI dispatches. It exists so a
 * real book can go end-to-end without the browser, and so an ingest can be
 * re-run from a shell when the drop target is
 * still being built, and the UI will later dispatch this same job rather than a
 * second implementation of it.
 *
 * Run on the Omeka host:
 *
 *   php ingest-inbox.php --item=42 --prefix=item-42/ --dry-run
 *   php ingest-inbox.php --item=42 --prefix=item-42/
 *   php ingest-inbox.php --item=42 --prefix=item-42/ --background
 *
 * Options:
 *   --item=ID       (required) item the captures become media of
 *   --prefix=P      inbox key prefix. Default: item-<ID>/
 *   --dry-run       list what would be ingested, in order, and exit. Writes nothing.
 *   --background    dispatch via PHP-CLI and return immediately. Default is
 *                   synchronous, so you watch it happen and see errors here.
 *   --keep          leave captures in the inbox after ingest (default: delete,
 *                   which is what makes a re-run resume rather than duplicate)
 *   --user=EMAIL    identity to own the job. Default: the first global admin.
 *   --verbose       show every job log line, including the AmazonS3 store's
 *                   four-lines-per-capture chatter. Default: our lines only.
 *
 * Synchronous is the default deliberately: a 250-page ledger is ~25 minutes, and
 * the first thing anyone wants from a new ingest path is to watch it work.
 * `--background` is the mode the UI will use.
 */

declare(strict_types=1);

use BulkPageIngest\Job\IngestInboxPages;
use BulkPageIngest\Service\InboxClient;
use Omeka\Entity\User;

require dirname(dirname(dirname(__DIR__))) . '/bootstrap.php';

$application = Omeka\Mvc\Application::init(
    require OMEKA_PATH . '/application/config/application.config.php'
);
$services = $application->getServiceManager();

$options = getopt('', ['item:', 'prefix:', 'user:', 'dry-run', 'background', 'keep', 'verbose']);

$itemId = (int) ($options['item'] ?? 0);
if ($itemId < 1) {
    fwrite(STDERR, "Required: --item=ID\n");
    exit(1);
}

$prefix = $options['prefix'] ?? sprintf('item-%d/', $itemId);
$dryRun = array_key_exists('dry-run', $options);
$background = array_key_exists('background', $options);
$deleteAfter = !array_key_exists('keep', $options);

$inbox = $services->get(InboxClient::class);

// ---------------------------------------------------------------------------
// Dry run: show exactly what the job would do, in the order it would do it.
// ---------------------------------------------------------------------------
if ($dryRun) {
    $captures = $inbox->listCaptures($prefix);
    printf("Inbox: s3://%s/%s\n", $inbox->bucket(), $prefix);
    printf("Captures: %d (order below is the order they become canvases)\n\n", count($captures));

    $total = 0;
    foreach ($captures as $index => $capture) {
        $total += $capture['size'];
        printf("  %4d  %-48s %8.1f MB\n", $index + 1, $capture['filename'], $capture['size'] / 1048576);
    }

    if ($captures) {
        printf(
            "\nTotal %.2f GB. Estimated ingest ~%d min at the measured 5-8 s per capture.\n",
            $total / 1073741824,
            (int) ceil(count($captures) * 6.5 / 60)
        );
    }
    printf("\nDry run — nothing was written and nothing was deleted.\n");
    exit(0);
}

// ---------------------------------------------------------------------------
// A job needs an owner: the dispatcher stamps the authenticated identity onto
// it, and the API calls inside the job are authorised as that user.
// ---------------------------------------------------------------------------
$entityManager = $services->get('Omeka\EntityManager');
$repository = $entityManager->getRepository(User::class);

if (isset($options['user'])) {
    $user = $repository->findOneBy(['email' => $options['user']]);
    if (!$user) {
        fwrite(STDERR, sprintf("No user with email %s\n", $options['user']));
        exit(1);
    }
} else {
    $user = $repository->findOneBy(['role' => 'global_admin'], ['id' => 'ASC']);
    if (!$user) {
        fwrite(STDERR, "No global_admin user found; pass --user=EMAIL\n");
        exit(1);
    }
}

$services->get('Omeka\AuthenticationService')->getStorage()->write($user);
printf("Running as %s (%s)\n", $user->getName(), $user->getEmail());

$strategyName = $background
    ? 'Omeka\Job\DispatchStrategy\PhpCli'
    : 'Omeka\Job\DispatchStrategy\Synchronous';

printf(
    "Dispatching %s for item %d, prefix %s (%s, %s)\n",
    IngestInboxPages::class,
    $itemId,
    $prefix,
    $background ? 'background' : 'synchronous',
    $deleteAfter ? 'delete after ingest' : 'keep in inbox'
);

$job = $services->get('Omeka\Job\Dispatcher')->dispatch(
    IngestInboxPages::class,
    [
        'item_id' => $itemId,
        'prefix' => $prefix,
        'delete_after' => $deleteAfter,
    ],
    $services->get($strategyName)
);

printf("Job %d finished with status: %s\n", $job->getId(), $job->getStatus());

// The job's own log lines carry the per-capture detail; surface them here so a
// synchronous run is self-contained rather than sending you to the admin UI.
//
// `Job::getLog()` is a newline-joined **string**, not an array — `addLog()`
// appends with `.=`. The AmazonS3 store is chatty (four lines per capture:
// original plus three thumbnails), so only our own lines are shown; pass
// --verbose for everything.
$log = (string) ($job->getLog() ?? '');
if ($log !== '') {
    $verbose = array_key_exists('verbose', $options);
    foreach (explode(PHP_EOL, $log) as $line) {
        if ($line === '') {
            continue;
        }
        if ($verbose || str_contains($line, 'BulkPageIngest:')) {
            printf("  %s\n", $line);
        }
    }
}

exit($job->getStatus() === 'error' ? 1 : 0);
