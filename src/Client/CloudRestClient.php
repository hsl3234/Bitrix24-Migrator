<?php

declare(strict_types=1);

namespace B24Migrator\Client;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

use B24Migrator\Support\Env;

final class CloudRestClient
{
    private string $webhookBaseUrl;
    private string $domain;
    private float $lastRequestAt = 0.0;
    private int $minIntervalMicros;
    private bool $adaptiveWorkHours;
    private int $maxRetries;

    public function __construct(
        string $webhookUrl,
        int $minIntervalMs = 520,
        int $maxRetries = 6,
        bool $adaptiveWorkHours = true
    ) {
        $normalized = rtrim(trim($webhookUrl), '/') . '/';
        $parts = parse_url($normalized);

        if (
            !is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host'])
            || empty($parts['path'])
            || !preg_match('#^/rest/\d+/[a-zA-Z0-9]+/$#', $parts['path'])
        ) {
            throw new \InvalidArgumentException(
                'Некорректный URL входящего вебхука. Ожидается формат: https://<домен>/rest/<user_id>/<код>/'
            );
        }

        $this->webhookBaseUrl = $normalized;
        $this->domain = $parts['host'];
        $this->minIntervalMicros = max(100, $minIntervalMs) * 1000;
        $this->adaptiveWorkHours = $adaptiveWorkHours;
        $this->maxRetries = max(1, $maxRetries);
    }

    public function getDomain(): string
    {
        return $this->domain;
    }

    /**
     * Calls a single Bitrix24 REST API method with automatic pacing and retry backoff.
     */
    public function call(string $method, array $params = []): array
    {
        $url = $this->webhookBaseUrl . ltrim($method, '/') . '.json';
        $attempt = 0;

        while (true) {
            $attempt++;
            $this->pace();

            [$httpCode, $rawBody, $curlErr] = $this->sendPost($url, $params);

            if ($curlErr !== null) {
                if ($attempt <= $this->maxRetries) {
                    $this->sleepBackoff($attempt);
                    continue;
                }
                throw new \RuntimeException("cURL error calling {$method}: {$curlErr}");
            }

            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded)) {
                if ($attempt <= $this->maxRetries && ($httpCode >= 500 || $httpCode === 429 || $httpCode === 0)) {
                    $this->sleepBackoff($attempt);
                    continue;
                }
                throw new \RuntimeException(
                    "Invalid JSON from {$method} (HTTP {$httpCode}): " . mb_substr($rawBody, 0, 300)
                );
            }

            $errorCode = (string)($decoded['error'] ?? '');
            if ($errorCode !== '') {
                if ($this->isRetryableError($errorCode, $httpCode) && $attempt <= $this->maxRetries) {
                    $this->handleRateLimitWait($errorCode, $decoded['time'] ?? [], $attempt);
                    continue;
                }
                $desc = (string)($decoded['error_description'] ?? $errorCode);
                throw new CloudRestException($method, $errorCode, $desc, $httpCode);
            }

            $this->guardOperatingQuota($decoded['time'] ?? []);

            return $decoded;
        }
    }

    /**
     * Executes up to N REST commands using `batch` (automatically chunked by 50).
     *
     * @param array<string, array{method: string, params?: array}|string> $commands
     * @return array{
     *   result: array<string, mixed>,
     *   errors: array<string, array>,
     *   total: array<string, int>,
     *   next: array<string, int>
     * }
     */
    public function batch(array $commands, bool $halt = false): array
    {
        if ($commands === []) {
            return ['result' => [], 'errors' => [], 'total' => [], 'next' => []];
        }

        $merged = ['result' => [], 'errors' => [], 'total' => [], 'next' => []];
        $chunks = array_chunk($commands, 50, true);

        foreach ($chunks as $chunk) {
            $cmdPayload = [];
            foreach ($chunk as $key => $spec) {
                if (is_string($spec)) {
                    $cmdPayload[(string)$key] = $spec;
                } else {
                    $m = $spec['method'];
                    $p = $spec['params'] ?? [];
                    $cmdPayload[(string)$key] = $p === [] ? $m : ($m . '?' . http_build_query($p));
                }
            }

            $resp = $this->call('batch', [
                'halt' => $halt ? 1 : 0,
                'cmd' => $cmdPayload,
            ]);

            $resBlock = $resp['result'] ?? [];

            foreach (($resBlock['result'] ?? []) as $k => $v) {
                $merged['result'][(string)$k] = $v;
            }
            foreach (($resBlock['result_error'] ?? []) as $k => $err) {
                if (!empty($err)) {
                    $merged['errors'][(string)$k] = $err;
                }
            }
            foreach (($resBlock['result_total'] ?? []) as $k => $tot) {
                $merged['total'][(string)$k] = (int)$tot;
            }
            foreach (($resBlock['result_next'] ?? []) as $k => $nxt) {
                $merged['next'][(string)$k] = (int)$nxt;
            }
            foreach (($resBlock['result_time'] ?? []) as $timeInfo) {
                if (is_array($timeInfo)) {
                    $this->guardOperatingQuota($timeInfo);
                }
            }
        }

        return $merged;
    }

    /**
     * Fast count query returning `total` from a list method.
     */
    public function count(string $method, array $params = []): int
    {
        $resp = $this->call($method, $params);
        if (isset($resp['total'])) {
            return (int)$resp['total'];
        }
        $result = $resp['result'] ?? [];
        if (is_array($result)) {
            return count($result);
        }
        return 0;
    }

    /**
     * Cursor-based generator (`>ID` + `start = -1`) for large entities (CRM, Tasks, etc.).
     * Yields batches (arrays of records) and passes the last seen ID.
     *
     * @return \Generator<int, array{items: array<int, array>, lastId: int}>
     */
    public function iterateByIdCursor(
        string $method,
        array $baseParams = [],
        int $afterId = 0,
        string $idField = 'ID',
        ?string $unwrapKey = null
    ): \Generator {
        $cursor = $afterId;

        while (true) {
            $params = $baseParams;
            $params['order'] = [$idField => 'ASC'];
            $params['filter'] = array_merge($baseParams['filter'] ?? [], ['>' . $idField => $cursor]);
            $params['start'] = -1;

            $resp = $this->call($method, $params);
            $items = $this->extractListItems($resp, $unwrapKey);

            if ($items === []) {
                break;
            }

            $maxId = $cursor;
            foreach ($items as $item) {
                $rawId = $item[$idField] ?? $item[strtolower($idField)] ?? null;
                if ($rawId !== null && (int)$rawId > $maxId) {
                    $maxId = (int)$rawId;
                }
            }

            if ($maxId <= $cursor) {
                // Safety break if method ignored `>ID` filter
                yield ['items' => $items, 'lastId' => $cursor];
                break;
            }

            $cursor = $maxId;
            yield ['items' => $items, 'lastId' => $cursor];

            if (count($items) < 50) {
                break;
            }
        }
    }

    /**
     * Standard offset-based generator (`start = 0, 50, 100...`) for methods without `>ID` support.
     *
     * @return \Generator<int, array{items: array<int, array>, nextOffset: ?int}>
     */
    public function iterateByOffset(
        string $method,
        array $baseParams = [],
        int $startOffset = 0,
        ?string $unwrapKey = null
    ): \Generator {
        $offset = $startOffset;

        while (true) {
            $params = $baseParams;
            $params['start'] = $offset;

            $resp = $this->call($method, $params);
            $items = $this->extractListItems($resp, $unwrapKey);

            if ($items === []) {
                break;
            }

            $next = isset($resp['next']) ? (int)$resp['next'] : null;
            yield ['items' => $items, 'nextOffset' => $next];

            if ($next === null || $next <= $offset) {
                break;
            }
            $offset = $next;
        }
    }

    /**
     * Streams a binary file from Cloud Bitrix24 (`DOWNLOAD_URL` / `contentUrl`) to local disk.
     */
    public function downloadFile(string $url, string $destPath): bool
    {
        if (str_starts_with($url, '/')) {
            $url = 'https://' . $this->domain . $url;
        }

        $dir = dirname($destPath);
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create download dir: {$dir}");
        }

        $attempt = 0;
        while ($attempt < $this->maxRetries) {
            $attempt++;
            $this->pace();

            $fp = fopen($destPath, 'wb');
            if ($fp === false) {
                throw new \RuntimeException("Cannot open temp file for writing: {$destPath}");
            }

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fp,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 6,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT => 'Bitrix24-Migrator/1.0',
            ]);

            $ok = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $contentType = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            curl_close($ch);
            fclose($fp);

            if ($ok && $httpCode >= 200 && $httpCode < 300 && is_file($destPath)) {
                $size = filesize($destPath);
                if ($size !== false && $size < 512 && str_contains($contentType, 'application/json')) {
                    $snippet = (string)file_get_contents($destPath);
                    if (str_contains($snippet, '"error"')) {
                        @unlink($destPath);
                        return false;
                    }
                }
                return true;
            }

            @unlink($destPath);
            if ($httpCode === 404 || $httpCode === 403 || $httpCode === 401) {
                return false;
            }
            $this->sleepBackoff($attempt);
        }

        return false;
    }

    private function extractListItems(array $resp, ?string $unwrapKey): array
    {
        $result = $resp['result'] ?? [];
        if (!is_array($result)) {
            return [];
        }
        if ($unwrapKey !== null && isset($result[$unwrapKey]) && is_array($result[$unwrapKey])) {
            return array_values($result[$unwrapKey]);
        }
        foreach (['items', 'tasks', 'types', 'categories', 'productRows'] as $autoKey) {
            if (isset($result[$autoKey]) && is_array($result[$autoKey]) && !array_is_list($result)) {
                return array_values($result[$autoKey]);
            }
        }
        return array_values($result);
    }

    /**
     * @return array{0: int, 1: string, 2: ?string}
     */
    private function sendPost(string $url, array $params): array
    {
        $ch = curl_init($url);
        $postFields = http_build_query($params);

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $postFields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/x-www-form-urlencoded',
                'Accept: application/json',
            ],
            CURLOPT_USERAGENT => 'Bitrix24-Migrator/1.0',
        ]);

        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = $body === false ? curl_error($ch) : null;
        curl_close($ch);

        return [$httpCode, is_string($body) ? $body : '', $err];
    }

    private function pace(): void
    {
        $targetMicros = $this->minIntervalMicros;
        $workHoursMs = Env::getInt('B24_MIGRATOR_WORK_HOURS_THROTTLE_MS', 850);
        $workHoursMicros = max(200, $workHoursMs) * 1000;

        if ($this->adaptiveWorkHours && $targetMicros < $workHoursMicros) {
            [$startUtcMin, $endUtcMin] = $this->parseWorkHoursWindow(
                Env::get('B24_MIGRATOR_WORK_HOURS_UTC', '05:30-16:30') ?? '05:30-16:30'
            );
            $utcMinutes = ((int)gmdate('G')) * 60 + (int)gmdate('i');
            if ($utcMinutes >= $startUtcMin && $utcMinutes < $endUtcMin) {
                $targetMicros = $workHoursMicros;
            }
        }

        $now = microtime(true);
        if ($this->lastRequestAt > 0.0) {
            $elapsedMicros = (int)(($now - $this->lastRequestAt) * 1_000_000);
            if ($elapsedMicros < $targetMicros) {
                usleep($targetMicros - $elapsedMicros);
            }
        }
        $this->lastRequestAt = microtime(true);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseWorkHoursWindow(string $spec): array
    {
        if (preg_match('/^(\d{1,2}):(\d{2})-(\d{1,2}):(\d{2})$/', trim($spec), $m)) {
            return [((int)$m[1]) * 60 + (int)$m[2], ((int)$m[3]) * 60 + (int)$m[4]];
        }
        return [330, 990]; // 05:30 - 16:30 UTC
    }

    private function isRetryableError(string $errorCode, int $httpCode): bool
    {
        if (in_array($httpCode, [429, 500, 502, 503, 504], true)) {
            return true;
        }
        return in_array($errorCode, [
            'QUERY_LIMIT_EXCEEDED',
            'OPERATION_TIME_LIMIT',
            'INTERNAL_SERVER_ERROR',
            'PORTAL_DELETED', // never retry, wait - remove PORTAL_DELETED
        ], true) && $errorCode !== 'PORTAL_DELETED';
    }

    private function handleRateLimitWait(string $errorCode, array $timeBlock, int $attempt): void
    {
        if ($errorCode === 'OPERATION_TIME_LIMIT' && !empty($timeBlock['operating_reset_at'])) {
            $wait = max(5, (int)$timeBlock['operating_reset_at'] - time() + 2);
            sleep(min($wait, 120));
            return;
        }
        $this->sleepBackoff($attempt);
    }

    private function guardOperatingQuota(array $timeBlock): void
    {
        $operating = (float)($timeBlock['operating'] ?? 0.0);
        // Bitrix24 Cloud blocks a method at 480s operating time within 10 minutes
        if ($operating >= 420.0) {
            usleep(3_000_000);
        } elseif ($operating >= 350.0) {
            usleep(1_500_000);
        }
    }

    private function sleepBackoff(int $attempt): void
    {
        $baseMs = min(30_000, (int)(600 * (2 ** ($attempt - 1))));
        $jitterMs = random_int(0, 400);
        usleep(($baseMs + $jitterMs) * 1000);
    }
}
