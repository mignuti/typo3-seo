<?php

declare(strict_types=1);

namespace Mignuti\Seo\License;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Licence of „Mignuti SEO + GEO Pro“ (WORD-167): one key for EXT:mignuti_seo and EXT:mignuti_geo.
 *
 * The key is checked offline – nothing is sent anywhere. Format: "MIGP1-<payload>.<signature>", both base64url; the
 * payload is JSON, the signature Ed25519 over "MIGP1-<payload>" (public key below, private key only at Mignuti Media).
 * Payload: v (1), id, p ("seo-geo"), t (site | agency | customer | trial), c (customer), d (domains; empty for agency),
 * n (instances, agency), i (issued, Y-m-d), e (expires, Y-m-d).
 *
 * Rules:
 *  - Development/Testing context and staging/local hosts (localhost, *.local, *.test, *.ddev.site, staging.*, *.qat.* …)
 *    get Pro without a key.
 *  - A domain matches itself and its subdomains ("example.org" covers "www.example.org"); "www." is ignored. The hosts checked
 *    are the current request host and the base hosts of all sites, so the backend may run on another domain.
 *  - After expiry every licence falls back to the free version: the extensions keep
 *    running, only the Pro functions switch off until the key is renewed.
 *  - Data and settings are never removed – without Pro the functions are only switched off.
 *
 * Source: EXT:mignuti_seo. EXT:mignuti_geo gets a copy from typo3/tools/sync-license.py – edit this file only.
 */
final class License
{
    public const EXT = 'mignuti_seo';
    public const OTHER_EXT = 'mignuti_geo';
    public const PRODUCT = 'seo-geo';
    public const PREFIX = 'MIGP1-';
    public const ENV = 'MIGNUTI_LICENSE_KEY';
    /** Release date of this version (informational since expiry always falls back to Free; set by the release). */
    public const RELEASED = '2026-12-06';
    /** Ed25519 public key (base64) of Mignuti Media for TYPO3 licences. */
    public const PUBLIC_KEY = 'CHQ6QyQ/nvCypCkeDTpkzpSJ++Cotqwbt8ppqGP2kVk=';

    public const STATUS_FREE = 'free';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_DEV = 'dev';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_OUTDATED = 'outdated';
    public const STATUS_TRIAL_ENDED = 'trial_ended';
    public const STATUS_DOMAIN = 'domain';
    public const STATUS_INVALID = 'invalid';
    public const STATUS_NO_SODIUM = 'no_sodium';

    private const DEV_SUFFIXES = ['localhost', 'local', 'test', 'example', 'invalid', 'ddev.site', 'lndo.site', 'docksal.site', 'docksal'];
    private const DEV_LABELS = ['staging', 'stage', 'stg', 'dev', 'develop', 'development', 'qat', 'qa', 'uat', 'test', 'testing', 'preview', 'sandbox'];

    /** @var array<string, mixed>|null */
    private static ?array $state = null;

    /** True when the Pro functions are available. */
    public static function pro(): bool
    {
        return self::state()['pro'];
    }

    /**
     * @return array{pro: bool, status: string, key: string, source: string, type: string, customer: string, domains: list<string>,
     *     instances: int, id: string, issued: string, expires: string, hosts: list<string>, matched: string, dev: bool}
     */
    public static function state(): array
    {
        return self::$state ??= self::evaluate(self::key(), self::hosts(), self::devContext(), date('Y-m-d'));
    }

    /** Forget the cached state (after saving a new key, in tests). */
    public static function reset(): void
    {
        self::$state = null;
    }

    /** @return array{0: string, 1: string} key and its source (env | mignuti_seo | mignuti_geo | '') */
    public static function keyWithSource(): array
    {
        $env = getenv(self::ENV);
        if (\is_string($env) && trim($env) !== '') {
            return [trim($env), 'env'];
        }
        foreach ([self::EXT, self::OTHER_EXT] as $ext) {
            $v = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][$ext]['licenseKey'] ?? '';
            if (\is_string($v) && trim($v) !== '') {
                return [trim($v), $ext];
            }
        }

        return ['', ''];
    }

    public static function key(): string
    {
        return self::keyWithSource()[0];
    }

    /**
     * Pure evaluation (unit tested).
     *
     * @param list<string> $hosts
     * @return array{pro: bool, status: string, key: string, source: string, type: string, customer: string, domains: list<string>,
     *     instances: int, id: string, issued: string, expires: string, hosts: list<string>, matched: string, dev: bool}
     */
    public static function evaluate(string $key, array $hosts, bool $devContext, string $today, ?string $publicKey = null, string $released = self::RELEASED): array
    {
        $hosts = array_values(array_unique(array_filter(array_map([self::class, 'normalizeHost'], $hosts))));
        $dev = $devContext || ($hosts !== [] && \count(array_filter($hosts, [self::class, 'isDevHost'])) === \count($hosts));
        $out = [
            'pro' => false, 'status' => self::STATUS_FREE, 'key' => $key, 'source' => '', 'type' => '', 'customer' => '',
            'domains' => [], 'instances' => 0, 'id' => '', 'issued' => '', 'expires' => '', 'hosts' => $hosts, 'matched' => '', 'dev' => $dev,
        ];
        if ($key !== '') {
            $payload = self::decode($key, $publicKey ?? self::PUBLIC_KEY, $error);
            if ($payload === null) {
                $out['status'] = $error;
            } else {
                $out['type'] = $payload['t'];
                $out['customer'] = $payload['c'];
                $out['domains'] = $payload['d'];
                $out['instances'] = $payload['n'];
                $out['id'] = $payload['id'];
                $out['issued'] = $payload['i'];
                $out['expires'] = $payload['e'];
                $matched = '';
                if ($payload['d'] === []) {
                    $matched = $payload['t'] === 'agency' ? '*' : '';
                } else {
                    foreach ($hosts as $h) {
                        foreach ($payload['d'] as $d) {
                            if (self::domainMatches($h, $d)) {
                                $matched = $h;
                                break 2;
                            }
                        }
                    }
                }
                $out['matched'] = $matched;
                $expired = $payload['e'] !== '' && $payload['e'] < $today;
                if ($matched === '') {
                    $out['status'] = self::STATUS_DOMAIN;
                } elseif (!$expired) {
                    $out['status'] = self::STATUS_ACTIVE;
                    $out['pro'] = true;
                } elseif ($payload['t'] === 'trial') {
                    $out['status'] = self::STATUS_TRIAL_ENDED;
                } else {
                    $out['status'] = self::STATUS_EXPIRED; // Pro ends with the licence – back to Free
                }
            }
        }
        if ($dev && !$out['pro']) {
            $out['pro'] = true;
            if ($out['status'] === self::STATUS_FREE) {
                $out['status'] = self::STATUS_DEV;
            }
        }

        return $out;
    }

    /**
     * @return array{v: int, id: string, p: string, t: string, c: string, d: list<string>, n: int, i: string, e: string}|null
     */
    public static function decode(string $key, string $publicKey, ?string &$error = null): ?array
    {
        $error = self::STATUS_INVALID;
        $key = preg_replace('/\s+/', '', $key) ?? '';
        if (!str_starts_with($key, self::PREFIX) || substr_count($key, '.') !== 1) {
            return null;
        }
        [$body, $sig] = explode('.', substr($key, \strlen(self::PREFIX)), 2);
        $json = self::b64d($body);
        $signature = self::b64d($sig);
        $pk = base64_decode($publicKey, true);
        if ($json === null || $signature === null || $pk === false) {
            return null;
        }
        if (!\function_exists('sodium_crypto_sign_verify_detached')) {
            $error = self::STATUS_NO_SODIUM;

            return null;
        }
        try {
            if (\strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES || \strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
                || !sodium_crypto_sign_verify_detached($signature, self::PREFIX . $body, $pk)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }
        $p = json_decode($json, true);
        if (!\is_array($p) || (int) ($p['v'] ?? 0) !== 1 || ($p['p'] ?? '') !== self::PRODUCT
            || !\in_array($p['t'] ?? '', ['site', 'agency', 'customer', 'trial'], true)) {
            return null;
        }
        $date = static fn ($v): string => \is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
        $domains = [];
        foreach ((array) ($p['d'] ?? []) as $d) {
            $d = self::normalizeHost((string) $d);
            if ($d !== '') {
                $domains[] = $d;
            }
        }
        $error = '';

        return [
            'v' => 1,
            'id' => (string) ($p['id'] ?? ''),
            'p' => self::PRODUCT,
            't' => (string) $p['t'],
            'c' => (string) ($p['c'] ?? ''),
            'd' => array_values(array_unique($domains)),
            'n' => max(0, (int) ($p['n'] ?? 0)),
            'i' => $date($p['i'] ?? ''),
            'e' => $date($p['e'] ?? ''),
        ];
    }

    /** Lower case, without scheme, port, path, trailing dot and leading "www.". */
    public static function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        if (str_contains($host, '://')) {
            $host = (string) parse_url($host, \PHP_URL_HOST);
        }
        $host = preg_replace('#[/?].*$#', '', $host) ?? '';
        if (str_starts_with($host, '[')) {
            $host = substr($host, 1, (int) strpos($host, ']') - 1);
        } elseif (substr_count($host, ':') === 1) {
            $host = explode(':', $host)[0];
        }
        $host = rtrim($host, '.');

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** "example.org" covers "example.org" and every subdomain of it. */
    public static function domainMatches(string $host, string $domain): bool
    {
        $host = self::normalizeHost($host);
        $domain = self::normalizeHost($domain);

        return $domain !== '' && ($host === $domain || str_ends_with($host, '.' . $domain));
    }

    /** Local and staging hosts – Pro is free there. Private IP addresses are not (intranets run in production). */
    public static function isDevHost(string $host): bool
    {
        $host = self::normalizeHost($host);
        if ($host === '' || $host === 'localhost' || $host === '::1' || str_starts_with($host, '127.')) {
            return true;
        }
        if (filter_var($host, \FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        foreach (self::DEV_SUFFIXES as $s) {
            if ($host === $s || str_ends_with($host, '.' . $s)) {
                return true;
            }
        }
        $labels = explode('.', $host);
        // Not the registrable part (last two labels): "staging.example.org", "example.qat.agency.dev" – but not "dev.to".
        foreach (\array_slice($labels, 0, max(0, \count($labels) - 2)) as $l) {
            if (\in_array($l, self::DEV_LABELS, true) || preg_match('/^(staging|stage|dev|test|qa)[0-9-]/', $l)) {
                return true;
            }
        }

        return false;
    }

    private static function devContext(): bool
    {
        try {
            $c = Environment::getContext();

            return $c->isDevelopment() || $c->isTesting();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> current request host + base hosts of all sites (all languages) */
    private static function hosts(): array
    {
        $hosts = [];
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $np = \is_object($request) && method_exists($request, 'getAttribute') ? $request->getAttribute('normalizedParams') : null;
        if ($np instanceof NormalizedParams && $np->getRequestHostOnly() !== '') {
            $hosts[] = $np->getRequestHostOnly();
        }
        try {
            foreach (GeneralUtility::makeInstance(SiteFinder::class)->getAllSites() as $site) {
                foreach ($site->getAllLanguages() as $lang) {
                    $h = $lang->getBase()->getHost();
                    if ($h !== '') {
                        $hosts[] = $h;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $hosts;
    }

    private static function b64d(string $s): ?string
    {
        if ($s === '' || preg_match('/[^A-Za-z0-9_-]/', $s)) {
            return null;
        }
        $r = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - \strlen($s) % 4) % 4), true);

        return $r === false ? null : $r;
    }
}
