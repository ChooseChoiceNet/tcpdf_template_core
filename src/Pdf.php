<?php

declare(strict_types=1);

namespace TcpdfTemplate;

use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\Tcpdf\Fpdi;

/**
 * TCPDF (+ FPDI) with the drawing helpers the renderer needs.
 * The renderer works in pt (unit = 'pt'), with the origin at the top-left of the page.
 *
 * Because it is an ordinary TCPDF / FPDI object, you can keep drawing on it after the template is rendered
 * (Template::toTcpdf()).
 */
class Pdf extends Fpdi
{
    /** @var array<string,string> background source key → FPDI source id */
    private array $backgroundSources = [];

    public function __construct(string $pdfVersion = '1.7')
    {
        parent::__construct('P', 'pt', 'A4', true, 'UTF-8', false, false);
        $this->setPrintHeader(false);
        $this->setPrintFooter(false);
        $this->SetMargins(0, 0, 0);
        $this->SetAutoPageBreak(false, 0);
        $this->setCellPaddings(0, 0, 0, 0);
        $this->setCellMargins(0, 0, 0, 0);
        $this->setPDFVersion($pdfVersion);
        $this->setImageScale(1);
    }

    /** #rrggbb / #rgb → [r, g, b] (0–255) */
    public static function rgb(?string $hex, string $fallback = '#000000'): array
    {
        $s = ltrim($hex ?: $fallback, '#');
        if (strlen($s) === 3) {
            $s = $s[0] . $s[0] . $s[1] . $s[1] . $s[2] . $s[2];
        }
        if (!preg_match('/^[0-9a-fA-F]{6}/', $s)) {
            return [0, 0, 0];
        }
        $n = hexdec(substr($s, 0, 6));
        return [($n >> 16) & 255, ($n >> 8) & 255, $n & 255];
    }

    /** Whether a line definition draws anything */
    public static function visible(?array $ln): bool
    {
        return is_array($ln) && ($ln['style'] ?? 'solid') !== 'none' && (float) ($ln['width'] ?? 0) > 0;
    }

    /** Set the stroke style from a LineDef (width pt / style / color). $width overrides the width */
    public function applyLine(array $ln, ?float $width = null): void
    {
        $w = $width ?? (float) $ln['width'];
        $style = ['width' => $w, 'cap' => 'butt', 'join' => 'miter', 'dash' => 0, 'phase' => 0, 'color' => self::rgb($ln['color'] ?? null)];
        switch ($ln['style'] ?? 'solid') {
            case 'dashed':
                $style['dash'] = sprintf('%F,%F', max(3, $w * 4), max(2, $w * 2.5));
                break;
            case 'dotted':
                $style['dash'] = sprintf('%F,%F', 0.001, max(1.5, $w * 2.2));
                $style['cap'] = 'round';
                break;
        }
        $this->setLineStyle($style);
    }

    /** Segment with a LineDef (double lines are drawn as two thin lines) */
    public function segment(float $x1, float $y1, float $x2, float $y2, ?array $ln): void
    {
        if (!self::visible($ln)) {
            return;
        }
        $w = (float) $ln['width'];
        if (($ln['style'] ?? '') === 'double') {
            $len = hypot($x2 - $x1, $y2 - $y1) ?: 1;
            $nx = -($y2 - $y1) / $len;
            $ny = ($x2 - $x1) / $len;
            $t = max(0.3, $w / 3);
            $off = max($t * 1.5, $w / 2);
            $this->applyLine(['style' => 'solid'] + $ln, $t);
            $this->rawLine($x1 + $nx * $off, $y1 + $ny * $off, $x2 + $nx * $off, $y2 + $ny * $off);
            $this->rawLine($x1 - $nx * $off, $y1 - $ny * $off, $x2 - $nx * $off, $y2 - $ny * $off);
            return;
        }
        $this->applyLine($ln);
        $this->rawLine($x1, $y1, $x2, $y2);
    }

    private function rawLine(float $x1, float $y1, float $x2, float $y2): void
    {
        $this->_outPoint($x1, $y1);
        $this->_outLine($x2, $y2);
        $this->_out('S');
    }

    public function rectBorder(float $x, float $y, float $w, float $h, ?array $ln): void
    {
        $this->segment($x, $y, $x + $w, $y, $ln);
        $this->segment($x, $y + $h, $x + $w, $y + $h, $ln);
        $this->segment($x, $y, $x, $y + $h, $ln);
        $this->segment($x + $w, $y, $x + $w, $y + $h, $ln);
    }

    public function fillRect(float $x, float $y, float $w, float $h, ?string $bg): void
    {
        if (!$bg) {
            return;
        }
        $this->SetFillColorArray(self::rgb($bg));
        $this->_outRect($x, $y, $w, $h, 'f');
    }

    /**
     * Draw an SVG path (M / L / Q / C / Z, absolute coordinates) offset by (ox, oy).
     * $fill = fill color (null = none), $stroke = LineDef (null = none).
     */
    public function tplPath(string $d, float $ox, float $oy, ?string $fill, ?array $stroke): void
    {
        $doStroke = self::visible($stroke);
        if (!$fill && !$doStroke) {
            return;
        }
        if ($fill) {
            $this->SetFillColorArray(self::rgb($fill));
        }
        if ($doStroke) {
            // Double lines in shapes are drawn as a single line (same as the JavaScript renderer)
            $this->applyLine(($stroke['style'] ?? '') === 'double' ? ['style' => 'solid'] + $stroke : $stroke);
        }
        preg_match_all('/[MLQCZmlqcz]|-?\d*\.?\d+(?:e[-+]?\d+)?/i', $d, $m);
        $tokens = $m[0];
        $i = 0;
        $n = count($tokens);
        $num = static function () use (&$i, $tokens): float {
            return (float) $tokens[$i++];
        };
        $cx = $cy = 0.0;
        $cmd = '';
        while ($i < $n) {
            if (ctype_alpha($tokens[$i])) {
                $cmd = strtoupper($tokens[$i++]);
            }
            switch ($cmd) {
                case 'M':
                    $cx = $num();
                    $cy = $num();
                    $this->_outPoint($ox + $cx, $oy + $cy);
                    $cmd = 'L';
                    break;
                case 'L':
                    $cx = $num();
                    $cy = $num();
                    $this->_outLine($ox + $cx, $oy + $cy);
                    break;
                case 'Q':
                    // Quadratic → cubic Bézier
                    $qx = $num();
                    $qy = $num();
                    $x = $num();
                    $y = $num();
                    $this->_outCurve(
                        $ox + $cx + 2 / 3 * ($qx - $cx), $oy + $cy + 2 / 3 * ($qy - $cy),
                        $ox + $x + 2 / 3 * ($qx - $x), $oy + $y + 2 / 3 * ($qy - $y),
                        $ox + $x, $oy + $y,
                    );
                    $cx = $x;
                    $cy = $y;
                    break;
                case 'C':
                    $x1 = $num();
                    $y1 = $num();
                    $x2 = $num();
                    $y2 = $num();
                    $cx = $num();
                    $cy = $num();
                    $this->_outCurve($ox + $x1, $oy + $y1, $ox + $x2, $oy + $y2, $ox + $cx, $oy + $cy);
                    break;
                case 'Z':
                    $this->_out('h');
                    $cmd = '';
                    break;
                default:
                    $i++;
            }
        }
        $this->_out($fill && $doStroke ? 'B' : ($fill ? 'f' : 'S'));
    }

    /**
     * Draw one line of text with its baseline at y.
     * $fakeBold = no bold font is available, so the text is also stroked.
     */
    public function textAt(string $text, float $x, float $baseline, float $size, array $rgb, bool $italic, bool $fakeBold): void
    {
        $this->SetTextColorArray($rgb);
        if ($fakeBold) {
            $this->SetDrawColorArray($rgb);
            $this->setTextRenderingMode($size * 0.03, true, false);
        }
        if ($italic) {
            $this->StartTransform();
            $this->SkewX(12, $x, $baseline);
        }
        $this->SetXY($x, $baseline);
        $this->Cell(0, 0, $text, 0, 0, 'L', false, '', 0, true, 'L', 'T');
        if ($italic) {
            $this->StopTransform();
        }
        if ($fakeBold) {
            $this->setTextRenderingMode(0, true, false);
        }
    }

    /**
     * Place a page of an existing PDF over the whole current page (FPDI).
     * $source = PDF bytes; $key identifies the source so that it is parsed only once.
     */
    public function placeBackground(string $key, string $source, int $pageNo, float $w, float $h): void
    {
        if (!isset($this->backgroundSources[$key])) {
            $this->setSourceFile(StreamReader::createByString($source));
            $this->backgroundSources[$key] = $key;
        }
        $tpl = $this->importPage($pageNo);
        $this->useTemplate($tpl, 0, 0, $w, $h);
    }

    /** Number of pages of a PDF (bytes) */
    public function countPages(string $source): int
    {
        return $this->setSourceFile(StreamReader::createByString($source));
    }
}
