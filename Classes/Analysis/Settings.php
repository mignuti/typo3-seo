<?php

declare(strict_types=1);

namespace Mignuti\Seo\Analysis;

use Mignuti\Seo\Backend\SiteConstants;
use TYPO3\CMS\Core\Site\Entity\Site;

/**
 * Thresholds of the checks. Order: defaults ← site settings (mignutiSeo.*, settings.yaml or site set) ←
 * TypoScript constants (plugin.tx_mignutiseo.*, also from a site package via @import). The customer's SEO rules
 * go there, no code changes.
 */
final class Settings
{
    public const DEFAULTS = [
        'titleMinChars' => 30,
        'titleMaxChars' => 60,
        'titleMaxPixels' => 600,
        'descriptionMinChars' => 120,
        'descriptionMaxChars' => 160,
        'descriptionMaxPixels' => 920,
        'descriptionMaxPixelsMobile' => 680,
        'minWords' => 300,
        'keywordDensityMin' => 0.5,
        'keywordDensityMax' => 3.0,
        'introWords' => 100,
        'maxSentenceWords' => 20,
        'longSentenceShare' => 25,
        'fleschGood' => 50,
        'fleschOk' => 30,
        'passiveShare' => 15,
        'slugMaxChars' => 75,
        'minInternalLinks' => 1,
        'minExternalLinks' => 0,
        'requireKeyword' => 0,
        'requireOgImage' => 1,
        'contentSelector' => 'main',
        'doktypes' => '1',
        'scoreGood' => 75,
        'scoreOk' => 50,
        'stopwords' => 'der,die,das,und,oder,aber,ein,eine,einer,eines,einem,einen,mit,von,zu,zum,zur,im,in,am,an,auf,für,fuer,bei,aus,the,and,of,for,a,an,to',
    ];

    /** @var array<string, int|float|string> */
    private array $values;

    /** @param array<string, mixed> $overrides */
    private function __construct(array $overrides)
    {
        $values = self::DEFAULTS;
        foreach ($overrides as $key => $value) {
            if (!\array_key_exists($key, self::DEFAULTS) || $value === null || $value === '' || \is_array($value)) {
                continue;
            }
            $default = self::DEFAULTS[$key];
            $values[$key] = \is_int($default) ? (int) $value : (\is_float($default) ? (float) str_replace(',', '.', (string) $value) : (string) $value);
        }
        $this->values = $values;
    }

    /** @var array<string, self> */
    private static array $cache = [];

    public static function forSite(?Site $site): self
    {
        if ($site === null) {
            return new self([]);
        }
        $id = $site->getIdentifier();
        if (isset(self::$cache[$id])) {
            return self::$cache[$id];
        }
        $overrides = self::siteSettings($site);
        foreach (SiteConstants::forSite($site) ?? [] as $key => $value) {
            $overrides[$key] = $value;
        }

        return self::$cache[$id] = new self($overrides);
    }

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        return new self($values);
    }

    /** @return array<string, mixed> */
    private static function siteSettings(Site $site): array
    {
        $out = [];
        try {
            if (method_exists($site, 'getSettings')) {
                $settings = $site->getSettings();
                foreach (array_keys(self::DEFAULTS) as $key) {
                    if ($settings->has('mignutiSeo.' . $key)) {
                        $out[$key] = $settings->get('mignutiSeo.' . $key);
                    }
                }
            }
        } catch (\Throwable) {
        }
        $raw = $site->getConfiguration()['settings']['mignutiSeo'] ?? null;
        if (\is_array($raw)) {
            foreach ($raw as $key => $value) {
                $out[$key] ??= $value;
            }
        }

        return $out;
    }

    public function int(string $key): int
    {
        return (int) $this->values[$key];
    }

    public function float(string $key): float
    {
        return (float) $this->values[$key];
    }

    public function string(string $key): string
    {
        return (string) $this->values[$key];
    }

    /** @return list<int> */
    public function doktypes(): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $this->string('doktypes')))));
    }

    /** @return list<string> */
    public function stopwords(): array
    {
        return array_values(array_filter(array_map(static fn (string $w): string => mb_strtolower(trim($w)), explode(',', $this->string('stopwords')))));
    }

    /** @return array<string, int|float|string> */
    public function all(): array
    {
        return $this->values;
    }
}
