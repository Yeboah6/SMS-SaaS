<?php

namespace App\Support\Pdf;

/**
 * A deliberately small PDF 1.4 writer for text-only billing documents (invoices and receipts): A4 pages, the
 * standard Helvetica fonts, lines of text and horizontal rules. No external library, no images, no scripts.
 */
class SimplePdf
{
    private const WIDTH = 595.28;

    private const HEIGHT = 841.89;

    private const MARGIN = 50.0;

    /** @var array<int, string> content streams, one per page */
    private array $pages = [];

    private string $current = '';

    private float $y;

    public function __construct(private readonly string $title)
    {
        $this->newPage();
    }

    public function text(string $text, float $size = 10, bool $bold = false, float $x = self::MARGIN, ?float $y = null): self
    {
        if ($y === null) {
            $this->ensureSpace($size * 1.5);
            $y = $this->y;
            $this->y -= $size * 1.5;
        }

        $this->current .= sprintf("BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $y, $this->escape($text));

        return $this;
    }

    /** A label/value line with the value right-aligned. */
    public function row(string $label, string $value, float $size = 10, bool $bold = false): self
    {
        $this->ensureSpace($size * 1.6);
        $y = $this->y;
        $this->text($label, $size, $bold, self::MARGIN, $y);
        $width = $this->width($value, $size, $bold);
        $this->text($value, $size, $bold, self::WIDTH - self::MARGIN - $width, $y);
        $this->y -= $size * 1.6;

        return $this;
    }

    public function space(float $points = 10): self
    {
        $this->y -= $points;

        return $this;
    }

    public function rule(): self
    {
        $this->ensureSpace(12);
        $this->current .= sprintf("0.7 G 0.5 w %.2F %.2F m %.2F %.2F l S 0 G\n", self::MARGIN, $this->y + 4, self::WIDTH - self::MARGIN, $this->y + 4);
        $this->y -= 10;

        return $this;
    }

    /** Wraps long text to the page width. */
    public function paragraph(string $text, float $size = 10): self
    {
        $max = self::WIDTH - 2 * self::MARGIN;
        $line = '';

        foreach (preg_split('/\s+/', trim($text)) ?: [] as $word) {
            $candidate = $line === '' ? $word : $line.' '.$word;

            if ($line !== '' && $this->width($candidate, $size) > $max) {
                $this->text($line, $size);
                $line = $word;
            } else {
                $line = $candidate;
            }
        }

        if ($line !== '') {
            $this->text($line, $size);
        }

        return $this;
    }

    public function output(): string
    {
        $this->pages[] = $this->current;
        $this->current = '';

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $next = 5;
        $pageObjects = [];

        foreach ($this->pages as $stream) {
            $pageId = $next++;
            $contentId = $next++;
            $kids[] = "{$pageId} 0 R";
            $pageObjects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::WIDTH, self::HEIGHT, $contentId);
            $pageObjects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream.'endstream';
        }

        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects += $pageObjects;
        $infoId = $next;
        $objects[$infoId] = '<< /Title ('.$this->escape($this->title).') /Producer (SMS SaaS) >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        $pdf .= 'trailer'."\n".'<< /Size '.(count($objects) + 1).' /Root 1 0 R /Info '.$infoId." 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        return $pdf;
    }

    private function newPage(): void
    {
        if ($this->current !== '') {
            $this->pages[] = $this->current;
        }

        $this->current = '';
        $this->y = self::HEIGHT - self::MARGIN;
    }

    private function ensureSpace(float $needed): void
    {
        if ($this->y - $needed < self::MARGIN) {
            $this->newPage();
        }
    }

    private function escape(string $text): string
    {
        $encoded = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $text);
        $encoded = $encoded === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) : $encoded;

        return strtr((string) $encoded, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
    }

    /** Approximate Helvetica width (average glyph widths), good enough to right-align short values. */
    private function width(string $text, float $size, bool $bold = false): float
    {
        $units = 0;

        foreach (str_split($text) as $char) {
            $units += match (true) {
                ctype_digit($char) => 556,
                $char === ' ' => 278,
                in_array($char, ['.', ',', ':', ';', 'i', 'l', 'j', '|', '\''], true) => 278,
                ctype_upper($char) => 667,
                default => 530,
            };
        }

        return $units * $size / 1000 * ($bold ? 1.05 : 1.0);
    }
}
