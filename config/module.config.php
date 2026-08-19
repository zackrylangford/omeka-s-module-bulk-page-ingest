<?php
namespace BulkPageIngest;

return [
    'controllers' => [
        'invokables' => [
            'BulkPageIngest\\Controller\\Admin\\Upload' => Controller\Admin\UploadController::class,
        ],
    ],

    'router' => [
        'routes' => [
            'admin' => [
                'child_routes' => [
                    'bulk-page-ingest' => [
                        'type' => 'Segment',
                        'options' => [
                            // Scoped to an item: captures always land on one item,
                            // and the id is what the inbox prefix is built from.
                            'route' => '/bulk-page-ingest/item/:item-id',
                            'constraints' => ['item-id' => '\\d+'],
                            'defaults' => [
                                '__NAMESPACE__' => 'BulkPageIngest\\Controller\\Admin',
                                'controller' => 'Upload',
                                'action' => 'index',
                            ],
                        ],
                        'may_terminate' => true,
                        'child_routes' => [
                            'presign' => [
                                'type' => 'Literal',
                                'options' => ['route' => '/presign', 'defaults' => ['action' => 'presign']],
                            ],
                            'start' => [
                                'type' => 'Literal',
                                'options' => ['route' => '/start', 'defaults' => ['action' => 'start']],
                            ],
                            'status' => [
                                'type' => 'Literal',
                                'options' => ['route' => '/status', 'defaults' => ['action' => 'status']],
                            ],
                            'staged' => [
                                'type' => 'Literal',
                                'options' => ['route' => '/staged', 'defaults' => ['action' => 'staged']],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ],

    'view_manager' => [
        'template_path_stack' => [
            OMEKA_PATH . '/modules/BulkPageIngest/view',
        ],
    ],

    'service_manager' => [
        'factories' => [
            Service\InboxClient::class => Service\InboxClientFactory::class,
            Service\BookPdf::class => Service\BookPdfFactory::class,
        ],
    ],

    /**
     * Where captures are staged between the browser and Omeka.
     *
     * The bucket is deliberately not part of any CloudFormation stack that this
     * module would update, so that tearing a stack down cannot destroy staged
     * captures. `template.yaml` creates it as its own stack.
     * **The bucket and the PDF builder are not named here.** They live in Omeka
     * settings, per install, set from the module's configuration page — see
     * BulkPageIngest\Module. They used to be `getenv() ?: <dev value>`, which
     * meant a production server with those variables unset silently used dev
     * infrastructure and looked healthy doing it.
     *
     * The two keys remain, empty, purely so a container-style deployment can
     * inject them through config; settings win when both are present.
     */
    'bulkpageingest' => [
        'bucket' => getenv('BULK_INGEST_BUCKET') ?: '',
        'region' => getenv('AWS_REGION') ?: 'us-east-1',

        /**
         * Lifetime of the presigned GET the ingester downloads through.
         *
         * Presigned URLs are minted **immediately before** each media is
         * created, not in a batch up front, so this only has to outlive one
         * page's ingest (~5-8 s measured). Fifteen minutes is generous slack
         * for a slow thumbnail, and short enough that a URL captured in a log
         * is inert long before anyone reads it.
         */
        'presign_ttl' => 900,

        /**
         * The whole-book PDF builder.
         *
         * Pre-generated at ingest rather than on demand: a patron who clicks
         * Download and waits a minute leaves. Storage is pennies — only
         * page-image books need one, and a PDF-sourced book already has its
         * original file to hand over.
         */
        'pdf_builder_function' => getenv('BULK_PDF_BUILDER_FUNCTION') ?: '',
        'iiif_base' => getenv('IIIF_BASE') ?: '',
        'namespace' => getenv('IIIF_NAMESPACE') ?: 'omeka',
    ],
];
