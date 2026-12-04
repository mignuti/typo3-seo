<?php

declare(strict_types=1);

namespace Mignuti\Seo\Redirect;

use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Texts of the redirect assistant (own language file, so the assistant stays separate from the analysis texts).
 */
final class Labels
{
    public const LL = 'LLL:EXT:mignuti_seo/Resources/Private/Language/redirects.xlf:';

    public static function get(string $key, mixed ...$args): string
    {
        $lang = $GLOBALS['LANG'] ?? null;
        if (!$lang instanceof LanguageService) {
            $lang = GeneralUtility::makeInstance(LanguageServiceFactory::class)->create('default');
        }
        $text = (string) $lang->sL(self::LL . $key);
        if ($text === '') {
            $text = $key;
        }
        if ($args !== []) {
            try {
                $text = vsprintf($text, array_map(static fn ($a): string => (string) $a, $args));
            } catch (\Throwable) {
            }
        }

        return $text;
    }
}
