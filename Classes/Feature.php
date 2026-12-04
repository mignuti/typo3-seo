<?php

declare(strict_types=1);

namespace Mignuti\Seo;

use Mignuti\Seo\License\License;

/**
 * Central switch for the functions of „Mignuti SEO + GEO Pro“ (epic WORD-166, licence WORD-167). Every Pro function
 * asks here, nowhere else; the answer comes from License (one key for SEO and GEO, checked offline). Without Pro the
 * functions are only switched off – data and settings stay. Free: the SEO traffic light with all checks, keyphrases,
 * Google preview, overview, CSV export.
 */
final class Feature
{
    /** Detail pages of records (site setting mignutiRecordPages): check, llms.txt, llms-full.txt. Pro. */
    public static function recordPagesEnabled(): bool
    {
        return License::pro();
    }

    // mig-word169:start
    /** Meta data (SEO title, description, focus keyword, noindex, OG) edited in the list of the module + CSV import. Pro. */
    public static function listEditingEnabled(): bool
    {
        return License::pro();
    }
    // mig-word169:end

    /** Redirect assistant: offer a redirect when a page is deleted, hidden or moved to another site; redirect check. Pro. */
    public static function redirectAssistantEnabled(): bool
    {
        return License::pro();
    }

    /** Orphaned pages, internal linking suggestions and cannibalisation list (WORD-171). Pro. */
    public static function linking(): bool
    {
        return License::pro();
    }

    /**
     * Up to four more keyphrases / synonyms per page and the most frequent terms (WORD-171). Free – the Pro list of
     * WORD-166 names linking hints, not keyphrases (Yoast offers several keyphrases for free as well).
     */
    public static function keyphrases(): bool
    {
        return true;
    }
}
