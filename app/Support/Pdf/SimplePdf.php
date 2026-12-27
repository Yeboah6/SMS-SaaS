<?php

namespace App\Support\Pdf;

/**
 * A deliberately small PDF 1.4 writer for text-only documents (invoices, receipts, report cards): A4 pages, the
 * standard Helvetica fonts, lines of text, table rows, coloured bars and horizontal rules. No external library, no
 * images, no scripts.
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

    private float $pageWidth = self::WIDTH;

    private float $pageHeight = self::HEIGHT;

    /** Phase 14: $landscape turns the A4 page sideways (for wide report tables); every existing document stays portrait. */
    public function __construct(private readonly string $title, bool $landscape = false)
    {
        if ($landscape) {
            [$this->pageWidth, $this->pageHeight] = [self::HEIGHT, self::WIDTH];
        }

        $this->newPage();
    }

    /** Width available between the margins, in points. */
    public function contentWidth(): float
    {
        return $this->pageWidth - 2 * self::MARGIN;
    }

    /** Starts a new page when less than $needed points are left on this one; true when it did. */
    public function breakIfNeeded(float $needed): bool
    {
        if ($this->y - $needed < self::MARGIN) {
            $this->newPage();

            return true;
        }

        return false;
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
        $this->text($value, $size, $bold, $this->pageWidth - self::MARGIN - $width, $y);
        $this->y -= $size * 1.6;

        return $this;
    }

    /**
     * One table row: each cell starts at the matching column offset (points from the left margin). Cells too wide for
     * their column are shortened. Pass $fill as #RRGGBB to shade the row behind the text.
     *
     * @param  array<int, string>  $cells
     * @param  array<int, float>  $columns  left offsets of each column, the first normally 0
     */
    public function columns(array $cells, array $columns, float $size = 9, bool $bold = false, ?string $fill = null): self
    {
        $height = $size * 1.7;
        $this->ensureSpace($height);
        $y = $this->y;

        if ($fill !== null && preg_match('/^#[0-9A-Fa-f]{6}$/', $fill)) {
            $this->current .= sprintf("%s rg %.2F %.2F %.2F %.2F re f 0 g\n", $this->rgb($fill), self::MARGIN - 4, $y - $size * 0.45, $this->pageWidth - 2 * self::MARGIN + 8, $height);
        }

        $right = $this->pageWidth - self::MARGIN;

        foreach (array_values($cells) as $i => $cell) {
            $x = self::MARGIN + ($columns[$i] ?? 0);
            $limit = (isset($columns[$i + 1]) ? self::MARGIN + $columns[$i + 1] : $right) - $x - 4;
            $text = $cell;

            while ($text !== '' && $this->width($text, $size, $bold) > $limit) {
                $text = mb_substr($text, 0, -2).'…';
                $text = $text === '…' ? '' : $text;
            }

            $this->text($text, $size, $bold, $x, $y);
        }

        $this->y -= $height;

        return $this;
    }

    /** A solid bar across the page in the given #RRGGBB colour (for a school's brand colour). */
    public function bar(string $color, float $height = 4): self
    {
        if (! preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
            return $this;
        }

        $this->ensureSpace($height + 6);
        $this->current .= sprintf("%s rg %.2F %.2F %.2F %.2F re f 0 g\n", $this->rgb($color), self::MARGIN, $this->y, $this->pageWidth - 2 * self::MARGIN, $height);
        $this->y -= $height + 8;

        return $this;
    }

    /** Text centred on the page. */
    public function centered(string $text, float $size = 10, bool $bold = false): self
    {
        $this->ensureSpace($size * 1.5);
        $x = max(self::MARGIN, ($this->pageWidth - $this->width($text, $size, $bold)) / 2);

        return $this->text($text, $size, $bold, $x);
    }

    public function space(float $points = 10): self
    {
        $this->y -= $points;

        return $this;
    }

    public function rule(): self
    {
        $this->ensureSpace(12);
        $this->current .= sprintf("0.7 G 0.5 w %.2F %.2F m %.2F %.2F l S 0 G\n", self::MARGIN, $this->y + 4, $this->pageWidth - self::MARGIN, $this->y + 4);
        $this->y -= 10;

        return $this;
    }

    /** Wraps long text to the page width. */
    public function paragraph(string $text, float $size = 10): self
    {
        $max = $this->pageWidth - 2 * self::MARGIN;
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
            $pageObjects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', $this->pageWidth, $this->pageHeight, $contentId);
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
        $this->y = $this->pageHeight - self::MARGIN;
    }

    private function ensureSpace(float $needed): void
    {
        if ($this->y - $needed < self::MARGIN) {
            $this->newPage();
        }
    }

    private function rgb(string $hex): string
    {
        return sprintf('%.3F %.3F %.3F', hexdec(substr($hex, 1, 2)) / 255, hexdec(substr($hex, 3, 2)) / 255, hexdec(substr($hex, 5, 2)) / 255);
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
