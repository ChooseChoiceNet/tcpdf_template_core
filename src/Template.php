<?php

declare(strict_types=1);

namespace TcpdfTemplate;

/**
 * A template file (.tcpdf / .pdfjs, JSON).
 *
 * ```php
 * $t = Template::load(__DIR__ . '/invoice.tcpdf');
 * $t->setValue('name', '山田 太郎')->setValues(['items' => [['name' => 'りんご', 'qty' => 2]]]);
 * $bytes = $t->toPdf(['fonts' => ['gothic' => __DIR__ . '/fonts/BIZUDPGothic-Regular.ttf']]);
 * $t->output('invoice.pdf');           // send to the browser
 * $json = $t->toJson();                 // save as a template that contains the values
 * ```
 */
final class Template
{
    /** File extension of templates made for this library (.pdfjs files can be read as well) */
    public const EXTENSION = '.tcpdf';
    public const EXTENSIONS = ['.tcpdf', '.pdfjs'];

    private array $design;
    private ?string $basePath = null;

    public function __construct(array $design)
    {
        $this->design = $design;
        $this->design['variables'] = Design::detectVariables($this->design);
    }

    /** Load from a JSON string or a decoded array */
    public static function parse(string|array $src): self
    {
        return new self(Design::parse($src));
    }

    /** Load a template file. A background PDF given by file name is looked up next to the template */
    public static function load(string $path): self
    {
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new TemplateFormatException("テンプレートを読めません: $path");
        }
        $t = self::parse($json);
        $t->basePath = dirname($path);
        return $t;
    }

    public function design(): array
    {
        return $this->design;
    }

    public function name(): string
    {
        return (string) ($this->design['name'] ?? '');
    }

    /** Variable definitions (name, type, label, fields, value) */
    public function variables(): array
    {
        return $this->design['variables'];
    }

    /** @return list<string> */
    public function variableNames(): array
    {
        return array_column($this->design['variables'], 'name');
    }

    public function getValue(string $name): mixed
    {
        foreach ($this->design['variables'] as $v) {
            if ($v['name'] === $name) {
                return $v['value'] ?? null;
            }
        }
        return null;
    }

    /** Set a variable's value. Unknown names throw (or are added when $strict = false) */
    public function setValue(string $name, mixed $value, bool $strict = true): self
    {
        foreach ($this->design['variables'] as &$v) {
            if ($v['name'] === $name) {
                $v['value'] = self::plain($value);
                return $this;
            }
        }
        unset($v);
        if ($strict) {
            throw new \InvalidArgumentException("テンプレートに変数「{$name}」はありません");
        }
        $this->design['variables'][] = [
            'name' => $name,
            'type' => is_array($value) && array_is_list($value) ? 'array' : (is_int($value) || is_float($value) ? 'number' : 'string'),
            'value' => self::plain($value),
        ];
        return $this;
    }

    /** @param array<string,mixed> $values */
    public function setValues(array $values, bool $strict = false): self
    {
        foreach ($values as $k => $v) {
            $this->setValue((string) $k, $v, $strict);
        }
        return $this;
    }

    public function clearValues(): self
    {
        foreach ($this->design['variables'] as &$v) {
            unset($v['value']);
        }
        unset($v);
        return $this;
    }

    /** Current values (unset variables are not included) */
    public function values(): array
    {
        return Design::valuesOf($this->design);
    }

    /** Dummy data for previews (missing values are generated) */
    public function dummy(): array
    {
        return Design::createDummyData($this->design);
    }

    /** Dates are stored as yyyy-mm-dd HH:mm:ss strings, objects as arrays */
    private static function plain(mixed $v): mixed
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d H:i:s');
        }
        if ($v instanceof \JsonSerializable) {
            return self::plain($v->jsonSerialize());
        }
        if (is_object($v)) {
            return self::plain(get_object_vars($v));
        }
        if (is_array($v)) {
            return array_map([self::class, 'plain'], $v);
        }
        return $v;
    }

    private function dataFor(array $options): array
    {
        $base = !empty($options['useDummy']) ? $this->dummy() : [];
        return array_merge($base, $this->values(), self::plain($options['data'] ?? []));
    }

    private function renderOptions(array $options): array
    {
        unset($options['data'], $options['useDummy']);
        if ($this->basePath !== null && !array_key_exists('basePath', $options)) {
            $options['basePath'] = $this->basePath;
        }
        return $options;
    }

    /**
     * Create the PDF and return its bytes. `data` takes precedence over the template's values;
     * with `useDummy` => true, variables without a value are filled with dummy data.
     * Other options: see Renderer.
     */
    public function toPdf(array $options = []): string
    {
        return Renderer::render($this->design, $this->dataFor($options), $this->renderOptions($options));
    }

    /** Create the PDF and return the TCPDF / FPDI object (add pages, sign, Output() yourself, ...) */
    public function toTcpdf(array $options = []): Pdf
    {
        return Renderer::renderToTcpdf($this->design, $this->dataFor($options), $this->renderOptions($options));
    }

    /**
     * Output the PDF like TCPDF::Output(): $dest = 'I' (inline in the browser), 'D' (download), 'F' (file), 'S' (string).
     */
    public function output(string $fileName = 'document.pdf', string $dest = 'I', array $options = []): string
    {
        return (string) $this->toTcpdf($options)->Output($fileName, $dest);
    }

    /** The template file (JSON string) */
    public function toJson(bool $pretty = true): string
    {
        return Design::toJson($this->design, $pretty);
    }

    public function save(string $path, bool $pretty = true): void
    {
        if (file_put_contents($path, $this->toJson($pretty)) === false) {
            throw new \RuntimeException("保存できません: $path");
        }
    }
}
