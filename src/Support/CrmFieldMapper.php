<?php

declare(strict_types=1);

namespace B24Migrator\Support;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use Bitrix\Main\Application;
use B24Migrator\Bootstrap;
use B24Migrator\Client\CloudRestClient;
use B24Migrator\Database\MigrationRepository;

/**
 * High-speed in-memory UF_CRM_* value translator for bulk CRM entity migration.
 */
final class CrmFieldMapper
{
    /** @var array<string, array<string, array{box_field: string, type: string, multiple: bool, settings: array}>> */
    private array $entityFields = [];

    /** @var array<string, string> "BOX_FIELD:cloud_enum_id" => box_enum_id */
    private array $enumMap = [];

    /** @var array<string, int> cloud_user_id => box_user_id */
    private array $userMap = [];

    /** @var array<string, string> cloud_stage_id => box_stage_id */
    private array $stageMap = [];

    public function __construct(
        private readonly MigrationRepository $repo,
        private readonly CloudRestClient $cloud
    ) {
        $this->preloadMaps();
    }

    public function reloadMaps(): void
    {
        $this->entityFields = [];
        $this->enumMap = [];
        $this->userMap = [];
        $this->stageMap = [];
        $this->preloadMaps();
    }

    public function mapUserId(int|string|null $cloudUserId, int $fallback = 1): int
    {
        if ($cloudUserId === null || $cloudUserId === '' || (int)$cloudUserId <= 0) {
            return $fallback;
        }
        return $this->userMap[(string)$cloudUserId] ?? $fallback;
    }

    public function mapOptionalUserId(int|string|null $cloudUserId): ?int
    {
        if ($cloudUserId === null || $cloudUserId === '' || (int)$cloudUserId <= 0) {
            return null;
        }
        return $this->userMap[(string)$cloudUserId] ?? null;
    }

    public function mapStageId(?string $cloudStageId, ?string $fallback = null): ?string
    {
        if ($cloudStageId === null || $cloudStageId === '') {
            return $fallback;
        }
        return $this->stageMap[$cloudStageId] ?? $cloudStageId;
    }

    /**
     * Translates all UF_CRM_* fields from a Cloud REST record into Box UF_CRM_* fields.
     *
     * @param string $boxEntityUfId e.g. 'CRM_LEAD', 'CRM_DEAL', 'CRM_CONTACT', 'CRM_COMPANY', 'CRM_QUOTE', 'CRM_5'
     * @param array<string, mixed> $cloudRow
     * @param bool $camelCaseKeys True for crm.item.list rows (ufCrm5_xxx)
     * @return array<string, mixed>
     */
    public function translateUserFields(string $boxEntityUfId, array $cloudRow, bool $camelCaseKeys = false): array
    {
        $defs = $this->getBoxEntityFieldDefs($boxEntityUfId);
        if ($defs === []) {
            return [];
        }

        $out = [];
        foreach ($cloudRow as $rawKey => $rawVal) {
            if ($rawVal === null || $rawVal === '' || $rawVal === [] || $rawVal === false) {
                continue;
            }

            $upperKey = $camelCaseKeys ? $this->camelUfToUpper((string)$rawKey, $boxEntityUfId) : (string)$rawKey;
            if (!str_starts_with($upperKey, 'UF_')) {
                continue;
            }

            // Remap Smart Process field prefix if cloudTypeId != boxTypeId
            $mappedFieldName = $this->repo->getBoxId('uf_field:' . $boxEntityUfId, $upperKey) ?? $upperKey;
            if (!isset($defs[$mappedFieldName])) {
                continue;
            }

            $meta = $defs[$mappedFieldName];
            $converted = $this->convertValue($mappedFieldName, $meta, $rawVal);
            if ($converted !== null && $converted !== '' && $converted !== []) {
                $out[$mappedFieldName] = $converted;
            }
        }

        return $out;
    }

    /**
     * @param array{type: string, multiple: bool, settings: array} $meta
     */
    private function convertValue(string $boxFieldName, array $meta, mixed $val): mixed
    {
        $type = $meta['type'];
        $multiple = $meta['multiple'];

        if ($multiple) {
            $list = is_array($val) ? $val : [$val];
            // Handle file single associative array passed inside multiple check
            if ($type === 'file' && isset($val['downloadUrl'])) {
                $list = [$val];
            }
            $mappedList = [];
            foreach ($list as $item) {
                $one = $this->convertSingleValue($boxFieldName, $type, $meta['settings'], $item);
                if ($one !== null && $one !== '') {
                    $mappedList[] = $one;
                }
            }
            return $mappedList;
        }

        if (is_array($val) && $type !== 'file') {
            $val = reset($val);
            if ($val === false) {
                return null;
            }
        }

        return $this->convertSingleValue($boxFieldName, $type, $meta['settings'], $val);
    }

    private function convertSingleValue(string $boxFieldName, string $type, array $settings, mixed $val): mixed
    {
        if ($val === null || $val === '') {
            return null;
        }

        switch ($type) {
            case 'enumeration':
                $key = $boxFieldName . ':' . (string)$val;
                return isset($this->enumMap[$key]) ? (int)$this->enumMap[$key] : null;

            case 'employee':
                $uid = $this->mapOptionalUserId((string)$val);
                return $uid;

            case 'boolean':
                if (is_bool($val)) {
                    return $val ? 1 : 0;
                }
                $s = strtoupper(trim((string)$val));
                return in_array($s, ['1', 'Y', 'TRUE', 'YES'], true) ? 1 : 0;

            case 'integer':
                return is_numeric($val) ? (int)$val : null;

            case 'double':
                return is_numeric($val) ? (float)$val : null;

            case 'date':
                $ts = is_string($val) ? strtotime($val) : false;
                return $ts !== false ? ConvertTimeStamp($ts, 'SHORT') : null;

            case 'datetime':
                $ts = is_string($val) ? strtotime($val) : false;
                return $ts !== false ? ConvertTimeStamp($ts, 'FULL') : null;

            case 'crm':
                return $this->mapCrmBindingValue((string)$val, $settings);

            case 'iblock_section':
                // Usually department binding
                $deptId = $this->repo->getBoxIntId('department', (int)$val);
                return $deptId;

            case 'iblock_element':
                $elId = $this->repo->getBoxIntId('list_element', (int)$val);
                return $elId;

            case 'file':
                if (is_array($val)) {
                    $dlUrl = $val['downloadUrl'] ?? $val['showUrl'] ?? null;
                    if (is_string($dlUrl) && $dlUrl !== '') {
                        return $this->downloadUfFile($dlUrl, (string)($val['id'] ?? uniqid()));
                    }
                }
                return null;

            default:
                return is_scalar($val) ? (string)$val : json_encode($val, JSON_UNESCAPED_UNICODE);
        }
    }

    private function mapCrmBindingValue(string $raw, array $settings): string|int|null
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        // Prefixed format: L_123, D_456, C_789, CO_10, Q_5, SI_3, T8f_99
        if (str_contains($raw, '_')) {
            [$prefix, $idPart] = explode('_', $raw, 2);
            $entityMapKey = match ($prefix) {
                'L' => 'crm_lead',
                'D' => 'crm_deal',
                'C' => 'crm_contact',
                'CO' => 'crm_company',
                'Q' => 'crm_quote',
                'SI' => 'crm_smart_invoice',
                default => str_starts_with($prefix, 'T')
                    ? ('crm_item_' . hexdec(substr($prefix, 1)))
                    : null,
            };
            if ($entityMapKey !== null) {
                $mapped = $this->repo->getBoxId($entityMapKey, $idPart);
                return $mapped !== null ? ($prefix . '_' . $mapped) : null;
            }
            return null;
        }

        // Unprefixed numeric ID when only 1 entity type is enabled in field SETTINGS
        if (ctype_digit($raw)) {
            $enabledTypes = [];
            foreach (['LEAD' => 'crm_lead', 'DEAL' => 'crm_deal', 'CONTACT' => 'crm_contact', 'COMPANY' => 'crm_company', 'QUOTE' => 'crm_quote'] as $flag => $mapType) {
                if (($settings[$flag] ?? 'N') === 'Y') {
                    $enabledTypes[] = $mapType;
                }
            }
            foreach ($settings as $sk => $sv) {
                if ($sv === 'Y' && preg_match('/^DYNAMIC_(\d+)$/', (string)$sk, $m)) {
                    $enabledTypes[] = 'crm_item_' . $m[1];
                }
            }
            if (count($enabledTypes) === 1) {
                return $this->repo->getBoxIntId($enabledTypes[0], (int)$raw);
            }
        }

        return null;
    }

    private function downloadUfFile(string $url, string $fileId): ?array
    {
        $tmpDir = Bootstrap::getTempDir() . '/uf_files';
        $dest = $tmpDir . '/uf_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $fileId) . '_' . uniqid('', true);
        if (!$this->cloud->downloadFile($url, $dest)) {
            return null;
        }
        $arr = \CFile::MakeFileArray($dest);
        if (!is_array($arr)) {
            @unlink($dest);
            return null;
        }
        $arr['MODULE_ID'] = 'crm';
        return $arr;
    }

    /**
     * Converts camelCase ufCrm5_1679639835052 -> UF_CRM_<boxTypeId>_1679639835052
     */
    private function camelUfToUpper(string $key, string $boxEntityUfId): string
    {
        if (str_starts_with($key, 'UF_')) {
            return $key;
        }
        if (preg_match('/^ufCrm(\d+)_(.+)$/', $key, $m)) {
            // Replace cloud typeId prefix with boxEntityUfId ("CRM_<boxTypeId>")
            if (preg_match('/^CRM_(\d+)$/', $boxEntityUfId, $bm)) {
                return 'UF_CRM_' . $bm[1] . '_' . strtoupper($m[2]);
            }
            return 'UF_CRM_' . $m[1] . '_' . strtoupper($m[2]);
        }
        if (str_starts_with($key, 'ufCrm_')) {
            return 'UF_CRM_' . strtoupper(substr($key, 6));
        }
        return $key;
    }

    /**
     * @return array<string, array{type: string, multiple: bool, settings: array}>
     */
    private function getBoxEntityFieldDefs(string $boxEntityUfId): array
    {
        if (isset($this->entityFields[$boxEntityUfId])) {
            return $this->entityFields[$boxEntityUfId];
        }

        $defs = [];
        $res = \CUserTypeEntity::GetList([], ['ENTITY_ID' => $boxEntityUfId]);
        while ($row = $res->Fetch()) {
            $full = \CUserTypeEntity::GetByID($row['ID']);
            $defs[(string)$row['FIELD_NAME']] = [
                'type' => (string)$row['USER_TYPE_ID'],
                'multiple' => ($row['MULTIPLE'] ?? 'N') === 'Y',
                'settings' => is_array($full['SETTINGS'] ?? null) ? $full['SETTINGS'] : [],
            ];
        }

        $this->entityFields[$boxEntityUfId] = $defs;
        return $defs;
    }

    private function preloadMaps(): void
    {
        $conn = Application::getConnection();

        $res = $conn->query(
            "SELECT entity_type, cloud_id, box_id FROM b_mig_id_map WHERE entity_type IN ('user', 'uf_enum', 'stage_id')"
        );
        while ($row = $res->fetch()) {
            $et = (string)$row['entity_type'];
            $cid = (string)$row['cloud_id'];
            $bid = (string)$row['box_id'];

            if ($et === 'user') {
                $this->userMap[$cid] = (int)$bid;
            } elseif ($et === 'uf_enum') {
                $this->enumMap[$cid] = $bid;
            } elseif ($et === 'stage_id') {
                $this->stageMap[$cid] = $bid;
            }
        }
    }
}
