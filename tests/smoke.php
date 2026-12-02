<?php
// Renders a template with dummy data: php tests/smoke.php in.pdfjs out.pdf [fontsDir]
require __DIR__ . '/../vendor/autoload.php';

use TcpdfTemplate\Template;

[$_, $in, $out] = $argv + [null, null, null];
$fontDir = $argv[3] ?? null;
$t = Template::load($in);
$opts = ['useDummy' => true, 'now' => new DateTimeImmutable('2026-12-02 10:00:00')];
if ($fontDir) {
    $opts['fonts'] = [
        'gothic' => "$fontDir/BIZUDPGothic-Regular.ttf",
        'gothicBold' => "$fontDir/BIZUDPGothic-Bold.ttf",
        'mincho' => "$fontDir/BIZUDPMincho-Regular.ttf",
    ];
    $opts['fontCacheDir'] = getenv('TMPDIR') . '/tcpdf-template-fonts';
}
$start = microtime(true);
file_put_contents($out, $t->toPdf($opts));
printf("%s: %d bytes, %.2fs\n", $out, filesize($out), microtime(true) - $start);
