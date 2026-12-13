<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use Bitrix\Main\Application;
use Bitrix\Tasks\CheckList\Task\TaskCheckListFacade;
use Bitrix\Tasks\V2\FormV2Feature;
use Bitrix\Tasks\V2\Internal\Compatibility\Rest\Task\Chat\AddCommentFacade;
use Bitrix\Tasks\V2\Internal\DI\Container as TasksV2Container;
use Bitrix\Tasks\V2\Public\Provider\Params\TaskParams;
use B24Migrator\Bootstrap;
use B24Migrator\Support\CliOutput;
use B24Migrator\Support\CrmFieldMapper;
use B24Migrator\Support\TimestampPreserver;

final class WorkgroupsTasksStage implements StageInterface
{
    public function getName(): string
    {
        return 'workgroups_tasks';
    }

    public function getDescription(): string
    {
        return 'Рабочие группы, Проекты и Задачи (иерархия подзадач, привязки к CRM, чек-листы, комментарии V1/V2)';
    }

    public function run(StageContext $context): void
    {
        Bootstrap::ensureModules(['socialnetwork', 'tasks', 'forum', 'im', 'crm']);
        CliOutput::title('Этап 6: Рабочие группы, Проекты и Задачи');

        $mapper = new CrmFieldMapper($context->repo, $context->cloud);

        // 6.1 Workgroups / Projects
        CliOutput::section('6.1. Рабочие группы и проекты (sonet_group.get)');
        $grpCnt = $this->syncWorkgroups($context, $mapper);
        CliOutput::success("Рабочие группы синхронизированы: {$grpCnt}");

        // 6.2 Tasks
        CliOutput::section('6.2. Задачи (tasks.task.list)');
        $taskStats = $this->syncTasks($context, $mapper);
        CliOutput::success(sprintf(
            'Задачи готовы: создано=%d, пропущено=%d, ошибок=%d',
            $taskStats['created'],
            $taskStats['skipped'],
            $taskStats['errors']
        ));

        // 6.3 Checklists & Task Comments via batch x50
        if (!$context->getBoolOption('skip-task-meta', false)) {
            CliOutput::section('6.3. Чек-листы и комментарии к задачам (batch x50)');
            $metaStats = $this->syncTaskChecklistsAndComments($context, $mapper);
            CliOutput::success(sprintf(
                'Детали задач готовы: пунктов чек-листов=%d, комментариев=%d',
                $metaStats['checklists'],
                $metaStats['comments']
            ));
        }

        $context->repo->saveCheckpoint(
            stage: $this->getName(),
            cursor: 'done',
            processed: $taskStats['created'] + $taskStats['skipped'],
            status: $taskStats['errors'] > 0 ? 'completed_with_errors' : 'completed',
            meta: $taskStats
        );
    }

    private function syncWorkgroups(StageContext $context, CrmFieldMapper $mapper): int
    {
        // Ensure default subject exists
        $subjectId = 0;
        $subRes = \CSocNetGroupSubject::GetList(['SORT' => 'ASC'], ['SITE_ID' => 's1']);
        if ($subRow = $subRes->Fetch()) {
            $subjectId = (int)$subRow['ID'];
        } elseif (!$context->dryRun) {
            $subjectId = (int)\CSocNetGroupSubject::Add([
                'SITE_ID' => 's1',
                'NAME' => 'Проекты и группы',
                'SORT' => 100,
            ]);
        }

        $synced = 0;
        foreach ($context->cloud->iterateByOffset('sonet_group.get') as $page) {
            foreach ($page['items'] as $g) {
                $cloudGid = (int)($g['ID'] ?? 0);
                if ($cloudGid <= 0) {
                    continue;
                }

                $boxGid = $context->repo->getBoxIntId('sonet_group', $cloudGid);
                $ownerBoxId = $mapper->mapUserId($g['OWNER_ID'] ?? null, 1);

                if (!$context->dryRun && $boxGid === null) {
                    $boxGid = (int)\CSocNetGroup::CreateGroup($ownerBoxId, [
                        'SITE_ID' => 's1',
                        'NAME' => trim((string)($g['NAME'] ?? 'Группа #' . $cloudGid)),
                        'DESCRIPTION' => (string)($g['DESCRIPTION'] ?? ''),
                        'VISIBLE' => ($g['VISIBLE'] ?? 'Y') === 'Y' ? 'Y' : 'N',
                        'OPENED' => ($g['OPENED'] ?? 'N') === 'Y' ? 'Y' : 'N',
                        'CLOSED' => ($g['CLOSED'] ?? 'N') === 'Y' ? 'Y' : 'N',
                        'PROJECT' => ($g['PROJECT'] ?? 'N') === 'Y' ? 'Y' : 'N',
                        'SUBJECT_ID' => $subjectId,
                        'INITIATE_PERMS' => SONET_ROLES_MODERATOR,
                        'SPAM_PERMS' => SONET_ROLES_USER,
                    ]);

                    if ($boxGid > 0) {
                        $context->repo->setMap('sonet_group', $cloudGid, $boxGid);
                    }
                }

                // Sync members
                if (!$context->dryRun && $boxGid !== null && $boxGid > 0) {
                    try {
                        $members = $context->cloud->call('sonet_group.user.get', ['ID' => $cloudGid])['result'] ?? [];
                        foreach ($members as $m) {
                            $mBoxUid = $mapper->mapOptionalUserId($m['USER_ID'] ?? null);
                            $role = (string)($m['ROLE'] ?? SONET_ROLES_USER);
                            if ($mBoxUid === null || $mBoxUid === $ownerBoxId || $role === SONET_ROLES_OWNER) {
                                continue;
                            }
                            $exists = \CSocNetUserToGroup::GetList([], [
                                'USER_ID' => $mBoxUid,
                                'GROUP_ID' => $boxGid,
                            ])->Fetch();
                            if (!$exists) {
                                \CSocNetUserToGroup::Add([
                                    'USER_ID' => $mBoxUid,
                                    'GROUP_ID' => $boxGid,
                                    'ROLE' => in_array($role, [SONET_ROLES_MODERATOR, SONET_ROLES_USER], true) ? $role : SONET_ROLES_USER,
                                    '=DATE_CREATE' => $GLOBALS['DB']->CurrentTimeFunction(),
                                    '=DATE_UPDATE' => $GLOBALS['DB']->CurrentTimeFunction(),
                                    'INITIATED_BY_TYPE' => SONET_INITIATED_BY_GROUP,
                                    'INITIATED_BY_USER_ID' => $ownerBoxId,
                                ]);
                            }
                        }
                    } catch (\Throwable) {
                    }
                }

                $synced++;
            }
        }

        return $synced;
    }

    /**
     * @return array{created: int, skipped: int, errors: int}
     */
    private function syncTasks(StageContext $context, CrmFieldMapper $mapper): array
    {
        $cpKey = 'workgroups_tasks_items';
        $cp = !$context->resetCheckpoint ? $context->repo->getCheckpoint($cpKey) : null;
        if ($cp && ($cp['status'] ?? '') === 'completed' && !$context->delta) {
            return ['created' => 0, 'skipped' => (int)($cp['total_processed'] ?? 0), 'errors' => 0];
        }
        $afterId = ($cp && $cp['last_cursor'] !== 'done' && !$context->delta) ? (int)$cp['last_cursor'] : 0;
        $baseDone = ($afterId > 0 && $cp) ? (int)$cp['total_processed'] : 0;

        $stats = ['created' => 0, 'skipped' => 0, 'errors' => 0];
        $taskApi = new \CTasks();
        $pendingParents = []; // boxTaskId => cloudParentTaskId

        $params = [
            'select' => [
                'ID', 'TITLE', 'DESCRIPTION', 'DESCRIPTION_IN_BBCODE', 'STATUS', 'PRIORITY', 'MARK',
                'MULTITASK', 'RESPONSIBLE_ID', 'CREATED_BY', 'CHANGED_BY', 'CLOSED_BY', 'GROUP_ID',
                'PARENT_ID', 'DEADLINE', 'START_DATE_PLAN', 'END_DATE_PLAN', 'CREATED_DATE',
                'CHANGED_DATE', 'CLOSED_DATE', 'TIME_ESTIMATE', 'ALLOW_CHANGE_DEADLINE',
                'ALLOW_TIME_TRACKING', 'TASK_CONTROL', 'ADD_IN_REPORT', 'ACCOMPLICES', 'AUDITORS',
                'UF_CRM_TASK',
            ],
        ];

        $batchNum = 0;
        foreach ($context->cloud->iterateByIdCursor('tasks.task.list', $params, $afterId, 'ID', 'tasks') as $batch) {
            $batchNum++;
            $items = $batch['items'];
            $cloudTaskIds = array_map(static fn($t) => (int)($t['id'] ?? $t['ID'] ?? 0), $items);
            $existingMap = $context->repo->getBoxIdBatch('task', $cloudTaskIds);

            foreach ($items as $t) {
                $cloudId = (int)($t['id'] ?? $t['ID'] ?? 0);
                if ($cloudId <= 0) {
                    continue;
                }
                if (isset($existingMap[(string)$cloudId]) && !$context->delta) {
                    $stats['skipped']++;
                    continue;
                }

                $responsibleId = $mapper->mapUserId($t['responsibleId'] ?? $t['RESPONSIBLE_ID'] ?? null, 1);
                $createdBy = $mapper->mapUserId($t['createdBy'] ?? $t['CREATED_BY'] ?? null, $responsibleId);
                $changedBy = $mapper->mapUserId($t['changedBy'] ?? $t['CHANGED_BY'] ?? null, $createdBy);
                $closedBy = $mapper->mapOptionalUserId($t['closedBy'] ?? $t['CLOSED_BY'] ?? null);

                $rawStatus = (int)($t['realStatus'] ?? $t['status'] ?? $t['STATUS'] ?? 2);
                if (!in_array($rawStatus, [1, 2, 3, 4, 5, 6, 7], true)) {
                    $rawStatus = 2;
                }

                $title = trim((string)($t['title'] ?? $t['TITLE'] ?? ''));
                if ($title === '') {
                    $title = 'Задача #' . $cloudId;
                }

                $fields = [
                    'TITLE' => $title,
                    'DESCRIPTION' => (string)($t['description'] ?? $t['DESCRIPTION'] ?? ''),
                    'DESCRIPTION_IN_BBCODE' => ($t['descriptionInBbcode'] ?? $t['DESCRIPTION_IN_BBCODE'] ?? 'Y') === 'N' ? 'N' : 'Y',
                    'STATUS' => $rawStatus,
                    'PRIORITY' => (int)($t['priority'] ?? $t['PRIORITY'] ?? 1),
                    'RESPONSIBLE_ID' => $responsibleId,
                    'CREATED_BY' => $createdBy,
                    'CHANGED_BY' => $changedBy,
                    'ALLOW_CHANGE_DEADLINE' => ($t['allowChangeDeadline'] ?? 'Y') === 'N' ? 'N' : 'Y',
                    'ALLOW_TIME_TRACKING' => ($t['allowTimeTracking'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'TASK_CONTROL' => ($t['taskControl'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'ADD_IN_REPORT' => ($t['addInReport'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'TIME_ESTIMATE' => (int)($t['timeEstimate'] ?? $t['TIME_ESTIMATE'] ?? 0),
                    'SITE_ID' => 's1',
                    'XML_ID' => 'CLOUD_TASK_' . $cloudId,
                ];

                $mark = (string)($t['mark'] ?? $t['MARK'] ?? '');
                if (in_array($mark, ['P', 'N'], true)) {
                    $fields['MARK'] = $mark;
                }

                $cloudGroupId = (int)($t['groupId'] ?? $t['GROUP_ID'] ?? 0);
                if ($cloudGroupId > 0) {
                    $boxGroupId = $context->repo->getBoxIntId('sonet_group', $cloudGroupId);
                    if ($boxGroupId !== null) {
                        $fields['GROUP_ID'] = $boxGroupId;
                    }
                }

                $cloudParentId = (int)($t['parentId'] ?? $t['PARENT_ID'] ?? 0);
                if ($cloudParentId > 0) {
                    $boxParentId = $context->repo->getBoxIntId('task', $cloudParentId);
                    if ($boxParentId !== null) {
                        $fields['PARENT_ID'] = $boxParentId;
                    }
                }

                foreach (['deadline' => 'DEADLINE', 'startDatePlan' => 'START_DATE_PLAN', 'endDatePlan' => 'END_DATE_PLAN'] as $cKey => $bKey) {
                    $rawDt = (string)($t[$cKey] ?? $t[$bKey] ?? '');
                    if ($rawDt !== '') {
                        $ts = strtotime($rawDt);
                        if ($ts !== false) {
                            $fields[$bKey] = ConvertTimeStamp($ts, 'FULL');
                        }
                    }
                }

                // Accomplices & Auditors
                foreach (['accomplices' => 'ACCOMPLICES', 'auditors' => 'AUDITORS'] as $cKey => $bKey) {
                    $rawUsers = $t[$cKey] ?? $t[$bKey] ?? [];
                    if (is_array($rawUsers) && $rawUsers !== []) {
                        $mappedUsers = [];
                        foreach ($rawUsers as $uid) {
                            $mu = $mapper->mapOptionalUserId($uid);
                            if ($mu !== null) {
                                $mappedUsers[] = $mu;
                            }
                        }
                        if ($mappedUsers !== []) {
                            $fields[$bKey] = array_values(array_unique($mappedUsers));
                        }
                    }
                }

                // UF_CRM_TASK bindings (L_123, D_456, C_789, CO_10, T8f_99)
                $rawCrmBindings = $t['ufCrmTask'] ?? $t['UF_CRM_TASK'] ?? [];
                if (is_array($rawCrmBindings) && $rawCrmBindings !== []) {
                    $mappedCrm = [];
                    foreach ($rawCrmBindings as $bind) {
                        $mb = $this->mapCrmTaskToken($context, (string)$bind);
                        if ($mb !== null) {
                            $mappedCrm[] = $mb;
                        }
                    }
                    if ($mappedCrm !== []) {
                        $fields['UF_CRM_TASK'] = $mappedCrm;
                    }
                }

                if ($context->dryRun) {
                    $stats['created']++;
                    continue;
                }

                try {
                    $boxTaskId = (int)$taskApi->Add($fields, [
                        'USER_ID' => 1,
                        'CHECK_RIGHTS_ON_FILES' => false,
                        'CLONE_DISK_FILE_ATTACHMENT' => false,
                    ]);
                } catch (\Throwable $e) {
                    $context->repo->logError($this->getName(), 'task', $cloudId, $e->getMessage(), ['title' => $title]);
                    $stats['errors']++;
                    continue;
                }

                if ($boxTaskId <= 0) {
                    $errs = $taskApi->GetErrors();
                    $errMsg = is_array($errs) && !empty($errs[0]['text']) ? $errs[0]['text'] : 'CTasks::Add failed';
                    $context->repo->logError($this->getName(), 'task', $cloudId, $errMsg, ['title' => $title]);
                    $stats['errors']++;
                    continue;
                }

                if ($cloudParentId > 0 && empty($fields['PARENT_ID'])) {
                    $pendingParents[$boxTaskId] = $cloudParentId;
                }

                $createdDt = TimestampPreserver::toMysqlDateTime((string)($t['createdDate'] ?? $t['CREATED_DATE'] ?? ''));
                $changedDt = TimestampPreserver::toMysqlDateTime((string)($t['changedDate'] ?? $t['CHANGED_DATE'] ?? ''));
                $closedDt = TimestampPreserver::toMysqlDateTime((string)($t['closedDate'] ?? $t['CLOSED_DATE'] ?? ''));

                TimestampPreserver::updateRow('b_tasks', 'ID', $boxTaskId, [
                    'CREATED_DATE' => $createdDt,
                    'CHANGED_DATE' => $changedDt ?? $createdDt,
                    'CLOSED_DATE' => $closedDt,
                    'CREATED_BY' => $createdBy,
                    'CHANGED_BY' => $changedBy,
                    'CLOSED_BY' => $closedBy,
                    'STATUS' => $rawStatus,
                ]);

                $context->repo->setMap('task', $cloudId, $boxTaskId, $changedDt);
                $stats['created']++;

                if ($context->limit > 0 && $stats['created'] >= $context->limit) {
                    break 2;
                }
            }

            $processed = $baseDone + $stats['created'] + $stats['skipped'];
            $context->repo->saveCheckpoint($cpKey, (string)$batch['lastId'], $processed, 'running');

            if ($batchNum % 20 === 0) {
                CliOutput::info(sprintf(
                    '  Задачи: обработано=%d (lastCloudId=%d, создано=%d, ошибок=%d, RAM=%dMB)',
                    $processed,
                    $batch['lastId'],
                    $stats['created'],
                    $stats['errors'],
                    (int)(memory_get_usage(true) / 1048576)
                ));
                Bootstrap::checkMemoryWatermark();
            }
        }

        // Resolve forward-referenced PARENT_ID links
        foreach ($pendingParents as $boxChildId => $cloudParentId) {
            $boxParentId = $context->repo->getBoxIntId('task', $cloudParentId);
            if ($boxParentId !== null && $boxParentId > 0) {
                TimestampPreserver::updateRow('b_tasks', 'ID', $boxChildId, ['PARENT_ID' => $boxParentId]);
            }
        }

        if ($context->limit <= 0) {
            $context->repo->saveCheckpoint($cpKey, 'done', $baseDone + $stats['created'] + $stats['skipped'], 'completed');
        }
        return $stats;
    }

    /**
     * Batch-fetches checklists & comments for 25 tasks at a time (50 REST commands per batch).
     *
     * @return array{checklists: int, comments: int}
     */
    private function syncTaskChecklistsAndComments(StageContext $context, CrmFieldMapper $mapper): array
    {
        $cpKey = 'workgroups_tasks_meta';
        $cp = !$context->resetCheckpoint ? $context->repo->getCheckpoint($cpKey) : null;
        $afterMapRowId = ($cp && $cp['last_cursor'] !== 'done' && !$context->delta) ? (int)$cp['last_cursor'] : 0;

        $conn = Application::getConnection();
        $out = ['checklists' => 0, 'comments' => 0];
        $isV2Chat = class_exists(FormV2Feature::class) && FormV2Feature::isOn();
        $v2CommentFacade = $isV2Chat ? TasksV2Container::getInstance()->get(AddCommentFacade::class) : null;

        while (true) {
            $rows = $conn->query(sprintf(
                "SELECT id, cloud_id, box_id FROM b_mig_id_map WHERE entity_type = 'task' AND id > %d ORDER BY id ASC LIMIT 25",
                $afterMapRowId
            ))->fetchAll();

            if ($rows === []) {
                break;
            }

            $cmds = [];
            foreach ($rows as $r) {
                $cid = (int)$r['cloud_id'];
                $cmds['cl_' . $cid] = ['method' => 'task.checklistitem.getlist', 'params' => [$cid]];
                $cmds['cm_' . $cid] = ['method' => 'task.commentitem.getlist', 'params' => [$cid]];
            }

            $batch = $context->cloud->batch($cmds);

            foreach ($rows as $r) {
                $afterMapRowId = (int)$r['id'];
                $cloudTaskId = (int)$r['cloud_id'];
                $boxTaskId = (int)$r['box_id'];

                if ($context->dryRun) {
                    continue;
                }

                // Checklists
                $clItems = $batch['result']['cl_' . $cloudTaskId] ?? [];
                if (is_array($clItems) && $clItems !== []) {
                    foreach ($clItems as $cl) {
                        $clCloudId = (int)($cl['ID'] ?? 0);
                        $title = trim((string)($cl['TITLE'] ?? ''));
                        if ($clCloudId <= 0 || $title === '' || $title === 'BX_CHECKLIST_1') {
                            continue;
                        }
                        if ($context->repo->getBoxIntId('task_checklist', $clCloudId) !== null) {
                            continue;
                        }
                        $authorId = $mapper->mapUserId($cl['CREATED_BY'] ?? null, 1);
                        try {
                            $clRes = TaskCheckListFacade::add($boxTaskId, $authorId, [
                                'TITLE' => $title,
                                'IS_COMPLETE' => ($cl['IS_COMPLETE'] ?? 'N') === 'Y' ? 'Y' : 'N',
                                'SORT_INDEX' => (int)($cl['SORT_INDEX'] ?? 10),
                            ]);
                            if ($clRes->isSuccess()) {
                                $newClId = (int)($clRes->getData()['ITEM']->getFields()['ID'] ?? 1);
                                $context->repo->setMap('task_checklist', $clCloudId, $newClId);
                                $out['checklists']++;
                            }
                        } catch (\Throwable) {
                        }
                    }
                }

                // Comments
                $cmItems = $batch['result']['cm_' . $cloudTaskId] ?? [];
                if (is_array($cmItems) && $cmItems !== []) {
                    foreach ($cmItems as $cm) {
                        $cmCloudId = (int)($cm['ID'] ?? 0);
                        $msg = trim((string)($cm['POST_MESSAGE'] ?? ''));
                        if ($cmCloudId <= 0 || $msg === '') {
                            continue;
                        }
                        $mapKey = $cloudTaskId . ':' . $cmCloudId;
                        if ($context->repo->getBoxId('task_comment', $mapKey) !== null) {
                            continue;
                        }

                        $authorId = $mapper->mapUserId($cm['AUTHOR_ID'] ?? null, 1);
                        $postDateMysql = TimestampPreserver::toMysqlDateTime((string)($cm['POST_DATE'] ?? ''));

                        try {
                            if ($v2CommentFacade !== null) {
                                $taskParams = new TaskParams(taskId: $boxTaskId, userId: 1, checkTaskAccess: false);
                                $res = $v2CommentFacade->addComment($taskParams, [
                                    'AUTHOR_ID' => $authorId,
                                    'POST_MESSAGE' => $msg,
                                ]);
                                if ($res->isSuccess() && $res->getId() > 0) {
                                    $imMsgId = (int)$res->getId();
                                    TimestampPreserver::updateRow('b_im_message', 'ID', $imMsgId, [
                                        'DATE_CREATE' => $postDateMysql,
                                        'AUTHOR_ID' => $authorId,
                                    ]);
                                    $context->repo->setMap('task_comment', $mapKey, $imMsgId);
                                    $out['comments']++;
                                }
                            } else {
                                $taskObj = \CTaskItem::getInstance($boxTaskId, 1);
                                $fMsgId = \CTaskCommentItem::add($taskObj, [
                                    'AUTHOR_ID' => $authorId,
                                    'POST_MESSAGE' => $msg,
                                ]);
                                if ($fMsgId > 0) {
                                    TimestampPreserver::updateRow('b_forum_message', 'ID', $fMsgId, [
                                        'POST_DATE' => $postDateMysql,
                                        'AUTHOR_ID' => $authorId,
                                    ]);
                                    $context->repo->setMap('task_comment', $mapKey, $fMsgId);
                                    $out['comments']++;
                                }
                            }
                        } catch (\Throwable) {
                        }
                    }
                }
            }

            $context->repo->saveCheckpoint($cpKey, (string)$afterMapRowId, $out['comments'] + $out['checklists'], 'running');
            Bootstrap::checkMemoryWatermark();
        }

        $context->repo->saveCheckpoint($cpKey, 'done', $out['comments'] + $out['checklists'], 'completed');
        return $out;
    }

    private function mapCrmTaskToken(StageContext $context, string $token): ?string
    {
        $token = trim($token);
        if (!str_contains($token, '_')) {
            return null;
        }
        [$prefix, $idPart] = explode('_', $token, 2);
        $mapKey = match ($prefix) {
            'L' => 'crm_lead',
            'D' => 'crm_deal',
            'C' => 'crm_contact',
            'CO' => 'crm_company',
            'Q' => 'crm_quote',
            'SI' => 'crm_smart_invoice',
            default => str_starts_with($prefix, 'T') ? ('crm_item_' . hexdec(substr($prefix, 1))) : null,
        };
        if ($mapKey === null) {
            return null;
        }
        $mapped = $context->repo->getBoxId($mapKey, $idPart);
        return $mapped !== null ? ($prefix . '_' . $mapped) : null;
    }
}
