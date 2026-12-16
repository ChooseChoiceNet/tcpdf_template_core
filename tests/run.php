<?php

declare(strict_types=1);

// Minimal test runner (no PHPUnit needed): php tests/run.php
require __DIR__ . '/../vendor/autoload.php';

use TcpdfTemplate\Design;
use TcpdfTemplate\Format;
use TcpdfTemplate\Template;

$failed = 0;
$count = 0;
function eq(mixed $actual, mixed $expected, string $label): void
{
    global $failed, $count;
    $count++;
    if ($actual !== $expected) {
        $failed++;
        fwrite(STDERR, "NG  $label\n    expected: " . var_export($expected, true) . "\n    actual:   " . var_export($actual, true) . "\n");
    }
}

/* ---------- Format ---------- */
$d = Format::toDate('2026-11-28');
eq(Format::formatDate($d, 'yyyy年M月d日（ddd）'), '2026年11月28日（土）', 'date + weekday');
eq(Format::formatDate($d, 'gge年M月d日'), '令和8年11月28日', 'Japanese era');
eq(Format::formatDate(Format::toDate('2019-04-30'), 'ggee'), '平成31', 'era boundary (Heisei)');
eq(Format::formatDate(Format::toDate('2019-05-01'), 'g e'), 'R 1', 'era boundary (Reiwa)');
eq(Format::formatDate(Format::toDate('2026/01/05 13:07:09'), 'tt h:mm:ss HH'), '午後 1:07:09 13', 'time');
eq(Format::formatDate($d, '"yyyy"yyyy'), 'yyyy2026', 'quoted literal');
eq(Format::formatValue(1234567.891, '#,##0.00'), '1,234,567.89', 'number #,##0.00');
eq(Format::formatValue(-1200, '¥#,##0'), '-¥1,200', 'negative currency');
eq(Format::formatValue(0.125, '0.0%'), '12.5%', 'percent');
eq(Format::formatValue('3,500', '#,##0円'), '3,500円', 'number from a string');
eq(Format::formatValue(12.0), '12', 'float without decimals');
eq(Format::formatValue(0.1 + 0.2), '0.3', 'float like JavaScript');
eq(Format::formatValue('abc', '#,##0'), 'abc', 'non-number with a number format');
$ctx = ['data' => ['a' => ['b' => 'x']], 'rows' => [['v' => 1], ['v' => '2'], ['v' => 'n/a']], 'page' => 2, 'pages' => 5];
eq(Format::fillText('{{a.b}} {{ _page }}/{{_pages}} {{sum:v}} {{avg:v|0.0}} {{count}} {{max:v}} {{missing}}', $ctx), 'x 2/5 3 1.5 3 2 ', 'placeholders and aggregates');
eq(Format::fillText('{{_no}}', ['data' => [], 'rowIndex' => 4]), '5', 'row number');

/* ---------- Design ---------- */
$sample = json_decode((string) file_get_contents(__DIR__ . '/fixtures/invoice.tcpdf'), true);
$design = Design::parse($sample);
$vars = array_column(Design::detectVariables($design), 'type', 'name');
eq($vars['items'] ?? null, 'array', 'table variable');
eq($vars['issueDate'] ?? null, 'date', 'date variable');
eq(isset($vars['_page']), false, 'reserved words are not variables');
$json = Design::toJson($design);
eq(Design::parse($json)['sections'] === $design['sections'], true, 'JSON round trip');
eq(str_contains($json, '"style": []'), false, 'empty objects are written as {}');
eq(Design::pageSizeMm(['size' => 'A4', 'orientation' => 'landscape']), ['width' => 297, 'height' => 210], 'landscape A4');
try {
    Design::parse('{"format":"other"}');
    eq(false, true, 'wrong format throws');
} catch (\TcpdfTemplate\TemplateFormatException) {
    eq(true, true, 'wrong format throws');
}
$legacy = Design::normalizeLine(['type' => 'line', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 4, 'direction' => 'vertical']);
eq([$legacy['start'], $legacy['end']], [['x' => 5.0, 'y' => 0.0], ['x' => 5.0, 'y' => 4.0]], 'legacy line');

// Cell graphics: fill mode keeps the old behaviour; box mode places the graphic and moves the text beside it
$cell = ['x' => 0.0, 'y' => 0.0, 'w' => 40.0, 'h' => 10.0];
$l = Design::cellGraphicLayout(['kind' => 'shape', 'inset' => 1], $cell, 1);
eq([$l['graphic'], $l['text']], [['x' => 1.0, 'y' => 1.0, 'w' => 38.0, 'h' => 8.0], $cell], 'cell graphic fill');
$l = Design::cellGraphicLayout(['kind' => 'shape', 'place' => 'box', 'w' => 6, 'h' => 6, 'align' => 'left', 'inset' => 1, 'textPos' => 'right', 'gap' => 1], $cell, 1);
eq([$l['graphic'], $l['text']], [['x' => 1.0, 'y' => 2.0, 'w' => 6.0, 'h' => 6.0], ['x' => 8.0, 'y' => 0.0, 'w' => 32.0, 'h' => 10.0]], 'cell graphic left, text right');
$l = Design::cellGraphicLayout(['kind' => 'shape', 'place' => 'box', 'w' => 6, 'h' => 20, 'align' => 'right', 'vAlign' => 'top', 'dx' => -2, 'inset' => 0, 'textPos' => 'left', 'gap' => 0], $cell, 1);
eq([$l['graphic'], $l['text']], [['x' => 32.0, 'y' => 0.0, 'w' => 6.0, 'h' => 10.0], ['x' => 0.0, 'y' => 0.0, 'w' => 32.0, 'h' => 10.0]], 'cell graphic right + offset, text left, height clamped');
$l = Design::cellGraphicLayout(['kind' => 'shape', 'place' => 'box', 'w' => 4, 'h' => 4, 'vAlign' => 'bottom', 'inset' => 0, 'textPos' => 'top', 'gap' => 1], $cell, 1);
eq($l['text'], ['x' => 0.0, 'y' => 0.0, 'w' => 40.0, 'h' => 5.0], 'cell graphic bottom, text top');

// Table borders: sides win over the table borders; on a shared edge the heavier line wins
use TcpdfTemplate\TableBorders;

$thin = ['width' => 0.5, 'style' => 'solid', 'color' => '#000000'];
$thick = ['width' => 1.5, 'style' => 'solid', 'color' => '#000000'];
$none = ['width' => 0.5, 'style' => 'none', 'color' => '#000000'];
eq(TableBorders::resolveEdge(null, null, 2, $thin), $thin, 'edge: default');
eq(TableBorders::resolveEdge(['side' => $none], null, 2, $thin), $none, 'edge: none on one side removes the default');
eq(TableBorders::resolveEdge(['side' => $none], ['side' => $thick], 2, $thin), $thick, 'edge: the heavier side wins');
eq(TableBorders::resolveEdge(['all' => $thick], null, 1, $thin), $thick, 'edge: older all-sides border vs the outer border');
$lines = [['size' => 7, 'cells' => [['text' => 'A', 'style' => ['borderBottom' => $thick]], ['text' => 'B', 'colSpan' => 2], ['text' => '']]]];
$e = TableBorders::bandEdges($lines, [10, 20, 30], [7], static fn (array $g): array => $g['cell']['style'] ?? [], false, null, true, $thin, $thin);
$bottoms = array_values(array_filter($e['segments'], static fn (array $g): bool => $g['y1'] === 7.0 && $g['y2'] === 7.0));
eq(array_map(static fn (array $g): array => [$g['x1'], $g['x2'], $g['line']['width']], $bottoms), [[0.0, 10.0, 1.5], [10.0, 60.0, 0.5]], 'band edges: bottom side + merged default');
eq(count(array_filter($e['segments'], static fn (array $g): bool => $g['x1'] === 30.0 && $g['x2'] === 30.0)), 0, 'band edges: no line inside a merged cell');
eq($e['after'][0]['side'], $thick, 'band edges: sides passed to the next unit');

/* ---------- Template ---------- */
$t = Template::load(__DIR__ . '/fixtures/invoice.tcpdf');
$t->setValue('company', '株式会社テスト')->setValues(['items' => [['name' => 'A', 'qty' => 1, 'price' => 2, 'amount' => 2]], 'issueDate' => new DateTimeImmutable('2026-12-02 09:00')]);
eq($t->getValue('issueDate'), '2026-12-02 09:00:00', 'dates are stored as strings');
try {
    $t->setValue('nope', 1);
    eq(false, true, 'unknown variable throws');
} catch (InvalidArgumentException) {
    eq(true, true, 'unknown variable throws');
}
$pdf = $t->toPdf(['useDummy' => true]);
eq(substr($pdf, 0, 8), '%PDF-1.7', 'PDF header');
$pdf13 = $t->toPdf(['pdfVersion' => '1.4']);
eq(substr($pdf13, 0, 8), '%PDF-1.4', 'PDF version');
eq(str_contains($t->toJson(), '株式会社テスト'), true, 'values are saved in the template');

// Many rows → page breaks with repeated headers
$many = array_map(static fn (int $i): array => ['name' => "品目$i", 'qty' => $i, 'price' => 10, 'amount' => 10 * $i], range(1, 80));
$pdf = $t->toPdf(['data' => ['items' => $many]]);
eq(preg_match_all('/\/Type\s*\/Page\b/', $pdf) >= 3, true, 'table breaks into pages');

// Limits for templates from unknown people
$over = static function (array $table, array $limits): string {
    $design = Design::parse(['format' => 'pdfjs-template', 'version' => 1, 'sections' => [['id' => 's', 'kind' => 'content', 'height' => 50, 'parts' => [
        ['id' => 't', 'type' => 'table', 'x' => 0, 'y' => 0, 'w' => 30, 'h' => 16, 'columns' => [['size' => 30]], 'rowSize' => 8] + $table,
    ]]]]);
    try {
        \TcpdfTemplate\Renderer::render($design, ['r' => array_fill(0, 20, ['a' => 1])], ['limits' => $limits]);
        return 'ok';
    } catch (\InvalidArgumentException $e) {
        return strtok($e->getMessage(), ' ');
    }
};
eq($over(['minRows' => 1000], []), 'ok', 'minRows within the limit');
eq($over(['minRows' => 50_000_000], []), 'minRows', 'minRows over the limit');
eq($over(['dataVar' => 'r'], []), 'ok', 'rows have no limit by default');
eq($over(['dataVar' => 'r'], ['rows' => 10]), 'rows', 'rows over the limit');

echo ($failed ? "FAILED $failed / $count" : "OK $count") . PHP_EOL;
exit($failed ? 1 : 0);
