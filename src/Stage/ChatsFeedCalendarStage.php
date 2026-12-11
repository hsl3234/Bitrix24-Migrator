<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use B24Migrator\Bootstrap;
use B24Migrator\Support\CliOutput;
use B24Migrator\Support\CrmFieldMapper;
use B24Migrator\Support\TimestampPreserver;

final class ChatsFeedCalendarStage implements StageInterface
{
    public function getName(): string
    {
        return 'chats_feed_calendar';
    }

    public function getDescription(): string
    {
        return 'Групповые, общие и клиентские чаты (im.*), посты Живой ленты и Календари компании';
    }

    public function run(StageContext $context): void
    {
        Bootstrap::ensureModules(['im', 'blog', 'socialnetwork', 'calendar']);
        CliOutput::title('Этап 9: Чаты (Групповые / Клиентские), Живая лента и Календари');

        $mapper = new CrmFieldMapper($context->repo, $context->cloud);

        // 9.1 Live Feed (Blog Posts)
        CliOutput::section('9.1. Сообщения Живой ленты (log.blogpost.get)');
        $postCnt = $this->syncBlogPosts($context, $mapper);
        CliOutput::success("Постов Живой ленты перенесено: {$postCnt}");

        // 9.2 Company Calendars
        CliOutput::section('9.2. Календари компании (calendar.section.get / calendar.event.get)');
        $calCnt = $this->syncCompanyCalendars($context, $mapper);
        CliOutput::success("Событий календаря компании перенесено: {$calCnt}");

        // 9.3 Accessible Group, Channel & Client Open-Line Chats
        CliOutput::section('9.3. Общие, групповые и клиентские чаты (im.recent.list -> im.dialog.messages.get)');
        $chatStats = $this->syncAccessibleChats($context, $mapper);
        CliOutput::success(sprintf(
            'Чаты перенесены: чатов=%d, сообщений=%d',
            $chatStats['chats'],
            $chatStats['messages']
        ));

        $context->repo->saveCheckpoint(
            stage: $this->getName(),
            cursor: 'done',
            processed: $postCnt + $calCnt + $chatStats['messages'],
            status: 'completed',
            meta: ['posts' => $postCnt, 'calendar_events' => $calCnt, 'chats' => $chatStats]
        );
    }

    private function syncBlogPosts(StageContext $context, CrmFieldMapper $mapper): int
    {
        $blogGroup = \CBlogGroup::GetList([], ['SITE_ID' => 's1'])->Fetch();
        $blogGroupId = $blogGroup ? (int)$blogGroup['ID'] : (int)\CBlogGroup::Add(['SITE_ID' => 's1', 'NAME' => 'Социальная сеть']);

        $blog = \CBlog::GetList([], ['GROUP_ID' => $blogGroupId, 'SITE_ID' => 's1'])->Fetch();
        if (!$blog && !$context->dryRun) {
            $newBlogId = (int)\CBlog::Add([
                'NAME' => 'Блог соцсети',
                'DESCRIPTION' => '',
                'GROUP_ID' => $blogGroupId,
                'ENABLE_COMMENTS' => 'Y',
                'ENABLE_IMG_VERIF' => 'N',
                'EMAIL_NOTIFY' => 'N',
                'URL' => 'socnet_blog_s1',
                'ACTIVE' => 'Y',
                'OWNER_ID' => 1,
                '=DATE_CREATE' => $GLOBALS['DB']->CurrentTimeFunction(),
                '=DATE_UPDATE' => $GLOBALS['DB']->CurrentTimeFunction(),
                'SOCNET_GROUP_ID' => false,
                'USE_SOCNET' => 'Y',
            ]);
            $blog = ['ID' => $newBlogId];
        }
        $blogId = (int)($blog['ID'] ?? 0);
        if ($blogId <= 0) {
            return 0;
        }

        $synced = 0;
        foreach ($context->cloud->iterateByOffset('log.blogpost.get') as $page) {
            foreach ($page['items'] as $p) {
                $cloudPostId = (int)($p['ID'] ?? 0);
                if ($cloudPostId <= 0) {
                    continue;
                }
                if ($context->repo->getBoxIntId('blog_post', $cloudPostId) !== null && !$context->delta) {
                    $synced++;
                    continue;
                }
                if ($context->dryRun) {
                    $synced++;
                    continue;
                }

                $authorId = $mapper->mapUserId($p['AUTHOR_ID'] ?? null, 1);
                $pubMysql = TimestampPreserver::toMysqlDateTime((string)($p['DATE_PUBLISH'] ?? '')) ?? date('Y-m-d H:i:s');
                $pubBitrix = ConvertTimeStamp(strtotime($pubMysql), 'FULL');

                $boxPostId = (int)\CBlogPost::Add([
                    'TITLE' => trim((string)($p['TITLE'] ?? 'Сообщение')),
                    'DETAIL_TEXT' => (string)($p['DETAIL_TEXT'] ?? ''),
                    'DETAIL_TEXT_TYPE' => 'text',
                    'BLOG_ID' => $blogId,
                    'AUTHOR_ID' => $authorId,
                    'DATE_CREATE' => $pubBitrix,
                    'DATE_PUBLISH' => $pubBitrix,
                    'PUBLISH_STATUS' => BLOG_PUBLISH_STATUS_PUBLISH,
                    'ENABLE_TRACKBACK' => 'N',
                    'ENABLE_COMMENTS' => 'Y',
                    'SOCNET_RIGHTS' => ['UA'],
                ]);

                if ($boxPostId > 0) {
                    TimestampPreserver::updateRow('b_blog_post', 'ID', $boxPostId, [
                        'DATE_CREATE' => $pubMysql,
                        'DATE_PUBLISH' => $pubMysql,
                    ]);

                    $logId = (int)\CSocNetLog::Add([
                        'EVENT_ID' => 'blog_post',
                        'BLOG_ID' => $blogId,
                        'SOURCE_ID' => $boxPostId,
                        'TITLE' => trim((string)($p['TITLE'] ?? 'Сообщение')),
                        'MESSAGE' => (string)($p['DETAIL_TEXT'] ?? ''),
                        'USER_ID' => $authorId,
                        'ENTITY_TYPE' => SONET_ENTITY_USER,
                        'ENTITY_ID' => $authorId,
                        'LOG_DATE' => $pubBitrix,
                        'SITE_ID' => 's1',
                    ]);
                    if ($logId > 0) {
                        \CSocNetLogRights::Add($logId, ['UA']);
                        TimestampPreserver::updateRow('b_sonet_log', 'ID', $logId, [
                            'LOG_DATE' => $pubMysql,
                            'LOG_UPDATE' => $pubMysql,
                        ]);
                    }

                    $context->repo->setMap('blog_post', $cloudPostId, $boxPostId);
                    $synced++;
                }
            }
        }

        return $synced;
    }

    private function syncCompanyCalendars(StageContext $context, CrmFieldMapper $mapper): int
    {
        $sections = $context->cloud->call('calendar.section.get', [
            'type' => 'company_calendar',
            'ownerId' => 0,
        ])['result'] ?? [];

        if (!is_array($sections) || $sections === []) {
            return 0;
        }

        $sectionMap = [];
        foreach ($sections as $sec) {
            $cSecId = (int)($sec['ID'] ?? 0);
            if ($cSecId <= 0) {
                continue;
            }
            $bSecId = $context->repo->getBoxIntId('calendar_section', $cSecId);
            if ($bSecId === null && !$context->dryRun) {
                $bSecId = (int)\CCalendarSect::Edit([
                    'arFields' => [
                        'CAL_TYPE' => 'company_calendar',
                        'OWNER_ID' => 0,
                        'NAME' => trim((string)($sec['NAME'] ?? 'Календарь компании')),
                        'COLOR' => (string)($sec['COLOR'] ?? '#2FC6F6'),
                        'CREATED_BY' => $mapper->mapUserId($sec['CREATED_BY'] ?? null, 1),
                    ],
                ]);
                if ($bSecId > 0) {
                    $context->repo->setMap('calendar_section', $cSecId, $bSecId);
                }
            }
            if ($bSecId !== null && $bSecId > 0) {
                $sectionMap[$cSecId] = $bSecId;
            }
        }

        $events = $context->cloud->call('calendar.event.get', [
            'type' => 'company_calendar',
            'ownerId' => 0,
            'from' => '2020-01-01',
            'to' => '2030-12-31',
        ])['result'] ?? [];

        $evSynced = 0;
        if (is_array($events)) {
            foreach ($events as $ev) {
                $cEvId = (int)($ev['ID'] ?? 0);
                if ($cEvId <= 0 || $context->repo->getBoxIntId('calendar_event', $cEvId) !== null) {
                    continue;
                }
                if ($context->dryRun) {
                    $evSynced++;
                    continue;
                }
                $cSecId = (int)($ev['SECT_ID'] ?? $ev['SECTION_ID'] ?? 0);
                $bSecId = $sectionMap[$cSecId] ?? reset($sectionMap);
                if (!$bSecId) {
                    continue;
                }

                $newEvId = (int)\CCalendar::SaveEvent([
                    'arFields' => [
                        'CAL_TYPE' => 'company_calendar',
                        'OWNER_ID' => 0,
                        'NAME' => trim((string)($ev['NAME'] ?? 'Событие')),
                        'DESCRIPTION' => (string)($ev['DESCRIPTION'] ?? ''),
                        'DATE_FROM' => (string)($ev['DATE_FROM'] ?? ''),
                        'DATE_TO' => (string)($ev['DATE_TO'] ?? ''),
                        'SKIP_TIME' => ($ev['DT_SKIP_TIME'] ?? 'N') === 'Y',
                        'SECTIONS' => [$bSecId],
                        'CREATED_BY' => $mapper->mapUserId($ev['CREATED_BY'] ?? null, 1),
                    ],
                    'userId' => 1,
                    'checkPermission' => false,
                ]);
                if ($newEvId > 0) {
                    $context->repo->setMap('calendar_event', $cEvId, $newEvId);
                    $evSynced++;
                }
            }
        }

        return $evSynced;
    }

    /**
     * @return array{chats: int, messages: int}
     */
    private function syncAccessibleChats(StageContext $context, CrmFieldMapper $mapper): array
    {
        $stats = ['chats' => 0, 'messages' => 0];

        // Paginate im.recent.list using LAST_MESSAGE_DATE / OFFSET
        $dialogs = [];
        $lastDate = null;
        $seenDialogIds = [];

        for ($pageIdx = 0; $pageIdx < 200; $pageIdx++) {
            $params = ['SKIP_NOTIFICATION' => 'Y'];
            if ($lastDate !== null) {
                $params['LAST_MESSAGE_DATE'] = $lastDate;
            }
            $resp = $context->cloud->call('im.recent.list', $params)['result'] ?? [];
            $items = $resp['items'] ?? [];
            if (!is_array($items) || $items === []) {
                break;
            }

            $newInPage = 0;
            foreach ($items as $it) {
                $did = (string)($it['id'] ?? '');
                // Migrate group chats, open channels, and open-line chats ("chatXXX")
                if (!str_starts_with($did, 'chat') || isset($seenDialogIds[$did])) {
                    continue;
                }
                $seenDialogIds[$did] = true;
                $dialogs[] = $it;
                $newInPage++;
            }

            $lastItem = end($items);
            $nextDate = $lastItem['message']['date'] ?? $lastItem['date_update'] ?? null;
            if (empty($resp['hasMore']) || !$nextDate || $nextDate === $lastDate || $newInPage === 0) {
                break;
            }
            $lastDate = $nextDate;
        }

        $imChatApi = new \CIMChat(0);

        foreach ($dialogs as $dlg) {
            $dialogId = (string)$dlg['id']; // "chat123"
            $cloudChatId = (int)substr($dialogId, 4);
            if ($cloudChatId <= 0) {
                continue;
            }

            $chatInfo = $dlg['chat'] ?? [];
            $title = trim((string)($dlg['title'] ?? $chatInfo['name'] ?? ('Чат #' . $cloudChatId)));
            $ownerBoxId = $mapper->mapUserId($chatInfo['owner'] ?? null, 1);

            // Fetch chat users if possible
            $boxMembers = [$ownerBoxId, 1];
            try {
                $uList = $context->cloud->call('im.dialog.users.list', ['DIALOG_ID' => $dialogId])['result'] ?? [];
                if (is_array($uList)) {
                    foreach ($uList as $cu) {
                        $mu = $mapper->mapOptionalUserId($cu['id'] ?? null);
                        if ($mu !== null) {
                            $boxMembers[] = $mu;
                        }
                    }
                }
            } catch (\Throwable) {
            }
            $boxMembers = array_values(array_unique($boxMembers));

            $boxChatId = $context->repo->getBoxIntId('im_chat', $cloudChatId);
            if ($boxChatId === null && !$context->dryRun) {
                $chatType = (($chatInfo['type'] ?? '') === 'open') ? IM_MESSAGE_OPEN : IM_MESSAGE_CHAT;
                $boxChatId = (int)$imChatApi->Add([
                    'TITLE' => $title,
                    'TYPE' => $chatType,
                    'AUTHOR_ID' => $ownerBoxId,
                    'USERS' => $boxMembers,
                    'SKIP_ADD_MESSAGE' => 'Y',
                ]);
                if ($boxChatId > 0) {
                    $context->repo->setMap('im_chat', $cloudChatId, $boxChatId);
                }
            }
            if ($boxChatId === null || $boxChatId <= 0) {
                continue;
            }
            $stats['chats']++;

            // Fetch messages in pages (newest -> oldest via LAST_ID, then insert oldest -> newest!)
            $allMessages = [];
            $cloudUsersNames = [];
            $lastMsgId = null;
            for ($mp = 0; $mp < 100; $mp++) {
                $mParams = ['DIALOG_ID' => $dialogId, 'LIMIT' => 50];
                if ($lastMsgId !== null) {
                    $mParams['LAST_ID'] = $lastMsgId;
                }
                try {
                    $mResp = $context->cloud->call('im.dialog.messages.get', $mParams)['result'] ?? [];
                } catch (\Throwable) {
                    break;
                }
                foreach (($mResp['users'] ?? []) as $uInfo) {
                    if (!empty($uInfo['id'])) {
                        $cloudUsersNames[(int)$uInfo['id']] = trim((string)($uInfo['name'] ?? ''));
                    }
                }
                $msgs = $mResp['messages'] ?? [];
                if (!is_array($msgs) || $msgs === []) {
                    break;
                }
                $minId = null;
                foreach ($msgs as $m) {
                    $mid = (int)($m['id'] ?? 0);
                    if ($mid <= 0) {
                        continue;
                    }
                    $allMessages[$mid] = $m;
                    if ($minId === null || $mid < $minId) {
                        $minId = $mid;
                    }
                }
                if (count($msgs) < 50 || $minId === null || $minId === $lastMsgId) {
                    break;
                }
                $lastMsgId = $minId;
            }

            ksort($allMessages); // chronological order (oldest first)
            $existingMsgMap = $context->repo->getBoxIdBatch('im_message', array_keys($allMessages));

            foreach ($allMessages as $cloudMsgId => $m) {
                if (isset($existingMsgMap[(string)$cloudMsgId]) || $context->dryRun) {
                    continue;
                }
                $text = trim((string)($m['text'] ?? ''));
                if ($text === '' && !empty($m['params']['FILE_ID'])) {
                    $text = '[Вложение из облачного чата]';
                }
                if ($text === '') {
                    continue;
                }

                $cloudAuthorId = (int)($m['author_id'] ?? 0);
                $isSystem = ($cloudAuthorId === 0);
                $mappedAuthor = $cloudAuthorId > 0 ? $mapper->mapOptionalUserId($cloudAuthorId) : null;

                // If author was an external Open-Lines client guest (not an intranet user), prefix client name!
                if ($mappedAuthor === null && $cloudAuthorId > 0) {
                    $guestName = $cloudUsersNames[$cloudAuthorId] ?? ('Клиент #' . $cloudAuthorId);
                    $text = "[b]{$guestName}:[/b]\n" . $text;
                    $mappedAuthor = $ownerBoxId;
                }

                $boxMsgId = (int)\CIMChat::AddMessage([
                    'TO_CHAT_ID' => $boxChatId,
                    'FROM_USER_ID' => $isSystem ? 0 : ($mappedAuthor ?? 1),
                    'SYSTEM' => $isSystem ? 'Y' : 'N',
                    'MESSAGE' => $text,
                    'PUSH' => 'N',
                    'SKIP_USER_CHECK' => 'Y',
                    'SKIP_COMMAND' => 'Y',
                    'SKIP_COUNTER_INCREMENTS' => 'Y',
                ]);

                if ($boxMsgId > 0) {
                    $dt = TimestampPreserver::toMysqlDateTime((string)($m['date'] ?? ''));
                    if ($dt !== null) {
                        TimestampPreserver::updateRow('b_im_message', 'ID', $boxMsgId, [
                            'DATE_CREATE' => $dt,
                        ]);
                    }
                    $context->repo->setMap('im_message', $cloudMsgId, $boxMsgId);
                    $stats['messages']++;
                }
            }
        }

        return $stats;
    }
}
