<?php

declare(strict_types=1);

namespace TcpdfTemplate;

/**
 * Borders of table cells, edge by edge (same rules as tableBorders.ts in pdfjs-template).
 * Each edge between two cells is drawn once: the sides set on the cells (borderTop / …) win over the table's
 * outer / inner borders, and when both cells set the shared edge, the heavier line is used.
 */
final class TableBorders
{
    public const SIDE_KEYS = ['top' => 'borderTop', 'right' => 'borderRight', 'bottom' => 'borderBottom', 'left' => 'borderLeft'];

    /** What a cell says about one side: ['side' => borderTop…, 'all' => border] or null */
    public static function sideInfo(?array $s, string $side): ?array
    {
        if (!$s) {
            return null;
        }
        $v = $s[self::SIDE_KEYS[$side]] ?? null;
        $all = $s['border'] ?? null;
        return $v || $all ? ['side' => $v ?: null, 'all' => $all ?: null] : null;
    }

    public static function weight(?array $l): float
    {
        if (!$l || ($l['style'] ?? 'solid') === 'none' || !((float) ($l['width'] ?? 0) > 0)) {
            return 0.0;
        }
        return (float) $l['width'] * (($l['style'] ?? '') === 'double' ? 3 : 1);
    }

    private static function heavier(array $a, array $b): array
    {
        return self::weight($b) > self::weight($a) ? $b : $a;
    }

    /** The line drawn on an edge (see resolveEdge in tableBorders.ts) */
    public static function resolveEdge(?array $a, ?array $b, int $cells, ?array $def): ?array
    {
        $ea = $a['side'] ?? null;
        $eb = $b['side'] ?? null;
        if ($ea || $eb) {
            return !$ea ? $eb : (!$eb ? $ea : self::heavier($ea, $eb));
        }
        $cands = array_values(array_filter([$a['all'] ?? null, $b['all'] ?? null]));
        if ((count($cands) < $cells || $cells === 1) && $def) {
            $cands[] = $def;
        }
        if (!$cands) {
            return null;
        }
        $out = array_shift($cands);
        foreach ($cands as $c) {
            $out = self::heavier($out, $c);
        }
        return $out;
    }

    private static function sameLine(array $a, array $b): bool
    {
        return (float) ($a['width'] ?? 0) === (float) ($b['width'] ?? 0) && ($a['style'] ?? '') === ($b['style'] ?? '') && ($a['color'] ?? '') === ($b['color'] ?? '');
    }

    /**
     * Edges of one unit (see bandEdges in tableBorders.ts).
     *
     * @param callable(array):array $style  style of a grid cell (Design::layoutBand item)
     * @param ?array $before  line-end sides of the previous unit, per field (null = starts the table / page)
     * @return array{segments: list<array{x1:float,y1:float,x2:float,y2:float,line:array}>, after: array}
     */
    public static function bandEdges(array $lines, array $fieldSizes, array $lineSizes, callable $style, bool $transpose, ?array $before, bool $last, ?array $inner, ?array $outer): array
    {
        $n = count($fieldSizes);
        $L = count($lines);
        $grid = Design::layoutBand($lines, $n);
        $own = [];
        foreach ($grid as $gi => $g) {
            for ($a = 0; $a < $g['lineSpan']; $a++) {
                for ($b = 0; $b < $g['fieldSpan']; $b++) {
                    $own[$g['line'] + $a][$g['field'] + $b] = $gi;
                }
            }
        }
        $styles = [];
        [$lineStart, $lineEnd, $fieldStart, $fieldEnd] = $transpose ? ['left', 'right', 'top', 'bottom'] : ['top', 'bottom', 'left', 'right'];
        $info = static function (?int $gi, string $side) use (&$styles, $grid, $style): ?array {
            if ($gi === null) {
                return null;
            }
            $styles[$gi] ??= $style($grid[$gi]);
            return self::sideInfo($styles[$gi], $side);
        };
        $acc = static function (array $sizes): array {
            $out = [0.0];
            foreach ($sizes as $v) {
                $out[] = end($out) + (float) $v;
            }
            return $out;
        };
        $fp = $acc($fieldSizes);
        $lp = $acc($lineSizes);

        $raw = [];
        $push = static function (bool $across, float $at, float $from, float $to, ?array $line) use (&$raw): void {
            if (!$line || self::weight($line) === 0.0) {
                return;
            }
            $k = count($raw) - 1;
            if ($k >= 0 && $raw[$k]['across'] === $across && $raw[$k]['at'] === $at && abs($raw[$k]['to'] - $from) < 1e-6 && self::sameLine($raw[$k]['line'], $line)) {
                $raw[$k]['to'] = $to;
            } else {
                $raw[] = ['across' => $across, 'at' => $at, 'from' => $from, 'to' => $to, 'line' => $line];
            }
        };
        // Edges between lines (across the fields)
        for ($l = 0; $l <= $L; $l++) {
            if ($l === $L && !$last) {
                continue;
            }
            for ($f = 0; $f < $n; $f++) {
                $up = $l > 0 ? ($own[$l - 1][$f] ?? null) : null;
                $down = $l < $L ? ($own[$l][$f] ?? null) : null;
                if ($up !== null && $up === $down) {
                    continue;
                }
                $a = $l > 0 ? $info($up, $lineEnd) : ($before[$f] ?? null);
                $b = $l < $L ? $info($down, $lineStart) : null;
                $edge = ($l === 0 && $before === null) || $l === $L;
                $push(true, $lp[$l], $fp[$f], $fp[$f + 1], self::resolveEdge($a, $b, $edge ? 1 : 2, $edge ? $outer : $inner));
            }
        }
        // Edges between fields (along the lines)
        for ($f = 0; $f <= $n; $f++) {
            for ($l = 0; $l < $L; $l++) {
                $left = $f > 0 ? ($own[$l][$f - 1] ?? null) : null;
                $right = $f < $n ? ($own[$l][$f] ?? null) : null;
                if ($left !== null && $left === $right) {
                    continue;
                }
                $edge = $f === 0 || $f === $n;
                $push(false, $fp[$f], $lp[$l], $lp[$l + 1], self::resolveEdge($info($left, $fieldEnd), $info($right, $fieldStart), $edge ? 1 : 2, $edge ? $outer : $inner));
            }
        }
        $pt = static fn (float $linePos, float $fieldPos): array => $transpose ? [$linePos, $fieldPos] : [$fieldPos, $linePos];
        $segments = [];
        foreach ($raw as $r) {
            [$x1, $y1] = $r['across'] ? $pt($r['at'], $r['from']) : $pt($r['from'], $r['at']);
            [$x2, $y2] = $r['across'] ? $pt($r['at'], $r['to']) : $pt($r['to'], $r['at']);
            $segments[] = ['x1' => $x1, 'y1' => $y1, 'x2' => $x2, 'y2' => $y2, 'line' => $r['line']];
        }
        $after = [];
        if ($L) {
            for ($f = 0; $f < $n; $f++) {
                $after[$f] = $info($own[$L - 1][$f] ?? null, $lineEnd);
            }
        } else {
            $after = $before ?? [];
        }
        return ['segments' => $segments, 'after' => $after];
    }
}
