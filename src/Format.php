<?php

declare(strict_types=1);

namespace TcpdfTemplate;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Value formatting and `{{variable}}` substitution (same rules as @pdfjs-template/core format.ts).
 */
final class Format
{
    /** `{{ key }}` / `{{ key | format }}` */
    public const PLACEHOLDER = '/\{\{\s*([^}|]+?)\s*(?:\|\s*([^}]*?)\s*)?\}\}/u';
    public const AGGREGATE = '/^(sum|avg|count|max|min)(?::(.+))?$/u';

    private const ERAS = [
        ['令和', 'R', '2019-05-01', 2019],
        ['平成', 'H', '1989-01-08', 1989],
        ['昭和', 'S', '1926-12-25', 1926],
        ['大正', 'T', '1912-07-30', 1912],
        ['明治', 'M', '1868-01-25', 1868],
    ];
    private const WEEK = ['日', '月', '火', '水', '木', '金', '土'];
    private const DATE_TOKEN = '/"[^"]*"|\'[^\']*\'|yyyy|yy|MM|M|dddd|ddd|dd|d|HH|H|hh|h|mm|m|ss|s|gg|g|ee|e|tt/';
    private const NUMBER_PATTERN = '/[#0][#0,]*(?:\.[#0]+)?/';

    public static function toDate(mixed $v): ?DateTimeImmutable
    {
        if ($v instanceof DateTimeImmutable) {
            return $v;
        }
        if ($v instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($v);
        }
        if (is_int($v) || is_float($v)) {
            // Milliseconds since the epoch (same as JavaScript's Date)
            $d = DateTimeImmutable::createFromFormat('U.u', sprintf('%.3F', $v / 1000));
            return $d === false ? null : $d->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        }
        if (is_string($v) && trim($v) !== '') {
            $s = trim($v);
            if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?$/', $s, $m)) {
                if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    return null;
                }
                return (new DateTimeImmutable())->setDate((int) $m[1], (int) $m[2], (int) $m[3])
                    ->setTime((int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0));
            }
            try {
                return new DateTimeImmutable($s);
            } catch (\Exception) {
                return null;
            }
        }
        return null;
    }

    /** @return array{0:string,1:string,2:int} name, abbreviation, era year */
    private static function eraOf(DateTimeImmutable $d): array
    {
        $ymd = $d->format('Y-m-d');
        foreach (self::ERAS as [$name, $abbr, $start, $year]) {
            if ($ymd >= $start) {
                return [$name, $abbr, (int) $d->format('Y') - $year + 1];
            }
        }
        return ['', '', (int) $d->format('Y')];
    }

    /** yyyy/MM/dd HH:mm:ss, ddd / dddd (weekday), gg / g (era), ee / e (era year), tt (午前 / 午後) */
    public static function formatDate(DateTimeImmutable $d, string $fmt): string
    {
        return (string) preg_replace_callback(self::DATE_TOKEN, static function (array $m) use ($d): string {
            $t = $m[0];
            $h = (int) $d->format('G');
            return match ($t) {
                'yyyy' => $d->format('Y'),
                'yy' => $d->format('y'),
                'MM' => $d->format('m'),
                'M' => $d->format('n'),
                'dddd' => self::WEEK[(int) $d->format('w')] . '曜日',
                'ddd' => self::WEEK[(int) $d->format('w')],
                'dd' => $d->format('d'),
                'd' => $d->format('j'),
                'HH' => $d->format('H'),
                'H' => $d->format('G'),
                'hh' => sprintf('%02d', $h % 12 ?: 12),
                'h' => (string) ($h % 12 ?: 12),
                'mm' => $d->format('i'),
                'm' => (string) (int) $d->format('i'),
                'ss' => $d->format('s'),
                's' => (string) (int) $d->format('s'),
                'gg' => self::eraOf($d)[0],
                'g' => self::eraOf($d)[1],
                'ee' => sprintf('%02d', self::eraOf($d)[2]),
                'e' => (string) self::eraOf($d)[2],
                'tt' => $h < 12 ? '午前' : '午後',
                default => substr($t, 1, -1),
            };
        }, $fmt);
    }

    public static function toNumber(mixed $v): int|float|null
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return is_finite($v) ? $v : null;
        }
        if (is_string($v) && trim($v) !== '') {
            $s = str_replace(',', '', trim($v));
            return is_numeric($s) ? $s + 0 : null;
        }
        return null;
    }

    /** #,##0 / #,##0.00 / ¥#,##0 / #,##0円 / 0.0% など */
    public static function formatNumber(int|float $n, string $fmt): string
    {
        if (!preg_match(self::NUMBER_PATTERN, $fmt, $m, PREG_OFFSET_CAPTURE)) {
            return self::numberString($n);
        }
        [$pat, $index] = $m[0];
        $decimals = strlen(explode('.', $pat)[1] ?? '');
        $value = str_contains($fmt, '%') ? $n * 100 : $n;
        $s = number_format(abs((float) $value), $decimals, '.', str_contains($pat, ',') ? ',' : '');
        $out = substr($fmt, 0, $index) . $s . substr($fmt, $index + strlen($pat));
        return $value < 0 ? '-' . $out : $out;
    }

    /** Number → string the way JavaScript's String(n) does it (no trailing .0) */
    public static function numberString(int|float $n): string
    {
        if (is_int($n)) {
            return (string) $n;
        }
        if (floor($n) === $n && abs($n) < 1e15) {
            return (string) (int) $n;
        }
        return rtrim(rtrim(sprintf('%.15G', $n), '0'), '.') ?: '0';
    }

    public static function stringify(mixed $v): string
    {
        return match (true) {
            $v === null => '',
            is_bool($v) => $v ? 'true' : 'false',
            is_int($v), is_float($v) => self::numberString($v),
            is_string($v) => $v,
            $v instanceof DateTimeInterface => self::formatDate(self::toDate($v), 'yyyy/MM/dd'),
            is_array($v) => implode(',', array_map([self::class, 'stringify'], $v)),
            $v instanceof \Stringable => (string) $v,
            default => '',
        };
    }

    public static function formatValue(mixed $v, ?string $fmt = null): string
    {
        if ($v === null) {
            return '';
        }
        if ($fmt === null || $fmt === '') {
            return self::stringify($v);
        }
        if (preg_match('/[#0]/', $fmt)) {
            $n = self::toNumber($v);
            if ($n !== null) {
                return self::formatNumber($n, $fmt);
            }
        }
        $d = self::toDate($v);
        if ($d !== null && preg_match('/[yMdHhms]/', $fmt)) {
            return self::formatDate($d, $fmt);
        }
        return self::stringify($v);
    }

    public static function getPath(mixed $obj, string $path): mixed
    {
        $cur = $obj;
        foreach (explode('.', $path) as $key) {
            if (is_array($cur)) {
                if (!array_key_exists($key, $cur)) {
                    return null;
                }
                $cur = $cur[$key];
            } elseif (is_object($cur)) {
                if (!isset($cur->{$key})) {
                    return null;
                }
                $cur = $cur->{$key};
            } else {
                return null;
            }
        }
        return $cur;
    }

    /**
     * Reserved words: _page / _pages / _no (row number) / _now, and sum:field avg: max: min: count.
     *
     * @param array{data:array<string,mixed>,row?:?array<string,mixed>,rowIndex?:?int,rows?:list<array<string,mixed>>,page?:int,pages?:int,now?:DateTimeImmutable} $ctx
     */
    public static function resolveKey(string $key, array $ctx): mixed
    {
        switch ($key) {
            case '_page':
                return $ctx['page'] ?? 1;
            case '_pages':
                return $ctx['pages'] ?? 1;
            case '_no':
                return isset($ctx['rowIndex']) ? $ctx['rowIndex'] + 1 : '';
            case '_now':
                return $ctx['now'] ?? new DateTimeImmutable();
        }
        if (preg_match(self::AGGREGATE, $key, $agg)) {
            $rows = $ctx['rows'] ?? [];
            $op = $agg[1];
            if ($op === 'count') {
                return count($rows);
            }
            $nums = [];
            foreach ($rows as $r) {
                $n = self::toNumber(self::getPath($r, $agg[2] ?? ''));
                if ($n !== null) {
                    $nums[] = $n;
                }
            }
            if (!$nums) {
                return $op === 'sum' ? 0 : '';
            }
            return match ($op) {
                'sum' => array_sum($nums),
                'avg' => array_sum($nums) / count($nums),
                'max' => max($nums),
                default => min($nums),
            };
        }
        if (isset($ctx['row'])) {
            $v = self::getPath($ctx['row'], $key);
            if ($v !== null) {
                return $v;
            }
        }
        return self::getPath($ctx['data'], $key);
    }

    /** @param array<string,mixed> $ctx see resolveKey() */
    public static function fillText(?string $tpl, array $ctx): string
    {
        if ($tpl === null || $tpl === '') {
            return '';
        }
        return (string) preg_replace_callback(
            self::PLACEHOLDER,
            static fn (array $m): string => self::formatValue(self::resolveKey(trim($m[1]), $ctx), isset($m[2]) && $m[2] !== '' ? $m[2] : null),
            $tpl,
        );
    }
}
