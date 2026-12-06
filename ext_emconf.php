<?php

/**
 * Extension Manager configuration for "mignuti_seo".
 */
$EM_CONF['mignuti_seo'] = [
    'title' => 'Mignuti SEO',
    'description' => 'SEO traffic light for editors: checks title, meta description, focus keyword, headings, text length, image alt texts, links, URL slug, robots/canonical, Open Graph and German readability (Flesch-Amstad) of the rendered page, with a live Google snippet preview in the page properties, a summary in the page module and a backend overview of all pages with CSV export. Thresholds via site settings or TypoScript constants. No external requests. Pro functions (detail pages of records, list editing with CSV import, redirect assistant, internal linking) with a Mignuti SEO + GEO Pro licence key, checked offline.',
    'category' => 'be',
    'author' => 'Mignuti Media (Eduard Ditler)',
    'author_email' => 'media@mignuti.com',
    'author_company' => 'Mignuti Media',
    'state' => 'stable',
    'version' => '1.4.1',
    'constraints' => [
        'depends' => [
            'typo3' => '12.4.0-14.3.99',
            'seo' => '12.4.0-14.3.99',
            'php' => '8.1.0-8.5.99',
        ],
        'conflicts' => [],
        'suggests' => [
            'redirects' => '12.4.0-14.3.99', // redirect assistant (WORD-170)
        ],
    ],
    'autoload' => [
        'psr-4' => ['Mignuti\\Seo\\' =>'Classes/'],
    ],
];
