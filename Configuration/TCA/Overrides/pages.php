<?php

declare(strict_types=1);

defined('TYPO3') or die();

// Fields of Mignuti SEO in the palette "seo" of the core extension seo (tab SEO): focus keyword, "do not rate" and
// the analysis (traffic light + snippet preview). Title/description/robots/canonical/OG are the core fields.
$ll = 'LLL:EXT:mignuti_seo/Resources/Private/Language/locallang_db.xlf:';
\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addTCAcolumns('pages', [
    'tx_mignutiseo_keyword' => [
        'exclude' => true,
        'label' => $ll . 'pages.tx_mignutiseo_keyword',
        'description' => $ll . 'pages.tx_mignutiseo_keyword.description',
        'config' => [
            'type' => 'input',
            'size' => 40,
            'max' => 255,
            'eval' => 'trim',
        ],
    ],
    'tx_mignutiseo_skip' => [
        'exclude' => true,
        'label' => $ll . 'pages.tx_mignutiseo_skip',
        'description' => $ll . 'pages.tx_mignutiseo_skip.description',
        'config' => [
            'type' => 'check',
            'renderType' => 'checkboxToggle',
            'default' => 0,
        ],
    ],
    'tx_mignutiseo_analysis' => [
        'exclude' => true,
        'label' => $ll . 'pages.tx_mignutiseo_analysis',
        'config' => [
            'type' => 'none',
            'renderType' => 'mignutiSeoAnalysis',
        ],
    ],
]);
\TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addFieldsToPalette(
    'pages',
    'seo',
    '--linebreak--, tx_mignutiseo_keyword, tx_mignutiseo_skip, --linebreak--, tx_mignutiseo_analysis',
    'after:description'
);

// WORD-171 (Pro): up to four more keyphrases / synonyms, one per line.
if (\Mignuti\Seo\Feature::keyphrases()) {
    \TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addTCAcolumns('pages', [
        'tx_mignutiseo_keyphrases' => [
            'exclude' => true,
            'label' => 'LLL:EXT:mignuti_seo/Resources/Private/Language/locallang_pro.xlf:pages.tx_mignutiseo_keyphrases',
            'description' => 'LLL:EXT:mignuti_seo/Resources/Private/Language/locallang_pro.xlf:pages.tx_mignutiseo_keyphrases.description',
            'config' => [
                'type' => 'text',
                'rows' => 3,
                'cols' => 40,
                'max' => 500,
            ],
        ],
    ]);
    \TYPO3\CMS\Core\Utility\ExtensionManagementUtility::addFieldsToPalette('pages', 'seo', 'tx_mignutiseo_keyphrases', 'after:tx_mignutiseo_keyword');
}
