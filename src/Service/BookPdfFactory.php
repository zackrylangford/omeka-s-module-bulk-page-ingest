<?php
namespace BulkPageIngest\Service;

use Aws\Lambda\LambdaClient;
use Interop\Container\ContainerInterface;
use Laminas\ServiceManager\Factory\FactoryInterface;
use Omeka\Service\Exception\RuntimeException;

class BookPdfFactory implements FactoryInterface
{
    public function __invoke(ContainerInterface $services, $requestedName, ?array $options = null)
    {
        if (!class_exists(LambdaClient::class)) {
            throw new RuntimeException(
                'BulkPageIngest needs aws-sdk-php, which the AmazonS3 module provides. '
                . 'Is the AmazonS3 module installed and active?'
            );
        }

        $config = $services->get('Config')['bulkpageingest'] ?? [];

        // Reuse the IIIF base the transcription module is already configured
        // with, so one setting drives every consumer of the Image API and there
        // is no second place to point at the wrong environment.
        $iiifBase = rtrim(
            (string) $services->get('Omeka\Settings')->get('transcription_manager_iiif_base', ''),
            '/'
        );
        if ($iiifBase === '') {
            throw new RuntimeException(
                'BulkPageIngest: no IIIF base configured. Set the IIIF Distribution Base URL '
                . 'in the Transcription Manager module configuration.'
            );
        }

        // No credentials passed: the instance role resolves over IMDS.
        $client = new LambdaClient([
            'version' => 'latest',
            'region' => $config['region'] ?? 'us-east-1',
        ]);

        // Per install, like the inbox bucket. Empty is a valid answer: the item
        // still ingests, it just gets no pre-built whole-book PDF — which is far
        // better than silently invoking another environment's builder and writing
        // into its bucket.
        $builder = \BulkPageIngest\Module::pdfBuilderFunction($services);
        if ($builder === '') {
            throw new RuntimeException(
                'BulkPageIngest: no whole-book PDF builder configured. Set it in '
                . 'Admin → Modules → Bulk Page Ingest → Configure, or leave it blank '
                . 'to skip PDF building.'
            );
        }

        return new BookPdf(
            $client,
            $builder,
            $iiifBase,
            $config['namespace'] ?? 'omeka'
        );
    }
}
