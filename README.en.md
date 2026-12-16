# choosechoicenet/tcpdf-template

**English** | [日本語](./README.md)

A PHP library that creates PDFs with [TCPDF](https://tcpdf.org/) from JSON templates (`.tcpdf` / `.pdfjs`) and variable values. With [FPDI](https://www.setasign.com/products/fpdi/about/) an existing PDF (such as a pre-printed form) can be used as the background.

- The template format is the same as [@pdfjs-template/core](https://github.com/ChooseChoiceNet/pdfjs_template_core) (JavaScript), with the same layout rules, so both produce nearly identical PDFs
- Parts: label, title, date/time, address, phone, recipient, table, line, image, shape
- Tables with multi-line headers / footers, merged cells, aggregates, vertical direction and automatic page breaks
- `{{variable}}` / `{{variable|format}}` placeholders with number and date formats (including Japanese eras)
- TrueType font embedding with subsetting; without fonts, TCPDF's built-in KozGo / KozMin CID fonts (not embedded) are used
- Background PDF (FPDI), PDF version 1.3–2.0, and access to the TCPDF object after rendering

Templates are made with the [web designer](https://github.com/ChooseChoiceNet/tcpdf_template_designer) (composer) or the [VS Code / Cursor extension](https://github.com/ChooseChoiceNet/tcpdf_template_designer_extension).

## Requirements

PHP 8.1+ (tested with 8.3; composer's platform is pinned to 8.3.37), `mbstring`, optionally `zlib` and `gd` / `imagick`. Dependencies: `tecnickcom/tcpdf` ^6.7 (LGPL-3.0) and `setasign/fpdi` ^2.6.11 (MIT).

## Install

```bash
composer config repositories.tcpdf-template vcs https://github.com/ChooseChoiceNet/tcpdf_template_core
composer require choosechoicenet/tcpdf-template:^0.1
```

## Usage

```php
use TcpdfTemplate\Template;

$t = Template::load(__DIR__ . '/templates/invoice.tcpdf');
$t->setValue('name', 'Taro Yamada')->setValues(['items' => [['name' => 'Apple', 'qty' => 2, 'price' => 150, 'amount' => 300]]]);
$options = ['fonts' => ['gothic' => __DIR__ . '/fonts/BIZUDPGothic-Regular.ttf'], 'fontCacheDir' => __DIR__ . '/var/fonts'];
$t->output('invoice.pdf', 'I', $options);   // or toPdf() / toTcpdf() / save()
```

Options: `fonts`, `fontCacheDir`, `embedFonts`, `subsetFonts`, `pdfVersion`, `title`, `now`, `data`, `useDummy`, `background` (`['file' => path]` or `['data' => bytes]`), `basePath`, `limits` (what one PDF may use; default `['minRows' => 1000, 'rows' => null, 'pngPixels' => 50000000]`, `null` = no limit). See the Japanese README for details.

CLI: `vendor/bin/tcpdf-template render <template> [-o out.pdf] [--data data.json] [--fonts fonts.json] [--source value|dummy|both]`, `variables`, `info`, `serve`.

Tests: `php tests/run.php`.

## License

[Apache License 2.0](./LICENSE). TCPDF is LGPL-3.0, FPDI is MIT.
