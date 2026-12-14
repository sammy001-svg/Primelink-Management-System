<?php
/**
 * Excel (.xlsx) writer — Primelink Management System
 *
 * Builds a genuine Excel workbook with no PHP extensions or libraries beyond
 * what every install has: the .xlsx container is a zip written by hand here,
 * deflated with zlib when available and stored otherwise. (The zip extension
 * is switched off on a stock XAMPP, so it cannot be relied on.)
 *
 * Covers what statements need: text, numbers, formulas with their values,
 * fonts, fills, borders, alignment, number formats, merged cells, column
 * widths, row heights, frozen panes, repeated print titles and page setup.
 *
 *   $book  = new XlsxWriter();
 *   $sheet = $book->addSheet('August 2026');
 *   $sheet->set(1, 1, 'Hello', ['bold' => true]);
 *   $sheet->set(2, 1, ['f' => 'SUM(A3:A9)', 'v' => 42.0], ['numfmt' => 'money']);
 *   $book->download('statement.xlsx');
 */

final class XlsxSheet {
    public array $cells   = [];   // [row][col] => ['v' => mixed, 's' => style id]
    public array $widths  = [];   // col => width in characters
    public array $heights = [];   // row => height in points
    public array $merges  = [];
    public ?array $freeze = null; // [row, col] of the first cell that scrolls
    public array $setup   = [
        'landscape'  => true,
        'paper'      => 9,        // 9 = A4
        'fit_width'  => true,
        'title_rows' => null,     // [first, last] rows repeated on every printed page
        'footer'     => '',
        'gridlines'  => false,
    ];

    public function __construct(private XlsxWriter $book, public string $name) {}

    /** Put a value in a cell. A value of ['f' => formula, 'v' => cached value] is a formula. */
    public function set(int $row, int $col, mixed $value, array $style = []): self {
        $this->cells[$row][$col] = ['v' => $value, 's' => $this->book->style($style)];
        return $this;
    }

    /** Merge a block. The style is applied to every cell in it, so borders run all the way round. */
    public function merge(int $r1, int $c1, int $r2, int $c2, array $style = []): self {
        if ($r1 === $r2 && $c1 === $c2) return $this;
        $this->merges[] = XlsxWriter::ref($r1, $c1) . ':' . XlsxWriter::ref($r2, $c2);
        if ($style) {
            for ($r = $r1; $r <= $r2; $r++) {
                for ($c = $c1; $c <= $c2; $c++) {
                    if (!isset($this->cells[$r][$c])) $this->set($r, $c, null, $style);
                }
            }
        }
        return $this;
    }

    public function width(int $col, float $chars): self { $this->widths[$col] = $chars; return $this; }
    public function height(int $row, float $points): self { $this->heights[$row] = $points; return $this; }
    public function freeze(int $row, int $col): self { $this->freeze = [$row, $col]; return $this; }
}

final class XlsxWriter {
    /** Number formats by name. Custom formats get ids from 164. */
    private const FORMATS = [
        'money' => '#,##0.00;(#,##0.00);"-"',
        'int'   => '#,##0',
        'text'  => '@',
    ];

    /** @var XlsxSheet[] */
    private array $sheets  = [];
    private array $fonts   = [];
    private array $fills   = [];
    private array $borders = [];
    private array $formats = [];
    private array $xfs     = [];

    public string $title   = '';
    public string $creator = '';

    public function __construct() {
        $this->style([]);   // style 0: the workbook default
    }

    public function addSheet(string $name): XlsxSheet {
        $name = trim(preg_replace('/[\[\]\:\*\?\/\\\\]/', ' ', $name)) ?: 'Sheet' . (count($this->sheets) + 1);
        $sheet = new XlsxSheet($this, mb_substr($name, 0, 31));
        $this->sheets[] = $sheet;
        return $sheet;
    }

    /** "A1"-style reference, 1-based row and column. */
    public static function ref(int $row, int $col): string {
        return self::col($col) . $row;
    }

    public static function col(int $col): string {
        $s = '';
        while ($col > 0) {
            $m   = ($col - 1) % 26;
            $s   = chr(65 + $m) . $s;
            $col = intdiv($col - 1, 26);
        }
        return $s;
    }

    /**
     * A style id for a set of options, shared between cells that look alike.
     *   bold, italic, size, color (hex), font
     *   fill (hex)
     *   border: 'all' | 'outline' | ['top' => 'thin', 'bottom' => 'double', …]
     *   border_color (hex)
     *   numfmt: 'money' | 'int' | 'text' | a format code
     *   align: left | center | right,  valign: top | center | bottom
     *   wrap, indent
     */
    public function style(array $s): int {
        $font = [
            'b'     => !empty($s['bold']),
            'i'     => !empty($s['italic']),
            'sz'    => (float)($s['size'] ?? 10),
            'color' => strtoupper((string)($s['color'] ?? '1F2937')),
            'name'  => (string)($s['font'] ?? 'Calibri'),
        ];
        $fontId = $this->intern($this->fonts, $font);

        $fillId = 0;
        if (!empty($s['fill'])) $fillId = $this->intern($this->fills, strtoupper((string)$s['fill'])) + 2;

        $borderId = 0;
        if (!empty($s['border'])) {
            $b = $s['border'];
            if ($b === 'all' || $b === 'outline') $b = ['left' => 'thin', 'right' => 'thin', 'top' => 'thin', 'bottom' => 'thin'];
            $sides = [];
            foreach (['left', 'right', 'top', 'bottom'] as $side) {
                if (!empty($b[$side])) $sides[$side] = (string)$b[$side];
            }
            if ($sides) {
                $sides['color'] = strtoupper((string)($s['border_color'] ?? '9CA3AF'));
                $borderId = $this->intern($this->borders, $sides) + 1;
            }
        }

        $fmtId = 0;
        if (!empty($s['numfmt'])) {
            $code  = self::FORMATS[$s['numfmt']] ?? (string)$s['numfmt'];
            $fmtId = $code === '@' ? 49 : $this->intern($this->formats, $code) + 164;
        }

        $xf = [
            'font'   => $fontId,
            'fill'   => $fillId,
            'border' => $borderId,
            'fmt'    => $fmtId,
            'h'      => $s['align'] ?? null,
            'v'      => $s['valign'] ?? 'center',
            'wrap'   => !empty($s['wrap']),
            'indent' => (int)($s['indent'] ?? 0),
        ];
        return $this->intern($this->xfs, $xf);
    }

    private function intern(array &$list, mixed $item): int {
        $key = json_encode($item);
        if (!isset($list[$key])) $list[$key] = count($list);
        return $list[$key];
    }

    /* ── Output ────────────────────────────────────────────────────── */

    /** Send the workbook to the browser as a download. */
    public function download(string $filename): void {
        $data = $this->build();
        while (ob_get_level() > 0) ob_end_clean();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $filename) . '"');
        header('Content-Length: ' . strlen($data));
        header('Cache-Control: private, max-age=0, must-revalidate');
        echo $data;
    }

    /** The .xlsx file as a string. */
    public function build(): string {
        if (!$this->sheets) $this->addSheet('Sheet1');

        $files = [
            '[Content_Types].xml'        => $this->contentTypes(),
            '_rels/.rels'                => $this->rootRels(),
            'docProps/core.xml'          => $this->coreProps(),
            'docProps/app.xml'           => $this->appProps(),
            'xl/workbook.xml'            => $this->workbook(),
            'xl/_rels/workbook.xml.rels' => $this->workbookRels(),
            'xl/styles.xml'              => $this->styles(),
        ];
        foreach ($this->sheets as $i => $sheet) {
            $files['xl/worksheets/sheet' . ($i + 1) . '.xml'] = $this->sheetXml($sheet);
        }
        return XlsxZip::build($files);
    }

    private static function x(?string $s): string {
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$s);
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private const HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    private const NS   = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const RNS  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private function contentTypes(): string {
        $x = self::HEAD . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
           . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
           . '<Default Extension="xml" ContentType="application/xml"/>'
           . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
           . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
           . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
           . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>';
        foreach ($this->sheets as $i => $s) {
            $x .= '<Override PartName="/xl/worksheets/sheet' . ($i + 1) . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return $x . '</Types>';
    }

    private function rootRels(): string {
        return self::HEAD . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';
    }

    private function coreProps(): string {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        return self::HEAD . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
            . 'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" '
            . 'xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::x($this->title) . '</dc:title>'
            . '<dc:creator>' . self::x($this->creator) . '</dc:creator>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '</cp:coreProperties>';
    }

    private function appProps(): string {
        return self::HEAD . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            . '<Application>Primelink Management System</Application></Properties>';
    }

    private function workbook(): string {
        $sheets = '';
        $names  = '';
        foreach ($this->sheets as $i => $s) {
            $sheets .= '<sheet name="' . self::x($s->name) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
            if ($s->setup['title_rows']) {
                [$a, $b] = $s->setup['title_rows'];
                $quoted  = "'" . str_replace("'", "''", $s->name) . "'";
                $names  .= '<definedName name="_xlnm.Print_Titles" localSheetId="' . $i . '">'
                         . self::x($quoted . '!$' . $a . ':$' . $b) . '</definedName>';
            }
        }
        return self::HEAD . '<workbook xmlns="' . self::NS . '" xmlns:r="' . self::RNS . '">'
            . '<workbookPr/><bookViews><workbookView/></bookViews>'
            . '<sheets>' . $sheets . '</sheets>'
            . ($names !== '' ? '<definedNames>' . $names . '</definedNames>' : '')
            . '<calcPr calcId="191029" fullCalcOnLoad="1"/>'
            . '</workbook>';
    }

    private function workbookRels(): string {
        $x = self::HEAD . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($this->sheets as $i => $s) {
            $x .= '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . ($i + 1) . '.xml"/>';
        }
        $x .= '<Relationship Id="rId' . (count($this->sheets) + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        return $x . '</Relationships>';
    }

    private function styles(): string {
        $x = self::HEAD . '<styleSheet xmlns="' . self::NS . '">';

        if ($this->formats) {
            $x .= '<numFmts count="' . count($this->formats) . '">';
            foreach ($this->formats as $code => $i) {
                $x .= '<numFmt numFmtId="' . ($i + 164) . '" formatCode="' . self::x($code) . '"/>';
            }
            $x .= '</numFmts>';
        }

        $x .= '<fonts count="' . count($this->fonts) . '">';
        foreach (array_keys($this->fonts) as $key) {
            $f  = json_decode($key, true);
            $x .= '<font>' . ($f['b'] ? '<b/>' : '') . ($f['i'] ? '<i/>' : '')
                . '<sz val="' . $f['sz'] . '"/><color rgb="FF' . $f['color'] . '"/>'
                . '<name val="' . self::x($f['name']) . '"/><family val="2"/></font>';
        }
        $x .= '</fonts>';

        $x .= '<fills count="' . (count($this->fills) + 2) . '">'
            . '<fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>';
        foreach (array_keys($this->fills) as $key) {
            $rgb = json_decode($key, true);
            $x  .= '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $rgb . '"/><bgColor indexed="64"/></patternFill></fill>';
        }
        $x .= '</fills>';

        $x .= '<borders count="' . (count($this->borders) + 1) . '"><border><left/><right/><top/><bottom/><diagonal/></border>';
        foreach (array_keys($this->borders) as $key) {
            $b  = json_decode($key, true);
            $x .= '<border>';
            foreach (['left', 'right', 'top', 'bottom'] as $side) {
                $x .= isset($b[$side])
                    ? '<' . $side . ' style="' . $b[$side] . '"><color rgb="FF' . $b['color'] . '"/></' . $side . '>'
                    : '<' . $side . '/>';
            }
            $x .= '<diagonal/></border>';
        }
        $x .= '</borders>';

        $x .= '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>';

        $x .= '<cellXfs count="' . count($this->xfs) . '">';
        foreach (array_keys($this->xfs) as $key) {
            $s  = json_decode($key, true);
            $x .= '<xf numFmtId="' . $s['fmt'] . '" fontId="' . $s['font'] . '" fillId="' . $s['fill'] . '" borderId="' . $s['border'] . '" xfId="0"'
                . ($s['fmt'] ? ' applyNumberFormat="1"' : '') . ' applyFont="1"'
                . ($s['fill'] ? ' applyFill="1"' : '') . ($s['border'] ? ' applyBorder="1"' : '')
                . ' applyAlignment="1"><alignment'
                . ($s['h'] ? ' horizontal="' . $s['h'] . '"' : '')
                . ' vertical="' . $s['v'] . '"'
                . ($s['wrap'] ? ' wrapText="1"' : '')
                . ($s['indent'] ? ' indent="' . $s['indent'] . '"' : '')
                . '/></xf>';
        }
        $x .= '</cellXfs>';

        return $x . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    }

    private function sheetXml(XlsxSheet $s): string {
        $maxRow = $s->cells ? max(array_keys($s->cells)) : 1;
        $maxCol = 1;
        foreach ($s->cells as $cols) if ($cols) $maxCol = max($maxCol, max(array_keys($cols)));
        if ($s->widths) $maxCol = max($maxCol, max(array_keys($s->widths)));

        $x = self::HEAD . '<worksheet xmlns="' . self::NS . '" xmlns:r="' . self::RNS . '">'
           . '<sheetPr><pageSetUpPr fitToPage="' . ($s->setup['fit_width'] ? 1 : 0) . '"/></sheetPr>'
           . '<dimension ref="A1:' . self::ref($maxRow, $maxCol) . '"/>';

        // Frozen headings
        $x .= '<sheetViews><sheetView workbookViewId="0"' . ($s->setup['gridlines'] ? '' : ' showGridLines="0"') . '>';
        if ($s->freeze) {
            [$fr, $fc] = $s->freeze;
            $ySplit = $fr - 1;
            $xSplit = $fc - 1;
            if ($ySplit > 0 || $xSplit > 0) {
                $pane = $ySplit > 0 && $xSplit > 0 ? 'bottomRight' : ($ySplit > 0 ? 'bottomLeft' : 'topRight');
                $tl   = self::ref($fr, $fc);
                $x   .= '<pane' . ($xSplit > 0 ? ' xSplit="' . $xSplit . '"' : '') . ($ySplit > 0 ? ' ySplit="' . $ySplit . '"' : '')
                      . ' topLeftCell="' . $tl . '" activePane="' . $pane . '" state="frozen"/>'
                      . '<selection pane="' . $pane . '" activeCell="' . $tl . '" sqref="' . $tl . '"/>';
            }
        }
        $x .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>';

        if ($s->widths) {
            ksort($s->widths);
            $x .= '<cols>';
            foreach ($s->widths as $c => $w) {
                $x .= '<col min="' . $c . '" max="' . $c . '" width="' . round($w, 2) . '" customWidth="1"/>';
            }
            $x .= '</cols>';
        }

        $x .= '<sheetData>';
        $rows = $s->cells;
        foreach (array_keys($s->heights) as $r) if (!isset($rows[$r])) $rows[$r] = [];
        ksort($rows);
        foreach ($rows as $r => $cols) {
            ksort($cols);
            $x .= '<row r="' . $r . '"' . (isset($s->heights[$r]) ? ' ht="' . round($s->heights[$r], 2) . '" customHeight="1"' : '') . '>';
            foreach ($cols as $c => $cell) {
                $x .= $this->cellXml(self::ref($r, $c), $cell['v'], $cell['s']);
            }
            $x .= '</row>';
        }
        $x .= '</sheetData>';

        if ($s->merges) {
            $x .= '<mergeCells count="' . count($s->merges) . '">';
            foreach ($s->merges as $m) $x .= '<mergeCell ref="' . $m . '"/>';
            $x .= '</mergeCells>';
        }

        $x .= '<printOptions horizontalCentered="1"/>'
            . '<pageMargins left="0.25" right="0.25" top="0.4" bottom="0.45" header="0.2" footer="0.2"/>'
            . '<pageSetup paperSize="' . (int)$s->setup['paper'] . '" orientation="' . ($s->setup['landscape'] ? 'landscape' : 'portrait') . '"'
            . ($s->setup['fit_width'] ? ' fitToWidth="1" fitToHeight="0"' : '') . '/>';

        if ($s->setup['footer'] !== '') {
            // In header/footer codes "&" starts a command, so a literal one is doubled
            $text = str_replace('&', '&&', $s->setup['footer']);
            $x   .= '<headerFooter><oddFooter>' . self::x('&L&8' . $text . '&R&8Page &P of &N') . '</oddFooter></headerFooter>';
        }

        return $x . '</worksheet>';
    }

    private function cellXml(string $ref, mixed $v, int $style): string {
        $s = $style ? ' s="' . $style . '"' : '';

        if (is_array($v) && isset($v['f'])) {
            $cached = $v['v'] ?? null;
            $val    = is_int($cached) || is_float($cached) ? '<v>' . self::num($cached) . '</v>' : '';
            return '<c r="' . $ref . '"' . $s . '><f>' . self::x(ltrim((string)$v['f'], '=')) . '</f>' . $val . '</c>';
        }
        if ($v === null || $v === '') return '<c r="' . $ref . '"' . $s . '/>';
        if (is_int($v) || is_float($v)) return '<c r="' . $ref . '"' . $s . '><v>' . self::num($v) . '</v></c>';
        if (is_bool($v)) return '<c r="' . $ref . '"' . $s . ' t="b"><v>' . ($v ? 1 : 0) . '</v></c>';

        return '<c r="' . $ref . '"' . $s . ' t="inlineStr"><is><t xml:space="preserve">' . self::x((string)$v) . '</t></is></c>';
    }

    private static function num(int|float $v): string {
        if (is_int($v)) return (string)$v;
        if (!is_finite($v)) return '0';
        $s = rtrim(rtrim(sprintf('%.6F', round($v, 6)), '0'), '.');
        return $s === '-0' ? '0' : $s;
    }
}

/**
 * Just enough of the zip format to package an .xlsx: local headers, file
 * data (deflated with zlib when it is there, stored when not), the central
 * directory and its end record.
 */
final class XlsxZip {
    public static function build(array $files): string {
        $out     = '';
        $central = '';
        $count   = 0;

        $t       = getdate();
        $dosTime = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
        $dosDate = (max(0, $t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];

        foreach ($files as $name => $data) {
            $data   = (string)$data;
            $crc    = crc32($data);
            $size   = strlen($data);
            $packed = function_exists('gzdeflate') ? gzdeflate($data, 6) : false;
            $method = $packed !== false ? 8 : 0;
            $body   = $packed !== false ? $packed : $data;
            $offset = strlen($out);

            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, $dosTime, $dosDate,
                         $crc, strlen($body), $size, strlen($name), 0)
                  . $name . $body;

            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $method, $dosTime, $dosDate,
                             $crc, strlen($body), $size, strlen($name), 0, 0, 0, 0, 0, $offset)
                      . $name;
            $count++;
        }

        return $out . $central
             . pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($out), 0);
    }
}
