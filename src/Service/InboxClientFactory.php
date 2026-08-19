<?php
namespace BulkPageIngest\Service;

use Aws\S3\S3Client;
use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Omeka\Service\Exception\RuntimeException;

class InboxClientFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        // aws-sdk-php is vendored by the AmazonS3 module, which autoloads it at
        // bootstrap. Say so plainly rather than letting PHP emit "Class
        // Aws\S3\S3Client not found" from somewhere deep in a job.
        if (!class_exists(S3Client::class)) {
            throw new RuntimeException(
                'BulkPageIngest needs aws-sdk-php, which the AmazonS3 module provides. '
                . 'Is the AmazonS3 module installed and active?'
            );
        }

        $config = $services->get('Config')['bulkpageingest'] ?? [];

        // Per install, from the module's configuration page — never a default.
        // A wrong-but-plausible bucket is the failure this module has to avoid:
        // uploads would land in another environment's inbox and succeed.
        $bucket = \BulkPageIngest\Module::inboxBucket($services);
        if ($bucket === '') {
            throw new RuntimeException(
                'BulkPageIngest: no inbox bucket configured. Set it in '
                . 'Admin → Modules → Bulk Page Ingest → Configure.'
            );
        }

        // No credentials passed: the default provider chain resolves the EC2
        // instance role over IMDS, so no keys live on the box.
        $client = new S3Client([
            'version' => 'latest',
            'region' => $config['region'] ?? 'us-east-1',
        ]);

        return new InboxClient($client, $bucket, (int) ($config['presign_ttl'] ?? 900));
    }
}
