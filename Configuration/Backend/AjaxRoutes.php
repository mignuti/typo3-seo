<?php

declare(strict_types=1);

// Backend AJAX route: the URL carries the CSRF token of the backend user (built with UriBuilder).
return [
    'mignuti_seo_analyze' => [
        'path' => '/mignuti-seo/analyze',
        'target' => \Mignuti\Seo\Controller\AjaxController::class . '::analyzeAction',
        'methods' => ['POST'],
    ],
    'mignuti_seo_box' => [
        'path' => '/mignuti-seo/box',
        'target' => \Mignuti\Seo\Controller\AjaxController::class . '::boxAction',
        'methods' => ['POST'],
    ],
    // mig-word169:start – list editing of meta data (SEO module, Pro)
    'mignuti_seo_meta' => [
        'path' => '/mignuti-seo/meta',
        'target' => \Mignuti\Seo\Controller\AjaxController::class . '::metaAction',
        'methods' => ['POST'],
    ],
    // mig-word169:end
];
