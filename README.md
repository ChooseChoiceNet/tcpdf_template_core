# choosechoicenet/tcpdf-template

[English](./README.en.md) | **日本語**

JSON 形式のテンプレート（`.tcpdf` / `.pdfjs`）と変数の値から、[TCPDF](https://tcpdf.org/) で PDF を生成する PHP ライブラリです。[FPDI](https://www.setasign.com/products/fpdi/about/) で既存の PDF（申込書などの書式）を背景に敷いて、その上に差し込むこともできます。

- テンプレートの形式は [@pdfjs-template/core](https://github.com/ChooseChoiceNet/pdfjs_template_core)（JavaScript 版）と同じです。レイアウトの規則（改ページ・表の押し下げ・重なり順・書式）も同じなので、どちらで作った PDF もほぼ同じ見た目になります
- 帳票向けのパーツ: ラベル・タイトル・日時・住所・電話番号・宛先・表・線・画像・図形
- 表は複数行の見出し / フッター、結合セル、集計（合計・平均など）、縦方向に対応し、データが増えると自動で改ページ（見出しの繰り返しあり）
- `{{変数}}` / `{{変数|書式}}` による差し込み。数値・日付（和暦を含む）の書式
- 日本語フォント（TrueType）を埋め込み（サブセット化で小さく）。フォント未指定でも TCPDF 内蔵の小塚ゴシック / 小塚明朝（埋め込みなし）で日本語を出力
- 背景 PDF（FPDI）、PDF バージョン（1.3〜2.0）
- 生成後の TCPDF オブジェクトを受け取り、ページの追加・署名などを続けられる

テンプレートは GUI で作ります: Web では [tcpdf-template-designer](https://github.com/ChooseChoiceNet/tcpdf_template_designer)（composer でインストール）、VS Code / Cursor では [TCPDF Template Designer 拡張](https://github.com/ChooseChoiceNet/tcpdf_template_designer_extension)。

## 関連プロジェクト

| リポジトリ | パッケージ | 役割 |
| --- | --- | --- |
| **tcpdf_template_core**（このリポジトリ） | `choosechoicenet/tcpdf-template`（composer） | テンプレートの読み書きと、TCPDF + FPDI による PDF 生成 |
| [tcpdf_template_designer](https://github.com/ChooseChoiceNet/tcpdf_template_designer) | `choosechoicenet/tcpdf-template-designer`（composer） | PHP で配信する Web デザイナー。プレビューはサーバーの TCPDF で作る |
| [tcpdf_template_designer_extension](https://github.com/ChooseChoiceNet/tcpdf_template_designer_extension) | VS Code / Cursor 拡張 | `.tcpdf` を開くとデザイナーが起動。プレビュー・PDF 出力は PHP（このライブラリ）で作る |
| [pdfjs_template_core](https://github.com/ChooseChoiceNet/pdfjs_template_core) ほか | `@pdfjs-template/*`（npm） | JavaScript 版。デザイナーの画面は両方で共通 |

## 動作環境

- PHP 8.1 以降（8.3 系で動作確認。composer の `platform` は 8.3.37 に固定しています）。Apache のモジュール版（mod_php）・FPM・CLI のどれでも動きます
- 拡張: `mbstring`（必須）、`zlib`（圧縮）、`gd` または `imagick`（透過 PNG を使う場合）
- 依存: `tecnickcom/tcpdf` ^6.7（LGPL-3.0）、`setasign/fpdi` ^2.6.11（MIT）

> TCPDF 7 系は tc-lib-pdf へのつなぎとして「非推奨」とされ API も別物のため、FPDI が対応している 6 系を使います。

## インストール

Packagist には公開していないため、GitHub をリポジトリとして指定します（`v0.1.3` はタグ）。

```bash
composer config repositories.tcpdf-template vcs https://github.com/ChooseChoiceNet/tcpdf_template_core
composer require choosechoicenet/tcpdf-template:^0.1
```

サーバーで composer を実行できないときは、手元で `composer install` した `vendor/` ごとアップロードしてください（手元の PHP が新しい場合も、`composer.json` に `"config": {"platform": {"php": "8.3.37"}}` を書いておくとサーバーの PHP に合う版が選ばれます）。

## 使い方

```php
require __DIR__ . '/vendor/autoload.php';

use TcpdfTemplate\Template;

$t = Template::load(__DIR__ . '/templates/invoice.tcpdf');

// 変数の一覧（名前・型・表のフィールド）
print_r($t->variables());

$t->setValue('name', '山田 太郎')          // テンプレートに無い変数名は例外
  ->setValues([
      'issueDate' => new DateTimeImmutable(),
      'items' => [
          ['name' => 'りんご', 'qty' => 2, 'price' => 150, 'amount' => 300],
      ],
  ]);

$options = [
    'fonts' => [
        'gothic' => __DIR__ . '/fonts/BIZUDPGothic-Regular.ttf',
        'gothicBold' => __DIR__ . '/fonts/BIZUDPGothic-Bold.ttf',
        'mincho' => __DIR__ . '/fonts/BIZUDPMincho-Regular.ttf',
    ],
    'fontCacheDir' => __DIR__ . '/var/fonts',   // 書き込めるフォルダー
];

$t->output('invoice.pdf', 'I', $options);    // ブラウザに表示（'D' でダウンロード、'F' でファイル）
$bytes = $t->toPdf($options);                // PDF のバイト列
$pdf = $t->toTcpdf($options);                // TCPDF / FPDI オブジェクト（続けて描画できる）
$t->save(__DIR__ . '/out/invoice-with-values.tcpdf'); // 値を入れたテンプレートとして保存
```

関数として使う場合は `TcpdfTemplate\Renderer::render($design, $data, $options)`（バイト列）/ `Renderer::renderToTcpdf()`、`TcpdfTemplate\Design::parse($json)` などを使います。

### オプション

| キー | 説明 |
| --- | --- |
| `fonts` | `gothic` / `gothicBold` / `mincho` / `minchoBold` と、`custom`（`['Meiryo' => ['regular' => パス, 'bold' => パス]]`）。TrueType（glyf）のファイル |
| `fontCacheDir` | TrueType を TCPDF 用に変換したフォントの置き場所（既定: システムの一時フォルダー）。初回だけ変換に数秒かかります |
| `embedFonts` | `['gothic' => false]` のように系統ごとに埋め込まない指定（テンプレートの `output.embedFonts` を上書き） |
| `subsetFonts` | サブセット化（既定 `true`。使った文字だけを埋め込むので小さくなる） |
| `pdfVersion` | `'1.3'`〜`'2.0'`（既定: テンプレートの `output.pdfVersion` → `1.7`） |
| `title` | PDF のタイトル（既定: テンプレート名） |
| `now` | 変数の無い日時パーツに使う日時（既定: 現在） |
| `data` / `useDummy` | `toPdf()` などで、値の上書き / 未設定の変数をダミーデータで埋める |
| `background` | 背景 PDF を差し替える: `['file' => パス]` または `['data' => バイト列]`（`page`・`apply` も指定可） |
| `basePath` | 背景 PDF をファイル名だけで指定したテンプレートの読み込み元（`Template::load()` はテンプレートのフォルダーを自動で設定。ファイル名以外のパスは無視） |
| `limits` | 1 つの PDF で使える量の上限。超えると `InvalidArgumentException`。既定は `['minRows' => 1000, 'rows' => null, 'pngPixels' => 50000000]`（`null` は上限なし）。`rows` は全部の表の行数の合計、`pngPixels` は全部の PNG 画像の画素数の合計。知らない人のテンプレートを受け付けるときは、小さくする |

### フォント

| テンプレートのフォント | フォントファイルあり | ファイルなし、または埋め込まない |
| --- | --- | --- |
| `gothic`（ゴシック） | 埋め込み（サブセット） | 小塚ゴシック Pro（TCPDF 内蔵 CID フォント、名前だけ） |
| `mincho`（明朝） | 埋め込み（サブセット） | 小塚明朝 Pro（同上） |
| システムフォント名 | `fonts.custom` に指定したファイルを埋め込み | フォント名だけを書き込む（文字幅は小塚ゴシック） |

- 埋め込まないフォントは PDF を開く環境のフォントで表示されます（Acrobat は日本語フォントを補います）
- 太字のファイルが無いときは、文字に輪郭線を重ねる擬似太字になります
- TrueType Collection（`.ttc`）と CFF の OpenType（`.otf`）は TCPDF が変換できないため、名前だけの指定になります

### コマンドライン

```bash
vendor/bin/tcpdf-template render templates/invoice.tcpdf -o out.pdf --data data.json --fonts fonts.json
vendor/bin/tcpdf-template render templates/invoice.tcpdf --source dummy        # ダミーデータで確認
vendor/bin/tcpdf-template variables templates/invoice.tcpdf                   # 変数の一覧（JSON）
vendor/bin/tcpdf-template info                                                 # PHP / TCPDF / FPDI の版
```

`fonts.json` は `{"gothic": "fonts/BIZUDPGothic-Regular.ttf"}` の形式（パスは fonts.json からの相対）。`serve` は標準入力の JSON（`{"design", "data", "options"}`）から PDF を標準出力に書くモードで、VS Code 拡張が使います。

## テンプレートの形式

`.tcpdf` は `.pdfjs` と同じ JSON です（`"format": "pdfjs-template"`）。項目の一覧は [テンプレートファイルの仕様](https://github.com/ChooseChoiceNet/pdfjs_template_core/blob/main/docs/ja/template-format.md)、変数と書式は [変数と書式](https://github.com/ChooseChoiceNet/pdfjs_template_core/blob/main/docs/ja/variables.md) を見てください。拡張子は VS Code でデザイナーを使い分けるためのもので、どちらの拡張子もこのライブラリで読めます。

## テスト

```bash
composer install
php tests/run.php
```

## ライセンス

[Apache License 2.0](./LICENSE)。依存する TCPDF は LGPL-3.0、FPDI は MIT です。
