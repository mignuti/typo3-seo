<?php

declare(strict_types=1);

// SEO-Ampel → Weiterleitungen (redirect assistant, WORD-170). Access is checked in the controller (module web_mignutiseo).
return [
    'mignuti_seo_redirects' => [
        'path' => '/mignuti-seo/redirects',
        'target' => \Mignuti\Seo\Controller\RedirectController::class . '::handleRequest',
        'methods' => ['GET', 'POST'],
    ],
];
