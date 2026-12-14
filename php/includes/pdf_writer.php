<?php
/**
 * PDF writer — Primelink Management System
 *
 * A small, dependency-free PDF generator for tabular documents such as the
 * landlord monthly statement. It uses the standard Helvetica fonts every PDF
 * reader carries, so nothing is embedded; text is measured with the published
 * Helvetica widths so figures can be right-aligned and long names trimmed to
 * fit a column.
 *
 * Coordinates are in points from the TOP-LEFT of the page (y grows downward);
 * text positions are baselines.
 *
 *   $pdf = new PdfWriter('A4', true);      // A4 landscape
 *   $pdf->addPage();
 *   $pdf->text(30, 40, 'Hello', 12, 'B');
 *   $pdf->download('file.pdf');
 */

final class PdfWriter {
    /** Font keys: R regular, B bold, I italic. */
    private const FONTS = ['R' => 'Helvetica', 'B' => 'Helvetica-Bold', 'I' => 'Helvetica-Oblique'];

    private float $w;
    private float $h;
    private array $pages  = [];
    private int   $cur    = -1;
    private array $images = [];   // name => [data, width, height, colourspace]

    public string $title  = '';
    public string $author = '';

    public function __construct(string $size = 'A4', bool $landscape = true) {
        [$pw, $ph] = strtoupper($size) === 'A3' ? [841.89, 1190.55] : [595.28, 841.89];
        [$this->w, $this->h] = $landscape ? [$ph, $pw] : [$pw, $ph];
    }

    public function pageWidth(): float  { return $this->w; }
    public function pageHeight(): float { return $this->h; }
    public function pageCount(): int    { return count($this->pages); }

    public function addPage(): void {
        $this->pages[] = '';
        $this->cur = count($this->pages) - 1;
    }

    /** Draw on an earlier page again, e.g. to add "Page x of y" at the end. */
    public function setPage(int $index): void {
        if (isset($this->pages[$index])) $this->cur = $index;
    }

    private function out(string $s): void {
        if ($this->cur < 0) $this->addPage();
        $this->pages[$this->cur] .= $s . "\n";
    }

    /* ── Text ──────────────────────────────────────────────────────── */

    /** Width of a string in points. */
    public function textWidth(string $s, float $size, string $font = 'R'): float {
        return $this->encWidth($this->enc($s), $size, $font);
    }

    /** The string, trimmed with an ellipsis if it is wider than $max. */
    public function fit(string $s, float $max, float $size, string $font = 'R'): string {
        if ($this->textWidth($s, $size, $font) <= $max) return $s;
        $chars = mb_str_split($s);
        while ($chars && $this->textWidth(implode('', $chars) . '…', $size, $font) > $max) array_pop($chars);
        return $chars ? rtrim(implode('', $chars)) . '…' : '';
    }

    /** Split text into lines no wider than $max. */
    public function wrap(string $s, float $max, float $size, string $font = 'R'): array {
        $lines = [];
        $line  = '';
        foreach (preg_split('/\s+/u', trim($s)) as $word) {
            $try = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && $this->textWidth($try, $size, $font) > $max) {
                $lines[] = $line;
                $line    = $word;
            } else {
                $line = $try;
            }
        }
        if ($line !== '') $lines[] = $line;
        return $lines;
    }

    /**
     * Write text with its baseline at y. $align: L, C or R — for C and R, x
     * is the centre or the right edge.
     */
    public function text(float $x, float $y, string $s, float $size, string $font = 'R', string $align = 'L', array $rgb = [0.11, 0.13, 0.18]): void {
        $e = $this->enc($s);
        if ($e === '') return;
        $tw = $this->encWidth($e, $size, $font);
        if ($align === 'R')     $x -= $tw;
        elseif ($align === 'C') $x -= $tw / 2;

        $this->out(sprintf('BT %s rg /F%s %s Tf 1 0 0 1 %s %s Tm (%s) Tj ET',
            $this->rgb($rgb), $font, $this->n($size), $this->n($x), $this->n($this->h - $y), $this->esc($e)));
    }

    /* ── Shapes ────────────────────────────────────────────────────── */

    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.5, array $rgb = [0, 0, 0]): void {
        $this->out(sprintf('%s RG %s w %s %s m %s %s l S',
            $this->rgb($rgb), $this->n($width),
            $this->n($x1), $this->n($this->h - $y1), $this->n($x2), $this->n($this->h - $y2)));
    }

    /** Rectangle with top-left at (x, y). Give a fill, a stroke, or both. */
    public function rect(float $x, float $y, float $w, float $h, ?array $fill = null, ?array $stroke = null, float $width = 0.5): void {
        if (!$fill && !$stroke) return;
        $ops = '';
        if ($fill)   $ops .= $this->rgb($fill) . ' rg ';
        if ($stroke) $ops .= $this->rgb($stroke) . ' RG ' . $this->n($width) . ' w ';
        $paint = $fill && $stroke ? 'B' : ($fill ? 'f' : 'S');
        $this->out($ops . sprintf('%s %s %s %s re %s',
            $this->n($x), $this->n($this->h - $y - $h), $this->n($w), $this->n($h), $paint));
    }

    /**
     * Place an image file (JPEG directly; PNG/GIF converted through GD when
     * it is available). Returns the drawn [width, height], or null when the
     * image cannot be used.
     */
    public function image(string $file, float $x, float $y, float $maxW, float $maxH): ?array {
        $key = 'Im' . substr(md5($file), 0, 8);
        if (!isset($this->images[$key])) {
            $img = $this->loadImage($file);
            if (!$img) return null;
            $this->images[$key] = $img;
        }
        [, $iw, $ih] = $this->images[$key];
        $scale = min($maxW / $iw, $maxH / $ih);
        $w = $iw * $scale;
        $h = $ih * $scale;
        $this->out(sprintf('q %s 0 0 %s %s %s cm /%s Do Q',
            $this->n($w), $this->n($h), $this->n($x), $this->n($this->h - $y - $h), $key));
        return [$w, $h];
    }

    private function loadImage(string $file): ?array {
        if (!is_file($file)) return null;
        $info = @getimagesize($file);
        if (!$info) return null;

        if ($info[2] === IMAGETYPE_JPEG) {
            $channels = (int)($info['channels'] ?? 3);
            if ($channels === 4) return null;   // CMYK JPEGs need special handling; skip rather than mis-render
            return [file_get_contents($file), (int)$info[0], (int)$info[1], $channels === 1 ? 'DeviceGray' : 'DeviceRGB'];
        }

        // Anything else: flatten onto white and re-encode as JPEG
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return null;
        $src = @imagecreatefromstring((string)file_get_contents($file));
        if (!$src) return null;
        $w   = imagesx($src);
        $h   = imagesy($src);
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
        ob_start();
        imagejpeg($dst, null, 92);
        $data = (string)ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);
        return $data !== '' ? [$data, $w, $h, 'DeviceRGB'] : null;
    }

    /* ── Output ────────────────────────────────────────────────────── */

    public function download(string $filename): void {
        $data = $this->build();
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $filename) . '"');
        header('Content-Length: ' . strlen($data));
        header('Cache-Control: private, max-age=0, must-revalidate');
        echo $data;
    }

    public function build(): string {
        if (!$this->pages) $this->addPage();

        $objects = [];   // object number => body
        $n = 3;          // 1 catalog, 2 page tree

        $fontRefs = '';
        foreach (self::FONTS as $key => $base) {
            $objects[$n] = '<< /Type /Font /Subtype /Type1 /BaseFont /' . $base . ' /Encoding /WinAnsiEncoding >>';
            $fontRefs   .= '/F' . $key . ' ' . $n . ' 0 R ';
            $n++;
        }

        $imageRefs = '';
        foreach ($this->images as $key => [$data, $iw, $ih, $cs]) {
            $objects[$n] = '<< /Type /XObject /Subtype /Image /Width ' . $iw . ' /Height ' . $ih
                         . ' /ColorSpace /' . $cs . ' /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($data)
                         . " >>\nstream\n" . $data . "\nendstream";
            $imageRefs  .= '/' . $key . ' ' . $n . ' 0 R ';
            $n++;
        }

        $resources = '<< /ProcSet [/PDF /Text /ImageB /ImageC] /Font << ' . $fontRefs . '>>'
                   . ($imageRefs !== '' ? ' /XObject << ' . $imageRefs . '>>' : '') . ' >>';

        $kids = [];
        foreach ($this->pages as $content) {
            $stream = $content;
            $filter = '';
            if (function_exists('gzcompress')) {
                $packed = gzcompress($content, 6);
                if ($packed !== false) { $stream = $packed; $filter = ' /Filter /FlateDecode'; }
            }
            $objects[$n] = '<< /Length ' . strlen($stream) . $filter . " >>\nstream\n" . $stream . "\nendstream";
            $contentNo   = $n++;

            $objects[$n] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . $this->n($this->w) . ' ' . $this->n($this->h) . ']'
                         . ' /Resources ' . $resources . ' /Contents ' . $contentNo . ' 0 R >>';
            $kids[] = $n++ . ' 0 R';
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';

        $infoNo = $n;
        $objects[$infoNo] = '<< /Title (' . $this->esc($this->enc($this->title)) . ')'
                          . ' /Author (' . $this->esc($this->enc($this->author)) . ')'
                          . ' /Producer (Primelink Management System)'
                          . ' /CreationDate (D:' . date('YmdHis') . ') >>';
        ksort($objects);

        $pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= $num . " 0 obj\n" . $body . "\nendobj\n";
        }

        $xref = strlen($pdf);
        $size = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . $size . ' /Root 1 0 R /Info ' . $infoNo . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";

        return $pdf;
    }

    /* ── Internals ─────────────────────────────────────────────────── */

    /** UTF-8 to the Windows-1252 bytes the standard fonts use. */
    private function enc(string $s): string {
        if ($s === '') return '';
        if (function_exists('mb_convert_encoding')) {
            $r = @mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
            if (is_string($r)) return $r;
        }
        if (function_exists('iconv')) {
            $r = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
            if (is_string($r)) return $r;
        }
        return preg_replace('/[^\x20-\x7E]/', '?', $s);
    }

    private function encWidth(string $e, float $size, string $font): float {
        $table = $font === 'B' ? self::BOLD : self::REGULAR;
        $sum   = 0;
        $len   = strlen($e);
        for ($i = 0; $i < $len; $i++) {
            $c    = ord($e[$i]);
            $sum += $table[$c] ?? (self::EXTRA[$c] ?? 556);
        }
        return $sum * $size / 1000;
    }

    private function esc(string $s): string {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $s);
    }

    private function rgb(array $c): string {
        return $this->n($c[0]) . ' ' . $this->n($c[1]) . ' ' . $this->n($c[2]);
    }

    private function n(float $v): string {
        $s = rtrim(rtrim(sprintf('%.3F', $v), '0'), '.');
        return ($s === '' || $s === '-0') ? '0' : $s;
    }

    /** Helvetica advance widths (1/1000 em) for characters 32–126. */
    private const REGULAR = [
        32 => 278, 33 => 278, 34 => 355, 35 => 556, 36 => 556, 37 => 889, 38 => 667, 39 => 191,
        40 => 333, 41 => 333, 42 => 389, 43 => 584, 44 => 278, 45 => 333, 46 => 278, 47 => 278,
        48 => 556, 49 => 556, 50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
        56 => 556, 57 => 556, 58 => 278, 59 => 278, 60 => 584, 61 => 584, 62 => 584, 63 => 556,
        64 => 1015, 65 => 667, 66 => 667, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
        72 => 722, 73 => 278, 74 => 500, 75 => 667, 76 => 556, 77 => 833, 78 => 722, 79 => 778,
        80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722, 86 => 667, 87 => 944,
        88 => 667, 89 => 667, 90 => 611, 91 => 278, 92 => 278, 93 => 278, 94 => 469, 95 => 556,
        96 => 333, 97 => 556, 98 => 556, 99 => 500, 100 => 556, 101 => 556, 102 => 278, 103 => 556,
        104 => 556, 105 => 222, 106 => 222, 107 => 500, 108 => 222, 109 => 833, 110 => 556, 111 => 556,
        112 => 556, 113 => 556, 114 => 333, 115 => 500, 116 => 278, 117 => 556, 118 => 500, 119 => 722,
        120 => 500, 121 => 500, 122 => 500, 123 => 334, 124 => 260, 125 => 334, 126 => 584,
    ];

    /** Helvetica-Bold advance widths for characters 32–126. */
    private const BOLD = [
        32 => 278, 33 => 333, 34 => 474, 35 => 556, 36 => 556, 37 => 889, 38 => 722, 39 => 238,
        40 => 333, 41 => 333, 42 => 389, 43 => 584, 44 => 278, 45 => 333, 46 => 278, 47 => 278,
        48 => 556, 49 => 556, 50 => 556, 51 => 556, 52 => 556, 53 => 556, 54 => 556, 55 => 556,
        56 => 556, 57 => 556, 58 => 333, 59 => 333, 60 => 584, 61 => 584, 62 => 584, 63 => 611,
        64 => 975, 65 => 722, 66 => 722, 67 => 722, 68 => 722, 69 => 667, 70 => 611, 71 => 778,
        72 => 722, 73 => 278, 74 => 556, 75 => 722, 76 => 611, 77 => 833, 78 => 722, 79 => 778,
        80 => 667, 81 => 778, 82 => 722, 83 => 667, 84 => 611, 85 => 722, 86 => 667, 87 => 944,
        88 => 667, 89 => 667, 90 => 611, 91 => 333, 92 => 278, 93 => 333, 94 => 584, 95 => 556,
        96 => 333, 97 => 556, 98 => 611, 99 => 556, 100 => 611, 101 => 556, 102 => 333, 103 => 611,
        104 => 611, 105 => 278, 106 => 278, 107 => 556, 108 => 278, 109 => 889, 110 => 611, 111 => 611,
        112 => 611, 113 => 611, 114 => 389, 115 => 556, 116 => 333, 117 => 611, 118 => 556, 119 => 778,
        120 => 556, 121 => 556, 122 => 500, 123 => 389, 124 => 280, 125 => 389, 126 => 584,
    ];

    /** Common Windows-1252 characters above 126 (regular weights; bold is close enough). */
    private const EXTRA = [
        128 => 556, 133 => 1000, 145 => 222, 146 => 222, 147 => 333, 148 => 333, 149 => 350,
        150 => 556, 151 => 1000, 160 => 278, 169 => 737, 174 => 737, 176 => 400, 183 => 278,
    ];
}
