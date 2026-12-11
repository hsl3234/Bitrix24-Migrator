<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use Bitrix\Crm\Category\DealCategory;
use Bitrix\Crm\Relation\RelationManager;
use Bitrix\Crm\RelationIdentifier;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\StatusTable;
use B24Migrator\Bootstrap;
use B24Migrator\Support\CliOutput;

final class CrmMetaStage implements StageInterface
{
    public function getName(): string
    {
        return 'crm_meta';
    }

    public function getDescription(): string
    {
        return 'Метаданные CRM: валюты, воронки, смарт-процессы, статусы/стадии и пользовательские поля UF_CRM_*';
    }

    public function run(StageContext $context): void
    {
        Bootstrap::ensureModules(['crm', 'iblock']);
        CliOutput::title('Этап 2: Метаданные CRM, Смарт-процессы, Воронки и Поля UF_*');

        // 2.1 Currencies
        CliOutput::section('2.1. Валюты CRM');
        $curCnt = $this->syncCurrencies($context);
        CliOutput::success("Валюты проверены/синхронизированы: {$curCnt}");

        // 2.2 Deal Categories (Pipelines)
        CliOutput::section('2.2. Воронки сделок (Deal Categories)');
        $dealCatCnt = $this->syncDealCategories($context);
        CliOutput::success("Воронки сделок синхронизированы: {$dealCatCnt}");

        // 2.3 Smart Processes (Dynamic Types + their Categories)
        CliOutput::section('2.3. Смарт-процессы CRM (Dynamic Types + Воронки)');
        $smartTypes = $this->syncSmartProcesses($context);
        CliOutput::success('Смарт-процессы синхронизированы: ' . count($smartTypes));

        // 2.4 CRM Statuses & Stages (Leads, Deals, Quotes, Smart Invoices, Smart Processes, Dictionaries)
        CliOutput::section('2.4. Справочники статусов и стадии всех воронок');
        $statusCnt = $this->syncStatusesAndStages($context);
        CliOutput::success("Статусы и стадии синхронизированы: {$statusCnt}");

        // 2.5 Custom User Fields (Lead, Deal, Contact, Company, Quote, Smart Invoice, 20 Smart Processes)
        CliOutput::section('2.5. Пользовательские поля CRM (UF_CRM_*) и значения списков');
        $ufStats = $this->syncAllCrmUserFields($context, $smartTypes);
        CliOutput::success(sprintf(
            'Пользовательские поля CRM: создано=%d, уже было/обновлено=%d, значений списков(enum)=%d, ошибок=%d',
            $ufStats['created'],
            $ufStats['existing'],
            $ufStats['enums'],
            $ufStats['errors']
        ));

        $context->repo->saveCheckpoint(
            stage: $this->getName(),
            cursor: 'done',
            processed: $ufStats['created'] + $ufStats['existing'],
            status: $ufStats['errors'] > 0 ? 'completed_with_errors' : 'completed',
            meta: [
                'deal_categories' => $dealCatCnt,
                'smart_processes' => count($smartTypes),
                'statuses' => $statusCnt,
                'uf_stats' => $ufStats,
            ]
        );
    }

    private function syncCurrencies(StageContext $context): int
    {
        $list = $context->cloud->call('crm.currency.list')['result'] ?? [];
        $cnt = 0;
        foreach ($list as $cur) {
            $code = trim((string)($cur['CURRENCY'] ?? ''));
            if ($code === '') {
                continue;
            }
            if (!$context->dryRun && !\CCrmCurrency::GetByID($code)) {
                \CCrmCurrency::Add([
                    'CURRENCY' => $code,
                    'AMOUNT_CNT' => (int)($cur['AMOUNT_CNT'] ?? 1),
                    'AMOUNT' => (float)($cur['AMOUNT'] ?? 1.0),
                    'SORT' => (int)($cur['SORT'] ?? 100),
                ]);
            }
            $cnt++;
        }
        return $cnt;
    }

    private function syncDealCategories(StageContext $context): int
    {
        $cats = $context->cloud->call('crm.category.list', ['entityTypeId' => \CCrmOwnerType::Deal])['result']['categories'] ?? [];
        $existingBoxCats = DealCategory::getAll(false);
        $byName = [];
        foreach ($existingBoxCats as $bc) {
            $byName[mb_strtolower(trim((string)$bc['NAME']))] = (int)$bc['ID'];
        }

        $cnt = 0;
        foreach ($cats as $cat) {
            $cloudCatId = (int)($cat['id'] ?? 0);
            $name = trim((string)($cat['name'] ?? 'Воронка ' . $cloudCatId));
            $sort = (int)($cat['sort'] ?? 100);
            $isDefault = ($cat['isDefault'] ?? 'N') === 'Y' || $cloudCatId === 0;

            if ($isDefault) {
                if (!$context->dryRun) {
                    DealCategory::setDefaultCategoryName($name);
                }
                $context->repo->setMap('deal_category', $cloudCatId, 0, null, ['name' => $name]);
                $cnt++;
                continue;
            }

            $boxCatId = $context->repo->getBoxIntId('deal_category', $cloudCatId);
            if ($boxCatId === null && isset($byName[mb_strtolower($name)])) {
                $boxCatId = $byName[mb_strtolower($name)];
            }

            if ($context->dryRun) {
                $cnt++;
                continue;
            }

            if ($boxCatId !== null && $boxCatId > 0) {
                DealCategory::update($boxCatId, ['NAME' => $name, 'SORT' => $sort]);
            } else {
                $boxCatId = (int)DealCategory::add(['NAME' => $name, 'SORT' => $sort]);
            }

            if ($boxCatId > 0) {
                $context->repo->setMap('deal_category', $cloudCatId, $boxCatId, null, ['name' => $name]);
                $cnt++;
            }
        }

        return $cnt;
    }

    /**
     * @return array<int, array{cloud_id: int, cloud_etid: int, box_id: int, box_etid: int, title: string}>
     */
    private function syncSmartProcesses(StageContext $context): array
    {
        $cloudTypes = [];
        foreach ($context->cloud->iterateByOffset('crm.type.list', [], 0, 'types') as $page) {
            foreach ($page['items'] as $t) {
                $cloudTypes[] = $t;
            }
        }

        $dataClass = Container::getInstance()->getDynamicTypeDataClass();
        $out = [];

        $boolFlagMap = [
            'isCategoriesEnabled'       => 'IS_CATEGORIES_ENABLED',
            'isStagesEnabled'           => 'IS_STAGES_ENABLED',
            'isBeginCloseDatesEnabled'  => 'IS_BEGIN_CLOSE_DATES_ENABLED',
            'isClientEnabled'           => 'IS_CLIENT_ENABLED',
            'isUseInUserfieldEnabled'   => 'IS_USE_IN_USERFIELD_ENABLED',
            'isLinkWithProductsEnabled' => 'IS_LINK_WITH_PRODUCTS_ENABLED',
            'isMycompanyEnabled'        => 'IS_MYCOMPANY_ENABLED',
            'isDocumentsEnabled'        => 'IS_DOCUMENTS_ENABLED',
            'isSourceEnabled'           => 'IS_SOURCE_ENABLED',
            'isObserversEnabled'        => 'IS_OBSERVERS_ENABLED',
            'isRecurringEnabled'        => 'IS_RECURRING_ENABLED',
            'isRecyclebinEnabled'       => 'IS_RECYCLEBIN_ENABLED',
            'isAutomationEnabled'       => 'IS_AUTOMATION_ENABLED',
            'isBizProcEnabled'          => 'IS_BIZ_PROC_ENABLED',
            'isSetOpenPermissions'      => 'IS_SET_OPEN_PERMISSIONS',
            'isPaymentsEnabled'         => 'IS_PAYMENTS_ENABLED',
            'isCountersEnabled'         => 'IS_COUNTERS_ENABLED',
        ];

        foreach ($cloudTypes as $sp) {
            $cloudId = (int)($sp['id'] ?? 0);
            $cloudEtId = (int)($sp['entityTypeId'] ?? 0);
            $title = trim((string)($sp['title'] ?? 'Смарт-процесс ' . $cloudEtId));
            if ($cloudEtId <= 0) {
                continue;
            }

            if ($context->dryRun) {
                $out[] = ['cloud_id' => $cloudId, 'cloud_etid' => $cloudEtId, 'box_id' => $cloudId, 'box_etid' => $cloudEtId, 'title' => $title];
                continue;
            }

            $existingObj = $dataClass::getList([
                'filter' => ['=ENTITY_TYPE_ID' => $cloudEtId],
                'limit' => 1,
            ])->fetchObject();

            $isNew = ($existingObj === null);
            $typeObj = $existingObj ?? $dataClass::createObject();

            if ($isNew) {
                $typeObj->set('ENTITY_TYPE_ID', $cloudEtId);
                $typeObj->set('NAME', $dataClass::generateName($title));
                $createdBy = $context->repo->getBoxIntId('user', (int)($sp['createdBy'] ?? 0), 1) ?? 1;
                $typeObj->set('CREATED_BY', $createdBy);
            }

            $typeObj->set('TITLE', $title);
            if (!empty($sp['code']) && $typeObj->entity->hasField('CODE')) {
                $typeObj->set('CODE', (string)$sp['code']);
            }

            foreach ($boolFlagMap as $cloudKey => $ormField) {
                if (isset($sp[$cloudKey]) && $typeObj->entity->hasField($ormField)) {
                    $typeObj->set($ormField, $sp[$cloudKey] === 'Y' ? 'Y' : 'N');
                }
            }

            $res = $typeObj->save();
            if (!$res->isSuccess()) {
                $err = implode('; ', $res->getErrorMessages());
                $context->repo->logError($this->getName(), 'smart_process', $cloudEtId, $err, $sp);
                CliOutput::error("Ошибка создания смарт-процесса #{$cloudEtId} ({$title}): {$err}");
                continue;
            }

            $boxId = (int)$typeObj->getId();
            $boxEtId = (int)$typeObj->getEntityTypeId();

            $context->repo->setMap('smart_type_etid', $cloudEtId, $boxEtId, null, ['title' => $title]);
            $context->repo->setMap('smart_type_id', $cloudId, $boxId, null, ['title' => $title, 'entityTypeId' => $boxEtId]);

            $out[] = [
                'cloud_id' => $cloudId,
                'cloud_etid' => $cloudEtId,
                'box_id' => $boxId,
                'box_etid' => $boxEtId,
                'title' => $title,
            ];
        }

        // Reload CRM dynamic types cache so Factories see newly created Smart Processes
        if (!$context->dryRun) {
            Container::getInstance()->getDynamicTypesMap()->load();
        }

        // Sync Categories for Smart Processes + Smart Invoice (31)
        $catCmds = [
            'cat_31' => ['method' => 'crm.category.list', 'params' => ['entityTypeId' => \CCrmOwnerType::SmartInvoice]],
        ];
        foreach ($out as $spMeta) {
            $catCmds['cat_' . $spMeta['cloud_etid']] = [
                'method' => 'crm.category.list',
                'params' => ['entityTypeId' => $spMeta['cloud_etid']],
            ];
        }

        $catBatch = $context->cloud->batch($catCmds);
        $etIdsToSync = array_merge([\CCrmOwnerType::SmartInvoice], array_column($out, 'cloud_etid'));

        foreach ($etIdsToSync as $cloudEtId) {
            $boxEtId = $cloudEtId === \CCrmOwnerType::SmartInvoice
                ? \CCrmOwnerType::SmartInvoice
                : ($context->repo->getBoxIntId('smart_type_etid', $cloudEtId) ?? $cloudEtId);

            $factory = Container::getInstance()->getFactory($boxEtId);
            if (!$factory || !$factory->isCategoriesSupported()) {
                continue;
            }

            $cloudCats = $catBatch['result']['cat_' . $cloudEtId]['categories'] ?? [];
            if (!is_array($cloudCats)) {
                continue;
            }

            $existingCats = $factory->getCategories();
            $boxCatByName = [];
            foreach ($existingCats as $ec) {
                $boxCatByName[mb_strtolower(trim((string)$ec->getName()))] = $ec;
            }

            foreach ($cloudCats as $cc) {
                $cloudCatId = (int)($cc['id'] ?? 0);
                $catName = trim((string)($cc['name'] ?? 'Воронка'));
                $catSort = (int)($cc['sort'] ?? 100);
                $isDef = ($cc['isDefault'] ?? 'N') === 'Y';

                if ($context->dryRun) {
                    continue;
                }

                if ($isDef) {
                    $defCat = $factory->getDefaultCategory() ?? $factory->createDefaultCategoryIfNotExist();
                    if ($catName !== '') {
                        $defCat->setName($catName);
                        $defCat->save();
                    }
                    $context->repo->setMap('sp_category_' . $cloudEtId, $cloudCatId, $defCat->getId(), null, ['name' => $catName]);
                    continue;
                }

                $mappedCatId = $context->repo->getBoxIntId('sp_category_' . $cloudEtId, $cloudCatId);
                $catObj = null;
                if ($mappedCatId !== null) {
                    $catObj = $factory->getCategory($mappedCatId);
                }
                if ($catObj === null && isset($boxCatByName[mb_strtolower($catName)])) {
                    $catObj = $boxCatByName[mb_strtolower($catName)];
                }

                if ($catObj !== null) {
                    $catObj->setName($catName);
                    $catObj->setSort($catSort);
                    $catObj->save();
                } else {
                    $catObj = $factory->createCategory([
                        'NAME' => $catName,
                        'SORT' => $catSort,
                    ]);
                    $catObj->save();
                }

                if ($catObj->getId() > 0) {
                    $context->repo->setMap('sp_category_' . $cloudEtId, $cloudCatId, $catObj->getId(), null, ['name' => $catName]);
                }
            }
        }

        // Sync Relations between Smart Processes / standard CRM entities if specified via crm.type.get
        if (!$context->dryRun && $out !== []) {
            $this->syncSmartProcessRelations($context, $out);
        }

        return $out;
    }

    /**
     * @param array<int, array{cloud_id: int, cloud_etid: int, box_id: int, box_etid: int, title: string}> $smartTypes
     */
    private function syncSmartProcessRelations(StageContext $context, array $smartTypes): void
    {
        $cmds = [];
        foreach ($smartTypes as $sp) {
            $cmds['t_' . $sp['cloud_id']] = ['method' => 'crm.type.get', 'params' => ['id' => $sp['cloud_id']]];
        }
        $batch = $context->cloud->batch($cmds);
        $relManager = Container::getInstance()->getRelationManager();

        foreach ($smartTypes as $sp) {
            $detail = $batch['result']['t_' . $sp['cloud_id']]['type'] ?? [];
            $relations = $detail['relations'] ?? [];
            $boxEtId = $sp['box_etid'];

            foreach (($relations['parent'] ?? []) as $p) {
                $parentEtId = (int)($p['entityTypeId'] ?? 0);
                if ($parentEtId <= 0) {
                    continue;
                }
                $id = new RelationIdentifier($parentEtId, $boxEtId);
                if (!$relManager->areTypesBound($id)) {
                    $relManager->bindTypes(
                        \Bitrix\Crm\Relation::create($parentEtId, $boxEtId, ($p['isChildrenListEnabled'] ?? 'Y') === 'Y')
                    );
                }
            }
            foreach (($relations['child'] ?? []) as $c) {
                $childEtId = (int)($c['entityTypeId'] ?? 0);
                if ($childEtId <= 0) {
                    continue;
                }
                $id = new RelationIdentifier($boxEtId, $childEtId);
                if (!$relManager->areTypesBound($id)) {
                    $relManager->bindTypes(
                        \Bitrix\Crm\Relation::create($boxEtId, $childEtId, ($c['isChildrenListEnabled'] ?? 'Y') === 'Y')
                    );
                }
            }
        }
    }

    private function syncStatusesAndStages(StageContext $context): int
    {
        $cloudStatuses = [];
        foreach ($context->cloud->iterateByOffset('crm.status.list', ['order' => ['SORT' => 'ASC']]) as $stPage) {
            foreach ($stPage['items'] as $stRow) {
                $cloudStatuses[] = $stRow;
            }
        }
        if ($cloudStatuses === []) {
            return 0;
        }

        // Group by Cloud ENTITY_ID
        $grouped = [];
        foreach ($cloudStatuses as $st) {
            $eid = (string)($st['ENTITY_ID'] ?? '');
            if ($eid !== '') {
                $grouped[$eid][] = $st;
            }
        }

        $synced = 0;

        foreach ($grouped as $cloudEntityId => $items) {
            [$boxEntityId, $boxPrefix] = $this->resolveBoxStatusEntity($context, $cloudEntityId);
            if ($boxEntityId === null) {
                continue;
            }

            if ($context->dryRun) {
                $synced += count($items);
                continue;
            }

            // Load existing statuses in Box for this ENTITY_ID
            $existingByCode = [];
            $existingBySuffix = [];
            $res = StatusTable::getList([
                'filter' => ['=ENTITY_ID' => $boxEntityId],
            ]);
            while ($row = $res->fetch()) {
                $sid = (string)$row['STATUS_ID'];
                $existingByCode[$sid] = $row;
                $suffix = str_contains($sid, ':') ? explode(':', $sid, 2)[1] : $sid;
                $existingBySuffix[$suffix] = $row;
            }

            $crmStatus = new \CCrmStatus($boxEntityId);

            foreach ($items as $st) {
                $cloudStatusId = (string)($st['STATUS_ID'] ?? '');
                if ($cloudStatusId === '') {
                    continue;
                }

                $suffix = str_contains($cloudStatusId, ':') ? explode(':', $cloudStatusId, 2)[1] : $cloudStatusId;
                $targetStatusId = $boxPrefix !== '' ? ($boxPrefix . ':' . $suffix) : $suffix;

                $name = trim((string)($st['NAME'] ?? $suffix));
                $sort = max(10, (int)($st['SORT'] ?? 100));
                $semantics = (string)($st['SEMANTICS'] ?? ($st['EXTRA']['SEMANTICS'] ?? ''));
                $color = (string)($st['COLOR'] ?? ($st['EXTRA']['COLOR'] ?? ''));

                $match = $existingByCode[$targetStatusId] ?? $existingBySuffix[$suffix] ?? null;

                if ($match !== null) {
                    $boxRowId = (int)$match['ID'];
                    $actualBoxStatusId = (string)$match['STATUS_ID'];
                    $upd = [
                        'NAME' => $name,
                        'SORT' => $sort,
                    ];
                    if ($color !== '') {
                        $upd['COLOR'] = $color;
                    }
                    StatusTable::update($boxRowId, $upd);
                } else {
                    // Insert directly via StatusTable so exact targetStatusId & SEMANTICS are preserved cleanly
                    $addFields = [
                        'ENTITY_ID' => $boxEntityId,
                        'STATUS_ID' => $targetStatusId,
                        'NAME' => $name,
                        'NAME_INIT' => $name,
                        'SORT' => $sort,
                        'SYSTEM' => ($st['SYSTEM'] ?? 'N') === 'Y' ? 'Y' : 'N',
                        'CATEGORY_ID' => (int)($this->extractCategoryIdFromStatusEntity($boxEntityId) ?? 0),
                    ];
                    if ($semantics !== '' && in_array($semantics, ['S', 'F', 'P'], true)) {
                        $addFields['SEMANTICS'] = $semantics;
                    }
                    if ($color !== '') {
                        $addFields['COLOR'] = $color;
                    }

                    $addRes = StatusTable::add($addFields);
                    if (!$addRes->isSuccess()) {
                        // Fallback via CCrmStatus
                        $newId = $crmStatus->Add([
                            'STATUS_ID' => $suffix,
                            'NAME' => $name,
                            'SORT' => $sort,
                            'SEMANTICS' => $semantics,
                            'COLOR' => $color,
                        ], false);
                        if (!$newId) {
                            continue;
                        }
                        $createdRow = StatusTable::getById((int)$newId)->fetch();
                        $actualBoxStatusId = (string)($createdRow['STATUS_ID'] ?? $targetStatusId);
                    } else {
                        $actualBoxStatusId = $targetStatusId;
                    }
                }

                $context->repo->setMap('stage_id', $cloudStatusId, $actualBoxStatusId, null, [
                    'entity_id' => $boxEntityId,
                    'name' => $name,
                ]);
                $synced++;
            }
        }

        StatusTable::cleanCache();
        return $synced;
    }

    /**
     * @return array{0: ?string, 1: string} [boxEntityId, boxStatusPrefix]
     */
    private function resolveBoxStatusEntity(StageContext $context, string $cloudEntityId): array
    {
        // 1. Custom Deal category stages: DEAL_STAGE_13 -> DEAL_STAGE_<boxCatId>, prefix C<boxCatId>
        if (preg_match('/^DEAL_STAGE_(\d+)$/', $cloudEntityId, $m)) {
            $cloudCatId = (int)$m[1];
            $boxCatId = $context->repo->getBoxIntId('deal_category', $cloudCatId);
            if ($boxCatId === null) {
                return [null, ''];
            }
            if ($boxCatId === 0) {
                return ['DEAL_STAGE', ''];
            }
            return ['DEAL_STAGE_' . $boxCatId, 'C' . $boxCatId];
        }

        // 2. Smart Process stages: DYNAMIC_143_STAGE_9 -> DYNAMIC_<boxEtId>_STAGE_<boxCatId>
        if (preg_match('/^DYNAMIC_(\d+)_STAGE_(\d+)$/', $cloudEntityId, $m)) {
            $cloudEtId = (int)$m[1];
            $cloudCatId = (int)$m[2];
            $boxEtId = $context->repo->getBoxIntId('smart_type_etid', $cloudEtId) ?? $cloudEtId;
            $factory = Container::getInstance()->getFactory($boxEtId);
            if (!$factory || !$factory->isStagesEnabled()) {
                return [null, ''];
            }
            $boxCatId = $context->repo->getBoxIntId('sp_category_' . $cloudEtId, $cloudCatId)
                ?? ($factory->getDefaultCategory()?->getId() ?? 0);
            if ($boxCatId <= 0) {
                return [null, ''];
            }
            return [$factory->getStagesEntityId($boxCatId), 'DT' . $boxEtId . '_' . $boxCatId];
        }

        // 3. Smart Invoice stages: SMART_INVOICE_STAGE_7 -> SMART_INVOICE_STAGE_<boxCatId>
        if (preg_match('/^SMART_INVOICE_STAGE_(\d+)$/', $cloudEntityId, $m)) {
            $cloudCatId = (int)$m[1];
            $factory = Container::getInstance()->getFactory(\CCrmOwnerType::SmartInvoice);
            if (!$factory) {
                return [null, ''];
            }
            $boxCatId = $context->repo->getBoxIntId('sp_category_31', $cloudCatId)
                ?? ($factory->getDefaultCategory()?->getId() ?? 0);
            if ($boxCatId <= 0) {
                return [null, ''];
            }
            return [$factory->getStagesEntityId($boxCatId), 'DT31_' . $boxCatId];
        }

        // 4. Standard static dictionaries (STATUS, DEAL_STAGE, SOURCE, CONTACT_TYPE, COMPANY_TYPE, QUOTE_STATUS, etc.)
        return [$cloudEntityId, ''];
    }

    private function extractCategoryIdFromStatusEntity(string $boxEntityId): ?int
    {
        if (preg_match('/_STAGE_(\d+)$/', $boxEntityId, $m)) {
            return (int)$m[1];
        }
        return null;
    }

    /**
     * @param array<int, array{cloud_id: int, cloud_etid: int, box_id: int, box_etid: int, title: string}> $smartTypes
     * @return array{created: int, existing: int, enums: int, errors: int}
     */
    private function syncAllCrmUserFields(StageContext $context, array $smartTypes): array
    {
        global $USER_FIELD_MANAGER;
        $supportedBoxTypes = array_fill_keys(array_keys($USER_FIELD_MANAGER->GetUserType()), true);

        $stats = ['created' => 0, 'existing' => 0, 'enums' => 0, 'errors' => 0];

        // A. Classic CRM entities via crm.<entity>.userfield.list + crm.<entity>.fields
        $classicEntities = [
            'CRM_LEAD'    => ['uf_method' => 'crm.lead.userfield.list',    'fields_method' => 'crm.lead.fields'],
            'CRM_DEAL'    => ['uf_method' => 'crm.deal.userfield.list',    'fields_method' => 'crm.deal.fields'],
            'CRM_CONTACT' => ['uf_method' => 'crm.contact.userfield.list', 'fields_method' => 'crm.contact.fields'],
            'CRM_COMPANY' => ['uf_method' => 'crm.company.userfield.list', 'fields_method' => 'crm.company.fields'],
            'CRM_QUOTE'   => ['uf_method' => 'crm.quote.userfield.list',   'fields_method' => 'crm.quote.fields'],
        ];

        $fieldsCmds = [];
        foreach ($classicEntities as $boxEntityId => $cfg) {
            $fieldsCmds[$boxEntityId . '_fl'] = ['method' => $cfg['fields_method']];
        }
        $classicBatch = $context->cloud->batch($fieldsCmds);

        foreach ($classicEntities as $boxEntityId => $cfg) {
            $ufList = [];
            foreach ($context->cloud->iterateByOffset($cfg['uf_method']) as $ufPage) {
                foreach ($ufPage['items'] as $ufItem) {
                    $ufList[] = $ufItem;
                }
            }
            $fieldMetaMap = $classicBatch['result'][$boxEntityId . '_fl'] ?? [];
            if ($ufList === []) {
                continue;
            }

            CliOutput::info(sprintf('  Обработка полей %s (%d шт.)...', $boxEntityId, count($ufList)));
            foreach ($ufList as $uf) {
                $cloudFieldName = (string)($uf['FIELD_NAME'] ?? '');
                if (!str_starts_with($cloudFieldName, 'UF_')) {
                    continue;
                }

                // Field names on classic CRM entities stay 1:1 identical (<= 50 chars)
                $boxFieldName = mb_substr($cloudFieldName, 0, 50);
                $meta = $fieldMetaMap[$cloudFieldName] ?? [];
                $label = trim((string)($meta['formLabel'] ?? $meta['listLabel'] ?? $meta['title'] ?? $cloudFieldName));
                if ($label === '') {
                    $label = $cloudFieldName;
                }

                $userTypeId = (string)($uf['USER_TYPE_ID'] ?? $meta['type'] ?? 'string');
                if (!isset($supportedBoxTypes[$userTypeId])) {
                    $userTypeId = 'string';
                }

                $enumItems = is_array($uf['LIST'] ?? null) ? $uf['LIST'] : (is_array($meta['items'] ?? null) ? $meta['items'] : []);

                $this->upsertSingleUserField(
                    context: $context,
                    boxEntityId: $boxEntityId,
                    cloudFieldName: $cloudFieldName,
                    boxFieldName: $boxFieldName,
                    userTypeId: $userTypeId,
                    multiple: ($uf['MULTIPLE'] ?? 'N') === 'Y',
                    mandatory: ($uf['MANDATORY'] ?? 'N') === 'Y',
                    sort: (int)($uf['SORT'] ?? 100),
                    settings: is_array($uf['SETTINGS'] ?? null) ? $uf['SETTINGS'] : [],
                    label: $label,
                    enumItems: $enumItems,
                    stats: $stats
                );
            }
        }

        // B. Smart Invoice (entityTypeId=31) + 20 Smart Processes via crm.item.fields
        $itemFieldCmds = [
            'if_31' => ['method' => 'crm.item.fields', 'params' => ['entityTypeId' => \CCrmOwnerType::SmartInvoice]],
        ];
        foreach ($smartTypes as $sp) {
            $itemFieldCmds['if_' . $sp['cloud_etid']] = [
                'method' => 'crm.item.fields',
                'params' => ['entityTypeId' => $sp['cloud_etid']],
            ];
        }
        $itemFieldsBatch = $context->cloud->batch($itemFieldCmds);

        // Smart Invoice UF entity ID
        $siFactory = Container::getInstance()->getFactory(\CCrmOwnerType::SmartInvoice);
        $dynamicTargets = [];
        if ($siFactory) {
            $dynamicTargets[] = [
                'cloud_etid' => \CCrmOwnerType::SmartInvoice,
                'box_uf_entity' => $siFactory->getUserFieldEntityId(),
                'cloud_type_id' => 0,
                'box_type_id' => 0,
                'title' => 'Smart Invoice',
            ];
        }
        foreach ($smartTypes as $sp) {
            $spFactory = Container::getInstance()->getFactory($sp['box_etid']);
            $boxUfEntity = $spFactory ? $spFactory->getUserFieldEntityId() : ('CRM_' . $sp['box_id']);
            $dynamicTargets[] = [
                'cloud_etid' => $sp['cloud_etid'],
                'box_uf_entity' => $boxUfEntity,
                'cloud_type_id' => $sp['cloud_id'],
                'box_type_id' => $sp['box_id'],
                'title' => $sp['title'],
            ];
        }

        foreach ($dynamicTargets as $dt) {
            $fieldsDict = $itemFieldsBatch['result']['if_' . $dt['cloud_etid']]['fields'] ?? [];
            if (!is_array($fieldsDict)) {
                continue;
            }

            foreach ($fieldsDict as $camelKey => $meta) {
                if (empty($meta['isDynamic']) && !str_starts_with((string)$camelKey, 'ufCrm')) {
                    continue;
                }
                $cloudUpperName = (string)($meta['upperName'] ?? '');
                if (!str_starts_with($cloudUpperName, 'UF_')) {
                    continue;
                }

                // Remap UF_CRM_<cloudTypeId>_<suffix> -> UF_CRM_<boxTypeId>_<suffix>
                $boxFieldName = $cloudUpperName;
                if ($dt['cloud_type_id'] > 0 && $dt['box_type_id'] > 0) {
                    $prefix = 'UF_CRM_' . $dt['cloud_type_id'] . '_';
                    if (str_starts_with($cloudUpperName, $prefix)) {
                        $boxFieldName = 'UF_CRM_' . $dt['box_type_id'] . '_' . substr($cloudUpperName, strlen($prefix));
                    }
                }
                $boxFieldName = mb_substr($boxFieldName, 0, 50);

                $label = trim((string)($meta['formLabel'] ?? $meta['title'] ?? $meta['listLabel'] ?? $boxFieldName));
                $userTypeId = (string)($meta['type'] ?? 'string');
                if (!isset($supportedBoxTypes[$userTypeId])) {
                    $userTypeId = 'string';
                }

                $this->upsertSingleUserField(
                    context: $context,
                    boxEntityId: $dt['box_uf_entity'],
                    cloudFieldName: $cloudUpperName,
                    boxFieldName: $boxFieldName,
                    userTypeId: $userTypeId,
                    multiple: !empty($meta['isMultiple']),
                    mandatory: !empty($meta['isRequired']),
                    sort: 100,
                    settings: is_array($meta['settings'] ?? null) ? $meta['settings'] : [],
                    label: $label,
                    enumItems: is_array($meta['items'] ?? null) ? $meta['items'] : [],
                    stats: $stats
                );
            }
        }

        return $stats;
    }

    /**
     * @param array<int, array> $enumItems
     * @param array{created: int, existing: int, enums: int, errors: int} $stats
     */
    private function upsertSingleUserField(
        StageContext $context,
        string $boxEntityId,
        string $cloudFieldName,
        string $boxFieldName,
        string $userTypeId,
        bool $multiple,
        bool $mandatory,
        int $sort,
        array $settings,
        string $label,
        array $enumItems,
        array &$stats
    ): void {
        if ($context->dryRun) {
            $stats['created']++;
            return;
        }

        $existingRow = \CUserTypeEntity::GetList([], [
            'ENTITY_ID' => $boxEntityId,
            'FIELD_NAME' => $boxFieldName,
        ])->Fetch();

        $ute = new \CUserTypeEntity();
        $ufId = 0;

        // Sanitize SETTINGS for iblock bindings so nonexistent cloud iblock IDs don't break UF creation
        if (in_array($userTypeId, ['iblock_section', 'iblock_element'], true)) {
            if ($userTypeId === 'iblock_section') {
                $settings['IBLOCK_ID'] = (int)\COption::GetOptionInt('intranet', 'iblock_structure', 3);
            }
        }

        if ($existingRow) {
            $ufId = (int)$existingRow['ID'];
            $ute->Update($ufId, [
                'EDIT_FORM_LABEL' => ['ru' => $label, 'en' => $label],
                'LIST_COLUMN_LABEL' => ['ru' => $label, 'en' => $label],
                'LIST_FILTER_LABEL' => ['ru' => $label, 'en' => $label],
            ]);
            $stats['existing']++;
        } else {
            // Note: create with MANDATORY='N' during migration so historical records never fail, store real mandatory flag in meta
            $ufId = (int)$ute->Add([
                'ENTITY_ID' => $boxEntityId,
                'FIELD_NAME' => $boxFieldName,
                'USER_TYPE_ID' => $userTypeId,
                'XML_ID' => $cloudFieldName,
                'SORT' => max(10, $sort),
                'MULTIPLE' => $multiple ? 'Y' : 'N',
                'MANDATORY' => 'N',
                'SHOW_FILTER' => 'I',
                'SHOW_IN_LIST' => 'Y',
                'EDIT_IN_LIST' => 'Y',
                'IS_SEARCHABLE' => 'Y',
                'SETTINGS' => $settings,
                'EDIT_FORM_LABEL' => ['ru' => $label, 'en' => $label],
                'LIST_COLUMN_LABEL' => ['ru' => $label, 'en' => $label],
                'LIST_FILTER_LABEL' => ['ru' => $label, 'en' => $label],
            ]);

            if ($ufId <= 0) {
                global $APPLICATION;
                $ex = $APPLICATION->GetException();
                $err = $ex ? $ex->GetString() : 'Unknown CUserTypeEntity::Add error';
                $context->repo->logError($this->getName(), 'userfield', $boxEntityId . ':' . $cloudFieldName, $err);
                $stats['errors']++;
                return;
            }
            $stats['created']++;
        }

        // Save field name mapping (critical when cloud UF_CRM_5_xxx maps to box UF_CRM_1_xxx)
        $context->repo->setMap('uf_field:' . $boxEntityId, $cloudFieldName, $boxFieldName, null, [
            'uf_id' => $ufId,
            'type' => $userTypeId,
            'was_mandatory' => $mandatory ? 'Y' : 'N',
            'label' => $label,
        ]);

        // Sync enumeration values and map cloud_enum_id -> box_enum_id
        if ($userTypeId === 'enumeration' && $enumItems !== [] && $ufId > 0) {
            $stats['enums'] += $this->syncEnumValues($context, $ufId, $boxFieldName, $enumItems);
        }
    }

    /**
     * @param array<int, array> $cloudEnumItems
     */
    private function syncEnumValues(StageContext $context, int $boxUfId, string $boxFieldName, array $cloudEnumItems): int
    {
        $existingByXml = [];
        $existingByVal = [];
        $enumApi = new \CUserFieldEnum();
        $res = $enumApi->GetList([], ['USER_FIELD_ID' => $boxUfId]);
        while ($row = $res->Fetch()) {
            if (!empty($row['XML_ID'])) {
                $existingByXml[(string)$row['XML_ID']] = $row;
            }
            $existingByVal[mb_strtolower(trim((string)$row['VALUE']))] = $row;
        }

        $setPayload = [];
        $nIdx = 0;

        foreach ($cloudEnumItems as $idx => $item) {
            $cloudEnumId = (string)($item['ID'] ?? '');
            $val = trim((string)($item['VALUE'] ?? ''));
            if ($cloudEnumId === '' || $val === '') {
                continue;
            }

            $xmlTag = 'CENUM_' . $cloudEnumId;
            $sort = (int)($item['SORT'] ?? (($idx + 1) * 10));
            $def = ($item['DEF'] ?? 'N') === 'Y' ? 'Y' : 'N';

            $match = $existingByXml[$xmlTag] ?? $existingByVal[mb_strtolower($val)] ?? null;
            if ($match !== null) {
                $setPayload[$match['ID']] = [
                    'VALUE' => $val,
                    'SORT' => $sort,
                    'DEF' => $def,
                    'XML_ID' => $xmlTag,
                ];
            } else {
                $setPayload['n' . $nIdx] = [
                    'VALUE' => $val,
                    'SORT' => $sort,
                    'DEF' => $def,
                    'XML_ID' => $xmlTag,
                ];
                $nIdx++;
            }
        }

        if ($setPayload === []) {
            return 0;
        }

        $enumApi->SetEnumValues($boxUfId, $setPayload);

        // Read back saved enums to store exact cloud_enum_id -> box_enum_id mapping
        $mappedCount = 0;
        $resAfter = $enumApi->GetList([], ['USER_FIELD_ID' => $boxUfId]);
        $byXmlAfter = [];
        $byValAfter = [];
        while ($row = $resAfter->Fetch()) {
            if (!empty($row['XML_ID'])) {
                $byXmlAfter[(string)$row['XML_ID']] = (int)$row['ID'];
            }
            $byValAfter[mb_strtolower(trim((string)$row['VALUE']))] = (int)$row['ID'];
        }

        foreach ($cloudEnumItems as $item) {
            $cloudEnumId = (string)($item['ID'] ?? '');
            $val = trim((string)($item['VALUE'] ?? ''));
            if ($cloudEnumId === '' || $val === '') {
                continue;
            }
            $xmlTag = 'CENUM_' . $cloudEnumId;
            $boxEnumId = $byXmlAfter[$xmlTag] ?? $byValAfter[mb_strtolower($val)] ?? null;
            if ($boxEnumId !== null) {
                $context->repo->setMap('uf_enum', $boxFieldName . ':' . $cloudEnumId, $boxEnumId);
                $mappedCount++;
            }
        }

        return $mappedCount;
    }
}
