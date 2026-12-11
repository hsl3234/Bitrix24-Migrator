<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use Bitrix\Crm\Integration\StorageType;
use Bitrix\Crm\Timeline\CommentEntry;
use Bitrix\Main\Application;
use Bitrix\Main\Type\DateTime as BitrixDateTime;
use B24Migrator\Bootstrap;
use B24Migrator\Support\CliOutput;
use B24Migrator\Support\CrmFieldMapper;
use B24Migrator\Support\TimestampPreserver;

final class CrmTimelineActivitiesStage implements StageInterface
{
    public function getName(): string
    {
        return 'crm_timeline_activities';
    }

    public function getDescription(): string
    {
        return 'Таймлайн CRM: комментарии по всем карточкам (batch x50), звонки, записи разговоров и дела';
    }

    public function run(StageContext $context): void
    {
        Bootstrap::ensureModules(['crm', 'disk']);
        CliOutput::title('Этап 10: Комментарии таймлайна CRM, Дела и Звонки');

        $mapper = new CrmFieldMapper($context->repo, $context->cloud);
        $onlyPart = $context->getStringOption('only', ''); // comments | activities | relink

        if ($onlyPart === 'relink') {
            $relinked = $this->relinkDeferredCallRecordings($context);
            CliOutput::success("Допривязано аудиозаписей к звонкам CRM: {$relinked}");
            return;
        }

        $cmCnt = 0;
        if ($onlyPart === '' || $onlyPart === 'comments') {
            CliOutput::section('10.1. Комментарии таймлайна CRM (batch x50 по всем сущностям)');
            $cmCnt = $this->syncTimelineComments($context, $mapper);
            CliOutput::success("Комментариев таймлайна перенесено: {$cmCnt}");
        }

        $actStats = ['created' => 0, 'skipped' => 0, 'errors' => 0];
        if ($onlyPart === '' || $onlyPart === 'activities') {
            CliOutput::section('10.2. Активности CRM: звонки, диалоги ОЛ, встречи, письма (crm.activity.list)');
            $actStats = $this->syncActivities($context, $mapper);
            CliOutput::success(sprintf(
                'Активности CRM готовы: создано=%d, пропущено=%d, ошибок=%d',
                $actStats['created'],
                $actStats['skipped'],
                $actStats['errors']
            ));
        }

        $context->repo->saveCheckpoint(
            stage: $this->getName(),
            cursor: 'done',
            processed: $cmCnt + $actStats['created'] + $actStats['skipped'],
            status: $actStats['errors'] > 0 ? 'completed_with_errors' : 'completed',
            meta: ['comments' => $cmCnt, 'activities' => $actStats]
        );
    }

    private function syncTimelineComments(StageContext $context, CrmFieldMapper $mapper): int
    {
        $conn = Application::getConnection();
        $totalComments = 0;

        $entitySpecs = [
            ['map_type' => 'crm_deal',    'rest_type' => 'deal',    'owner_type_id' => \CCrmOwnerType::Deal],
            ['map_type' => 'crm_lead',    'rest_type' => 'lead',    'owner_type_id' => \CCrmOwnerType::Lead],
            ['map_type' => 'crm_contact', 'rest_type' => 'contact', 'owner_type_id' => \CCrmOwnerType::Contact],
            ['map_type' => 'crm_company', 'rest_type' => 'company', 'owner_type_id' => \CCrmOwnerType::Company],
        ];

        // Also include mapped Smart Processes
        $spRes = $conn->query("SELECT cloud_id, box_id FROM b_mig_id_map WHERE entity_type = 'smart_type_etid'");
        while ($sp = $spRes->fetch()) {
            $cEtId = (int)$sp['cloud_id'];
            $bEtId = (int)$sp['box_id'];
            $entitySpecs[] = [
                'map_type' => 'crm_item_' . $bEtId,
                'rest_type' => 'dynamic_' . $cEtId,
                'owner_type_id' => $bEtId,
            ];
        }

        foreach ($entitySpecs as $spec) {
            $cpKey = 'tl_comments_' . $spec['map_type'];
            $cp = !$context->resetCheckpoint ? $context->repo->getCheckpoint($cpKey) : null;
            if ($cp && $cp['status'] === 'completed' && !$context->delta) {
                continue;
            }
            $afterMapId = ($cp && $cp['last_cursor'] !== 'done' && !$context->delta) ? (int)$cp['last_cursor'] : 0;
            $specComments = 0;
            $batchCount = 0;

            CliOutput::info("  Сканирование комментариев таймлайна [{$spec['rest_type']}]...");

            while (true) {
                $rows = $conn->query(sprintf(
                    "SELECT id, cloud_id, box_id FROM b_mig_id_map WHERE entity_type = '%s' AND id > %d ORDER BY id ASC LIMIT 50",
                    $conn->getSqlHelper()->forSql($spec['map_type']),
                    $afterMapId
                ))->fetchAll();

                if ($rows === []) {
                    break;
                }

                $batchCount++;
                $cmds = [];
                foreach ($rows as $r) {
                    $cid = (int)$r['cloud_id'];
                    $cmds['c_' . $cid] = [
                        'method' => 'crm.timeline.comment.list',
                        'params' => [
                            'filter' => [
                                'ENTITY_ID' => $cid,
                                'ENTITY_TYPE' => $spec['rest_type'],
                            ],
                            'select' => ['ID', 'COMMENT', 'CREATED', 'AUTHOR_ID'],
                        ],
                    ];
                }

                $batch = $context->cloud->batch($cmds);

                foreach ($rows as $r) {
                    $afterMapId = (int)$r['id'];
                    $cloudEntityId = (int)$r['cloud_id'];
                    $boxEntityId = (int)$r['box_id'];

                    $comments = $batch['result']['c_' . $cloudEntityId] ?? [];
                    if (!is_array($comments) || $comments === []) {
                        continue;
                    }

                    foreach ($comments as $cm) {
                        $cloudCmId = (int)($cm['ID'] ?? 0);
                        $text = trim((string)($cm['COMMENT'] ?? ''));
                        if ($cloudCmId <= 0 || $text === '') {
                            continue;
                        }
                        if ($context->repo->getBoxIntId('crm_tl_comment', $cloudCmId) !== null) {
                            continue;
                        }
                        if ($context->dryRun) {
                            $specComments++;
                            continue;
                        }

                        $authorId = $mapper->mapUserId($cm['AUTHOR_ID'] ?? null, 1);
                        $createdMysql = TimestampPreserver::toMysqlDateTime((string)($cm['CREATED'] ?? ''));

                        try {
                            $entryParams = [
                                'TEXT' => $text,
                                'AUTHOR_ID' => $authorId,
                                'BINDINGS' => [
                                    [
                                        'ENTITY_TYPE_ID' => $spec['owner_type_id'],
                                        'ENTITY_ID' => $boxEntityId,
                                    ],
                                ],
                            ];
                            if ($createdMysql !== null) {
                                $entryParams['CREATED'] = BitrixDateTime::createFromTimestamp(strtotime($createdMysql));
                            }

                            $boxEntryId = (int)CommentEntry::create($entryParams);
                            if ($boxEntryId > 0) {
                                if ($createdMysql !== null) {
                                    TimestampPreserver::updateRow('b_crm_timeline', 'ID', $boxEntryId, [
                                        'CREATED' => $createdMysql,
                                        'AUTHOR_ID' => $authorId,
                                    ]);
                                }
                                $context->repo->setMap('crm_tl_comment', $cloudCmId, $boxEntryId);
                                $specComments++;
                            }
                        } catch (\Throwable) {
                        }
                    }
                }

                $context->repo->saveCheckpoint($cpKey, (string)$afterMapId, $specComments, 'running');
                if ($batchCount % 40 === 0) {
                    CliOutput::info(sprintf(
                        '    [%s] проверено пачек=%d, найдено комментариев=%d (RAM=%dMB)',
                        $spec['rest_type'],
                        $batchCount,
                        $specComments,
                        (int)(memory_get_usage(true) / 1048576)
                    ));
                    Bootstrap::checkMemoryWatermark();
                }
            }

            $context->repo->saveCheckpoint($cpKey, 'done', $specComments, 'completed');
            $totalComments += $specComments;
        }

        return $totalComments;
    }

    /**
     * @return array{created: int, skipped: int, errors: int}
     */
    private function syncActivities(StageContext $context, CrmFieldMapper $mapper): array
    {
        $cpKey = 'crm_activities_stream';
        $cp = !$context->resetCheckpoint ? $context->repo->getCheckpoint($cpKey) : null;
        if ($cp && ($cp['status'] ?? '') === 'completed' && !$context->delta) {
            return ['created' => 0, 'skipped' => (int)($cp['total_processed'] ?? 0), 'errors' => 0];
        }
        $afterId = ($cp && $cp['last_cursor'] !== 'done' && !$context->delta) ? (int)$cp['last_cursor'] : 0;
        $baseDone = ($afterId > 0 && $cp) ? (int)$cp['total_processed'] : 0;

        $stats = ['created' => 0, 'skipped' => 0, 'errors' => 0];
        $params = [
            'select' => ['*', 'COMMUNICATIONS'],
        ];

        $batchNum = 0;
        foreach ($context->cloud->iterateByIdCursor('crm.activity.list', $params, $afterId) as $batch) {
            $batchNum++;
            $items = $batch['items'];

            $cloudActIds = array_map(static fn($a) => (int)$a['ID'], $items);
            $existingMap = $context->repo->getBoxIdBatch('crm_activity', $cloudActIds);

            foreach ($items as $act) {
                $cloudActId = (int)$act['ID'];
                if (isset($existingMap[(string)$cloudActId]) && !$context->delta) {
                    $stats['skipped']++;
                    continue;
                }

                $typeId = (int)($act['TYPE_ID'] ?? 0);
                // Skip pure Task mirror activities (TYPE_ID=3) because WorkgroupsTasksStage creates real tasks with UF_CRM_TASK!
                if ($typeId === \CCrmActivityType::Task) {
                    $stats['skipped']++;
                    continue;
                }

                $ownerTypeId = (int)($act['OWNER_TYPE_ID'] ?? 0);
                $cloudOwnerId = (int)($act['OWNER_ID'] ?? 0);
                $boxOwnerId = $this->resolveBoxOwnerId($context, $ownerTypeId, $cloudOwnerId);
                if ($boxOwnerId === null || $boxOwnerId <= 0) {
                    $stats['skipped']++;
                    continue;
                }

                $responsibleId = $mapper->mapUserId($act['RESPONSIBLE_ID'] ?? null, 1);
                $authorId = $mapper->mapUserId($act['AUTHOR_ID'] ?? null, $responsibleId);
                $editorId = $mapper->mapUserId($act['EDITOR_ID'] ?? null, $authorId);

                // Resolve provider safely (fallback unknown external REST app providers to standard CALL / CUSTOM)
                $providerId = (string)($act['PROVIDER_ID'] ?? '');
                $providerTypeId = (string)($act['PROVIDER_TYPE_ID'] ?? '');
                if ($typeId === \CCrmActivityType::Provider && !\CCrmActivity::GetActivityProvider(['PROVIDER_ID' => $providerId])) {
                    $providerId = 'CRM_TODO';
                    $providerTypeId = 'TODO';
                }

                $fields = [
                    'TYPE_ID' => $typeId,
                    'PROVIDER_ID' => $providerId,
                    'PROVIDER_TYPE_ID' => $providerTypeId,
                    'OWNER_ID' => $boxOwnerId,
                    'OWNER_TYPE_ID' => $ownerTypeId,
                    'SUBJECT' => trim((string)($act['SUBJECT'] ?? 'Дело #' . $cloudActId)),
                    'COMPLETED' => ($act['COMPLETED'] ?? 'Y') === 'Y' ? 'Y' : 'N',
                    'STATUS' => (int)($act['STATUS'] ?? 2),
                    'RESPONSIBLE_ID' => $responsibleId,
                    'AUTHOR_ID' => $authorId,
                    'EDITOR_ID' => $editorId,
                    'PRIORITY' => (int)($act['PRIORITY'] ?? 2),
                    'DIRECTION' => (int)($act['DIRECTION'] ?? 0),
                    'DESCRIPTION' => (string)($act['DESCRIPTION'] ?? ''),
                    'DESCRIPTION_TYPE' => (int)($act['DESCRIPTION_TYPE'] ?? 1),
                    'LOCATION' => (string)($act['LOCATION'] ?? ''),
                    'ORIGIN_ID' => 'CLOUD_ACT_' . $cloudActId,
                    'BINDINGS' => [
                        [
                            'OWNER_TYPE_ID' => $ownerTypeId,
                            'OWNER_ID' => $boxOwnerId,
                        ],
                    ],
                ];

                if (!empty($act['SETTINGS']) && is_array($act['SETTINGS'])) {
                    $fields['SETTINGS'] = $act['SETTINGS'];
                }

                foreach (['START_TIME', 'END_TIME', 'DEADLINE'] as $tf) {
                    if (!empty($act[$tf])) {
                        $ts = strtotime((string)$act[$tf]);
                        if ($ts !== false) {
                            $fields[$tf] = ConvertTimeStamp($ts, 'FULL');
                        }
                    }
                }

                // Map COMMUNICATIONS (Phone / Email bindings to Contact/Lead/Company)
                $comms = [];
                if (!empty($act['COMMUNICATIONS']) && is_array($act['COMMUNICATIONS'])) {
                    foreach ($act['COMMUNICATIONS'] as $cm) {
                        $val = trim((string)($cm['VALUE'] ?? ''));
                        if ($val === '') {
                            continue;
                        }
                        $cmEtId = (int)($cm['ENTITY_TYPE_ID'] ?? $ownerTypeId);
                        $cmBoxId = $this->resolveBoxOwnerId($context, $cmEtId, (int)($cm['ENTITY_ID'] ?? 0)) ?? $boxOwnerId;
                        $comms[] = [
                            'TYPE' => (string)($cm['TYPE'] ?? 'PHONE'),
                            'VALUE' => $val,
                            'ENTITY_TYPE_ID' => $cmBoxId === $boxOwnerId ? $ownerTypeId : $cmEtId,
                            'ENTITY_ID' => $cmBoxId,
                        ];
                    }
                }
                if ($comms === []) {
                    $comms[] = [
                        'TYPE' => $typeId === \CCrmActivityType::Email ? 'EMAIL' : 'PHONE',
                        'VALUE' => '',
                        'ENTITY_TYPE_ID' => $ownerTypeId,
                        'ENTITY_ID' => $boxOwnerId,
                    ];
                }
                $fields['COMMUNICATIONS'] = $comms;

                // Link already-downloaded Disk call recording files (or save deferred cloud file IDs for server sync!)
                $cloudDiskFileIds = [];
                $boxDiskFileIds = [];
                if (!empty($act['FILES']) && is_array($act['FILES'])) {
                    foreach ($act['FILES'] as $fInfo) {
                        $cfId = (int)($fInfo['id'] ?? 0);
                        if ($cfId > 0) {
                            $cloudDiskFileIds[] = $cfId;
                            $bfId = $context->repo->getBoxIntId('disk_file', $cfId);
                            if ($bfId !== null && $bfId > 0) {
                                $boxDiskFileIds[] = $bfId;
                            }
                        }
                    }
                }
                if ($boxDiskFileIds !== []) {
                    $fields['STORAGE_TYPE_ID'] = StorageType::Disk;
                    $fields['STORAGE_ELEMENT_IDS'] = $boxDiskFileIds;
                }

                if ($context->dryRun) {
                    $stats['created']++;
                    continue;
                }

                $boxActId = (int)\CCrmActivity::Add($fields, false, false, [
                    'REGISTER_SONET_EVENT' => false,
                ]);

                if ($boxActId <= 0) {
                    $err = \CCrmActivity::GetLastErrorMessage() ?: 'CCrmActivity::Add failed';
                    $context->repo->logError($this->getName(), 'crm_activity', $cloudActId, $err);
                    $stats['errors']++;
                    continue;
                }

                $createdMysql = TimestampPreserver::toMysqlDateTime((string)($act['CREATED'] ?? ''));
                $updatedMysql = TimestampPreserver::toMysqlDateTime((string)($act['LAST_UPDATED'] ?? ''));
                TimestampPreserver::updateRow('b_crm_act', 'ID', $boxActId, [
                    'CREATED' => $createdMysql,
                    'LAST_UPDATED' => $updatedMysql ?? $createdMysql,
                    'AUTHOR_ID' => $authorId,
                    'EDITOR_ID' => $editorId,
                ]);

                // Also align associated timeline row timestamp
                if ($createdMysql !== null) {
                    $conn = Application::getConnection();
                    $conn->queryExecute(sprintf(
                        "UPDATE b_crm_timeline SET CREATED = '%s', AUTHOR_ID = %d WHERE ASSOCIATED_ENTITY_TYPE_ID = %d AND ASSOCIATED_ENTITY_ID = %d",
                        $conn->getSqlHelper()->forSql($createdMysql),
                        $authorId,
                        \CCrmOwnerType::Activity,
                        $boxActId
                    ));
                }

                $meta = ($cloudDiskFileIds !== [] && count($boxDiskFileIds) < count($cloudDiskFileIds))
                    ? ['deferred_disk_files' => $cloudDiskFileIds]
                    : null;

                $context->repo->setMap('crm_activity', $cloudActId, $boxActId, $updatedMysql, $meta);
                $stats['created']++;

                if ($context->limit > 0 && $stats['created'] >= $context->limit) {
                    break 2;
                }
            }

            $processed = $baseDone + $stats['created'] + $stats['skipped'];
            $context->repo->saveCheckpoint($cpKey, (string)$batch['lastId'], $processed, 'running');

            if ($batchNum % 40 === 0) {
                CliOutput::info(sprintf(
                    '  Активности CRM: обработано=%d (lastCloudId=%d, создано=%d, ошибок=%d, RAM=%dMB)',
                    $processed,
                    $batch['lastId'],
                    $stats['created'],
                    $stats['errors'],
                    (int)(memory_get_usage(true) / 1048576)
                ));
                Bootstrap::checkMemoryWatermark();
            }
        }

        if ($context->limit <= 0) {
            $context->repo->saveCheckpoint($cpKey, 'done', $baseDone + $stats['created'] + $stats['skipped'], 'completed');
        }
        return $stats;
    }

    /**
     * Attaches newly downloaded Disk audio recordings to already-migrated CRM Call Activities on the dedicated server.
     */
    private function relinkDeferredCallRecordings(StageContext $context): int
    {
        $conn = Application::getConnection();
        $res = $conn->query(
            "SELECT id, cloud_id, box_id, meta_json FROM b_mig_id_map WHERE entity_type = 'crm_activity' AND meta_json IS NOT NULL"
        );

        $relinked = 0;
        while ($row = $res->fetch()) {
            $meta = json_decode((string)$row['meta_json'], true) ?: [];
            $deferred = $meta['deferred_disk_files'] ?? [];
            if (!is_array($deferred) || $deferred === []) {
                continue;
            }

            $boxDiskIds = [];
            foreach ($deferred as $cfId) {
                $bfId = $context->repo->getBoxIntId('disk_file', (int)$cfId);
                if ($bfId !== null && $bfId > 0) {
                    $boxDiskIds[] = $bfId;
                }
            }

            if ($boxDiskIds !== []) {
                $boxActId = (int)$row['box_id'];
                TimestampPreserver::updateRow('b_crm_act', 'ID', $boxActId, [
                    'STORAGE_TYPE_ID' => StorageType::Disk,
                    'STORAGE_ELEMENT_IDS' => serialize($boxDiskIds),
                ]);
                $relinked++;
            }
        }

        return $relinked;
    }

    private function resolveBoxOwnerId(StageContext $context, int $ownerTypeId, int $cloudOwnerId): ?int
    {
        if ($cloudOwnerId <= 0) {
            return null;
        }
        $mapKey = match ($ownerTypeId) {
            \CCrmOwnerType::Lead => 'crm_lead',
            \CCrmOwnerType::Deal => 'crm_deal',
            \CCrmOwnerType::Contact => 'crm_contact',
            \CCrmOwnerType::Company => 'crm_company',
            \CCrmOwnerType::Quote => 'crm_quote',
            \CCrmOwnerType::SmartInvoice => 'crm_smart_invoice',
            default => $ownerTypeId >= 128 ? ('crm_item_' . $ownerTypeId) : null,
        };
        if ($mapKey === null) {
            return null;
        }
        return $context->repo->getBoxIntId($mapKey, $cloudOwnerId);
    }
}
