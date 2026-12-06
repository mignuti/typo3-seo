<?php

declare(strict_types=1);

namespace Mignuti\Seo\License;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\FormProtection\AbstractFormProtection;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Licence card at the end of the backend modules of EXT:mignuti_seo and EXT:mignuti_geo: status, expiry, domains and –
 * for system maintainers – a field to enter or remove the key (written to the extension configuration of both
 * extensions, so one key serves both). Without Pro: a short factual note which functions the key unlocks.
 *
 * Source: EXT:mignuti_seo. EXT:mignuti_geo gets a copy from typo3/tools/sync-license.py – edit this file only.
 */
final class LicensePanel
{
    public const TOKEN_FORM = 'mignuti_license';
    public const ACTION = 'license';
    private const XLF = 'LLL:EXT:mignuti_seo/Resources/Private/Language/license.xlf:';
    private const SLUG = 'seo';
    /** true once license.mignuti.com is live (Go-live OK by Eduard) – then the card links straight to the shop. */
    public const SHOP_LIVE = false;
    private const SHOP_URL = 'https://license.mignuti.com/%s/buy/typo3-seo-geo';
    /** Result codes of handle(). */
    public const RESULTS = ['saved', 'removed', 'token', 'denied', 'format', 'failed'];

    /** Pro functions of the bundle (label keys), shown in the note. */
    private const FEATURES = ['feature.records', 'feature.listEdit', 'feature.redirects', 'feature.linking', 'feature.geoLight', 'feature.stats'];

    /**
     * Handles the POST of the key form. Returns null when the request is not for the licence form.
     *
     * @param array<string, mixed> $params
     * @return string|null result code (saved | removed | token | denied | format | failed) for vars(), via redirect
     */
    public static function handle(array $params, AbstractFormProtection $protection): ?string
    {
        if ((string) ($params['action'] ?? '') !== self::ACTION) {
            return null;
        }
        if (!$protection->validateToken((string) ($params['formToken'] ?? ''), self::TOKEN_FORM, 'save')) {
            return 'token';
        }
        if (!self::mayEdit()) {
            return 'denied';
        }
        $key = preg_replace('/\s+/', '', (string) ($params['licenseKey'] ?? '')) ?? '';
        if (mb_strlen($key) > 4000 || ($key !== '' && !str_starts_with($key, License::PREFIX))) {
            return 'format';
        }
        $config = GeneralUtility::makeInstance(ExtensionConfiguration::class);
        try {
            foreach ([License::EXT, License::OTHER_EXT] as $ext) {
                if (!ExtensionManagementUtility::isLoaded($ext)) {
                    continue;
                }
                $current = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][$ext] ?? [];
                $current = \is_array($current) ? $current : [];
                $current['licenseKey'] = $key;
                $config->set($ext, $current);
                $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][$ext]['licenseKey'] = $key;
            }
        } catch (\Throwable) {
            return 'failed';
        }
        License::reset();

        return $key === '' ? 'removed' : 'saved';
    }

    /**
     * Variables for the template ({lic.…}).
     *
     * @param string $result code from handle() (query parameter "lic" after the redirect)
     * @return array<string, mixed>
     */
    public static function vars(AbstractFormProtection $protection, string $result = ''): array
    {
        $s = License::state();
        [, $source] = License::keyWithSource();
        $de = ($GLOBALS['LANG'] ?? null) instanceof LanguageService && $GLOBALS['LANG']->lang === 'de';
        $utm = 'utm_source=typo3-' . self::SLUG . '&utm_medium=backend&utm_campaign=license';
        $status = $s['status'];
        $statusText = self::t('status.' . ($status === License::STATUS_ACTIVE && $s['expires'] === '' ? 'active_unlimited' : $status));
        if (\in_array($status, [License::STATUS_ACTIVE, License::STATUS_EXPIRED, License::STATUS_OUTDATED, License::STATUS_TRIAL_ENDED], true) && $s['expires'] !== '') {
            $statusText = sprintf($statusText, self::date($s['expires'], $de));
        }
        $key = $s['key'];

        return [
            'pro' => $s['pro'],
            'status' => $status,
            'statusText' => $statusText,
            'good' => \in_array($status, [License::STATUS_ACTIVE, License::STATUS_DEV], true),
            'tone' => \in_array($status, [License::STATUS_ACTIVE, License::STATUS_DEV], true) ? 'good' : ($s['pro'] ? 'warn' : 'off'),
            'open' => !$s['pro'] || $result !== '',
            'hasKey' => $key !== '',
            'keyMasked' => $key === '' ? '' : substr($key, 0, 14) . '…' . substr($key, -6),
            'fromEnv' => $source === 'env',
            'type' => $s['type'] !== '' ? self::t('type.' . $s['type']) : '',
            'customer' => $s['customer'],
            'domains' => $s['domains'] === [] ? ($s['type'] === 'agency' ? self::t('domains.any') : '') : implode(', ', $s['domains']),
            'instances' => $s['type'] === 'agency' ? $s['instances'] : 0,
            'expires' => $s['expires'] !== '' ? self::date($s['expires'], $de) : ($s['type'] !== '' ? self::t('expires.unlimited') : ''),
            'id' => $s['id'],
            'hosts' => implode(', ', $s['hosts']),
            'dev' => $s['dev'],
            'canEdit' => self::mayEdit() && $source !== 'env',
            'token' => $protection->generateToken(self::TOKEN_FORM, 'save'),
            'action' => self::ACTION,
            'saved' => \in_array($result, self::RESULTS, true) ? ['ok' => \in_array($result, ['saved', 'removed'], true), 'message' => self::t('save.' . $result)] : null,
            'features' => array_map(static fn (string $f): string => self::t($f), self::FEATURES),
            'shop' => self::SHOP_LIVE
                ? sprintf(self::SHOP_URL, $de ? 'de' : 'en') . '?' . $utm
                : 'https://mignuti.com' . ($de ? '/de/plugins/' . self::SLUG . '/' : '/plugins/' . self::SLUG . '/') . '?' . $utm . '#editions',
            'l' => [
                'title' => self::t('title'),
                'proNote' => self::t('proNote'),
                'proLocked' => self::t('proLocked'),
                'shop' => self::t('shop'),
                'newtab' => self::t('newtab'),
                'key' => self::t('key'),
                'keyHelp' => self::t('keyHelp'),
                'save' => self::t('save'),
                'remove' => self::t('remove'),
                'type' => self::t('field.type'),
                'customer' => self::t('field.customer'),
                'domains' => self::t('field.domains'),
                'instances' => self::t('field.instances'),
                'expires' => self::t('field.expires'),
                'id' => self::t('field.id'),
                'hosts' => self::t('field.hosts'),
                'fromEnv' => self::t('fromEnv'),
                'onlyMaintainer' => self::t('onlyMaintainer'),
                'dev' => self::t('dev'),
                'privacy' => self::t('privacy'),
            ],
        ];
    }

    public static function t(string $key): string
    {
        $lang = $GLOBALS['LANG'] ?? null;

        return $lang instanceof LanguageService ? (string) $lang->sL(self::XLF . $key) : $key;
    }

    private static function mayEdit(): bool
    {
        $user = $GLOBALS['BE_USER'] ?? null;

        return $user instanceof BackendUserAuthentication && $user->isAdmin() && $user->isSystemMaintainer();
    }

    private static function date(string $ymd, bool $de): string
    {
        $t = strtotime($ymd);

        return $t === false ? $ymd : date($de ? 'd.m.Y' : 'Y-m-d', $t);
    }
}
