<?php
/**
 * Petit générateur de PDF sans dépendance (hébergement mutualisé, pas de Composer).
 * Pages A4 portrait, polices standard Helvetica et Helvetica-Bold (WinAnsi),
 * texte, traits et rectangles. Coordonnées en points, origine en haut à gauche.
 * Suffisant pour l'export de la compta : du texte et des tableaux.
 */

declare(strict_types=1);

final class Pdf
{
    public const WIDTH = 595.28;
    public const HEIGHT = 841.89;

    /** Chasses Helvetica (1/1000 em), caractères 32 à 126. */
    private const W_REGULAR = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];

    /** Chasses Helvetica-Bold, caractères 32 à 126. */
    private const W_BOLD = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
    ];

    /** @var string[] contenu de chaque page */
    private array $pages = [];
    private string $title;
    private int $current = -1;

    public function __construct(string $title = '')
    {
        $this->title = $title;
    }

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->current = count($this->pages) - 1;
    }

    /** Revient sur une page déjà créée (ex. numéros de page à la fin). */
    public function setPage(int $index): void
    {
        if (isset($this->pages[$index])) {
            $this->current = $index;
        }
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    /** Convertit l'UTF-8 en WinAnsi (caractères introuvables remplacés). */
    public static function encode(string $text): string
    {
        $text = strtr($text, [
            "\u{202F}" => "\u{00A0}", "\u{2212}" => '-', "\u{2192}" => '->', "\u{2190}" => '<-',
            "\u{2713}" => 'OK', "\u{2717}" => 'X', "\u{2265}" => '>=', "\u{2264}" => '<=', "\u{00D7}" => 'x',
        ]);
        $out = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        return $out === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '' : $out;
    }

    /** Largeur d'un texte (en points). */
    public function textWidth(string $text, float $size, bool $bold = false): float
    {
        $table = $bold ? self::W_BOLD : self::W_REGULAR;
        $w = 0;
        $bytes = self::encode($text);
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i++) {
            $c = ord($bytes[$i]);
            if ($c >= 32 && $c <= 126) {
                $w += $table[$c - 32];
            } elseif ($c === 0xA0) {
                $w += 278;
            } elseif ($c >= 0xC0 && $c < 0xE0) {
                $w += 700;
            } else {
                $w += 556;
            }
        }
        return $w * $size / 1000;
    }

    /** Raccourcit un texte avec « … » pour tenir dans une largeur. */
    public function fit(string $text, float $width, float $size, bool $bold = false): string
    {
        if ($this->textWidth($text, $size, $bold) <= $width) {
            return $text;
        }
        while ($text !== '' && $this->textWidth($text . '…', $size, $bold) > $width) {
            $text = mb_substr($text, 0, -1);
        }
        return rtrim($text) . '…';
    }

    private static function color(string $hex): string
    {
        $hex = ltrim($hex, '#');
        if (!preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            $hex = '000000';
        }
        return sprintf('%.3F %.3F %.3F', hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255);
    }

    private function write(string $ops): void
    {
        if ($this->pages === []) {
            $this->addPage();
        }
        $this->pages[$this->current] .= $ops . "\n";
    }

    /**
     * Texte. $y = ligne de base, depuis le haut. $align : L, R (x = bord droit) ou C (x = centre).
     */
    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, string $color = '#000000', string $align = 'L'): void
    {
        if ($text === '') {
            return;
        }
        if ($align === 'R') {
            $x -= $this->textWidth($text, $size, $bold);
        } elseif ($align === 'C') {
            $x -= $this->textWidth($text, $size, $bold) / 2;
        }
        $s = strtr(self::encode($text), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '', "\n" => ' ']);
        $this->write(sprintf(
            'BT %s rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET',
            self::color($color), $bold ? 'F2' : 'F1', $size, $x, self::HEIGHT - $y, $s
        ));
    }

    public function line(float $x1, float $y1, float $x2, float $y2, string $color = '#cccccc', float $width = 0.5): void
    {
        $this->write(sprintf('%s RG %.2F w %.2F %.2F m %.2F %.2F l S', self::color($color), $width, $x1, self::HEIGHT - $y1, $x2, self::HEIGHT - $y2));
    }

    /** Rectangle plein ; $y = bord haut. */
    public function rect(float $x, float $y, float $w, float $h, string $fill): void
    {
        $this->write(sprintf('%s rg %.2F %.2F %.2F %.2F re f', self::color($fill), $x, self::HEIGHT - $y - $h, $w, $h));
    }

    /** Document PDF complet. */
    public function output(): string
    {
        if ($this->pages === []) {
            $this->addPage();
        }
        $objects = [];
        $n = count($this->pages);
        // 1 catalogue, 2 pages, 3 police normale, 4 police grasse, 5 infos, puis page/contenu par page.
        $kids = [];
        for ($i = 0; $i < $n; $i++) {
            $kids[] = (6 + $i * 2) . ' 0 R';
        }
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $n . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $title = strtr(self::encode($this->title), ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
        $objects[5] = '<< /Title (' . $title . ') /Producer (Site Benny\'s) /CreationDate (D:' . date('YmdHis') . ') >>';
        foreach ($this->pages as $i => $content) {
            $pageId = 6 + $i * 2;
            $contentId = $pageId + 1;
            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::WIDTH, self::HEIGHT, $contentId
            );
            $stream = function_exists('gzcompress') ? gzcompress($content) : $content;
            $filter = function_exists('gzcompress') ? ' /Filter /FlateDecode' : '';
            $objects[$contentId] = '<< /Length ' . strlen($stream) . $filter . " >>\nstream\n" . $stream . "\nendstream";
        }
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 " . $count . "\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . $count . " /Root 1 0 R /Info 5 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
        return $pdf;
    }
}
