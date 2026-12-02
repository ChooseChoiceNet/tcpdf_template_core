<?php

declare(strict_types=1);

namespace TcpdfTemplate;

/**
 * Shape paths (origin at the top-left, y grows downward), the same as @pdfjs-template/core shapes.ts.
 * Paths are SVG path strings using only M / L / Q / C / Z, drawn by Pdf::tplPath().
 */
final class Shapes
{
    public const KINDS = [
        'rect', 'roundRect', 'ellipse', 'triangle', 'rightTriangle', 'diamond', 'parallelogram', 'trapezoid',
        'pentagon', 'hexagon', 'octagon', 'star', 'cross', 'arrowRight', 'arrowLeft', 'arrowUp', 'arrowDown',
        'chevron', 'balloon',
    ];

    private static function f(float $n): string
    {
        return Format::numberString(round($n, 2));
    }

    /** @param list<array{0:float,1:float}> $pts */
    private static function poly(array $pts): string
    {
        $out = [];
        foreach ($pts as $i => [$x, $y]) {
            $out[] = ($i ? 'L' : 'M') . self::f($x) . ' ' . self::f($y);
        }
        return implode(' ', $out) . ' Z';
    }

    /** @return list<array{0:float,1:float}> */
    private static function regular(int $n, float $w, float $h, ?float $inner = null): array
    {
        $pts = [];
        $steps = $inner ? $n * 2 : $n;
        for ($i = 0; $i < $steps; $i++) {
            $r = $inner && $i % 2 ? $inner : 1;
            $a = -M_PI / 2 + ($i * 2 * M_PI) / $steps;
            $pts[] = [$w / 2 + (cos($a) * $r * $w) / 2, $h / 2 + (sin($a) * $r * $h) / 2];
        }
        return $pts;
    }

    private static function roundRect(float $w, float $h, float $r, float $tail = 0): string
    {
        $r = max(0, min($r, $w / 2, ($h - $tail) / 2));
        $b = $h - $tail;
        $f = self::f(...);
        $tailPart = $tail ? " L{$f($w * 0.35)} {$f($b)} L{$f($w * 0.2)} {$f($h)} L{$f($w * 0.2)} {$f($b)}" : '';
        return "M{$f($r)} 0 L{$f($w - $r)} 0 Q{$f($w)} 0 {$f($w)} {$f($r)} L{$f($w)} {$f($b - $r)} Q{$f($w)} {$f($b)} {$f($w - $r)} {$f($b)}"
            . $tailPart
            . " L{$f($r)} {$f($b)} Q0 {$f($b)} 0 {$f($b - $r)} L0 {$f($r)} Q0 0 {$f($r)} 0 Z";
    }

    /** Path of a shape that fits a w × h box. r = corner radius (same unit) */
    public static function path(string $kind, float $w, float $h, float $r = 0): string
    {
        switch ($kind) {
            case 'roundRect':
                return self::roundRect($w, $h, $r ?: min($w, $h) * 0.15);
            case 'ellipse':
                $k = 0.5522847498;
                $rx = $w / 2;
                $ry = $h / 2;
                $f = self::f(...);
                return "M0 {$f($ry)} C0 {$f($ry - $ry * $k)} {$f($rx - $rx * $k)} 0 {$f($rx)} 0 "
                    . "C{$f($rx + $rx * $k)} 0 {$f($w)} {$f($ry - $ry * $k)} {$f($w)} {$f($ry)} "
                    . "C{$f($w)} {$f($ry + $ry * $k)} {$f($rx + $rx * $k)} {$f($h)} {$f($rx)} {$f($h)} "
                    . "C{$f($rx - $rx * $k)} {$f($h)} 0 {$f($ry + $ry * $k)} 0 {$f($ry)} Z";
            case 'triangle':
                return self::poly([[$w / 2, 0], [$w, $h], [0, $h]]);
            case 'rightTriangle':
                return self::poly([[0, 0], [$w, $h], [0, $h]]);
            case 'diamond':
                return self::poly([[$w / 2, 0], [$w, $h / 2], [$w / 2, $h], [0, $h / 2]]);
            case 'parallelogram':
                return self::poly([[$w * 0.25, 0], [$w, 0], [$w * 0.75, $h], [0, $h]]);
            case 'trapezoid':
                return self::poly([[$w * 0.2, 0], [$w * 0.8, 0], [$w, $h], [0, $h]]);
            case 'pentagon':
                return self::poly(self::regular(5, $w, $h));
            case 'hexagon':
                return self::poly([[$w * 0.25, 0], [$w * 0.75, 0], [$w, $h / 2], [$w * 0.75, $h], [$w * 0.25, $h], [0, $h / 2]]);
            case 'octagon':
                $a = $w * 0.29;
                $b = $h * 0.29;
                return self::poly([[$a, 0], [$w - $a, 0], [$w, $b], [$w, $h - $b], [$w - $a, $h], [$a, $h], [0, $h - $b], [0, $b]]);
            case 'star':
                return self::poly(self::regular(5, $w, $h, 0.42));
            case 'cross':
                $a = $w / 3;
                $b = $h / 3;
                return self::poly([[$a, 0], [$w - $a, 0], [$w - $a, $b], [$w, $b], [$w, $h - $b], [$w - $a, $h - $b], [$w - $a, $h], [$a, $h], [$a, $h - $b], [0, $h - $b], [0, $b], [$a, $b]]);
            case 'arrowRight':
                $hd = min($w * 0.45, $h);
                return self::poly([[0, $h * 0.3], [$w - $hd, $h * 0.3], [$w - $hd, 0], [$w, $h / 2], [$w - $hd, $h], [$w - $hd, $h * 0.7], [0, $h * 0.7]]);
            case 'arrowLeft':
                $hd = min($w * 0.45, $h);
                return self::poly([[$w, $h * 0.3], [$hd, $h * 0.3], [$hd, 0], [0, $h / 2], [$hd, $h], [$hd, $h * 0.7], [$w, $h * 0.7]]);
            case 'arrowUp':
                $hd = min($h * 0.45, $w);
                return self::poly([[$w * 0.3, $h], [$w * 0.3, $hd], [0, $hd], [$w / 2, 0], [$w, $hd], [$w * 0.7, $hd], [$w * 0.7, $h]]);
            case 'arrowDown':
                $hd = min($h * 0.45, $w);
                return self::poly([[$w * 0.3, 0], [$w * 0.3, $h - $hd], [0, $h - $hd], [$w / 2, $h], [$w, $h - $hd], [$w * 0.7, $h - $hd], [$w * 0.7, 0]]);
            case 'chevron':
                $dd = min($w * 0.35, $h / 2);
                return self::poly([[0, 0], [$w - $dd, 0], [$w, $h / 2], [$w - $dd, $h], [0, $h], [$dd, $h / 2]]);
            case 'balloon':
                return self::roundRect($w, $h, $r ?: min($w, $h) * 0.15, $h * 0.22);
            case 'rect':
            default:
                return self::poly([[0, 0], [$w, 0], [$w, $h], [0, $h]]);
        }
    }

    /** Area inside the shape where text is placed @return array{x:float,y:float,w:float,h:float} */
    public static function textBox(string $kind, float $w, float $h): array
    {
        return match ($kind) {
            'triangle' => ['x' => $w * 0.25, 'y' => $h * 0.4, 'w' => $w * 0.5, 'h' => $h * 0.55],
            'balloon' => ['x' => 0, 'y' => 0, 'w' => $w, 'h' => $h * 0.78],
            'diamond', 'ellipse', 'star' => ['x' => $w * 0.15, 'y' => $h * 0.15, 'w' => $w * 0.7, 'h' => $h * 0.7],
            default => ['x' => 0, 'y' => 0, 'w' => $w, 'h' => $h],
        };
    }

    /**
     * Shape of a line end as an SVG path (same unit as the line).
     * tip = the end point, from = the other end. cut = shorten the line by this much.
     *
     * @param array{x:float,y:float} $tip
     * @param array{x:float,y:float} $from
     * @return array{d:string,filled:bool,cut:float}|null
     */
    public static function arrowHead(?string $kind, array $tip, array $from, float $width, float $unit = 1): ?array
    {
        if (!$kind || $kind === 'none') {
            return null;
        }
        $len = hypot($tip['x'] - $from['x'], $tip['y'] - $from['y']);
        if ($len < 1e-6) {
            return null;
        }
        $ux = ($tip['x'] - $from['x']) / $len;
        $uy = ($tip['y'] - $from['y']) / $len;
        $nx = -$uy;
        $ny = $ux;
        $L = (4 + ($width / $unit) * 3.5) * $unit;
        $W = $L * 0.42;
        $f = static fn (float $v): string => Format::numberString(round($v, 2));
        $P = static fn (float $along, float $side): string => $f($tip['x'] - $ux * $along + $nx * $side) . ' ' . $f($tip['y'] - $uy * $along + $ny * $side);
        switch ($kind) {
            case 'arrow':
                return ['d' => "M {$P(0, 0)} L {$P($L, $W)} L {$P($L, -$W)} Z", 'filled' => true, 'cut' => min($L * 0.9, $len)];
            case 'open':
                return ['d' => "M {$P($L, $W)} L {$P(0, 0)} L {$P($L, -$W)}", 'filled' => false, 'cut' => $width / 2];
            case 'diamond':
                return ['d' => "M {$P(-$L * 0.5, 0)} L {$P(0, $W)} L {$P($L * 0.5, 0)} L {$P(0, -$W)} Z", 'filled' => true, 'cut' => 0];
            case 'square':
                $h = $W * 0.8;
                return ['d' => "M {$P(-$h, $h)} L {$P($h, $h)} L {$P($h, -$h)} L {$P(-$h, -$h)} Z", 'filled' => true, 'cut' => 0];
            case 'circle':
                $r = $W * 0.8;
                $k = $r * 0.5523;
                $cx = $tip['x'];
                $cy = $tip['y'];
                return [
                    'd' => "M {$f($cx - $r)} {$f($cy)} C {$f($cx - $r)} {$f($cy - $k)} {$f($cx - $k)} {$f($cy - $r)} {$f($cx)} {$f($cy - $r)} "
                        . "C {$f($cx + $k)} {$f($cy - $r)} {$f($cx + $r)} {$f($cy - $k)} {$f($cx + $r)} {$f($cy)} "
                        . "C {$f($cx + $r)} {$f($cy + $k)} {$f($cx + $k)} {$f($cy + $r)} {$f($cx)} {$f($cy + $r)} "
                        . "C {$f($cx - $k)} {$f($cy + $r)} {$f($cx - $r)} {$f($cy + $k)} {$f($cx - $r)} {$f($cy)} Z",
                    'filled' => true,
                    'cut' => 0,
                ];
        }
        return null;
    }
}
