<?php

declare(strict_types=1);

return [
    'frontend' => [
        'mignuti/seo/preview-access' => [
            'target' => \Mignuti\Seo\Middleware\PreviewAccess::class,
            'after' => ['typo3/cms-frontend/backend-user-authentication'],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
    ],
];
