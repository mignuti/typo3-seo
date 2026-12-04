<?php

declare(strict_types=1);

namespace Mignuti\Seo\EventListener;

use Mignuti\Seo\Analysis\LiveRecords;
use Mignuti\Seo\Analysis\Messages;
use Mignuti\Seo\Analysis\PageAnalysis;
use Mignuti\Seo\Analysis\ResultRepository;
use Mignuti\Seo\Analysis\Settings;
use Mignuti\Seo\Controller\AjaxController;
use TYPO3\CMS\Backend\Controller\Event\ModifyPageLayoutContentEvent;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Page module: compact traffic light above the content with the most important open points and links to the page
 * properties (tab SEO) and the overview. The page module never waits for a check: a result older than the page or
 * its content is shown as „checking again“ and renewed in the background (AJAX), then the box is replaced.
 */
final class PageModuleHeader
{
    public function __invoke(ModifyPageLayoutContentEvent $event): void
    {
        try {
            $html = $this->box($event);
        } catch (\Throwable) {
            $html = '';
        }
        if ($html !== '') {
            GeneralUtility::makeInstance(PageRenderer::class)->addCssFile('EXT:mignuti_seo/Resources/Public/Css/seo.css');
            $event->addHeaderContent($html);
        }
    }

    private function box(ModifyPageLayoutContentEvent $event): string
    {
        $request = $event->getRequest();
        $id = (int) ($request->getQueryParams()['id'] ?? 0);
        if ($id <= 0) {
            return '';
        }
        $language = 0;
        $moduleData = $request->getAttribute('moduleData');
        if (\is_object($moduleData) && method_exists($moduleData, 'get')) {
            $language = (int) $moduleData->get('language', 0);
        }
        $uid = $id;
        if ($language > 0) {
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable('pages');
            $qb->select('uid')->from('pages')->where(
                $qb->expr()->eq('l10n_parent', $qb->createNamedParameter($id, Connection::PARAM_INT)),
                $qb->expr()->eq('sys_language_uid', $qb->createNamedParameter($language, Connection::PARAM_INT))
            );
            LiveRecords::add($qb, 'pages');
            $translated = $qb->executeQuery()->fetchOne();
            $uid = $translated ? (int) $translated : $id;
        }
        if (!AjaxController::mayRead($uid)) {
            return '';
        }
        // Pages that are not rated (folders, shortcuts, „do not rate“) get no box and no background check.
        $record = BackendUtility::getRecord('pages', $uid, 'uid,doktype,tx_mignutiseo_skip');
        try {
            $settings = Settings::forSite(GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($id));
        } catch (\Throwable) {
            return '';
        }
        if (!\is_array($record) || (int) $record['tx_mignutiseo_skip'] === 1 || !\in_array((int) $record['doktype'], $settings->doktypes(), true)) {
            return '';
        }
        $stored = GeneralUtility::makeInstance(ResultRepository::class)->get($uid);
        $stale = GeneralUtility::makeInstance(PageAnalysis::class)->isStale($uid, $stored);
        $html = self::render($uid, $id, $stored, (string) $request->getUri(), $stale ? ($stored === null ? 'first' : 'updating') : '');
        if ($stale) {
            GeneralUtility::makeInstance(PageRenderer::class)->loadJavaScriptModule('@mignuti/seo/box.js');
        }

        return $html;
    }

    /**
     * The box. $pending = '' (current), 'updating' (old result, renewal running) or 'first' (never checked).
     *
     * @param array<string, mixed>|null $stored
     */
    public static function render(int $uid, int $id, ?array $stored, string $returnUrl, string $pending = ''): string
    {
        $m = new Messages();
        $uriBuilder = GeneralUtility::makeInstance(UriBuilder::class);
        $edit = (string) $uriBuilder->buildUriFromRoute('record_edit', ['edit' => ['pages' => [$uid => 'edit']], 'returnUrl' => $returnUrl]);
        $overview = (string) $uriBuilder->buildUriFromRoute('web_mignutiseo', ['id' => $id]);
        $status = $stored !== null ? (string) $stored['status'] : 'none';
        $attrs = '';
        if ($pending !== '') {
            $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
            $token = $request instanceof \Psr\Http\Message\ServerRequestInterface ? AjaxController::formProtection($request)->generateToken('mignuti_seo', 'analyze_ajax') : '';
            $attrs = ' data-mseo-box="' . htmlspecialchars((string) $uriBuilder->buildUriFromRoute('ajax_mignuti_seo_box')) . '"'
                . ' data-uid="' . $uid . '" data-id="' . $id . '" data-token="' . htmlspecialchars($token) . '"'
                . ' data-return-url="' . htmlspecialchars($returnUrl) . '" data-failed="' . htmlspecialchars($m->label('box.failed')) . '" aria-busy="true"';
        }
        $h = '<div class="mseo-box mseo-box--' . htmlspecialchars($status) . ($pending !== '' ? ' mseo-box--pending' : '') . '" role="status"' . $attrs . '>';
        $h .= '<span class="mseo-light mseo-light--' . htmlspecialchars($pending === 'first' ? 'checking' : $status) . '" aria-hidden="true"><span class="mseo-lamp mseo-lamp--bad"></span><span class="mseo-lamp mseo-lamp--ok"></span><span class="mseo-lamp mseo-lamp--good"></span></span>';
        $h .= '<div class="mseo-box-text">';
        if ($stored === null) {
            $h .= '<p class="mseo-box-title">' . htmlspecialchars($m->label('box.first')) . '</p>';
        } else {
            $h .= '<p class="mseo-box-title">' . htmlspecialchars($m->label('box.title', $m->status($status), (int) $stored['score'])) . '</p>';
            $h .= '<span class="mseo-small">' . htmlspecialchars($pending === 'updating' ? $m->label('box.updating')
                : $m->label('summary', (int) $stored['problems'], (int) $stored['improvements']) . ' · ' . $m->label('box.analyzed', BackendUtility::datetime((int) $stored['analyzed']))) . '</span>';
            $open = array_values(array_filter($m->checks($stored['checks']), static fn (array $c): bool => $c['status'] === 'bad' || $c['status'] === 'ok'));
            $icons = ['good' => '✓', 'ok' => '!', 'bad' => '✕', 'info' => 'i'];
            if ($open !== []) {
                $h .= '<ul>';
                foreach (\array_slice($open, 0, 4) as $c) {
                    $h .= '<li><span class="mseo-icon mseo-icon--' . htmlspecialchars($c['status']) . '" aria-hidden="true">' . $icons[$c['status']] . '</span><span><span class="visually-hidden">' . htmlspecialchars($m->label('icon.' . $c['status'])) . ': </span>'
                        . htmlspecialchars($c['title'] . ': ' . $c['text']) . '</span></li>';
                }
                $h .= '</ul>';
                if (\count($open) > 4) {
                    $h .= '<span class="mseo-small">' . htmlspecialchars($m->label('box.more', \count($open) - 4)) . '</span>';
                }
            }
        }
        $h .= '</div><div class="mseo-box-actions"><a class="btn btn-default btn-sm" href="' . htmlspecialchars($edit) . '">' . htmlspecialchars($m->label('box.edit')) . '</a>';
        $h .= '<a class="btn btn-default btn-sm" href="' . htmlspecialchars($overview) . '">' . htmlspecialchars($m->label('box.overview')) . '</a></div></div>';

        return $h;
    }
}
