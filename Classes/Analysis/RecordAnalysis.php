<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * SEO check of one detail page of a record (entry of RecordPages): everything comes from the rendered page – title,
 * description, robots and canonical are not fields of a page record here but of the record (or of the plugin's
 * template). Without the rendered page there is nothing to check (no fallback to content elements).
 */
final class RecordAnalysis
{
    /** Part of the state: a new version of the checks re-checks all detail pages. */
    public const RULES_VERSION = PageAnalysis::RULES_VERSION . '-r1';

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public function run(Site $site, array $entry, bool $persist = false, bool $useCache = true): array
    {
        $settings = Settings::forSite($site);
        $languageId = (int) $entry['language'];
        $state = self::state($entry);
        $content = GeneralUtility::makeInstance(ContentFetcher::class)->fetch($site, (int) $entry['detailPage'], $languageId, (string) $entry['url'], $state, $settings, $useCache, false);
        $repo = GeneralUtility::makeInstance(RecordResultRepository::class);
        $out = ['id' => $entry['id'], 'url' => $entry['url'], 'language' => $languageId, 'state' => $state];
        if (($content['source'] ?? '') !== 'frontend') {
            if ($persist) {
                $repo->save($site->getIdentifier(), $entry, [], 'error', $state, (string) $entry['title'], '', '', (string) ($content['fetchError'] ?? ''));
            }

            return $out + ['error' => 'fetch', 'fetchError' => (string) ($content['fetchError'] ?? '')];
        }
        $renderedTitle = (string) ($content['title'] ?? '');
        $description = (string) ($content['description'] ?? '');
        $path = (string) parse_url((string) $entry['url'], \PHP_URL_PATH);
        try {
            $langPath = rtrim((string) parse_url((string) $site->getLanguageById($languageId)->getBase(), \PHP_URL_PATH), '/');
        } catch (\Throwable) {
            $langPath = '';
        }
        if ($langPath !== '' && str_starts_with($path, $langPath . '/')) {
            $path = substr($path, \strlen($langPath));
        }
        $page = [
            'title' => $renderedTitle,
            'seo_title' => $renderedTitle,
            'description' => $description,
            'slug' => $path,
            'tx_mignutiseo_keyword' => '',
            'no_index' => 0,
            'no_follow' => 0,
            'canonical_link' => '',
            'og_title' => '',
            'og_image' => 0,
        ];
        $siteId = $site->getIdentifier();
        $duplicates = [
            'title' => $repo->duplicates($siteId, $languageId, 'seo_title', $renderedTitle, (string) $entry['id'], (string) $entry['url']),
            'description' => $repo->duplicates($siteId, $languageId, 'description', $description, (string) $entry['id'], (string) $entry['url']),
        ];
        $locale = '';
        try {
            $language = $site->getLanguageById($languageId);
            $locale = method_exists($language, 'getLocale') ? (string) $language->getLocale() : '';
        } catch (\Throwable) {
        }
        $result = GeneralUtility::makeInstance(Analyzer::class)->analyze($page, $content, $settings, $duplicates, [
            'url' => (string) $entry['url'],
            'german' => $locale === '' || str_starts_with(strtolower($locale), 'de'),
            'storedDescription' => $description,
            'record' => true,
        ]);
        $h1 = array_values(array_filter((array) ($content['h1'] ?? []), static fn ($t): bool => trim((string) $t) !== ''));
        $title = $h1 !== [] ? trim((string) $h1[0]) : ($entry['title'] !== '' ? (string) $entry['title'] : $renderedTitle);
        if ($persist) {
            $repo->save($siteId, $entry, $result, 'frontend', $state, $title, $renderedTitle, $description);
            // WORD-171 (Pro): links of the detail page (incoming links of pages, linked detail pages).
            if (\Mignuti\Seo\Feature::linking()) {
                GeneralUtility::makeInstance(\Mignuti\Seo\Linking\LinkGraph::class)->store($site, 0, (int) $entry['detailPage'], $languageId, $content, (string) $entry['id']);
            }
        }

        return $out + ['result' => $result, 'title' => $title, 'source' => 'frontend', 'settings' => $settings->all()];
    }

    /** @param array<string, mixed> $entry */
    public static function state(array $entry): string
    {
        return sha1((string) $entry['state'] . '|' . self::RULES_VERSION);
    }

    /** @param array<string, mixed>|null $stored */
    public static function isStale(?array $stored, array $entry): bool
    {
        return $stored === null || ($stored['state'] ?? '') !== self::state($entry) || (int) ($stored['analyzed'] ?? 0) < time() - 30 * 86400;
    }
}
