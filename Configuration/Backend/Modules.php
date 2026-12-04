<?php

declare(strict_types=1);

// Web → SEO-Ampel (with page tree). access "user": admins always, editors when granted in their backend group.
return [
    'web_mignutiseo' => [
        'parent' => 'web',
        'position' => ['after' => 'web_info'],
        'access' => 'user',
        // All workspaces (WORD-169): list editing writes through the DataHandler, so in a workspace it changes the
        // workspace version; checks and the traffic light stay those of the live pages.
        'workspaces' => '*',
        'iconIdentifier' => 'mignuti-seo-module',
        'path' => '/module/web/mignuti-seo',
        'labels' => 'LLL:EXT:mignuti_seo/Resources/Private/Language/locallang_mod.xlf',
        'routes' => [
            '_default' => [
                'target' => \Mignuti\Seo\Controller\ModuleController::class . '::handleRequest',
                'methods' => ['GET', 'POST'],
            ],
        ],
    ],
];
