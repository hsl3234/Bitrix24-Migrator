<?php

declare(strict_types=1);

namespace B24Migrator\Support;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

final class CliOutput
{
    public static function title(string $text): void
    {
        $line = str_repeat('═', mb_strlen($text) + 4);
        echo PHP_EOL . "\033[1;36m╔{$line}╗\033[0m" . PHP_EOL;
        echo "\033[1;36m║  {$text}  ║\033[0m" . PHP_EOL;
        echo "\033[1;36m╚{$line}╝\033[0m" . PHP_EOL;
    }

    public static function section(string $text): void
    {
        echo PHP_EOL . "\033[1;33m▸ {$text}\033[0m" . PHP_EOL;
    }

    public static function info(string $text): void
    {
        echo "  {$text}" . PHP_EOL;
    }

    public static function success(string $text): void
    {
        echo "  \033[0;32m✔\033[0m {$text}" . PHP_EOL;
    }

    public static function warn(string $text): void
    {
        echo "  \033[0;33m⚠\033[0m {$text}" . PHP_EOL;
    }

    public static function error(string $text): void
    {
        fwrite(STDERR, "  \033[0;31m✖ {$text}\033[0m" . PHP_EOL);
    }

    /**
     * @param string[] $headers
     * @param array<int, array<int, string|int|float>> $rows
     */
    public static function table(array $headers, array $rows): void
    {
        $widths = [];
        foreach ($headers as $i => $h) {
            $widths[$i] = mb_strlen((string)$h);
        }
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $len = mb_strlen((string)$cell);
                if (!isset($widths[$i]) || $len > $widths[$i]) {
                    $widths[$i] = $len;
                }
            }
        }

        $sep = '  +';
        foreach ($widths as $w) {
            $sep .= str_repeat('-', $w + 2) . '+';
        }

        echo $sep . PHP_EOL;
        echo '  |';
        foreach ($headers as $i => $h) {
            echo ' ' . self::pad((string)$h, $widths[$i]) . ' |';
        }
        echo PHP_EOL . $sep . PHP_EOL;

        foreach ($rows as $row) {
            echo '  |';
            foreach ($headers as $i => $_) {
                $val = (string)($row[$i] ?? '');
                echo ' ' . self::pad($val, $widths[$i]) . ' |';
            }
            echo PHP_EOL;
        }
        echo $sep . PHP_EOL;
    }

    private static function pad(string $str, int $width): string
    {
        $diff = $width - mb_strlen($str);
        return $diff > 0 ? $str . str_repeat(' ', $diff) : $str;
    }
}
