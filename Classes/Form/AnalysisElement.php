<?php

declare(strict_types=1);

namespace Mignuti\Seo\Form;

use Mignuti\Seo\Analysis\Messages;
use Mignuti\Seo\Analysis\PixelWidth;
use Mignuti\Seo\Analysis\Settings;
use TYPO3\CMS\Backend\Form\Element\AbstractFormElement;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Page\JavaScriptModuleInstruction;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Page properties, tab SEO: traffic light, live Google snippet preview (desktop / mobile) and the checks with hints.
 * The markup is a shell; Resources/Public/JavaScript/analysis.js reads the form fields, updates the preview while
 * typing and asks the AJAX route for the checks (no inline script/style – backend CSP).
 */
final class AnalysisElement extends AbstractFormElement
{
    private function token(): string
    {
        $request = $this->data['request'] ?? ($GLOBALS['TYPO3_REQUEST'] ?? null);
        $protection = $request instanceof \Psr\Http\Message\ServerRequestInterface
            ? \Mignuti\Seo\Controller\AjaxController::formProtection($request)
            : \TYPO3\CMS\Core\FormProtection\FormProtectionFactory::get();

        return $protection->generateToken('mignuti_seo', 'analyze_ajax');
    }

    /** @return array<string, mixed> */
    public function render(): array
    {
        $result = $this->initializeResultArray();
        $row = $this->data['databaseRow'];
        $uid = (string) ($row['uid'] ?? '');
        $site = $this->data['site'] ?? null;
        $settings = Settings::forSite($site instanceof Site ? $site : null);
        $m = new Messages();

        $base = '';
        $siteName = '';
        if ($site instanceof Site) {
            $langId = (int) (\is_array($row['sys_language_uid'] ?? null) ? ($row['sys_language_uid'][0] ?? 0) : ($row['sys_language_uid'] ?? 0));
            try {
                $language = $site->getLanguageById($langId);
            } catch (\Throwable) {
                $language = $site->getDefaultLanguage();
            }
            $base = rtrim((string) $language->getBase(), '/');
            $siteName = method_exists($language, 'getWebsiteTitle') ? (string) $language->getWebsiteTitle() : '';
            $siteName = $siteName !== '' ? $siteName : (string) ($site->getConfiguration()['websiteTitle'] ?? '');
        }
        $fields = [];
        foreach (['title', 'seo_title', 'description', 'slug', 'tx_mignutiseo_keyword', 'no_index', 'no_follow', 'canonical_link', 'og_title', 'og_description', 'tx_mignutiseo_keyphrases' /* WORD-171 */] as $f) {
            $fields[$f] = 'data[pages][' . $uid . '][' . $f . ']';
        }
        $labels = [];
        foreach (['status.good', 'status.ok', 'status.bad', 'status.none', 'status.skip', 'status.checking', 'status.error', 'ui.refresh',
            'ui.desktop', 'ui.mobile', 'ui.preview', 'ui.titleMeter', 'ui.descriptionMeter', 'ui.unsaved', 'ui.score', 'ui.showGood',
            'ui.hint', 'ui.checks', 'ui.noDescription', 'ui.untitled', 'icon.good', 'icon.ok', 'icon.bad', 'icon.info', 'ui.region', 'ui.previewOf'] as $k) {
            $labels[$k] = $m->label($k);
        }
        $ajax = (string) GeneralUtility::makeInstance(UriBuilder::class)->buildUriFromRoute('ajax_mignuti_seo_analyze');
        $attrs = [
            'class' => 'mseo',
            'data-mseo' => '1',
            'data-url' => $ajax,
            'data-uid' => $uid,
            'data-token' => $this->token(),
            'data-fields' => (string) json_encode($fields),
            'data-widths' => (string) json_encode(PixelWidth::table(), \JSON_UNESCAPED_UNICODE),
            'data-settings' => (string) json_encode([
                'titleMaxPixels' => $settings->int('titleMaxPixels'),
                'titleMinChars' => $settings->int('titleMinChars'),
                'titleMaxChars' => $settings->int('titleMaxChars'),
                'descriptionMaxPixels' => $settings->int('descriptionMaxPixels'),
                'descriptionMaxPixelsMobile' => $settings->int('descriptionMaxPixelsMobile'),
                'descriptionMinChars' => $settings->int('descriptionMinChars'),
                'descriptionMaxChars' => $settings->int('descriptionMaxChars'),
            ]),
            'data-labels' => (string) json_encode($labels, \JSON_UNESCAPED_UNICODE),
            'data-base' => $base,
            'data-site-name' => $siteName,
            'role' => 'region',
            'aria-label' => $labels['ui.region'],
        ];
        $html = '<div class="formengine-field-item t3js-formengine-field-item"><div';
        foreach ($attrs as $name => $value) {
            $html .= ' ' . $name . '="' . htmlspecialchars($value, \ENT_QUOTES) . '"';
        }
        $html .= '><p class="mseo-loading">' . htmlspecialchars($labels['status.checking']) . '</p></div></div>';
        $result['html'] = $html;
        $result['stylesheetFiles'][] = 'EXT:mignuti_seo/Resources/Public/Css/seo.css';
        $result['javaScriptModules'][] = JavaScriptModuleInstruction::create('@mignuti/seo/analysis.js');

        return $result;
    }
}
