<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use Bitrix\Crm\Service\Container;
use Bitrix\Main\Type\Date;
use B24Migrator\Bootstrap;
use B24Migrator\Support\CliOutput;
use B24Migrator\Support\CrmFieldMapper;
use B24Migrator\Support\TimestampPreserver;

final class CrmEntitiesStage implements StageInterface
{
    public function getName(): string
    {
        return 'crm_entities';
    }

    public function getDescription(): string
    {
        return 'Сущности CRM: Лиды, Сделки, Предложения, Смарт-счета и элементы всех Смарт-процессов';
    }

    public function run(StageContext $context): void
    {
        Bootstrap::ensureModules(['crm']);
        CliOutput::title('Этап 5: Лиды, Сделки, Предложения, Счета и Смарт-процессы');

        $mapper = new CrmFieldMapper($context->repo, $context->cloud);
        $onlySub = $context->getStringOption('only', ''); // optional: leads, deals, quotes, dynamic

        $summary = [];

        if ($onlySub === '' || $onlySub === 'leads') {
            CliOutput::section('5.1. Импорт Лидов (crm.lead.list)');
            $summary['leads'] = $this->syncLeads($context, $mapper);
            CliOutput::success(sprintf(
                'Лиды готовы: создано=%d, пропущено=%d, ошибок=%d',
                $summary['leads']['created'],
                $summary['leads']['skipped'],
                $summary['leads']['errors']
            ));
        }

        if ($onlySub === '' || $onlySub === 'deals') {
            CliOutput::section('5.2. Импорт Сделок (crm.deal.list)');
            $summary['deals'] = $this->syncDeals($context, $mapper);
            CliOutput::success(sprintf(
                'Сделки готовы: создано=%d, пропущено=%d, ошибок=%d',
                $summary['deals']['created'],
                $summary['deals']['skipped'],
                $summary['deals']['errors']
            ));
        }

        if ($onlySub === '' || $onlySub === 'quotes') {
            CliOutput::section('5.3. Импорт Предложений (crm.quote.list)');
            $summary['quotes'] = $this->syncQuotes($context, $mapper);
            CliOutput::success(sprintf(
                'Предложения готовы: создано=%d, пропущено=%d, ошибок=%d',
                $summary['quotes']['created'],
                $summary['quotes']['skipped'],
                $summary['quotes']['errors']
            ));
        }

        if ($onlySub === '' || $onlySub === 'dynamic') {
            CliOutput::section('5.4. Импорт Смарт-счетов (31) и всех 20 Смарт-процессов (crm.item.list)');
            $summary['dynamic'] = $this->syncDynamicItems($context, $mapper);
            CliOutput::success(sprintf(
                'Смарт-процессы и счета готовы: создано=%d, пропущено=%d, ошибок=%d',
                $summary['dynamic']['created'],
                $summary['dynamic']['skipped'],
                $summary['dynamic']['errors']
            ));
        }

        $totCreated = 0;
        $totErr = 0;
        foreach ($summary as $s) {
            $totCreated += ($s['created'] ?? 0) + ($s['skipped'] ?? 0);
            $totErr += ($s['errors'] ?? 0);
        }

        $context->repo->saveCheckpoint(
            stage: $this->getName(),
            cursor: 'done',
            processed: $totCreated,
            status: $totErr > 0 ? 'completed_with_errors' : 'completed',
            meta: $summary
        );
    }

    /**
     * @return array{created: int, skipped: int, errors: int}
     */
    private function syncLeads(StageContext $context, CrmFieldMapper $mapper): array
    {
        $cpKey = 'crm_entities_leads';
        $cp = !$context->resetCheckpoint ? $context->repo->getCheckpoint($cpKey) : null;
        if ($cp && ($cp['status'] ?? '') === 'completed' && !$context->delta) {
            return ['created' => 0, 'skipped' => (int)($cp['total_processed'] ?? 0), 'errors' => 0];
        }
        $afterId = ($cp && $cp['last_cursor'] !== 'done' && !$context->delta) ? (int)$cp['last_cursor'] : 0;
        $baseDone = ($afterId > 0 && $cp) ? (int)$cp['total_processed'] : 0;

        $stats = ['created' => 0, 'skipped' => 0, 'errors' => 0];
        $api = new \CCrmLead(false);

        $params = [
            'select' => ['*', 'UF_*', 'PHONE', 'EMAIL', 'WEB', 'IM'],
        ];

        $batchNum = 0;
        foreach ($context->cloud->iterateByIdCursor('crm.lead.list', $params, $afterId) as $batch) {
            $batchNum++;
            $items = $batch['items'];

            $cloudLeadIds = [];
            $cloudContactIds = [];
            $cloudCompanyIds = [];
            foreach ($items as $r) {
                $cloudLeadIds[] = (int)$r['ID'];
                if (!empty($r['CONTACT_ID']) && (int)$r['CONTACT_ID'] > 0) {
                    $cloudContactIds[] = (int)$r['CONTACT_ID'];
                }
                if (!empty($r['COMPANY_ID']) && (int)$r['COMPANY_ID'] > 0) {
                    $cloudCompanyIds[] = (int)$r['COMPANY_ID'];
                }
            }

            $existingLeads = $context->repo->getBoxIdBatch('crm_lead', $cloudLeadIds);
            $contactMap = $context->repo->getBoxIdBatch('crm_contact', $cloudContactIds);
            $companyMap = $context->repo->getBoxIdBatch('crm_company', $cloudCompanyIds);

            foreach ($items as $row) {
                $cloudId = (int)$row['ID'];
                if (isset($existingLeads[(string)$cloudId]) && !$context->delta) {
                    $stats['skipped']++;
                    continue;
                }

                $assignedBy = $mapper->mapUserId($row['ASSIGNED_BY_ID'] ?? null, 1);
                $createdBy = $mapper->mapUserId($row['CREATED_BY_ID'] ?? null, $assignedBy);
                $modifyBy = $mapper->mapUserId($row['MODIFY_BY_ID'] ?? null, $createdBy);

                $title = trim((string)($row['TITLE'] ?? ''));
                if ($title === '') {
                    $title = 'Лид #' . $cloudId;
                }

                $fields = [
                    'TITLE' => $title,
                    'HONORIFIC' => (string)($row['HONORIFIC'] ?? ''),
                    'NAME' => trim((string)($row['NAME'] ?? '')),
                    'SECOND_NAME' => trim((string)($row['SECOND_NAME'] ?? '')),
                    'LAST_NAME' => trim((string)($row['LAST_NAME'] ?? '')),
                    'COMPANY_TITLE' => trim((string)($row['COMPANY_TITLE'] ?? '')),
                    'POST' => trim((string)($row['POST'] ?? '')),
                    'STATUS_ID' => $mapper->mapStageId((string)($row['STATUS_ID'] ?? 'NEW'), 'NEW'),
                    'STATUS_DESCRIPTION' => (string)($row['STATUS_DESCRIPTION'] ?? ''),
                    'SOURCE_ID' => (string)($row['SOURCE_ID'] ?? ''),
                    'SOURCE_DESCRIPTION' => (string)($row['SOURCE_DESCRIPTION'] ?? ''),
                    'CURRENCY_ID' => (string)($row['CURRENCY_ID'] ?? 'RUB'),
                    'OPPORTUNITY' => (float)($row['OPPORTUNITY'] ?? 0.0),
                    'IS_MANUAL_OPPORTUNITY' => ($row['IS_MANUAL_OPPORTUNITY'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'OPENED' => ($row['OPENED'] ?? 'Y') === 'Y' ? 'Y' : 'N',
                    'IS_RETURN_CUSTOMER' => ($row['IS_RETURN_CUSTOMER'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'COMMENTS' => (string)($row['COMMENTS'] ?? ''),
                    'ASSIGNED_BY_ID' => $assignedBy,
                    'CREATED_BY_ID' => $createdBy,
                    'MODIFY_BY_ID' => $modifyBy,
                    'ORIGINATOR_ID' => 'CLOUD_B24',
                    'ORIGIN_ID' => (string)$cloudId,
                ];

                if (!empty($row['BIRTHDATE'])) {
                    $bts = strtotime((string)$row['BIRTHDATE']);
                    if ($bts !== false) {
                        $fields['BIRTHDATE'] = ConvertTimeStamp($bts, 'SHORT');
                    }
                }

                $cCont = (string)($row['CONTACT_ID'] ?? '');
                if ($cCont !== '' && isset($contactMap[$cCont])) {
                    $fields['CONTACT_ID'] = (int)$contactMap[$cCont];
                }
                $cComp = (string)($row['COMPANY_ID'] ?? '');
                if ($cComp !== '' && isset($companyMap[$cComp])) {
                    $fields['COMPANY_ID'] = (int)$companyMap[$cComp];
                }

                $fm = CrmClientsStage::extractMultiFields($row);
                if ($fm !== []) {
                    $fields['FM'] = $fm;
                }

                foreach ($mapper->translateUserFields('CRM_LEAD', $row) as $ufK => $ufV) {
                    $fields[$ufK] = $ufV;
                }

                if ($context->dryRun) {
                    $stats['created']++;
                    continue;
                }

                $opts = [
                    'DISABLE_USER_FIELD_CHECK' => true,
                    'DISABLE_REQUIRED_USER_FIELD_CHECK' => true,
                    'REGISTER_SONET_EVENT' => false,
                    'CURRENT_USER' => $createdBy,
                ];

                if (isset($existingLeads[(string)$cloudId])) {
                    $boxId = (int)$existingLeads[(string)$cloudId];
                    $api->Update($boxId, $fields, false, false, $opts);
                } else {
                    $boxId = (int)$api->Add($fields, false, $opts);
                    if ($boxId <= 0) {
                        $err = $api->LAST_ERROR ?: 'CCrmLead::Add error';
                        $context->repo->logError($this->getName(), 'crm_lead', $cloudId, $err, ['title' => $title]);
                        $stats['errors']++;
                        continue;
                    }
                }

                $dateCreate = TimestampPreserver::toMysqlDateTime((string)($row['DATE_CREATE'] ?? ''));
                $dateModify = TimestampPreserver::toMysqlDateTime((string)($row['DATE_MODIFY'] ?? ''));
                $dateClosed = TimestampPreserver::toMysqlDateTime((string)($row['DATE_CLOSED'] ?? ''));
                TimestampPreserver::updateRow('b_crm_lead', 'ID', $boxId, [
                    'DATE_CREATE' => $dateCreate,
                    'DATE_MODIFY' => $dateModify ?? $dateCreate,
                    'DATE_CLOSED' => $dateClosed,
                    'CREATED_BY_ID' => $createdBy,
                    'MODIFY_BY_ID' => $modifyBy,
                ]);

                $context->repo->setMap('crm_lead', $cloudId, $boxId, $dateModify);
                $stats['created']++;

                if ($context->limit > 0 && $stats['created'] >= $context->limit) {
                    break 2;
                }
            }

            $processed = $baseDone + $stats['created'] + $stats['skipped'];
            $context->repo->saveCheckpoint($cpKey, (string)$batch['lastId'], $processed, 'running');

            if ($batchNum % 20 === 0) {
                CliOutput::info(sprintf(
                    '  Лиды: обработано=%d (lastCloudId=%d, создано=%d, ошибок=%d, RAM=%dMB)',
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
     * @return array{created: int, skipped: int, errors: int}
     */
    private function syncDeals(StageContext $context, CrmFieldMapper $mapper): array
    {
        $cpKey = 'crm_entities_deals';
        $cp = !$context->resetCheckpoint ? $context->repo->getCheckpoint($cpKey) : null;
        if ($cp && ($cp['status'] ?? '') === 'completed' && !$context->delta) {
            return ['created' => 0, 'skipped' => (int)($cp['total_processed'] ?? 0), 'errors' => 0];
        }
        $afterId = ($cp && $cp['last_cursor'] !== 'done' && !$context->delta) ? (int)$cp['last_cursor'] : 0;
        $baseDone = ($afterId > 0 && $cp) ? (int)$cp['total_processed'] : 0;

        $stats = ['created' => 0, 'skipped' => 0, 'errors' => 0];
        $api = new \CCrmDeal(false);

        // Preload deal category map
        $catMap = [0 => 0];
        foreach ([0, 1, 3, 13] as $knownCat) {
            $m = $context->repo->getBoxIntId('deal_category', $knownCat);
            if ($m !== null) {
                $catMap[$knownCat] = $m;
            }
        }

        $params = [
            'select' => ['*', 'UF_*'],
        ];

        $batchNum = 0;
        foreach ($context->cloud->iterateByIdCursor('crm.deal.list', $params, $afterId) as $batch) {
            $batchNum++;
            $items = $batch['items'];

            $cloudDealIds = [];
            $cloudContactIds = [];
            $cloudCompanyIds = [];
            $cloudLeadIds = [];
            foreach ($items as $r) {
                $cloudDealIds[] = (int)$r['ID'];
                if (!empty($r['CONTACT_ID']) && (int)$r['CONTACT_ID'] > 0) {
                    $cloudContactIds[] = (int)$r['CONTACT_ID'];
                }
                if (!empty($r['COMPANY_ID']) && (int)$r['COMPANY_ID'] > 0) {
                    $cloudCompanyIds[] = (int)$r['COMPANY_ID'];
                }
                if (!empty($r['LEAD_ID']) && (int)$r['LEAD_ID'] > 0) {
                    $cloudLeadIds[] = (int)$r['LEAD_ID'];
                }
            }

            $existingDeals = $context->repo->getBoxIdBatch('crm_deal', $cloudDealIds);
            $contactMap = $context->repo->getBoxIdBatch('crm_contact', $cloudContactIds);
            $companyMap = $context->repo->getBoxIdBatch('crm_company', $cloudCompanyIds);
            $leadMap = $context->repo->getBoxIdBatch('crm_lead', $cloudLeadIds);

            foreach ($items as $row) {
                $cloudId = (int)$row['ID'];
                if (isset($existingDeals[(string)$cloudId]) && !$context->delta) {
                    $stats['skipped']++;
                    continue;
                }

                $assignedBy = $mapper->mapUserId($row['ASSIGNED_BY_ID'] ?? null, 1);
                $createdBy = $mapper->mapUserId($row['CREATED_BY_ID'] ?? null, $assignedBy);
                $modifyBy = $mapper->mapUserId($row['MODIFY_BY_ID'] ?? null, $createdBy);

                $cloudCatId = (int)($row['CATEGORY_ID'] ?? 0);
                if (!isset($catMap[$cloudCatId])) {
                    $catMap[$cloudCatId] = $context->repo->getBoxIntId('deal_category', $cloudCatId, 0) ?? 0;
                }
                $boxCatId = $catMap[$cloudCatId];

                $defaultStage = $boxCatId > 0 ? "C{$boxCatId}:NEW" : 'NEW';
                $boxStageId = $mapper->mapStageId((string)($row['STAGE_ID'] ?? ''), $defaultStage);

                $title = trim((string)($row['TITLE'] ?? ''));
                if ($title === '') {
                    $title = 'Сделка #' . $cloudId;
                }

                $fields = [
                    'TITLE' => $title,
                    'TYPE_ID' => (string)($row['TYPE_ID'] ?? ''),
                    'CATEGORY_ID' => $boxCatId,
                    'STAGE_ID' => $boxStageId,
                    'PROBABILITY' => isset($row['PROBABILITY']) ? (int)$row['PROBABILITY'] : null,
                    'CURRENCY_ID' => (string)($row['CURRENCY_ID'] ?? 'RUB'),
                    'OPPORTUNITY' => (float)($row['OPPORTUNITY'] ?? 0.0),
                    'IS_MANUAL_OPPORTUNITY' => ($row['IS_MANUAL_OPPORTUNITY'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'TAX_VALUE' => (float)($row['TAX_VALUE'] ?? 0.0),
                    'CLOSED' => ($row['CLOSED'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'OPENED' => ($row['OPENED'] ?? 'Y') === 'Y' ? 'Y' : 'N',
                    'IS_NEW' => ($row['IS_NEW'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'IS_RETURN_CUSTOMER' => ($row['IS_RETURN_CUSTOMER'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'IS_REPEATED_APPROACH' => ($row['IS_REPEATED_APPROACH'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'COMMENTS' => (string)($row['COMMENTS'] ?? ''),
                    'SOURCE_ID' => (string)($row['SOURCE_ID'] ?? ''),
                    'SOURCE_DESCRIPTION' => (string)($row['SOURCE_DESCRIPTION'] ?? ''),
                    'ASSIGNED_BY_ID' => $assignedBy,
                    'CREATED_BY_ID' => $createdBy,
                    'MODIFY_BY_ID' => $modifyBy,
                    'ORIGINATOR_ID' => 'CLOUD_B24',
                    'ORIGIN_ID' => (string)$cloudId,
                ];

                foreach (['BEGINDATE', 'CLOSEDATE'] as $dtField) {
                    if (!empty($row[$dtField])) {
                        $ts = strtotime((string)$row[$dtField]);
                        if ($ts !== false) {
                            $fields[$dtField] = ConvertTimeStamp($ts, 'SHORT');
                        }
                    }
                }

                $cCont = (string)($row['CONTACT_ID'] ?? '');
                if ($cCont !== '' && isset($contactMap[$cCont])) {
                    $fields['CONTACT_ID'] = (int)$contactMap[$cCont];
                }
                $cComp = (string)($row['COMPANY_ID'] ?? '');
                if ($cComp !== '' && isset($companyMap[$cComp])) {
                    $fields['COMPANY_ID'] = (int)$companyMap[$cComp];
                }
                $cLead = (string)($row['LEAD_ID'] ?? '');
                if ($cLead !== '' && isset($leadMap[$cLead])) {
                    $fields['LEAD_ID'] = (int)$leadMap[$cLead];
                }

                foreach ($mapper->translateUserFields('CRM_DEAL', $row) as $ufK => $ufV) {
                    $fields[$ufK] = $ufV;
                }

                if ($context->dryRun) {
                    $stats['created']++;
                    continue;
                }

                $opts = [
                    'DISABLE_USER_FIELD_CHECK' => true,
                    'DISABLE_REQUIRED_USER_FIELD_CHECK' => true,
                    'REGISTER_SONET_EVENT' => false,
                    'CURRENT_USER' => $createdBy,
                ];

                if (isset($existingDeals[(string)$cloudId])) {
                    $boxId = (int)$existingDeals[(string)$cloudId];
                    $api->Update($boxId, $fields, false, false, $opts);
                } else {
                    $boxId = (int)$api->Add($fields, false, $opts);
                    if ($boxId <= 0) {
                        $err = $api->LAST_ERROR ?: 'CCrmDeal::Add error';
                        $context->repo->logError($this->getName(), 'crm_deal', $cloudId, $err, ['title' => $title]);
                        $stats['errors']++;
                        continue;
                    }
                }

                $dateCreate = TimestampPreserver::toMysqlDateTime((string)($row['DATE_CREATE'] ?? ''));
                $dateModify = TimestampPreserver::toMysqlDateTime((string)($row['DATE_MODIFY'] ?? ''));
                TimestampPreserver::updateRow('b_crm_deal', 'ID', $boxId, [
                    'DATE_CREATE' => $dateCreate,
                    'DATE_MODIFY' => $dateModify ?? $dateCreate,
                    'CREATED_BY_ID' => $createdBy,
                    'MODIFY_BY_ID' => $modifyBy,
                ]);

                $context->repo->setMap('crm_deal', $cloudId, $boxId, $dateModify);
                $stats['created']++;

                if ($context->limit > 0 && $stats['created'] >= $context->limit) {
                    break 2;
                }
            }

            $processed = $baseDone + $stats['created'] + $stats['skipped'];
            $context->repo->saveCheckpoint($cpKey, (string)$batch['lastId'], $processed, 'running');

            if ($batchNum % 20 === 0) {
                CliOutput::info(sprintf(
                    '  Сделки: обработано=%d (lastCloudId=%d, создано=%d, ошибок=%d, RAM=%dMB)',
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
     * @return array{created: int, skipped: int, errors: int}
     */
    private function syncQuotes(StageContext $context, CrmFieldMapper $mapper): array
    {
        $stats = ['created' => 0, 'skipped' => 0, 'errors' => 0];
        $api = new \CCrmQuote(false);

        foreach ($context->cloud->iterateByIdCursor('crm.quote.list', ['select' => ['*', 'UF_*']]) as $batch) {
            foreach ($batch['items'] as $row) {
                $cloudId = (int)$row['ID'];
                if ($context->repo->getBoxIntId('crm_quote', $cloudId) !== null && !$context->delta) {
                    $stats['skipped']++;
                    continue;
                }

                $assignedBy = $mapper->mapUserId($row['ASSIGNED_BY_ID'] ?? null, 1);
                $createdBy = $mapper->mapUserId($row['CREATED_BY_ID'] ?? null, $assignedBy);
                $modifyBy = $mapper->mapUserId($row['MODIFY_BY_ID'] ?? null, $createdBy);

                $fields = [
                    'TITLE' => trim((string)($row['TITLE'] ?? 'Предложение #' . $cloudId)),
                    'STATUS_ID' => $mapper->mapStageId((string)($row['STATUS_ID'] ?? 'DRAFT'), 'DRAFT'),
                    'CURRENCY_ID' => (string)($row['CURRENCY_ID'] ?? 'RUB'),
                    'OPPORTUNITY' => (float)($row['OPPORTUNITY'] ?? 0.0),
                    'TAX_VALUE' => (float)($row['TAX_VALUE'] ?? 0.0),
                    'COMMENTS' => (string)($row['COMMENTS'] ?? ''),
                    'CONTENT' => (string)($row['CONTENT'] ?? ''),
                    'TERMS' => (string)($row['TERMS'] ?? ''),
                    'OPENED' => ($row['OPENED'] ?? 'Y') === 'Y' ? 'Y' : 'N',
                    'CLOSED' => ($row['CLOSED'] ?? 'N') === 'Y' ? 'Y' : 'N',
                    'ASSIGNED_BY_ID' => $assignedBy,
                    'CREATED_BY_ID' => $createdBy,
                    'MODIFY_BY_ID' => $modifyBy,
                ];

                foreach (['DEAL_ID' => 'crm_deal', 'LEAD_ID' => 'crm_lead', 'COMPANY_ID' => 'crm_company', 'CONTACT_ID' => 'crm_contact', 'MYCOMPANY_ID' => 'crm_company'] as $fk => $mapType) {
                    if (!empty($row[$fk]) && (int)$row[$fk] > 0) {
                        $mappedFk = $context->repo->getBoxIntId($mapType, (int)$row[$fk]);
                        if ($mappedFk !== null) {
                            $fields[$fk] = $mappedFk;
                        }
                    }
                }

                foreach ($mapper->translateUserFields('CRM_QUOTE', $row) as $ufK => $ufV) {
                    $fields[$ufK] = $ufV;
                }

                if ($context->dryRun) {
                    $stats['created']++;
                    continue;
                }

                $opts = [
                    'DISABLE_USER_FIELD_CHECK' => true,
                    'DISABLE_REQUIRED_USER_FIELD_CHECK' => true,
                    'REGISTER_SONET_EVENT' => false,
                ];
                $boxId = (int)$api->Add($fields, false, $opts);
                if ($boxId <= 0) {
                    $context->repo->logError($this->getName(), 'crm_quote', $cloudId, $api->LAST_ERROR ?: 'CCrmQuote::Add error');
                    $stats['errors']++;
                    continue;
                }

                $dateCreate = TimestampPreserver::toMysqlDateTime((string)($row['DATE_CREATE'] ?? ''));
                $dateModify = TimestampPreserver::toMysqlDateTime((string)($row['DATE_MODIFY'] ?? ''));
                TimestampPreserver::updateRow('b_crm_quote', 'ID', $boxId, [
                    'DATE_CREATE' => $dateCreate,
                    'DATE_MODIFY' => $dateModify ?? $dateCreate,
                    'CREATED_BY_ID' => $createdBy,
                    'MODIFY_BY_ID' => $modifyBy,
                ]);

                $context->repo->setMap('crm_quote', $cloudId, $boxId, $dateModify);
                $stats['created']++;
            }
        }

        return $stats;
    }

    /**
     * @return array{created: int, skipped: int, errors: int}
     */
    private function syncDynamicItems(StageContext $context, CrmFieldMapper $mapper): array
    {
        $totalStats = ['created' => 0, 'skipped' => 0, 'errors' => 0];

        // Collect Smart Invoice (31) + all Smart Processes from Cloud
        $targets = [
            ['cloud_etid' => \CCrmOwnerType::SmartInvoice, 'title' => 'Счета (Smart Invoices)'],
        ];
        foreach ($context->cloud->iterateByOffset('crm.type.list', [], 0, 'types') as $p) {
            foreach ($p['items'] as $sp) {
                $etId = (int)($sp['entityTypeId'] ?? 0);
                if ($etId > 0) {
                    $targets[] = ['cloud_etid' => $etId, 'title' => (string)($sp['title'] ?? 'SP ' . $etId)];
                }
            }
        }

        Container::getInstance()->getDynamicTypesMap()->load();

        foreach ($targets as $target) {
            $cloudEtId = $target['cloud_etid'];
            $boxEtId = $cloudEtId === \CCrmOwnerType::SmartInvoice
                ? \CCrmOwnerType::SmartInvoice
                : ($context->repo->getBoxIntId('smart_type_etid', $cloudEtId) ?? $cloudEtId);

            $factory = Container::getInstance()->getFactory($boxEtId);
            if (!$factory) {
                CliOutput::warn("Пропуск смарт-процесса {$target['title']} (entityTypeId={$boxEtId} не найден в коробке).");
                continue;
            }

            $mapEntityKey = $cloudEtId === \CCrmOwnerType::SmartInvoice ? 'crm_smart_invoice' : ('crm_item_' . $boxEtId);
            $cpKey = 'crm_entities_dyn_' . $cloudEtId;
            $cp = !$context->resetCheckpoint ? $context->repo->getCheckpoint($cpKey) : null;
            if ($cp && ($cp['status'] ?? '') === 'completed' && !$context->delta) {
                $totalStats['skipped'] += (int)($cp['total_processed'] ?? 0);
                continue;
            }
            $afterId = ($cp && $cp['last_cursor'] !== 'done' && !$context->delta) ? (int)$cp['last_cursor'] : 0;

            $boxUfEntityId = $factory->getUserFieldEntityId();
            $tableName = $factory->getDataClass()::getTableName();
            $defaultCatId = $factory->isCategoriesSupported() ? ($factory->getDefaultCategory()?->getId() ?? 0) : 0;

            $spCreated = 0;
            $spSkipped = 0;
            $spErrors = 0;
            $batchNum = 0;

            CliOutput::info("  → {$target['title']} (entityTypeId={$cloudEtId})...");

            $params = [
                'entityTypeId' => $cloudEtId,
                'select' => ['*'],
            ];

            foreach ($context->cloud->iterateByIdCursor('crm.item.list', $params, $afterId, 'id', 'items') as $batch) {
                $batchNum++;
                $items = $batch['items'];
                $cloudIds = array_map(static fn($r) => (int)$r['id'], $items);
                $existingMap = $context->repo->getBoxIdBatch($mapEntityKey, $cloudIds);

                foreach ($items as $row) {
                    $cloudId = (int)$row['id'];
                    if (isset($existingMap[(string)$cloudId]) && !$context->delta) {
                        $spSkipped++;
                        continue;
                    }

                    if ($context->dryRun) {
                        $spCreated++;
                        continue;
                    }

                    $assignedBy = $mapper->mapUserId($row['assignedById'] ?? null, 1);
                    $createdBy = $mapper->mapUserId($row['createdBy'] ?? null, $assignedBy);
                    $updatedBy = $mapper->mapUserId($row['updatedBy'] ?? null, $createdBy);

                    $item = $factory->createItem();
                    $title = trim((string)($row['title'] ?? ''));
                    if ($title !== '' && $item->hasField('TITLE')) {
                        $item->setTitle($title);
                    }

                    if ($factory->isCategoriesSupported() && isset($row['categoryId'])) {
                        $boxCatId = $context->repo->getBoxIntId('sp_category_' . $cloudEtId, (int)$row['categoryId'], $defaultCatId);
                        if ($boxCatId !== null && $boxCatId > 0) {
                            $item->setCategoryId($boxCatId);
                        }
                    }

                    if ($factory->isStagesEnabled() && !empty($row['stageId'])) {
                        $mappedStage = $mapper->mapStageId((string)$row['stageId']);
                        if ($mappedStage !== null) {
                            $item->setStageId($mappedStage);
                        }
                    }

                    $item->setAssignedById($assignedBy);
                    $item->setCreatedBy($createdBy);
                    $item->setUpdatedBy($updatedBy);

                    if ($item->hasField('OPENED') && isset($row['opened'])) {
                        $item->setOpened($row['opened'] === 'Y' || $row['opened'] === true);
                    }
                    if ($item->hasField('XML_ID')) {
                        $item->setXmlId(!empty($row['xmlId']) ? (string)$row['xmlId'] : ('CLOUD_ITEM_' . $cloudId));
                    }
                    if ($item->hasField('CURRENCY_ID') && !empty($row['currencyId'])) {
                        $item->setCurrencyId((string)$row['currencyId']);
                    }
                    if ($item->hasField('OPPORTUNITY') && isset($row['opportunity'])) {
                        $item->setOpportunity((float)$row['opportunity']);
                    }
                    if ($item->hasField('IS_MANUAL_OPPORTUNITY') && isset($row['isManualOpportunity'])) {
                        $item->setIsManualOpportunity($row['isManualOpportunity'] === 'Y' || $row['isManualOpportunity'] === true);
                    }
                    if ($item->hasField('COMPANY_ID') && !empty($row['companyId'])) {
                        $boxComp = $context->repo->getBoxIntId('crm_company', (int)$row['companyId']);
                        if ($boxComp !== null) {
                            $item->setCompanyId($boxComp);
                        }
                    }
                    if ($item->hasField('CONTACT_ID') && !empty($row['contactId'])) {
                        $boxCont = $context->repo->getBoxIntId('crm_contact', (int)$row['contactId']);
                        if ($boxCont !== null) {
                            $item->setContactId($boxCont);
                        }
                    }
                    if ($item->hasField('SOURCE_ID') && !empty($row['sourceId'])) {
                        $item->setSourceId((string)$row['sourceId']);
                    }
                    if ($item->hasField('BEGINDATE') && !empty($row['begindate'])) {
                        $ts = strtotime((string)$row['begindate']);
                        if ($ts !== false) {
                            $item->setBegindate(Date::createFromTimestamp($ts));
                        }
                    }
                    if ($item->hasField('CLOSEDATE') && !empty($row['closedate'])) {
                        $ts = strtotime((string)$row['closedate']);
                        if ($ts !== false) {
                            $item->setClosedate(Date::createFromTimestamp($ts));
                        }
                    }
                    if ($item->hasField('OBSERVERS') && !empty($row['observers']) && is_array($row['observers'])) {
                        $obsIds = [];
                        foreach ($row['observers'] as $ou) {
                            $mu = $mapper->mapOptionalUserId($ou);
                            if ($mu !== null) {
                                $obsIds[] = $mu;
                            }
                        }
                        if ($obsIds !== []) {
                            $item->setObservers($obsIds);
                        }
                    }

                    // Parent entity relations (parentId1, parentId2, parentId136, etc.)
                    foreach ($row as $rk => $rv) {
                        if (!empty($rv) && preg_match('/^parentId(\d+)$/', (string)$rk, $pm)) {
                            $pEtId = (int)$pm[1];
                            $pField = 'PARENT_ID_' . $pEtId;
                            if ($item->hasField($pField)) {
                                $pMapKey = match ($pEtId) {
                                    \CCrmOwnerType::Lead => 'crm_lead',
                                    \CCrmOwnerType::Deal => 'crm_deal',
                                    \CCrmOwnerType::Contact => 'crm_contact',
                                    \CCrmOwnerType::Company => 'crm_company',
                                    \CCrmOwnerType::Quote => 'crm_quote',
                                    \CCrmOwnerType::SmartInvoice => 'crm_smart_invoice',
                                    default => 'crm_item_' . $pEtId,
                                };
                                $mappedParent = $context->repo->getBoxIntId($pMapKey, (int)$rv);
                                if ($mappedParent !== null) {
                                    $item->set($pField, $mappedParent);
                                }
                            }
                        }
                    }

                    // Custom User Fields (ufCrm*)
                    foreach ($mapper->translateUserFields($boxUfEntityId, $row, camelCaseKeys: true) as $ufK => $ufV) {
                        if ($item->hasField($ufK)) {
                            $item->set($ufK, $ufV);
                        }
                    }

                    $op = $factory->getAddOperation($item);
                    $op->disableAllChecks();
                    $op->disableAutomation();
                    $op->disableBizProc();
                    $res = $op->launch();

                    if (!$res->isSuccess()) {
                        $err = implode('; ', $res->getErrorMessages());
                        $context->repo->logError($this->getName(), $mapEntityKey, $cloudId, $err);
                        $spErrors++;
                        continue;
                    }

                    $boxId = (int)$item->getId();

                    $createdTime = TimestampPreserver::toMysqlDateTime((string)($row['createdTime'] ?? ''));
                    $updatedTime = TimestampPreserver::toMysqlDateTime((string)($row['updatedTime'] ?? ''));
                    $movedTime = TimestampPreserver::toMysqlDateTime((string)($row['movedTime'] ?? ''));

                    $tsCols = [
                        'CREATED_TIME' => $createdTime,
                        'UPDATED_TIME' => $updatedTime ?? $createdTime,
                        'CREATED_BY' => $createdBy,
                        'UPDATED_BY' => $updatedBy,
                    ];
                    if ($movedTime !== null && $factory->isStagesEnabled()) {
                        $tsCols['MOVED_TIME'] = $movedTime;
                    }
                    TimestampPreserver::updateRow($tableName, 'ID', $boxId, $tsCols);

                    $context->repo->setMap($mapEntityKey, $cloudId, $boxId, $updatedTime);
                    $spCreated++;
                }

                $context->repo->saveCheckpoint($cpKey, (string)$batch['lastId'], $spCreated + $spSkipped, 'running');
                if ($batchNum % 20 === 0) {
                    CliOutput::info(sprintf(
                        '    %s: создано=%d, пропущено=%d, ошибок=%d (lastId=%d, RAM=%dMB)',
                        $target['title'],
                        $spCreated,
                        $spSkipped,
                        $spErrors,
                        $batch['lastId'],
                        (int)(memory_get_usage(true) / 1048576)
                    ));
                    Bootstrap::checkMemoryWatermark();
                }
            }

            $context->repo->saveCheckpoint($cpKey, 'done', $spCreated + $spSkipped, 'completed');
            $totalStats['created'] += $spCreated;
            $totalStats['skipped'] += $spSkipped;
            $totalStats['errors'] += $spErrors;
        }

        return $totalStats;
    }
}
