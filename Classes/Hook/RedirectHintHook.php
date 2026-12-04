<?php

declare(strict_types=1);

namespace Mignuti\Seo\Hook;

use Mignuti\Seo\Redirect\HintRepository;
use Mignuti\Seo\Redirect\Labels;
use Mignuti\Seo\Redirect\RedirectAssistant;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageQueue;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * DataHandler hook: when a page is deleted, hidden or moved to another site, its public addresses are remembered
 * beforehand. If the action went through, each address becomes a redirect suggestion (Web → SEO-Ampel →
 * Weiterleitungen) and the editor gets a notification. Slug changes are left to the core (EXT:redirects creates
 * those redirects itself). Only in the live workspace; nothing is created automatically.
 */
final class RedirectHintHook
{
    /** @var array<string, array{reason: string, addresses: list<array<string, mixed>>, target: string}> */
    private array $pending = [];

    // --- delete / move (cmdmap) ---------------------------------------------------------------------------------

    public function processCmdmap_preProcess(string $command, string $table, $id, $value, DataHandler $dataHandler, $pasteUpdate = false): void
    {
        if ($table !== 'pages' || !$this->active($dataHandler) || !\in_array($command, ['delete', 'move'], true)) {
            return;
        }
        try {
            $assistant = GeneralUtility::makeInstance(RedirectAssistant::class);
            $uid = (int) $id;
            $record = $assistant->page($uid);
            if ($record === null) {
                return;
            }
            $language = (int) $record['sys_language_uid'];
            $default = $language > 0 ? (int) $record['l10n_parent'] : $uid;
            if ($command === 'delete') {
                // Deleting a translation only affects that language; deleting a page takes its subpages along.
                $addresses = $assistant->addresses($default, $language > 0 ? $language : null);
                if ($language === 0) {
                    foreach ($assistant->subpages($uid) as $sub) {
                        array_push($addresses, ...$assistant->addresses($sub));
                    }
                }
                $this->pending['pages:' . $uid] = ['reason' => 'deleted', 'addresses' => $addresses, 'target' => $assistant->suggestedTarget($default)];

                return;
            }
            // Move: the slug stays, the address only changes when the page lands in another site.
            if ($language > 0 || !$this->movesToOtherSite($uid, (int) $value)) {
                return;
            }
            $addresses = $assistant->addresses($uid);
            foreach ($assistant->subpages($uid) as $sub) {
                array_push($addresses, ...$assistant->addresses($sub));
            }
            $this->pending['pages:' . $uid] = ['reason' => 'moved', 'addresses' => $addresses, 'target' => ''];
        } catch (\Throwable) {
            // never stand in the way of the editor's action
        }
    }

    public function processCmdmap_postProcess(string $command, string $table, $id, $value, DataHandler $dataHandler, $pasteUpdate = false, $pasteDatamap = false): void
    {
        $key = 'pages:' . (int) $id;
        if ($table !== 'pages' || !isset($this->pending[$key])) {
            return;
        }
        $pending = $this->pending[$key];
        unset($this->pending[$key]);
        try {
            $assistant = GeneralUtility::makeInstance(RedirectAssistant::class);
            if ($command === 'delete' && $assistant->page((int) $id) !== null) {
                return; // not deleted (no permission, error)
            }
            if ($command === 'move') {
                // The moved page (and subpages) keep their uid: the redirect goes to the page at its new place.
                foreach ($pending['addresses'] as &$a) {
                    $a['target'] = 't3://page?uid=' . (int) $a['page'];
                }
                unset($a);
            }
            $this->store($pending['addresses'], $pending['reason'], $pending['target']);
        } catch (\Throwable) {
        }
    }

    // --- hide (datamap) -----------------------------------------------------------------------------------------

    /** @param array<string, mixed> $incomingFieldArray */
    public function processDatamap_preProcessFieldArray(array &$incomingFieldArray, string $table, $id, DataHandler $dataHandler): void
    {
        if ($table !== 'pages' || !is_numeric($id) || (int) ($incomingFieldArray['hidden'] ?? 0) !== 1 || !$this->active($dataHandler)) {
            return;
        }
        try {
            $assistant = GeneralUtility::makeInstance(RedirectAssistant::class);
            $record = $assistant->page((int) $id);
            if ($record === null || (int) $record['hidden'] === 1) {
                return;
            }
            $language = (int) $record['sys_language_uid'];
            $default = $language > 0 ? (int) $record['l10n_parent'] : (int) $id;
            // Hiding the default-language page takes all languages offline, hiding a translation only that one.
            $this->pending['pages:' . (int) $id] = [
                'reason' => 'hidden',
                'addresses' => $assistant->addresses($default, $language > 0 ? $language : null),
                'target' => $assistant->suggestedTarget($default),
            ];
        } catch (\Throwable) {
        }
    }

    /** @param array<string, mixed> $fieldArray */
    public function processDatamap_afterDatabaseOperations(string $status, string $table, $id, array $fieldArray, DataHandler $dataHandler): void
    {
        $key = 'pages:' . (is_numeric($id) ? (int) $id : 0);
        if ($table !== 'pages' || $status !== 'update' || !isset($this->pending[$key])) {
            return;
        }
        $pending = $this->pending[$key];
        unset($this->pending[$key]);
        try {
            $record = GeneralUtility::makeInstance(RedirectAssistant::class)->page((int) $id);
            if ($record !== null && (int) $record['hidden'] === 1) {
                $this->store($pending['addresses'], 'hidden', $pending['target']);
            }
        } catch (\Throwable) {
        }
    }

    // ------------------------------------------------------------------------------------------------------------

    /** @param list<array<string, mixed>> $addresses */
    private function store(array $addresses, string $reason, string $target): void
    {
        $assistant = GeneralUtility::makeInstance(RedirectAssistant::class);
        $repo = GeneralUtility::makeInstance(HintRepository::class);
        $new = [];
        $linksByPage = [];
        foreach ($addresses as $a) {
            if ($assistant->redirectExists((string) $a['host'], (string) $a['path'])) {
                continue;
            }
            $links = $linksByPage[(int) $a['page']] ??= $assistant->inboundLinks((int) $a['page']);
            if ($repo->add($a, $reason, $links, (string) ($a['target'] ?? $target))) {
                $new[] = $a + ['links' => $links];
            }
        }
        if ($new === [] || Environment::isCli()) {
            return;
        }
        $first = $new[0];
        $text = \count($new) === 1
            ? Labels::get('notify.one.' . $reason, $first['title'], $first['path']) . ($first['links'] > 0 ? ' ' . Labels::get('notify.links', $first['links']) : '')
            : Labels::get('notify.many.' . $reason, \count($new), $first['title']);
        $message = GeneralUtility::makeInstance(FlashMessage::class, $text . ' ' . Labels::get('notify.where'), Labels::get('notify.title'), ContextualFeedbackSeverity::WARNING, true);
        // Notification queue: shown as a toast on the next backend view, also after actions in the page tree (AJAX).
        GeneralUtility::makeInstance(FlashMessageService::class)->getMessageQueueByIdentifier(FlashMessageQueue::NOTIFICATION_QUEUE)->enqueue($message);
    }

    private function active(DataHandler $dataHandler): bool
    {
        $user = $dataHandler->BE_USER ?? null;

        return RedirectAssistant::available() && \is_object($user) && (int) ($user->workspace ?? 0) === 0;
    }

    private function movesToOtherSite(int $uid, int $target): bool
    {
        $assistant = GeneralUtility::makeInstance(RedirectAssistant::class);
        $pid = $target >= 0 ? $target : (int) ($assistant->page(abs($target))['pid'] ?? 0);
        $finder = GeneralUtility::makeInstance(SiteFinder::class);
        try {
            $from = $finder->getSiteByPageId($uid)->getIdentifier();
        } catch (\Throwable) {
            return false;
        }
        try {
            $to = $pid > 0 ? $finder->getSiteByPageId($pid)->getIdentifier() : '';
        } catch (\Throwable) {
            $to = '';
        }

        return $from !== $to;
    }
}
