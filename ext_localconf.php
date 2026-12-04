<?php

declare(strict_types=1);

defined('TYPO3') or die();

// FormEngine element: traffic light + snippet preview in the page properties (tab SEO).
$GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['nodeRegistry'][1764806400] = [
    'nodeName' => 'mignutiSeoAnalysis',
    'priority' => 40,
    'class' => \Mignuti\Seo\Form\AnalysisElement::class,
];

// Extracted page content (rendered HTML → text, headings, images, links), keyed by page state. File backend: no table.
$GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['mignuti_seo'] ??= [
    'frontend' => \TYPO3\CMS\Core\Cache\Frontend\VariableFrontend::class,
    'backend' => \TYPO3\CMS\Core\Cache\Backend\FileBackend::class,
    'options' => ['defaultLifetime' => 3600],
    'groups' => ['pages'],
];

// --- Redirect assistant (WORD-170, Pro): remember the addresses of pages before delete / hide / move to another
// site and offer a core redirect afterwards (Web → SEO-Ampel → Weiterleitungen).
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['mignuti_seo_redirects'] = \Mignuti\Seo\Hook\RedirectHintHook::class;
$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass']['mignuti_seo_redirects'] = \Mignuti\Seo\Hook\RedirectHintHook::class;
