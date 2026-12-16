<?php

declare(strict_types=1);

namespace TcpdfTemplate;

use DateTimeImmutable;

/**
 * Template + data → PDF with TCPDF (+ FPDI for background PDFs).
 * The layout rules are the same as @pdfjs-template/core render.ts:
 * coordinates are in pt with the origin at the top-left of the page; layout is decided first, then the parts are
 * drawn in stacking order.
 *
 * Options:
 * - fonts:        ['gothic' => path, 'gothicBold' => path, 'mincho' => path, 'minchoBold' => path,
 *                  'custom' => ['Family name' => ['regular' => path, 'bold' => path]]]
 * - fontCacheDir: where converted TCPDF fonts are kept (default: the system temp dir)
 * - embedFonts:   ['gothic' => false, ...] overrides the template's output.embedFonts
 * - subsetFonts:  bool (default true)
 * - pdfVersion:   '1.3'–'2.0' (default: the template's output.pdfVersion → 1.7)
 * - title:        PDF title (default: the template name)
 * - now:          DateTimeInterface used by date parts without a variable (default: now)
 * - background:   ['file' => path] or ['data' => bytes], optionally with 'page' and 'apply'; overrides page.background
 * - basePath:     folder used to resolve page.background.fileName when the template has no embedded PDF
 *                 (only set this for trusted templates; Template::load() sets it to the template's folder)
 * - limits:       what one PDF may use; null = no limit. Over a limit an InvalidArgumentException is thrown
 *                 ['minRows' => 1000, 'rows' => null, 'pngPixels' => 50000000]
 *                 (rows = rows of all tables together, pngPixels = pixels of all PNG images together)
 */
final class Renderer
{
    private Pdf $pdf;
    private Fonts $fonts;
    private array $design;
    private array $data;
    private DateTimeImmutable $now;
    private int $pageCount = 0;
    private float $pageW;
    private float $pageH;
    /** @var list<array{0:float,1:int,2:\Closure}> */
    private array $ops = [];
    /** @var array<string,?array{bytes:string,type:string,w:int,h:int}> */
    private array $images = [];
    /** @var array{minRows:?int,rows:?int,pngPixels:?int} */
    private array $limits = ['minRows' => 1000, 'rows' => null, 'pngPixels' => 50_000_000];
    private int $rowsUsed = 0;
    private int $pngPixelsUsed = 0;
    private float $bodyBottom;
    /** @var \Closure(int):float */
    private \Closure $bodyTop;

    private static function mm(float $v): float
    {
        return $v * Design::MM_TO_PT;
    }

    /** Render and return the PDF bytes */
    public static function render(array $design, array $data = [], array $options = []): string
    {
        return self::renderToTcpdf($design, $data, $options)->Output('', 'S');
    }

    /** Render and return the TCPDF / FPDI object (you can keep drawing on it) */
    public static function renderToTcpdf(array $design, array $data = [], array $options = []): Pdf
    {
        $r = new self();
        return $r->run($design, $data, $options);
    }

    private function run(array $design, array $data, array $options): Pdf
    {
        foreach ($design['sections'] as &$s) {
            $s['parts'] = Design::syncLines(array_map(
                static fn (array $p): array => ($p['type'] ?? '') === 'line' ? Design::normalizeLine($p) : $p,
                $s['parts'] ?? [],
            ));
        }
        unset($s);
        $this->design = $design;
        $this->data = $data;
        $this->limits = array_merge($this->limits, $options['limits'] ?? []);
        $now = $options['now'] ?? null;
        $this->now = $now instanceof \DateTimeInterface ? DateTimeImmutable::createFromInterface($now) : new DateTimeImmutable();

        $version = (string) ($options['pdfVersion'] ?? $design['output']['pdfVersion'] ?? '1.7');
        if (!in_array($version, Design::PDF_VERSIONS, true)) {
            $version = '1.7';
        }
        $this->pdf = new Pdf($version);
        $this->pdf->SetTitle((string) ($options['title'] ?? $design['name'] ?? ''));
        $this->pdf->SetCreator('tcpdf-template');
        $this->pdf->setFontSubsetting($options['subsetFonts'] ?? true);
        $embed = array_merge($design['output']['embedFonts'] ?? [], $options['embedFonts'] ?? []);
        $this->fonts = new Fonts($this->pdf, $options['fonts'] ?? [], $embed, $options['fontCacheDir'] ?? null);

        ['width' => $width, 'height' => $height] = Design::pageSizeMm($design['page']);
        $this->pageW = self::mm($width);
        $this->pageH = self::mm($height);
        $m = $design['page']['margin'];
        $header = null;
        $footer = null;
        $contents = [];
        foreach ($design['sections'] as $s) {
            match ($s['kind'] ?? 'content') {
                'header' => $header ??= $s,
                'footer' => $footer ??= $s,
                default => $contents[] = $s,
            };
        }
        $headerOn = $design['page']['headerOn'] ?? 'all';
        $footerOn = $design['page']['footerOn'] ?? 'all';
        $headerShown = static fn (int $i): bool => $header !== null
            && ($headerOn === 'all' || ($headerOn === 'first' && $i === 0) || ($headerOn === 'notFirst' && $i > 0));
        $this->bodyTop = static fn (int $i): float => self::mm($m['top'] + ($headerShown($i) ? $header['height'] : 0));
        $this->bodyBottom = self::mm($height - $m['bottom'] - ($footer !== null && $footerOn !== 'none' ? $footer['height'] : 0));
        $this->newPage();

        // 1. Layout (decides page breaks and push-downs)
        $Z = 100000;
        $cursor = ['pageIndex' => 0, 'y' => ($this->bodyTop)(0)];
        foreach ($contents as $i => $s) {
            $cursor = $this->flowContent($s, ($i + 1) * $Z, $cursor);
        }
        $n = $this->pageCount;
        for ($i = 0; $i < $n; $i++) {
            if ($header !== null && $headerShown($i)) {
                $this->placeFixedSection($header, 0, $i, self::mm($m['top']));
            }
            $showFooter = $footerOn === 'all' || ($footerOn === 'last' && $i === $n - 1) || ($footerOn === 'notLast' && $i < $n - 1);
            if ($footer !== null && $showFooter) {
                $this->placeFixedSection($footer, (count($contents) + 1) * $Z, $i, self::mm($height - $m['bottom'] - $footer['height']));
            }
        }
        $this->placeBackground($options);

        // 2. Create the pages and draw in stacking order
        $orientation = $this->pageW > $this->pageH ? 'L' : 'P';
        for ($i = 0; $i < $n; $i++) {
            $this->pdf->AddPage($orientation, [$this->pageW, $this->pageH]);
        }
        usort($this->ops, static fn (array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        foreach ($this->ops as [, , $run]) {
            $run();
        }
        $this->pdf->lastPage();
        return $this->pdf;
    }

    private function checkLimit(string $key, int $value): void
    {
        $max = $this->limits[$key];
        if ($max !== null && $value > $max) {
            throw new \InvalidArgumentException("$key is over the limit ($value > $max)");
        }
    }

    private function newPage(): int
    {
        return $this->pageCount++;
    }

    private function queue(float $z, int $pageIndex, \Closure $run): void
    {
        $pdf = $this->pdf;
        $this->ops[] = [$z, count($this->ops), static function () use ($pdf, $pageIndex, $run): void {
            $pdf->setPage($pageIndex + 1);
            $run($pdf);
        }];
    }

    private function fillCtx(int $pageIndex, array $extra = []): array
    {
        return ['data' => $this->data, 'now' => $this->now, 'page' => $pageIndex + 1, 'pages' => $this->pageCount] + $extra;
    }

    /* ---------- Background (FPDI) ---------- */

    private function placeBackground(array $options): void
    {
        $bg = is_array($this->design['page']['background'] ?? null) ? $this->design['page']['background'] : [];
        $opt = is_array($options['background'] ?? null) ? $options['background'] : [];
        $bytes = null;
        if (isset($opt['data'])) {
            $bytes = (string) $opt['data'];
        } elseif (isset($opt['file'])) {
            $bytes = @file_get_contents((string) $opt['file']) ?: null;
        } elseif (!empty($bg['src']) && preg_match('/^data:application\/pdf;base64,(.*)$/is', trim((string) $bg['src']), $mm)) {
            $bytes = base64_decode($mm[1], true) ?: null;
        } elseif (!empty($bg['fileName']) && isset($options['basePath'])) {
            // Only a file directly in basePath (no folders, so a template cannot point elsewhere)
            $path = rtrim((string) $options['basePath'], '/\\') . DIRECTORY_SEPARATOR . basename(str_replace('\\', '/', (string) $bg['fileName']));
            $bytes = is_file($path) ? (file_get_contents($path) ?: null) : null;
        }
        if ($bytes === null || !str_starts_with(ltrim($bytes), '%PDF')) {
            return;
        }
        $first = max(1, (int) ($opt['page'] ?? $bg['page'] ?? 1));
        $apply = (string) ($opt['apply'] ?? $bg['apply'] ?? 'all');
        $total = null;
        $key = md5($bytes);
        for ($i = 0; $i < $this->pageCount; $i++) {
            if ($apply === 'first' && $i > 0) {
                break;
            }
            $this->queue(-1, $i, function (Pdf $pdf) use ($bytes, $key, $first, $apply, $i, &$total): void {
                $total ??= $pdf->countPages($bytes);
                $no = min($total, $apply === 'sequence' ? $first + $i : $first);
                $pdf->placeBackground($key, $bytes, $no, $this->pageW, $this->pageH);
            });
        }
    }

    /* ---------- Text ---------- */

    /** @return list<string> */
    private function wrap(string $text, float $size, float $maxW): array
    {
        $out = [];
        foreach (preg_split('/\r?\n/', $text) as $para) {
            if ($maxW <= 0 || $this->pdf->GetStringWidth($para, '', '', $size) <= $maxW) {
                $out[] = $para;
                continue;
            }
            $cur = '';
            foreach (mb_str_split($para) as $ch) {
                $next = $cur . $ch;
                if ($cur !== '' && $this->pdf->GetStringWidth($next, '', '', $size) > $maxW) {
                    // Line-start kinsoku: keep punctuation and closing brackets on the previous line
                    if (preg_match('/[、。，．,.）」』】〕!?！？ー]/u', $ch)) {
                        $out[] = $next;
                        $cur = '';
                        continue;
                    }
                    $out[] = $cur;
                    $cur = $ch;
                } else {
                    $cur = $next;
                }
            }
            $out[] = $cur;
        }
        return $out;
    }

    /** @param array{0:float,1:float} $padDefault mm */
    private function drawTextBox(Pdf $pdf, string $text, array $r, array $s, array $padDefault): void
    {
        if ($text === '') {
            return;
        }
        $f = $s['font'] ?? [];
        $size = (float) ($f['size'] ?? 10);
        ['name' => $fontName, 'fake' => $fake] = $this->fonts->get($f);
        $pdf->SetFont($fontName, '', $size);
        $padX = isset($s['padding']) ? self::mm((float) $s['padding']) : self::mm($padDefault[0]);
        $padY = isset($s['padding']) ? self::mm((float) $s['padding']) : self::mm($padDefault[1]);
        $lines = $this->wrap($text, $size, $r['w'] - $padX * 2);
        $lh = $size * 1.25;
        $total = count($lines) * $lh;
        $v = $s['vAlign'] ?? 'top';
        $top = match ($v) {
            'bottom' => $r['y'] + $r['h'] - $padY - $total,
            'middle' => $r['y'] + ($r['h'] - $total) / 2,
            default => $r['y'] + $padY,
        };
        $rgb = Pdf::rgb($f['color'] ?? null);
        $a = $s['align'] ?? 'left';
        foreach ($lines as $ln) {
            $w = $ln === '' ? 0 : $pdf->GetStringWidth($ln, '', '', $size);
            $x = match ($a) {
                'right' => $r['x'] + $r['w'] - $padX - $w,
                'center' => $r['x'] + ($r['w'] - $w) / 2,
                default => $r['x'] + $padX,
            };
            $baseline = $top + ($lh - $size) / 2 + $size * 0.86;
            if ($ln !== '') {
                $pdf->textAt($ln, $x, $baseline, $size, $rgb, !empty($f['italic']), $fake);
            }
            $th = max(0.4, $size / 18);
            $deco = ['width' => $th, 'style' => 'solid', 'color' => $f['color'] ?? '#000000'];
            if (!empty($f['underline']) && $w) {
                $pdf->segment($x, $baseline + $size * 0.12, $x + $w, $baseline + $size * 0.12, $deco);
            }
            if (!empty($f['strike']) && $w) {
                $pdf->segment($x, $baseline - $size * 0.3, $x + $w, $baseline - $size * 0.3, $deco);
            }
            $top += $lh;
        }
    }

    /* ---------- Parts ---------- */

    private function partText(array $p, array $ctx): string
    {
        $f = static fn (?string $t): string => Format::fillText($t, $ctx);
        switch ($p['type']) {
            case 'label':
            case 'title':
                return $f($p['text'] ?? '');
            case 'datetime':
                $raw = !empty($p['variable']) ? Format::getPath($ctx['data'], $p['variable']) : $ctx['now'];
                $d = Format::toDate($raw);
                return ($p['prefix'] ?? '') . ($d ? Format::formatDate($d, ($p['format'] ?? '') ?: 'yyyy/MM/dd') : Format::formatValue($raw));
            case 'address':
                $postal = $f($p['postal'] ?? '');
                $addr = $f($p['address'] ?? '');
                return implode("\n", array_filter([$postal !== '' ? (!empty($p['postalMark']) ? '〒' : '') . $postal : '', $addr], 'strlen'));
            case 'phone':
                $items = [];
                foreach ([[$p['telLabel'] ?? '', $f($p['tel'] ?? '')], [$p['faxLabel'] ?? '', $f($p['fax'] ?? '')]] as [$l, $v]) {
                    if ($v !== '') {
                        $items[] = $l !== '' ? "$l: $v" : $v;
                    }
                }
                return implode(($p['layout'] ?? 'inline') === 'stack' ? "\n" : '　', $items);
            case 'recipient':
                $name = $f($p['name'] ?? '');
                $hon = $p['honorific'] ?? '';
                return implode("\n", array_filter(
                    [$f($p['company'] ?? ''), $f($p['department'] ?? ''), $name !== '' ? $name . ($hon !== '' ? ' ' . $hon : '') : ''],
                    'strlen',
                ));
        }
        return '';
    }

    /* ---------- Images and shapes ---------- */

    /** Use the variable's value (a data URL) when present, otherwise the fixed image */
    private static function pickImage(mixed $variableValue, ?string $src): string
    {
        return is_string($variableValue) && str_starts_with($variableValue, 'data:') ? $variableValue : ($src ?? '');
    }

    /** Decode a PNG / JPEG data URL (cached; broken images are null) */
    private function image(string $src): ?array
    {
        if ($src === '') {
            return null;
        }
        if (array_key_exists($src, $this->images)) {
            return $this->images[$src];
        }
        $img = null;
        if (preg_match('/^data:image\/(png|jpe?g);base64,(.*)$/is', trim($src), $m)) {
            $bytes = base64_decode($m[2], true);
            $info = $bytes !== false ? @getimagesizefromstring($bytes) : false;
            if ($info) {
                // Checked before decoding: a small file can expand to a huge image
                if ($info[2] === IMAGETYPE_PNG) {
                    $this->checkLimit('pngPixels', $this->pngPixelsUsed += $info[0] * $info[1]);
                }
                $img = ['bytes' => $bytes, 'type' => strtolower($m[1]) === 'png' ? 'PNG' : 'JPG', 'w' => $info[0], 'h' => $info[1]];
            }
        }
        return $this->images[$src] = $img;
    }

    private function drawImageIn(Pdf $pdf, string $src, array $r, ?string $fit, array $s): void
    {
        $img = $this->image($src);
        if (!$img || $img['w'] <= 0 || $img['h'] <= 0) {
            return;
        }
        ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h] = $r;
        if ($fit !== 'stretch') {
            $k = min($r['w'] / $img['w'], $r['h'] / $img['h']);
            $w = $img['w'] * $k;
            $h = $img['h'] * $k;
            $x = match ($s['align'] ?? 'center') {
                'left' => $r['x'],
                'right' => $r['x'] + $r['w'] - $w,
                default => $r['x'] + ($r['w'] - $w) / 2,
            };
            $y = match ($s['vAlign'] ?? 'middle') {
                'top' => $r['y'],
                'bottom' => $r['y'] + $r['h'] - $h,
                default => $r['y'] + ($r['h'] - $h) / 2,
            };
        }
        if ($w <= 0 || $h <= 0) {
            return;
        }
        try {
            $pdf->Image('@' . $img['bytes'], $x, $y, $w, $h, $img['type'], '', '', false, 300, '', false, false, 0, false, false, false);
        } catch (\Throwable) {
            // Broken images are not drawn
        }
    }

    private function drawShapeIn(Pdf $pdf, string $kind, array $r, ?string $fill, ?array $ln, ?float $radiusMm): void
    {
        $pdf->tplPath(Shapes::path($kind, $r['w'], $r['h'], $radiusMm !== null ? self::mm($radiusMm) : 0), $r['x'], $r['y'], $fill ?: null, $ln);
    }

    private function drawShapePart(Pdf $pdf, array $p, array $r, array $s, array $fctx): void
    {
        $this->drawShapeIn($pdf, (string) ($p['shape'] ?? 'rect'), $r, $p['fill'] ?? null, $p['stroke'] ?? null, isset($p['radius']) ? (float) $p['radius'] : null);
        $tb = Shapes::textBox((string) ($p['shape'] ?? 'rect'), $r['w'], $r['h']);
        $box = ['x' => $r['x'] + $tb['x'], 'y' => $r['y'] + $tb['y'], 'w' => $tb['w'], 'h' => $tb['h']];
        $this->drawTextBox($pdf, Format::fillText($p['text'] ?? '', $fctx), $box, array_merge(['align' => 'center', 'vAlign' => 'middle'], $s), [1, 0.5]);
    }

    /** Line (X / Y = page position of the top-left of the line's bounding box) */
    private function drawLinePart(Pdf $pdf, array $p, float $X, float $Y): void
    {
        $ln = $p['line'] ?? null;
        if (!Pdf::visible($ln)) {
            return;
        }
        $a = ['x' => $X + self::mm($p['start']['x'] - $p['x']), 'y' => $Y + self::mm($p['start']['y'] - $p['y'])];
        $b = ['x' => $X + self::mm($p['end']['x'] - $p['x']), 'y' => $Y + self::mm($p['end']['y'] - $p['y'])];
        $w = (float) $ln['width'];
        $ha = Shapes::arrowHead($p['start']['arrow'] ?? null, $a, $b, $w);
        $hb = Shapes::arrowHead($p['end']['arrow'] ?? null, $b, $a, $w);
        $len = hypot($b['x'] - $a['x'], $b['y'] - $a['y']);
        if ($len > 0) {
            $ux = ($b['x'] - $a['x']) / $len;
            $uy = ($b['y'] - $a['y']) / $len;
            $ca = $ha['cut'] ?? 0;
            $cb = $hb['cut'] ?? 0;
            if ($ca + $cb < $len) {
                $pdf->segment($a['x'] + $ux * $ca, $a['y'] + $uy * $ca, $b['x'] - $ux * $cb, $b['y'] - $uy * $cb, $ln);
            }
        }
        foreach ([$ha, $hb] as $h) {
            if ($h) {
                $solid = ['style' => 'solid'] + $ln;
                $pdf->tplPath($h['d'], 0, 0, $h['filled'] ? ($ln['color'] ?? '#000000') : null, $h['filled'] ? null : $solid);
            }
        }
    }

    private function drawSimplePart(Pdf $pdf, array $p, float $X, float $Y, array $fctx): void
    {
        $r = ['x' => $X, 'y' => $Y, 'w' => self::mm((float) $p['w']), 'h' => self::mm((float) $p['h'])];
        $s = Design::mergeStyle($this->design['defaults'], $p['style'] ?? []);
        if ($p['type'] === 'line') {
            $this->drawLinePart($pdf, $p, $X, $Y);
            return;
        }
        $pdf->fillRect($r['x'], $r['y'], $r['w'], $r['h'], $s['bg'] ?? null);
        if ($p['type'] === 'image') {
            $v = !empty($p['variable']) ? Format::getPath($this->data, $p['variable']) : null;
            $this->drawImageIn($pdf, self::pickImage($v, $p['src'] ?? ''), $r, $p['fit'] ?? 'contain', $s);
        } elseif ($p['type'] === 'shape') {
            $this->drawShapePart($pdf, $p, $r, $s, $fctx);
        } else {
            $this->drawTextBox($pdf, $this->partText($p, $fctx), $r, $s, [0.5, 0.3]);
        }
        $pdf->rectBorder($r['x'], $r['y'], $r['w'], $r['h'], $s['border'] ?? null);
    }

    private function placeSimplePart(float $z, int $pageIndex, array $p, float $X, float $Y): void
    {
        $this->queue($z, $pageIndex, fn (Pdf $pdf) => $this->drawSimplePart($pdf, $p, $X, $Y, $this->fillCtx($pageIndex)));
    }

    /* ---------- Tables ---------- */

    private function tableRows(array $t): array
    {
        $v = Format::getPath($this->data, (string) ($t['dataVar'] ?? ''));
        return is_array($v) ? array_values($v) : [];
    }

    private static function bodyLine(array $t): array
    {
        $cells = [];
        foreach ($t['columns'] as $c) {
            $text = ($c['text'] ?? '') !== '' ? $c['text']
                : (!empty($c['field']) && ($c['graphic']['kind'] ?? '') !== 'image'
                    ? '{{' . $c['field'] . (!empty($c['format']) ? '|' . $c['format'] : '') . '}}'
                    : '');
            $cells[] = ['text' => $text, 'style' => $c['style'] ?? null, 'graphic' => $c['graphic'] ?? null];
        }
        return ['size' => $t['rowSize'], 'cells' => $cells];
    }

    private function styleFor(array $t, array $u, array $cell, int $fieldIndex): array
    {
        $kind = $u['kind'];
        $band = $kind === 'header' ? ($t['headerStyle'] ?? []) : ($kind === 'footer' ? ($t['footerStyle'] ?? []) : ($t['bodyStyle'] ?? []));
        $stripe = $kind === 'body' && !empty($t['stripe']) && ($u['rowIndex'] ?? 0) % 2 === 1 ? ['bg' => $t['stripe']] : null;
        $col = $kind === 'body' ? ($t['columns'][$fieldIndex]['style'] ?? null) : null;
        return Design::mergeStyle($this->design['defaults'], $t['style'] ?? [], $band, $stripe, $col, $kind === 'body' ? null : ($cell['style'] ?? null));
    }

    /** Image of a cell (variables are looked up in the row first, then globally) */
    private function cellImage(array $u, array $rows, array $cell): string
    {
        $g = $cell['graphic'] ?? null;
        if (!$g || ($g['kind'] ?? '') !== 'image') {
            return '';
        }
        if ($u['kind'] === 'body' && !isset($u['row']) && !empty($g['variable'])) {
            return '';
        }
        $v = !empty($g['variable'])
            ? Format::resolveKey($g['variable'], ['data' => $this->data, 'row' => $u['row'] ?? null, 'rowIndex' => $u['rowIndex'] ?? null, 'rows' => $rows])
            : null;
        return self::pickImage($v, $g['src'] ?? '');
    }

    private static function unitSize(array $u): float
    {
        return self::mm(array_sum(array_map(static fn (array $l): float => (float) $l['size'], $u['lines'])));
    }

    /** Borders of a unit (see bandEdges). `$edge` = {before, last} */
    private function unitEdges(array $t, array $u, \stdClass $edge): array
    {
        return TableBorders::bandEdges(
            $u['lines'],
            array_map(static fn (array $c): float => self::mm((float) $c['size']), $t['columns']),
            array_map(static fn (array $l): float => self::mm((float) $l['size']), $u['lines']),
            fn (array $g): array => $this->styleFor($t, $u, $g['cell'], $g['field']),
            ($t['direction'] ?? 'horizontal') === 'vertical',
            $edge->before,
            $edge->last,
            $t['innerBorder'] ?? null,
            $t['outerBorder'] ?? null,
        );
    }

    /**
     * Queue one unit (header / one data row / footer). Vertical tables are transposed.
     * Returns ['edge' => {before, last} (set last when it ends the page), 'after' => sides for the next unit].
     */
    private function placeUnit(float $z, int $pageIndex, array $t, array $u, float $X, float $Y, array $rows, ?array $before): array
    {
        $edge = (object) ['before' => $before, 'last' => false];
        $this->queue($z, $pageIndex, function (Pdf $pdf) use ($pageIndex, $t, $u, $X, $Y, $rows, $edge): void {
            $transpose = ($t['direction'] ?? 'horizontal') === 'vertical';
            $fieldSizes = array_map(static fn (array $c): float => self::mm((float) $c['size']), $t['columns']);
            $lineSizes = array_map(static fn (array $l): float => self::mm((float) $l['size']), $u['lines']);
            $pos = static function (array $sizes): array {
                $out = [];
                $acc = 0.0;
                foreach ($sizes as $s) {
                    $out[] = $acc;
                    $acc += $s;
                }
                return $out;
            };
            $fieldPos = $pos($fieldSizes);
            $linePos = $pos($lineSizes);
            $sum = static fn (array $arr, int $from, int $n): float => array_sum(array_slice($arr, $from, $n));
            $fctx = $this->fillCtx($pageIndex, ['row' => $u['row'] ?? null, 'rowIndex' => $u['rowIndex'] ?? null, 'rows' => $rows]);
            foreach (Design::layoutBand($u['lines'], count($t['columns'])) as $g) {
                $along = $sum($fieldSizes, $g['field'], $g['fieldSpan']);
                $across = $sum($lineSizes, $g['line'], $g['lineSpan']);
                $r = $transpose
                    ? ['x' => $X + $linePos[$g['line']], 'y' => $Y + $fieldPos[$g['field']], 'w' => $across, 'h' => $along]
                    : ['x' => $X + $fieldPos[$g['field']], 'y' => $Y + $linePos[$g['line']], 'w' => $along, 'h' => $across];
                $s = $this->styleFor($t, $u, $g['cell'], $g['field']);
                $pdf->fillRect($r['x'], $r['y'], $r['w'], $r['h'], $s['bg'] ?? null);
                $gr = $g['cell']['graphic'] ?? null;
                $empty = $u['kind'] === 'body' && !isset($u['row']);
                $tr = $r;
                if ($gr) {
                    $lay = Design::cellGraphicLayout($gr, $r, self::mm(1));
                    $ir = $lay['graphic'];
                    $tr = $lay['text'];
                    // A placed box aligns the image inside it by the box's own position; fill mode follows the cell's alignment
                    $imgAlign = ($gr['place'] ?? 'fill') === 'box'
                        ? ['align' => $gr['align'] ?? 'center', 'vAlign' => $gr['vAlign'] ?? 'middle']
                        : array_merge(['align' => 'center', 'vAlign' => 'middle'], $s);
                    if (($gr['kind'] ?? '') === 'image') {
                        $this->drawImageIn($pdf, $this->cellImage($u, $rows, $g['cell']), $ir, $gr['fit'] ?? 'contain', $imgAlign);
                    } elseif (!empty($gr['shape']) && !$empty) {
                        $this->drawShapeIn($pdf, $gr['shape'], $ir, $gr['fill'] ?? null, $gr['stroke'] ?? null, isset($gr['radius']) ? (float) $gr['radius'] : null);
                    }
                }
                $text = $empty ? '' : Format::fillText($g['cell']['text'] ?? '', $fctx);
                if ($tr['w'] > 0 && $tr['h'] > 0) {
                    $this->drawTextBox($pdf, $text, $tr, array_merge(['vAlign' => 'middle'], $s), [1, 0.4]);
                }
            }
            foreach ($this->unitEdges($t, $u, $edge)['segments'] as $e) {
                $pdf->segment($X + $e['x1'], $Y + $e['y1'], $X + $e['x2'], $Y + $e['y2'], $e['line']);
            }
        });
        return ['edge' => $edge, 'after' => $this->unitEdges($t, $u, $edge)['after']];
    }

    /** Lay out a table; returns the page it ends on and its bottom (pt). paginate = break pages inside content */
    private function placeTable(float $z, int $pageIndex, array $t, float $X, float $Y, bool $paginate): array
    {
        $rows = $this->tableRows($t);
        $minRows = (int) ($t['minRows'] ?? 0);
        $this->checkLimit('minRows', $minRows);
        $count = max(count($rows), $minRows);
        $this->checkLimit('rows', $this->rowsUsed += $count);
        $body = [];
        $line = self::bodyLine($t);
        for ($i = 0; $i < $count; $i++) {
            $body[] = ['kind' => 'body', 'lines' => [$line], 'row' => $rows[$i] ?? null, 'rowIndex' => $i];
        }
        $header = !empty($t['header']) ? ['kind' => 'header', 'lines' => $t['header']] : null;
        $footer = !empty($t['footer']) ? ['kind' => 'footer', 'lines' => $t['footer']] : null;
        $fieldTotal = self::mm(array_sum(array_map(static fn (array $c): float => (float) $c['size'], $t['columns'])));
        // Borders: each unit draws the edges up to the next one; the last unit on a page also draws its closing edge
        $prev = null;
        $place = function (int $pi, array $u, float $x, float $y) use (&$prev, $z, $t, $rows): void {
            $prev = $this->placeUnit($z, $pi, $t, $u, $x, $y, $rows, $prev ? $prev['after'] : null);
        };
        $finish = function () use (&$prev): void {
            if ($prev) {
                $prev['edge']->last = true;
            }
            $prev = null;
        };

        if (($t['direction'] ?? 'horizontal') === 'vertical') {
            // Headings on the left, data columns to the right (no page breaks)
            $x = $X;
            $right = $this->pageW - self::mm((float) $this->design['page']['margin']['right']) + 0.01;
            $footW = $footer ? self::unitSize($footer) : 0;
            foreach (array_merge([$header], $body, [$footer]) as $u) {
                if (!$u) {
                    continue;
                }
                if ($u['kind'] === 'body' && $x + self::unitSize($u) + $footW > $right) {
                    continue;
                }
                $place($pageIndex, $u, $x, $Y);
                $x += self::unitSize($u);
            }
            $finish();
            return ['pageIndex' => $pageIndex, 'bottom' => $Y + $fieldTotal];
        }

        $y = $Y;
        $units = array_values(array_filter(array_merge([$header], $body, [$footer])));
        foreach ($units as $i => $u) {
            $h = self::unitSize($u);
            // Avoid a page break right after the header: check it together with the first data row
            $need = $u['kind'] === 'header' && isset($units[$i + 1]) ? $h + self::unitSize($units[$i + 1]) : $h;
            if ($paginate && $y + $need > $this->bodyBottom + 0.01 && $y > ($this->bodyTop)($pageIndex) + 0.01) {
                $finish();
                if ($pageIndex === $this->pageCount - 1) {
                    $this->newPage();
                }
                $pageIndex++;
                $y = ($this->bodyTop)($pageIndex);
                if (!empty($t['repeatHeader']) && $header && $u['kind'] !== 'header') {
                    $place($pageIndex, $header, $X, $y);
                    $y += self::unitSize($header);
                }
            }
            $place($pageIndex, $u, $X, $y);
            $y += $h;
        }
        $finish();
        return ['pageIndex' => $pageIndex, 'bottom' => $y];
    }

    /* ---------- Sections ---------- */

    /** Layout is decided top to bottom (stacking order is the order of the parts array = z) @return list<array{0:array,1:int}> */
    private static function byPosition(array $parts): array
    {
        $list = [];
        foreach (array_values($parts) as $z => $p) {
            $list[] = [$p, $z];
        }
        usort($list, static fn (array $a, array $b): int => ($a[0]['y'] <=> $b[0]['y']) ?: ($a[0]['x'] <=> $b[0]['x']) ?: ($a[1] <=> $b[1]));
        return $list;
    }

    /** Header / footer (fixed position, no page breaks) */
    private function placeFixedSection(array $s, int $zBase, int $pageIndex, float $top): void
    {
        $left = self::mm((float) $this->design['page']['margin']['left']);
        foreach (self::byPosition($s['parts'] ?? []) as [$p, $z]) {
            $X = $left + self::mm((float) $p['x']);
            $Y = $top + self::mm((float) $p['y']);
            if ($p['type'] === 'table') {
                $this->placeTable($zBase + $z, $pageIndex, $p, $X, $Y, false);
            } else {
                $this->placeSimplePart($zBase + $z, $pageIndex, $p, $X, $Y);
            }
        }
    }

    /**
     * Flow a content section: parts below a table are pushed down by as much as the table grows;
     * a new page is started when they do not fit.
     */
    private function flowContent(array $s, int $zBase, array $cursor): array
    {
        $left = self::mm((float) $this->design['page']['margin']['left']);
        if (!empty($s['pageBreakBefore']) && $cursor['y'] > ($this->bodyTop)($cursor['pageIndex']) + 0.01) {
            if ($cursor['pageIndex'] === $this->pageCount - 1) {
                $this->newPage();
            }
            $cursor = ['pageIndex' => $cursor['pageIndex'] + 1, 'y' => ($this->bodyTop)($cursor['pageIndex'] + 1)];
        }
        $anchors = [['from' => -INF, 'pageIndex' => $cursor['pageIndex'], 'base' => $cursor['y']]];
        foreach (self::byPosition($s['parts'] ?? []) as [$p, $z]) {
            $a = null;
            foreach ($anchors as $x) {
                if ($x['from'] <= $p['y'] + 1e-6) {
                    $a = $x;
                }
            }
            $Y = $a['base'] + self::mm((float) $p['y']);
            if ($p['type'] !== 'table' && $Y + self::mm((float) $p['h']) > $this->bodyBottom + 0.01 && $Y > ($this->bodyTop)($a['pageIndex']) + 0.01) {
                // A part that does not fit goes to the next page, and the following parts shift with it
                if ($a['pageIndex'] === $this->pageCount - 1) {
                    $this->newPage();
                }
                $a = ['from' => (float) $p['y'], 'pageIndex' => $a['pageIndex'] + 1, 'base' => ($this->bodyTop)($a['pageIndex'] + 1) - self::mm((float) $p['y'])];
                $anchors[] = $a;
                $Y = $a['base'] + self::mm((float) $p['y']);
            }
            $X = $left + self::mm((float) $p['x']);
            if ($p['type'] === 'table') {
                $res = $this->placeTable($zBase + $z, $a['pageIndex'], $p, $X, $Y, true);
                $anchors[] = ['from' => $p['y'] + $p['h'], 'pageIndex' => $res['pageIndex'], 'base' => $res['bottom'] - self::mm($p['y'] + $p['h'])];
            } else {
                $this->placeSimplePart($zBase + $z, $a['pageIndex'], $p, $X, $Y);
            }
        }
        $last = $anchors[0];
        foreach ($anchors as $x) {
            if ($x['pageIndex'] > $last['pageIndex'] || ($x['pageIndex'] === $last['pageIndex'] && $x['base'] > $last['base'])) {
                $last = $x;
            }
        }
        return ['pageIndex' => $last['pageIndex'], 'y' => min($last['base'] + self::mm((float) $s['height']), $this->bodyBottom)];
    }

    /** Font families used by a template (gothic / mincho / system font names) @return list<string> */
    public static function usedFontFamilies(array $design): array
    {
        $out = [Fonts::familyKey($design['defaults']['font'] ?? []) => true];
        $visit = static function (mixed $o) use (&$visit, &$out): void {
            if (!is_array($o)) {
                return;
            }
            if (isset($o['font']['family']) && is_string($o['font']['family']) && $o['font']['family'] !== '') {
                $out[$o['font']['family']] = true;
            }
            foreach ($o as $v) {
                $visit($v);
            }
        };
        foreach ($design['sections'] ?? [] as $s) {
            $visit($s['parts'] ?? []);
        }
        return array_keys($out);
    }
}
