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

final class ListsRpaStage implements StageInterface
{
    public function getName(): string
    {
        return 'lists_rpa';
    }

    public function getDescription(): string
    {
        return 'Универсальные списки и Процессы в ленте новостей (структура полей и элементы)';
    }

    public function run(StageContext $context): void
    {
        Bootstrap::ensureModules(['iblock', 'lists']);
        CliOutput::title('Этап 7: Универсальные списки, Процессы в ленте и RPA');

        $mapper = new CrmFieldMapper($context->repo, $context->cloud);
        $totalElements = 0;
        $totalLists = 0;

        foreach (['lists', 'bitrix_processes'] as $iblockType) {
            $cloudLists = [];
            foreach ($context->cloud->iterateByOffset('lists.get', ['IBLOCK_TYPE_ID' => $iblockType]) as $page) {
                foreach ($page['items'] as $lst) {
                    $cloudLists[] = $lst;
                }
            }

            foreach ($cloudLists as $lst) {
                $cloudIblockId = (int)($lst['ID'] ?? 0);
                $listName = trim((string)($lst['NAME'] ?? 'Список #' . $cloudIblockId));
                if ($cloudIblockId <= 0) {
                    continue;
                }

                CliOutput::section("Список [{$iblockType}] #{$cloudIblockId}: {$listName}");
                $boxIblockId = $this->ensureListIblock($context, $iblockType, $lst);
                if ($boxIblockId <= 0) {
                    continue;
                }
                $totalLists++;

                // Sync list properties (lists.field.get)
                $propMap = $this->syncListFields($context, $iblockType, $cloudIblockId, $boxIblockId);

                // Sync list elements via fast >ID cursor
                $cnt = $this->syncListElements($context, $mapper, $iblockType, $cloudIblockId, $boxIblockId, $propMap);
                $totalElements += $cnt;
                CliOutput::success("  Список '{$listName}' готов: перенесено/проверено элементов = {$cnt}");
            }
        }

        $context->repo->saveCheckpoint(
            stage: $this->getName(),
            cursor: 'done',
            processed: $totalElements,
            status: 'completed',
            meta: ['lists' => $totalLists, 'elements' => $totalElements]
        );
    }

    private function ensureListIblock(StageContext $context, string $iblockType, array $lst): int
    {
        $cloudIblockId = (int)$lst['ID'];
        $mapped = $context->repo->getBoxIntId('list_iblock', $cloudIblockId);
        if ($mapped !== null && $mapped > 0) {
            return $mapped;
        }

        $xmlId = 'CLOUD_LIST_' . $cloudIblockId;
        $existing = \CIBlock::GetList([], ['TYPE' => $iblockType, '=XML_ID' => $xmlId, 'CHECK_PERMISSIONS' => 'N'])->Fetch();
        if ($existing) {
            $id = (int)$existing['ID'];
            $context->repo->setMap('list_iblock', $cloudIblockId, $id);
            return $id;
        }

        // For bitrix_processes standard built-in processes (vacation, business trip, etc.), match by NAME if default exists
        if ($iblockType === 'bitrix_processes') {
            $byName = \CIBlock::GetList([], ['TYPE' => $iblockType, '=NAME' => trim((string)$lst['NAME']), 'CHECK_PERMISSIONS' => 'N'])->Fetch();
            if ($byName) {
                $id = (int)$byName['ID'];
                $context->repo->setMap('list_iblock', $cloudIblockId, $id);
                return $id;
            }
        }

        if ($context->dryRun) {
            return 1;
        }

        $ib = new \CIBlock();
        $newId = (int)$ib->Add([
            'IBLOCK_TYPE_ID' => $iblockType,
            'LID' => ['s1'],
            'NAME' => trim((string)($lst['NAME'] ?? 'Список ' . $cloudIblockId)),
            'DESCRIPTION' => (string)($lst['DESCRIPTION'] ?? ''),
            'SORT' => (int)($lst['SORT'] ?? 500),
            'ACTIVE' => 'Y',
            'WORKFLOW' => 'N',
            'BIZPROC' => ($lst['BIZPROC'] ?? 'Y') === 'Y' ? 'Y' : 'N',
            'RIGHTS_MODE' => 'S',
            'XML_ID' => $xmlId,
            'GROUP_ID' => [1 => 'X', 2 => 'R'],
        ]);

        if ($newId <= 0) {
            $context->repo->logError($this->getName(), 'list_iblock', $cloudIblockId, $ib->LAST_ERROR ?: 'CIBlock::Add failed');
            return 0;
        }

        $context->repo->setMap('list_iblock', $cloudIblockId, $newId);
        return $newId;
    }

    /**
     * @return array<string, array{box_prop_id: int, type: string, user_type: string, multiple: bool, enum_map: array<string, int>}>
     */
    private function syncListFields(StageContext $context, string $iblockType, int $cloudIblockId, int $boxIblockId): array
    {
        $rawFields = $context->cloud->call('lists.field.get', [
            'IBLOCK_TYPE_ID' => $iblockType,
            'IBLOCK_ID' => $cloudIblockId,
        ])['result'] ?? [];

        if (!is_array($rawFields)) {
            return [];
        }

        $existingProps = [];
        $pRes = \CIBlockProperty::GetList([], ['IBLOCK_ID' => $boxIblockId]);
        while ($pr = $pRes->Fetch()) {
            $existingProps[(string)$pr['XML_ID']] = $pr;
            if (!empty($pr['CODE'])) {
                $existingProps['CODE:' . $pr['CODE']] = $pr;
            }
        }

        $propApi = new \CIBlockProperty();
        $propMap = [];

        foreach ($rawFields as $fieldKey => $f) {
            if (!str_starts_with((string)$fieldKey, 'PROPERTY_')) {
                continue;
            }

            $rawType = (string)($f['TYPE'] ?? 'S');
            $propType = 'S';
            $userType = '';
            if (str_contains($rawType, ':')) {
                [$propType, $userType] = explode(':', $rawType, 2);
            } elseif (in_array($rawType, ['S', 'N', 'L', 'F', 'G', 'E'], true)) {
                $propType = $rawType;
            }

            // Fallback unsupported File/Element refs without target iblock to String if needed
            if ($propType === 'F') {
                continue;
            }

            $xmlTag = 'CLPROP_' . $fieldKey;
            $code = trim((string)($f['CODE'] ?? ''));
            $match = $existingProps[$xmlTag] ?? ($code !== '' ? ($existingProps['CODE:' . $code] ?? null) : null);
            $multiple = ($f['MULTIPLE'] ?? 'N') === 'Y';

            $boxPropId = 0;
            if ($match !== null) {
                $boxPropId = (int)$match['ID'];
            } elseif (!$context->dryRun) {
                $pFields = [
                    'IBLOCK_ID' => $boxIblockId,
                    'NAME' => trim((string)($f['NAME'] ?? $fieldKey)),
                    'ACTIVE' => 'Y',
                    'SORT' => (int)($f['SORT'] ?? 500),
                    'CODE' => $code !== '' ? $code : $fieldKey,
                    'PROPERTY_TYPE' => in_array($propType, ['S', 'N', 'L'], true) ? $propType : 'S',
                    'USER_TYPE' => in_array($userType, ['Date', 'DateTime', 'employee', 'ECrm', 'HTML'], true) ? $userType : '',
                    'MULTIPLE' => $multiple ? 'Y' : 'N',
                    'IS_REQUIRED' => 'N',
                    'XML_ID' => $xmlTag,
                ];

                if ($propType === 'L' && !empty($f['DISPLAY_VALUES_FORM']) && is_array($f['DISPLAY_VALUES_FORM'])) {
                    $values = [];
                    $sIdx = 10;
                    foreach ($f['DISPLAY_VALUES_FORM'] as $cEnumId => $enumVal) {
                        $values['n' . $sIdx] = [
                            'VALUE' => (string)$enumVal,
                            'SORT' => $sIdx,
                            'DEF' => 'N',
                            'XML_ID' => 'LPENUM_' . $cEnumId,
                        ];
                        $sIdx += 10;
                    }
                    $pFields['VALUES'] = $values;
                }

                $boxPropId = (int)$propApi->Add($pFields);
            }

            if ($boxPropId > 0) {
                $enumMap = [];
                if ($propType === 'L') {
                    $eRes = \CIBlockPropertyEnum::GetList([], ['PROPERTY_ID' => $boxPropId]);
                    while ($er = $eRes->Fetch()) {
                        $x = (string)$er['XML_ID'];
                        if (str_starts_with($x, 'LPENUM_')) {
                            $enumMap[substr($x, 7)] = (int)$er['ID'];
                        }
                    }
                }
                $context->repo->setMap('list_prop:' . $cloudIblockId, (string)$fieldKey, (string)$boxPropId);
                $propMap[(string)$fieldKey] = [
                    'box_prop_id' => $boxPropId,
                    'type' => $propType,
                    'user_type' => $userType,
                    'multiple' => $multiple,
                    'enum_map' => $enumMap,
                ];
            }
        }

        return $propMap;
    }

    /**
     * @param array<string, array{box_prop_id: int, type: string, user_type: string, multiple: bool, enum_map: array<string, int>}> $propMap
     */
    private function syncListElements(
        StageContext $context,
        CrmFieldMapper $mapper,
        string $iblockType,
        int $cloudIblockId,
        int $boxIblockId,
        array $propMap
    ): int {
        $cpKey = 'lists_elements_' . $cloudIblockId;
        $cp = !$context->resetCheckpoint ? $context->repo->getCheckpoint($cpKey) : null;
        if ($cp && ($cp['status'] ?? '') === 'completed' && !$context->delta) {
            return (int)($cp['total_processed'] ?? 0);
        }
        $afterId = ($cp && $cp['last_cursor'] !== 'done' && !$context->delta) ? (int)$cp['last_cursor'] : 0;
        $baseDone = ($afterId > 0 && $cp) ? (int)$cp['total_processed'] : 0;

        $created = 0;
        $skipped = 0;
        $elApi = new \CIBlockElement();

        $params = [
            'IBLOCK_TYPE_ID' => $iblockType,
            'IBLOCK_ID' => $cloudIblockId,
        ];

        $batchNum = 0;
        foreach ($context->cloud->iterateByIdCursor('lists.element.get', $params, $afterId) as $batch) {
            $batchNum++;
            $items = $batch['items'];
            $cloudIds = array_map(static fn($r) => (int)$r['ID'], $items);
            $existingMap = $context->repo->getBoxIdBatch('list_element', $cloudIds);

            foreach ($items as $el) {
                $cloudElId = (int)($el['ID'] ?? 0);
                if ($cloudElId <= 0) {
                    continue;
                }
                if (isset($existingMap[(string)$cloudElId]) && !$context->delta) {
                    $skipped++;
                    continue;
                }

                $createdBy = $mapper->mapUserId($el['CREATED_BY'] ?? null, 1);
                $modifiedBy = $mapper->mapUserId($el['MODIFIED_BY'] ?? null, $createdBy);

                $propValues = [];
                foreach ($propMap as $cloudPropKey => $pMeta) {
                    if (empty($el[$cloudPropKey]) || !is_array($el[$cloudPropKey])) {
                        continue;
                    }
                    // Bitrix lists.element.get returns PROPERTY_XXX as ["valueId" => "actualValue", ...]
                    $vals = array_values($el[$cloudPropKey]);
                    $mappedVals = [];
                    foreach ($vals as $v) {
                        if ($v === null || $v === '') {
                            continue;
                        }
                        if ($pMeta['type'] === 'L') {
                            if (isset($pMeta['enum_map'][(string)$v])) {
                                $mappedVals[] = $pMeta['enum_map'][(string)$v];
                            }
                        } elseif ($pMeta['user_type'] === 'employee') {
                            $mu = $mapper->mapOptionalUserId($v);
                            if ($mu !== null) {
                                $mappedVals[] = $mu;
                            }
                        } else {
                            $mappedVals[] = is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE);
                        }
                    }
                    if ($mappedVals !== []) {
                        $propValues[$pMeta['box_prop_id']] = $pMeta['multiple'] ? $mappedVals : $mappedVals[0];
                    }
                }

                if ($context->dryRun) {
                    $created++;
                    continue;
                }

                $boxElId = (int)$elApi->Add([
                    'IBLOCK_ID' => $boxIblockId,
                    'NAME' => trim((string)($el['NAME'] ?? 'Элемент #' . $cloudElId)),
                    'ACTIVE' => 'Y',
                    'CREATED_BY' => $createdBy,
                    'MODIFIED_BY' => $modifiedBy,
                    'XML_ID' => 'CLOUD_LEL_' . $cloudElId,
                    'PROPERTY_VALUES' => $propValues,
                ], false, false, false);

                if ($boxElId <= 0) {
                    $context->repo->logError($this->getName(), 'list_element', $cloudElId, $elApi->LAST_ERROR ?: 'CIBlockElement::Add error');
                    continue;
                }

                $dtCreate = TimestampPreserver::toMysqlDateTime((string)($el['DATE_CREATE'] ?? ''));
                $dtMod = TimestampPreserver::toMysqlDateTime((string)($el['TIMESTAMP_X'] ?? ''));
                if ($dtCreate !== null || $dtMod !== null) {
                    TimestampPreserver::updateRow('b_iblock_element', 'ID', $boxElId, [
                        'DATE_CREATE' => $dtCreate,
                        'TIMESTAMP_X' => $dtMod ?? $dtCreate,
                        'CREATED_BY' => $createdBy,
                        'MODIFIED_BY' => $modifiedBy,
                    ]);
                }

                $context->repo->setMap('list_element', $cloudElId, $boxElId);
                $created++;

                if ($context->limit > 0 && $created >= $context->limit) {
                    break 2;
                }
            }

            $processed = $baseDone + $created + $skipped;
            $context->repo->saveCheckpoint($cpKey, (string)$batch['lastId'], $processed, 'running');

            if ($batchNum % 40 === 0) {
                CliOutput::info(sprintf(
                    '    Элементы списка #%d: обработано=%d (lastCloudId=%d, создано=%d, RAM=%dMB)',
                    $cloudIblockId,
                    $processed,
                    $batch['lastId'],
                    $created,
                    (int)(memory_get_usage(true) / 1048576)
                ));
                Bootstrap::checkMemoryWatermark();
            }
        }

        if ($context->limit <= 0) {
            $context->repo->saveCheckpoint($cpKey, 'done', $baseDone + $created + $skipped, 'completed');
        }
        return $baseDone + $created + $skipped;
    }
}
