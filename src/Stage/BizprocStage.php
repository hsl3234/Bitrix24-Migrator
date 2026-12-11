<?php

declare(strict_types=1);

namespace B24Migrator\Stage;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use Bitrix\Main\Application;
use B24Migrator\Bootstrap;
use B24Migrator\Support\CliOutput;

final class BizprocStage implements StageInterface
{
    public function getName(): string
    {
        return 'bizproc_automation';
    }

    public function getDescription(): string
    {
        return 'Шаблоны Бизнес-процессов и Роботов CRM (с автозаменой ID сотрудников, отделов, стадий и полей)';
    }

    public function run(StageContext $context): void
    {
        Bootstrap::ensureModules(['bizproc', 'crm', 'lists', 'iblock']);
        CliOutput::title('Этап 11: Бизнес-процессы и Роботы CRM');

        $enableAutoExec = $context->getBoolOption('enable-autoexec', false);
        if (!$enableAutoExec) {
            CliOutput::info('Примечание: AUTO_EXECUTE ставится в 0 на время миграции (чтобы роботы не срабатывали при докачке). Для включения передайте --enable-autoexec.');
        }

        [$userMap, $deptMap, $stageMap] = $this->loadRemapDictionaries();

        $docTargets = [
            ['cloud' => ['crm', 'CCrmDocumentDeal', 'DEAL'],       'box' => ['crm', 'CCrmDocumentDeal', 'DEAL'],       'uf_entity' => 'CRM_DEAL'],
            ['cloud' => ['crm', 'CCrmDocumentLead', 'LEAD'],       'box' => ['crm', 'CCrmDocumentLead', 'LEAD'],       'uf_entity' => 'CRM_LEAD'],
            ['cloud' => ['crm', 'CCrmDocumentContact', 'CONTACT'], 'box' => ['crm', 'CCrmDocumentContact', 'CONTACT'], 'uf_entity' => 'CRM_CONTACT'],
            ['cloud' => ['crm', 'CCrmDocumentCompany', 'COMPANY'], 'box' => ['crm', 'CCrmDocumentCompany', 'COMPANY'], 'uf_entity' => 'CRM_COMPANY'],
        ];

        // Add all 20 Smart Processes
        $conn = Application::getConnection();
        $spRes = $conn->query("SELECT cloud_id, box_id, meta_json FROM b_mig_id_map WHERE entity_type = 'smart_type_id'");
        while ($sp = $spRes->fetch()) {
            $meta = json_decode((string)($sp['meta_json'] ?? '{}'), true) ?: [];
            $etId = (int)($meta['entityTypeId'] ?? 0);
            $boxTypeId = (int)$sp['box_id'];
            if ($etId > 0) {
                $docType = ['crm', 'Bitrix\\Crm\\Integration\\BizProc\\Document\\Dynamic', 'DYNAMIC_' . $etId];
                $docTargets[] = [
                    'cloud' => $docType,
                    'box' => $docType,
                    'uf_entity' => 'CRM_' . $boxTypeId,
                ];
            }
        }

        $stats = ['created' => 0, 'updated' => 0, 'errors' => 0];
        $loader = \CBPWorkflowTemplateLoader::GetLoader();

        foreach ($docTargets as $dt) {
            $ufFieldMap = $this->loadUfFieldNameMap($dt['uf_entity']);

            try {
                $templates = $context->cloud->call('bizproc.workflow.template.list', [
                    'select' => [
                        'ID', 'NAME', 'DESCRIPTION', 'AUTO_EXECUTE', 'SYSTEM_CODE',
                        'TEMPLATE', 'PARAMETERS', 'VARIABLES', 'CONSTANTS', 'DOCUMENT_STATUS',
                    ],
                    'filter' => ['DOCUMENT_TYPE' => $dt['cloud']],
                ])['result'] ?? [];
            } catch (\Throwable) {
                continue;
            }

            if (!is_array($templates) || $templates === []) {
                continue;
            }

            CliOutput::info(sprintf('  Документ %s: найдено шаблонов БП/роботов = %d', $dt['box'][2], count($templates)));

            foreach ($templates as $tpl) {
                $cloudTplId = (int)($tpl['ID'] ?? 0);
                if ($cloudTplId <= 0 || empty($tpl['TEMPLATE']) || !is_array($tpl['TEMPLATE'])) {
                    continue;
                }

                $remappedTree = $this->remapAst($tpl['TEMPLATE'], $userMap, $deptMap, $stageMap, $ufFieldMap);
                $remappedParams = is_array($tpl['PARAMETERS'] ?? null) ? $this->remapAst($tpl['PARAMETERS'], $userMap, $deptMap, $stageMap, $ufFieldMap) : [];
                $remappedVars = is_array($tpl['VARIABLES'] ?? null) ? $this->remapAst($tpl['VARIABLES'], $userMap, $deptMap, $stageMap, $ufFieldMap) : [];
                $remappedConsts = is_array($tpl['CONSTANTS'] ?? null) ? $this->remapAst($tpl['CONSTANTS'], $userMap, $deptMap, $stageMap, $ufFieldMap) : [];

                $docStatus = (string)($tpl['DOCUMENT_STATUS'] ?? '');
                if ($docStatus !== '' && isset($stageMap[$docStatus])) {
                    $docStatus = $stageMap[$docStatus];
                }

                $fields = [
                    'DOCUMENT_TYPE' => $dt['box'],
                    'AUTO_EXECUTE' => $enableAutoExec ? (int)($tpl['AUTO_EXECUTE'] ?? 0) : 0,
                    'NAME' => trim((string)($tpl['NAME'] ?? 'БП #' . $cloudTplId)),
                    'DESCRIPTION' => (string)($tpl['DESCRIPTION'] ?? ''),
                    'TEMPLATE' => $remappedTree,
                    'PARAMETERS' => $remappedParams,
                    'VARIABLES' => $remappedVars,
                    'CONSTANTS' => $remappedConsts,
                    'SYSTEM_CODE' => (string)($tpl['SYSTEM_CODE'] ?? ''),
                    'USER_ID' => 1,
                    'MODIFIER_USER' => new \CBPWorkflowTemplateUser(1),
                ];
                if ($docStatus !== '') {
                    $fields['DOCUMENT_STATUS'] = $docStatus;
                }

                if ($context->dryRun) {
                    $stats['created']++;
                    continue;
                }

                try {
                    $existingBoxTplId = $context->repo->getBoxIntId('bizproc_template', $cloudTplId);
                    if ($existingBoxTplId !== null && $existingBoxTplId > 0) {
                        $loader->Update($existingBoxTplId, $fields, true);
                        $stats['updated']++;
                    } else {
                        $newTplId = (int)$loader->Add($fields, true);
                        if ($newTplId > 0) {
                            $context->repo->setMap('bizproc_template', $cloudTplId, $newTplId, null, [
                                'orig_auto_execute' => (int)($tpl['AUTO_EXECUTE'] ?? 0),
                                'doc_type' => $dt['box'][2],
                            ]);
                            $stats['created']++;
                        }
                    }
                } catch (\Throwable $e) {
                    $context->repo->logError($this->getName(), 'bizproc_template', $cloudTplId, $e->getMessage(), ['name' => $fields['NAME']]);
                    $stats['errors']++;
                }
            }
        }

        CliOutput::success(sprintf(
            'Шаблоны БП/роботов перенесены: создано=%d, обновлено=%d, ошибок=%d',
            $stats['created'],
            $stats['updated'],
            $stats['errors']
        ));

        $context->repo->saveCheckpoint(
            stage: $this->getName(),
            cursor: 'done',
            processed: $stats['created'] + $stats['updated'],
            status: $stats['errors'] > 0 ? 'completed_with_errors' : 'completed',
            meta: $stats
        );
    }

    /**
     * Recursively remaps user_X, group_dX, stage IDs, and UF_CRM_* field codes inside a Bizproc AST.
     */
    private function remapAst(mixed $node, array $userMap, array $deptMap, array $stageMap, array $ufMap): mixed
    {
        if (is_array($node)) {
            $out = [];
            foreach ($node as $k => $v) {
                $newKey = is_string($k) ? $this->remapStringToken($k, $userMap, $deptMap, $stageMap, $ufMap) : $k;
                $out[$newKey] = $this->remapAst($v, $userMap, $deptMap, $stageMap, $ufMap);
            }
            return $out;
        }

        if (is_string($node)) {
            return $this->remapStringToken($node, $userMap, $deptMap, $stageMap, $ufMap);
        }

        return $node;
    }

    private function remapStringToken(string $str, array $userMap, array $deptMap, array $stageMap, array $ufMap): string
    {
        if ($str === '') {
            return '';
        }

        // Exact stage ID match
        if (isset($stageMap[$str])) {
            return $stageMap[$str];
        }

        // Exact UF code match
        if (isset($ufMap[$str])) {
            return $ufMap[$str];
        }

        // Replace user_12345 tokens (including inside expressions like "{=Document:ASSIGNED_BY}" or "[user_100]")
        $str = (string)preg_replace_callback('/\buser_(\d+)\b/', static function (array $m) use ($userMap): string {
            $cid = $m[1];
            return isset($userMap[$cid]) ? ('user_' . $userMap[$cid]) : $m[0];
        }, $str);

        // Replace department tokens group_d123 or group_dr123
        $str = (string)preg_replace_callback('/\bgroup_d(r?)(\d+)\b/', static function (array $m) use ($deptMap): string {
            $rec = $m[1];
            $cid = $m[2];
            return isset($deptMap[$cid]) ? ('group_d' . $rec . $deptMap[$cid]) : $m[0];
        }, $str);

        // Replace UF_CRM_<cloudTypeId>_xxx inside "{=Document:UF_CRM_5_...}" expressions
        if ($ufMap !== [] && str_contains($str, 'UF_CRM_')) {
            $str = strtr($str, $ufMap);
        }

        return $str;
    }

    /**
     * @return array{0: array<string, string>, 1: array<string, string>, 2: array<string, string>}
     */
    private function loadRemapDictionaries(): array
    {
        $conn = Application::getConnection();
        $users = [];
        $depts = [];
        $stages = [];

        $res = $conn->query(
            "SELECT entity_type, cloud_id, box_id FROM b_mig_id_map WHERE entity_type IN ('user', 'department', 'stage_id')"
        );
        while ($r = $res->fetch()) {
            $et = (string)$r['entity_type'];
            if ($et === 'user') {
                $users[(string)$r['cloud_id']] = (string)$r['box_id'];
            } elseif ($et === 'department') {
                $depts[(string)$r['cloud_id']] = (string)$r['box_id'];
            } elseif ($et === 'stage_id') {
                $stages[(string)$r['cloud_id']] = (string)$r['box_id'];
            }
        }

        return [$users, $depts, $stages];
    }

    /**
     * @return array<string, string>
     */
    private function loadUfFieldNameMap(string $boxEntityUfId): array
    {
        $conn = Application::getConnection();
        $h = $conn->getSqlHelper();
        $et = $h->forSql('uf_field:' . $boxEntityUfId);
        $res = $conn->query("SELECT cloud_id, box_id FROM b_mig_id_map WHERE entity_type = '{$et}'");
        $map = [];
        while ($r = $res->fetch()) {
            if ($r['cloud_id'] !== $r['box_id']) {
                $map[(string)$r['cloud_id']] = (string)$r['box_id'];
            }
        }
        return $map;
    }
}
