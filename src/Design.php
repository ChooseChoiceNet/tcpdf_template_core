<?php

declare(strict_types=1);

namespace TcpdfTemplate;

/**
 * Model operations on a template (an associative array decoded from the JSON),
 * the same rules as @pdfjs-template/core model.ts.
 */
final class Design
{
    public const FORMAT = 'pdfjs-template';
    public const VERSION = 1;
    public const MM_TO_PT = 72 / 25.4;

    /** Width / height (mm, portrait) */
    public const PAGE_SIZES = [
        'A3' => [297, 420],
        'A4' => [210, 297],
        'A5' => [148, 210],
        'B4' => [257, 364],
        'B5' => [182, 257],
        'Letter' => [215.9, 279.4],
        'Legal' => [215.9, 355.6],
    ];

    public const PDF_VERSIONS = ['1.3', '1.4', '1.5', '1.6', '1.7', '2.0'];

    private const RESERVED = ['_page', '_pages', '_no', '_now'];

    /** Keys whose empty value must be written as `{}` (not `[]`) when saved */
    private const OBJECT_KEYS = [
        'style', 'dummy', 'font', 'margin', 'output', 'embedFonts', 'headerStyle', 'bodyStyle', 'footerStyle',
        'defaults', 'page', 'attach', 'graphic', 'stroke', 'line', 'outerBorder', 'innerBorder', 'border', 'background',
        'start', 'end',
    ];

    public static function defaultPage(): array
    {
        return [
            'size' => 'A4',
            'orientation' => 'portrait',
            'width' => 210,
            'height' => 297,
            'margin' => ['top' => 12, 'right' => 15, 'bottom' => 12, 'left' => 15],
            'headerOn' => 'all',
            'footerOn' => 'all',
        ];
    }

    public static function createEmpty(string $name = '新しいテンプレート'): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'name' => $name,
            'page' => self::defaultPage(),
            'defaults' => ['font' => ['size' => 10, 'family' => 'gothic', 'color' => '#000000']],
            'sections' => [],
            'variables' => [],
            'dummy' => [],
        ];
    }

    /**
     * Validate a JSON string / decoded array as a template and fill in defaults.
     *
     * @throws TemplateFormatException
     */
    public static function parse(string|array $src): array
    {
        if (is_string($src)) {
            try {
                $src = json_decode($src, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (\JsonException $e) {
                throw new TemplateFormatException('テンプレートの JSON を読み取れません: ' . $e->getMessage(), 0, $e);
            }
        }
        if (!is_array($src) || ($src['format'] ?? null) !== self::FORMAT) {
            throw new TemplateFormatException('pdfjs / tcpdf テンプレートではありません（format が違います）');
        }
        if (($src['version'] ?? 0) > self::VERSION) {
            throw new TemplateFormatException('未対応のバージョンです: ' . $src['version']);
        }
        $base = self::createEmpty();
        $o = $src;
        $d = array_merge($base, $o);
        $d['format'] = self::FORMAT;
        $d['version'] = self::VERSION;
        $page = is_array($o['page'] ?? null) ? $o['page'] : [];
        $d['page'] = array_merge($base['page'], $page);
        $d['page']['margin'] = array_merge($base['page']['margin'], is_array($page['margin'] ?? null) ? $page['margin'] : []);
        $d['defaults'] = ['font' => array_merge($base['defaults']['font'], is_array($o['defaults']['font'] ?? null) ? $o['defaults']['font'] : [])];
        $d['sections'] = is_array($o['sections'] ?? null) ? array_values($o['sections']) : [];
        $d['variables'] = is_array($o['variables'] ?? null) ? array_values($o['variables']) : [];
        $d['dummy'] = is_array($o['dummy'] ?? null) ? $o['dummy'] : [];
        foreach ($d['sections'] as &$s) {
            $parts = [];
            foreach (is_array($s['parts'] ?? null) ? $s['parts'] : [] as $p) {
                $p['style'] = is_array($p['style'] ?? null) ? $p['style'] : [];
                $parts[] = match ($p['type'] ?? '') {
                    'table' => self::normalizeTable($p),
                    'line' => self::normalizeLine($p),
                    default => $p,
                };
            }
            $s['parts'] = self::syncLines($parts);
            $s['height'] = (float) ($s['height'] ?? 0);
        }
        unset($s);
        return $d;
    }

    /** Serialize to JSON (empty objects are written as `{}` so that the JavaScript designer can read them) */
    public static function toJson(array $design, bool $pretty = true): string
    {
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;
        return json_encode(self::objectify($design), $pretty ? $flags | JSON_PRETTY_PRINT : $flags);
    }

    private static function objectify(mixed $v, ?string $key = null): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        if ($v === []) {
            return $key !== null && in_array($key, self::OBJECT_KEYS, true) ? new \stdClass() : [];
        }
        $out = [];
        foreach ($v as $k => $x) {
            $out[$k] = self::objectify($x, is_string($k) ? $k : null);
        }
        return $out;
    }

    /** Page width / height (mm, orientation applied) @return array{width:float,height:float} */
    public static function pageSizeMm(array $p): array
    {
        $custom = ($p['size'] ?? 'A4') === 'custom' || !isset(self::PAGE_SIZES[$p['size'] ?? 'A4']);
        [$w, $h] = $custom ? [(float) ($p['width'] ?? 210), (float) ($p['height'] ?? 297)] : self::PAGE_SIZES[$p['size']];
        $portrait = $custom || ($p['orientation'] ?? 'portrait') === 'portrait';
        return $portrait ? ['width' => $w, 'height' => $h] : ['width' => $h, 'height' => $w];
    }

    /* ---------- Styles ---------- */

    /** Later styles win. Empty values are ignored, and `font` is merged per property */
    public static function mergeStyle(?array ...$styles): array
    {
        $out = [];
        $font = [];
        foreach ($styles as $s) {
            if (!$s) {
                continue;
            }
            foreach ($s as $k => $v) {
                if ($v === null || $v === '') {
                    continue;
                }
                if ($k === 'font') {
                    if (is_array($v)) {
                        foreach ($v as $fk => $fv) {
                            if ($fv !== null && $fv !== '') {
                                $font[$fk] = $fv;
                            }
                        }
                    }
                } else {
                    $out[$k] = $v;
                }
            }
        }
        $out['font'] = $font;
        return $out;
    }

    /* ---------- Lines ---------- */

    /** @return array{x:float,y:float,w:float,h:float} */
    public static function lineBox(array $start, array $end): array
    {
        return [
            'x' => min($start['x'], $end['x']),
            'y' => min($start['y'], $end['y']),
            'w' => abs($end['x'] - $start['x']),
            'h' => abs($end['y'] - $start['y']),
        ];
    }

    /** Convert a legacy line (`direction`) to start / end and update its bounding box */
    public static function normalizeLine(array $p): array
    {
        $start = $p['start'] ?? null;
        $end = $p['end'] ?? null;
        if (!is_array($start) || !is_array($end)) {
            $x = (float) ($p['x'] ?? 0);
            $y = (float) ($p['y'] ?? 0);
            $w = (float) ($p['w'] ?? 0);
            $h = (float) ($p['h'] ?? 0);
            [$start, $end] = match ($p['direction'] ?? 'horizontal') {
                'vertical' => [['x' => $x + $w / 2, 'y' => $y], ['x' => $x + $w / 2, 'y' => $y + $h]],
                'diagonal' => [['x' => $x, 'y' => $y], ['x' => $x + $w, 'y' => $y + $h]],
                'diagonal2' => [['x' => $x, 'y' => $y + $h], ['x' => $x + $w, 'y' => $y]],
                default => [['x' => $x, 'y' => $y + $h / 2], ['x' => $x + $w, 'y' => $y + $h / 2]],
            };
        }
        unset($p['direction']);
        $p['start'] = $start;
        $p['end'] = $end;
        return array_merge($p, self::lineBox($start, $end));
    }

    /** Connection point on a part (mm) */
    public static function anchorPoint(array $p, string $a): array
    {
        $fx = in_array($a, ['tl', 'l', 'bl'], true) ? 0 : (in_array($a, ['tr', 'r', 'br'], true) ? 1 : 0.5);
        $fy = in_array($a, ['tl', 't', 'tr'], true) ? 0 : (in_array($a, ['bl', 'b', 'br'], true) ? 1 : 0.5);
        return ['x' => $p['x'] + $p['w'] * $fx, 'y' => $p['y'] + $p['h'] * $fy];
    }

    /** Move attached line ends to their targets and update the bounding boxes */
    public static function syncLines(array $parts): array
    {
        $byId = [];
        foreach ($parts as $p) {
            if (isset($p['id'])) {
                $byId[$p['id']] = $p;
            }
        }
        foreach ($parts as &$p) {
            if (($p['type'] ?? '') !== 'line') {
                continue;
            }
            foreach (['start', 'end'] as $k) {
                $e = $p[$k];
                if (!isset($e['attach'])) {
                    continue;
                }
                $t = $byId[$e['attach']['partId'] ?? ''] ?? null;
                if (!$t || ($t['type'] ?? '') === 'line') {
                    unset($e['attach']);
                } else {
                    $e = array_merge($e, self::anchorPoint($t, $e['attach']['anchor'] ?? 'c'));
                }
                $p[$k] = $e;
            }
            $p = array_merge($p, self::lineBox($p['start'], $p['end']));
        }
        unset($p);
        return $parts;
    }

    /* ---------- Tables ---------- */

    /** Match the number of header / footer cells to the number of columns */
    public static function normalizeTable(array $t): array
    {
        $t['columns'] = array_values($t['columns'] ?? []);
        $n = count($t['columns']);
        foreach (['header', 'footer'] as $band) {
            $lines = [];
            foreach ($t[$band] ?? [] as $l) {
                $cells = [];
                for ($i = 0; $i < $n; $i++) {
                    $cells[] = $l['cells'][$i] ?? ['text' => ''];
                }
                $l['cells'] = $cells;
                $lines[] = $l;
            }
            $t[$band] = $lines;
        }
        return $t;
    }

    /**
     * Where a cell's graphic and text go (same as cellGraphicLayout in pdfjs-template).
     * `$r` is the cell ['x','y','w','h'], `$k` the units per mm. In fill mode the text covers the whole cell.
     *
     * @return array{graphic: array{x:float,y:float,w:float,h:float}, text: array{x:float,y:float,w:float,h:float}}
     */
    public static function cellGraphicLayout(array $g, array $r, float $k): array
    {
        $n = static fn ($v, float $d): float => is_numeric($v) ? (float) $v : $d;
        $inset = max(0.0, $n($g['inset'] ?? null, 0.5)) * $k;
        $inner = ['x' => $r['x'] + $inset, 'y' => $r['y'] + $inset, 'w' => max(0.0, $r['w'] - $inset * 2), 'h' => max(0.0, $r['h'] - $inset * 2)];
        if (($g['place'] ?? 'fill') !== 'box') {
            return ['graphic' => $inner, 'text' => $r];
        }
        $w = min($inner['w'], max(0.0, $n($g['w'] ?? null, 10)) * $k);
        $h = min($inner['h'], max(0.0, $n($g['h'] ?? null, 10)) * $k);
        $x = match ($g['align'] ?? 'center') {
            'left' => $inner['x'],
            'right' => $inner['x'] + $inner['w'] - $w,
            default => $inner['x'] + ($inner['w'] - $w) / 2,
        } + $n($g['dx'] ?? null, 0) * $k;
        $y = match ($g['vAlign'] ?? 'middle') {
            'top' => $inner['y'],
            'bottom' => $inner['y'] + $inner['h'] - $h,
            default => $inner['y'] + ($inner['h'] - $h) / 2,
        } + $n($g['dy'] ?? null, 0) * $k;
        $graphic = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h];
        $gap = $n($g['gap'] ?? null, 1) * $k;
        $right = $r['x'] + $r['w'];
        $bottom = $r['y'] + $r['h'];
        $text = $r;
        switch ($g['textPos'] ?? 'over') {
            case 'left':
                $text = ['x' => $r['x'], 'y' => $r['y'], 'w' => max(0.0, min($right, $x - $gap) - $r['x']), 'h' => $r['h']];
                break;
            case 'right':
                $tx = max($r['x'], $x + $w + $gap);
                $text = ['x' => $tx, 'y' => $r['y'], 'w' => max(0.0, $right - $tx), 'h' => $r['h']];
                break;
            case 'top':
                $text = ['x' => $r['x'], 'y' => $r['y'], 'w' => $r['w'], 'h' => max(0.0, min($bottom, $y - $gap) - $r['y'])];
                break;
            case 'bottom':
                $ty = max($r['y'], $y + $h + $gap);
                $text = ['x' => $r['x'], 'y' => $ty, 'w' => $r['w'], 'h' => max(0.0, $bottom - $ty)];
                break;
        }
        return ['graphic' => $graphic, 'text' => $text];
    }

    /**
     * List the cells to draw, taking spans into account (covered cells are omitted).
     *
     * @return list<array{line:int,field:int,lineSpan:int,fieldSpan:int,cell:array}>
     */
    public static function layoutBand(array $lines, int $fieldCount): array
    {
        $covered = [];
        $out = [];
        $n = count($lines);
        foreach (array_values($lines) as $li => $ln) {
            for ($fi = 0; $fi < $fieldCount; $fi++) {
                if (isset($covered["$li,$fi"])) {
                    continue;
                }
                $c = $ln['cells'][$fi] ?? ['text' => ''];
                $fieldSpan = max(1, min((int) ($c['colSpan'] ?? 1), $fieldCount - $fi));
                $lineSpan = max(1, min((int) ($c['rowSpan'] ?? 1), $n - $li));
                for ($a = 0; $a < $lineSpan; $a++) {
                    for ($b = 0; $b < $fieldSpan; $b++) {
                        if ($a || $b) {
                            $covered[($li + $a) . ',' . ($fi + $b)] = true;
                        }
                    }
                }
                $out[] = ['line' => $li, 'field' => $fi, 'lineSpan' => $lineSpan, 'fieldSpan' => $fieldSpan, 'cell' => $c];
            }
        }
        return $out;
    }

    /* ---------- Variables ---------- */

    /** @return list<string> */
    private static function keysIn(?string $text): array
    {
        if ($text === null || $text === '') {
            return [];
        }
        preg_match_all(Format::PLACEHOLDER, $text, $m);
        $out = [];
        foreach ($m[1] as $k) {
            $key = trim($k);
            if (in_array($key, self::RESERVED, true) || preg_match(Format::AGGREGATE, $key)) {
                continue;
            }
            $out[] = explode('.', $key)[0];
        }
        return $out;
    }

    /** @return list<?string> */
    private static function textsOf(array $p): array
    {
        return match ($p['type'] ?? '') {
            'label', 'title', 'shape' => [$p['text'] ?? ''],
            'address' => [$p['postal'] ?? '', $p['address'] ?? ''],
            'phone' => [$p['tel'] ?? '', $p['fax'] ?? ''],
            'recipient' => [$p['company'] ?? '', $p['department'] ?? '', $p['name'] ?? ''],
            'table' => array_merge(...array_map(
                static fn (array $l): array => array_map(static fn (array $c): string => (string) ($c['text'] ?? ''), $l['cells'] ?? []),
                array_merge($p['header'] ?? [], $p['footer'] ?? []),
            ) ?: [[]]),
            default => [],
        };
    }

    /** Detect variables from the parts, keeping existing definitions (type, label, value) */
    public static function detectVariables(array $d): array
    {
        $found = [];
        $add = static function (?string $name, string $type, ?array $fields = null) use (&$found): void {
            if ($name === null || $name === '') {
                return;
            }
            if (isset($found[$name])) {
                if ($type === 'array') {
                    $found[$name]['type'] = 'array';
                    $found[$name]['fields'] = array_values(array_unique(array_merge($found[$name]['fields'] ?? [], $fields ?? [])));
                }
                return;
            }
            $found[$name] = ['name' => $name, 'type' => $type] + ($fields !== null ? ['fields' => $fields] : []);
        };
        foreach ($d['sections'] ?? [] as $s) {
            foreach ($s['parts'] ?? [] as $p) {
                $type = $p['type'] ?? '';
                if ($type === 'datetime' && !empty($p['variable'])) {
                    $add($p['variable'], 'date');
                }
                if ($type === 'image' && !empty($p['variable'])) {
                    $add($p['variable'], 'image');
                }
                if ($type === 'table') {
                    $fields = [];
                    foreach ($p['columns'] ?? [] as $c) {
                        if (!empty($c['field'])) {
                            $fields[] = $c['field'];
                        }
                        foreach (self::keysIn($c['text'] ?? '') as $k) {
                            $fields[] = $k;
                        }
                    }
                    foreach ($p['footer'] ?? [] as $l) {
                        foreach ($l['cells'] ?? [] as $c) {
                            preg_match_all(Format::PLACEHOLDER, (string) ($c['text'] ?? ''), $m);
                            foreach ($m[1] as $k) {
                                if (preg_match(Format::AGGREGATE, trim($k), $agg) && !empty($agg[2])) {
                                    $fields[] = $agg[2];
                                }
                            }
                        }
                    }
                    $add($p['dataVar'] ?? '', 'array', array_values(array_unique($fields)));
                }
                foreach (self::textsOf($p) as $t) {
                    foreach (self::keysIn($t) as $k) {
                        $add($k, 'string');
                    }
                }
            }
        }
        $prev = [];
        foreach ($d['variables'] ?? [] as $v) {
            $prev[$v['name']] = $v;
        }
        $out = [];
        foreach ($found as $name => $v) {
            $old = $prev[$name] ?? null;
            if ($old) {
                $fixed = in_array($v['type'], ['array', 'image'], true);
                if (!$fixed && !in_array($old['type'] ?? '', ['array', 'image'], true)) {
                    $v['type'] = $old['type'] ?? $v['type'];
                }
                if (isset($old['label'])) {
                    $v['label'] = $old['label'];
                }
                if (array_key_exists('value', $old)) {
                    $v['value'] = $old['value'];
                }
            }
            $out[] = $v;
        }
        return $out;
    }

    /** Variables' values as a data array (unset variables are not included) */
    public static function valuesOf(array $d): array
    {
        $out = [];
        foreach ($d['variables'] ?? [] as $v) {
            if (array_key_exists('value', $v) && $v['value'] !== null) {
                $out[$v['name']] = $v['value'];
            }
        }
        return $out;
    }

    private static function sampleScalar(string $name, string $type): mixed
    {
        $n = mb_strtolower($name);
        return match (true) {
            $type === 'date' || (bool) preg_match('/date|日付|日$/u', $n) => '2026-11-28',
            $type === 'number' || (bool) preg_match('/total|amount|price|sum|合計|金額/u', $n) => 123456,
            (bool) preg_match('/postal|zip|郵便/u', $n) => '100-0001',
            (bool) preg_match('/fax/u', $n) => '03-1234-5679',
            (bool) preg_match('/tel|phone|電話/u', $n) => '03-1234-5678',
            (bool) preg_match('/address|住所/u', $n) => "東京都千代田区千代田1-1\nサンプルビル 3F",
            (bool) preg_match('/company|会社/u', $n) => '株式会社サンプル',
            (bool) preg_match('/dept|department|部署/u', $n) => '営業部',
            (bool) preg_match('/name|氏名|名前/u', $n) => '山田 太郎',
            (bool) preg_match('/title|タイトル/u', $n) => 'サンプル',
            (bool) preg_match('/note|memo|備考/u', $n) => 'お振込手数料はご負担ください。',
            default => 'サンプル',
        };
    }

    private static function sampleField(string $field, int $i): mixed
    {
        $f = mb_strtolower($field);
        return match (true) {
            (bool) preg_match('/qty|quantity|count|数量/u', $f) => ($i % 4) + 1,
            (bool) preg_match('/price|単価/u', $f) => [1200, 3500, 800, 15000, 2400][$i % 5],
            (bool) preg_match('/amount|金額|total|小計/u', $f) => [1200, 7000, 2400, 60000, 2400][$i % 5],
            (bool) preg_match('/date|日付/u', $f) => sprintf('2026-11-%02d', $i + 1),
            default => $field . ' ' . ($i + 1),
        };
    }

    /** Dummy data for previews (existing dummy values are kept) */
    public static function createDummyData(array $d, int $rows = 5): array
    {
        $out = is_array($d['dummy'] ?? null) ? $d['dummy'] : [];
        foreach ($d['variables'] ?? [] as $v) {
            if (array_key_exists($v['name'], $out) || ($v['type'] ?? '') === 'image') {
                continue;
            }
            if (($v['type'] ?? '') === 'array') {
                $list = [];
                for ($i = 0; $i < $rows; $i++) {
                    $row = [];
                    foreach ($v['fields'] ?? [] as $f) {
                        $row[$f] = self::sampleField($f, $i);
                    }
                    $list[] = $row;
                }
                $out[$v['name']] = $list;
            } else {
                $out[$v['name']] = self::sampleScalar($v['name'], $v['type'] ?? 'string');
            }
        }
        return $out;
    }
}
