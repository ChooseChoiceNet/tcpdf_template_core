<?php

declare(strict_types=1);

namespace TcpdfTemplate;

/**
 * Resolves the template's font families to TCPDF fonts.
 *
 * - gothic / mincho (the bundled families) and system font names (custom families) are given as TrueType / OpenType
 *   (glyf) files; they are converted once with TCPDF_FONTS::addTTFfont() into the cache directory and embedded
 *   (subset by default).
 * - Families that are not embedded (embedFonts[family] = false, or no file) use TCPDF's Japanese CID fonts, which are
 *   referenced by name only (gothic → KozGoPro-Medium, mincho → KozMinPro-Regular; viewers substitute a Japanese font).
 *   For a custom family that is not embedded, the family name is written as the font name with KozGo's widths.
 */
final class Fonts
{
    /** @var array<string,array{name:string,fake:bool}> */
    private array $cache = [];
    private string $cacheDir;

    /**
     * @param array{gothic?:string,gothicBold?:string,mincho?:string,minchoBold?:string,custom?:array<string,array{regular?:string,bold?:string}>} $files font file paths
     * @param array<string,bool> $embed per family; false = do not embed
     */
    public function __construct(
        private readonly Pdf $pdf,
        private readonly array $files = [],
        private readonly array $embed = [],
        ?string $cacheDir = null,
    ) {
        $this->cacheDir = rtrim($cacheDir ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tcpdf-template-fonts'), '/\\');
    }

    public static function familyKey(?array $font): string
    {
        return isset($font['family']) && $font['family'] !== '' ? (string) $font['family'] : 'gothic';
    }

    /** Whether a font file is configured for the family */
    public function hasFile(string $family): bool
    {
        return $this->fileFor($family, false)['path'] !== null;
    }

    /** @return array{path:?string,realBold:bool} */
    private function fileFor(string $family, bool $bold): array
    {
        $f = $this->files;
        $ok = static fn (?string $p): ?string => $p !== null && $p !== '' && is_file($p) ? $p : null;
        if ($family === 'gothic' || $family === 'mincho') {
            $g = $ok($f['gothic'] ?? null);
            $gb = $ok($f['gothicBold'] ?? null);
            $m = $ok($f['mincho'] ?? null);
            $mb = $ok($f['minchoBold'] ?? null);
            $path = $family === 'mincho'
                ? ($bold ? ($mb ?? $m ?? $gb ?? $g) : ($m ?? $g))
                : ($bold ? ($gb ?? $g ?? $mb ?? $m) : ($g ?? $m));
            return ['path' => $path, 'realBold' => $family === 'mincho' ? $mb !== null : $gb !== null];
        }
        $c = $f['custom'][$family] ?? [];
        $r = $ok($c['regular'] ?? null);
        $b = $ok($c['bold'] ?? null);
        return ['path' => $bold ? ($b ?? $r) : ($r ?? $b), 'realBold' => $b !== null];
    }

    /** TCPDF font name and whether bold has to be simulated @return array{name:string,fake:bool} */
    public function get(array $font): array
    {
        $family = self::familyKey($font);
        $bold = !empty($font['bold']);
        $key = $family . ':' . ($bold ? 'bold' : 'regular');
        return $this->cache[$key] ??= $this->load($family, $bold);
    }

    /** @return array{name:string,fake:bool} */
    private function load(string $family, bool $bold): array
    {
        ['path' => $path, 'realBold' => $realBold] = $this->fileFor($family, $bold);
        if ($path !== null && ($this->embed[$family] ?? true) !== false) {
            $name = $this->convert($path);
            if ($name !== null) {
                return ['name' => $name, 'fake' => $bold && !$realBold];
            }
        }
        if ($family === 'mincho') {
            return ['name' => 'kozminproregular', 'fake' => $bold];
        }
        if ($family === 'gothic') {
            return ['name' => 'kozgopromedium', 'fake' => $bold];
        }
        return ['name' => $this->named($family), 'fake' => $bold];
    }

    /** Whether the file is a TrueType font with glyf outlines (TCPDF cannot convert CFF / TTC files) */
    public static function isTrueType(string $path): bool
    {
        $h = @fopen($path, 'rb');
        if ($h === false) {
            return false;
        }
        $head = (string) fread($h, 12);
        $ok = false;
        if (strlen($head) === 12 && in_array(substr($head, 0, 4), ["\x00\x01\x00\x00", 'true'], true)) {
            $n = unpack('n', substr($head, 4, 2))[1];
            $dir = (string) fread($h, $n * 16);
            for ($i = 0; $i < $n; $i++) {
                if (substr($dir, $i * 16, 4) === 'glyf') {
                    $ok = true;
                    break;
                }
            }
        }
        fclose($h);
        return $ok;
    }

    /** Convert a TrueType file to a TCPDF font (cached) and register it. Null when it cannot be converted */
    private function convert(string $path): ?string
    {
        if (!self::isTrueType($path)) {
            return null;
        }
        $dir = $this->cacheDir . DIRECTORY_SEPARATOR . md5((realpath($path) ?: $path) . '|' . filesize($path) . '|' . filemtime($path)) . DIRECTORY_SEPARATOR;
        $done = $dir . 'font.json';
        $name = null;
        if (is_file($done)) {
            $name = json_decode((string) file_get_contents($done), true)['name'] ?? null;
        }
        if ($name === null || !is_file($dir . $name . '.php')) {
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("フォントのキャッシュフォルダーを作れません: $dir");
            }
            $name = \TCPDF_FONTS::addTTFfont($path, 'TrueTypeUnicode', '', 32, $dir);
            if (!$name) {
                return null;
            }
            file_put_contents($done, json_encode(['name' => $name, 'file' => $path]));
        }
        $this->pdf->AddFont($name, '', $dir . $name . '.php');
        return $name;
    }

    /** A font that is referenced by its family name only (KozGo's metrics) */
    private function named(string $family): string
    {
        $ps = preg_replace('/[\s()<>\[\]{}\/%]+/', '', $family) ?: 'Font';
        $id = 'tpln' . substr(md5($ps), 0, 10);
        $dir = $this->cacheDir . DIRECTORY_SEPARATOR . 'named' . DIRECTORY_SEPARATOR;
        $file = $dir . $id . '.php';
        if (!is_file($file)) {
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException("フォントのキャッシュフォルダーを作れません: $dir");
            }
            $base = rtrim(K_PATH_FONTS, '/\\') . DIRECTORY_SEPARATOR . 'kozgopromedium.php';
            file_put_contents($file, "<?php\nrequire " . var_export($base, true) . ";\n\$name = " . var_export($ps, true) . ";\n");
        }
        $this->pdf->AddFont($id, '', $file);
        return $id;
    }
}
