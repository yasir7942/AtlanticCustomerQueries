<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Minimal Excel (.xlsx) writer with no dependencies beyond zlib: one worksheet, a bold frozen
 * header row with filters, real numbers and dates, and text cells. Text is always stored as
 * text (never as a formula), so spreadsheet formula injection is not possible.
 *
 * The ZIP container is written by hand, so the "zip" PHP extension is not required.
 */
final class XlsxWriter
{
    private const MAX_CELL_TEXT = 32767;
    private const STYLE_HEADER = 1;
    private const STYLE_DATE = 2;

    /** @var resource rows of sheet XML, kept in a temp stream so large exports stay off the PHP heap */
    private $rows;
    private int $rowCount = 0;
    private int $colCount = 0;
    /** @var array<int,int> column index => widest value (characters) */
    private array $widths = [];

    public function __construct(private string $sheetName = 'Sheet1')
    {
        $this->sheetName = mb_substr(preg_replace('#[\\\\/?*\[\]:]#', ' ', $sheetName) ?: 'Sheet1', 0, 31);
        $this->rows = fopen('php://temp/maxmemory:8388608', 'w+b');
    }

    /** @param list<string> $cells */
    public function addHeader(array $cells): void
    {
        $this->writeRow($cells, self::STYLE_HEADER);
    }

    /** @param list<int|float|string|\DateTimeInterface|null> $cells */
    public function addRow(array $cells): void
    {
        $this->writeRow($cells, 0);
    }

    /** The finished workbook as .xlsx bytes. */
    public function build(): string
    {
        $lastCol = self::column(max(1, $this->colCount) - 1);
        $lastRow = max(1, $this->rowCount);
        $range = 'A1:' . $lastCol . $lastRow;

        $cols = '';
        foreach ($this->widths as $i => $w) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . min(60, max(8, $w + 2)) . '" customWidth="1"/>';
        }
        $sheetHead = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . '<sheetFormatPr defaultRowHeight="15"/>'
            . ($cols !== '' ? '<cols>' . $cols . '</cols>' : '')
            . '<sheetData>';
        $sheetTail = '</sheetData>' . ($this->rowCount > 0 ? '<autoFilter ref="' . $range . '"/>' : '') . '</worksheet>';

        $sheet = fopen('php://temp/maxmemory:8388608', 'w+b');
        fwrite($sheet, $sheetHead);
        rewind($this->rows);
        stream_copy_to_stream($this->rows, $sheet);
        fwrite($sheet, $sheetTail);

        $name = self::xml($this->sheetName);
        $quotedName = "'" . str_replace("'", "''", $this->sheetName) . "'";
        $absRange = '$A$1:$' . $lastCol . '$' . $lastRow;

        $zip = new ZipBuilder();
        $zip->addString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>');
        $zip->addString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . $name . '" sheetId="1" r:id="rId1"/></sheets>'
            . ($this->rowCount > 0 ? '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">' . self::xml($quotedName . '!' . $absRange) . '</definedName></definedNames>' : '')
            . '</workbook>');
        $zip->addString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        $zip->addString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy-mm-dd hh:mm"/></numFmts>'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDBE6FE"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');
        $zip->addStream('xl/worksheets/sheet1.xml', $sheet);
        fclose($sheet);
        return $zip->finish();
    }

    /** Column letters for a 0-based index: 0 => A, 25 => Z, 26 => AA. */
    public static function column(int $index): string
    {
        $s = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }
        return $s;
    }

    private function writeRow(array $cells, int $style): void
    {
        $r = ++$this->rowCount;
        $xml = '<row r="' . $r . '">';
        foreach (array_values($cells) as $i => $v) {
            $ref = self::column($i) . $r;
            $this->colCount = max($this->colCount, $i + 1);
            $s = $style ? ' s="' . $style . '"' : '';
            if ($v === null || $v === '') {
                if ($style) {
                    $xml .= '<c r="' . $ref . '"' . $s . '/>';
                }
                continue;
            }
            if ($v instanceof \DateTimeInterface) {
                // Excel serial date of the wall-clock time shown (no time zone in Excel).
                $wall = new \DateTimeImmutable($v->format('Y-m-d H:i:s'), new \DateTimeZone('UTC'));
                $serial = $wall->getTimestamp() / 86400 + 25569;
                $xml .= '<c r="' . $ref . '" s="' . self::STYLE_DATE . '"><v>' . round($serial, 8) . '</v></c>';
                $this->width($i, 16);
            } elseif (is_int($v) || is_float($v)) {
                $text = (string) $v;
                $xml .= '<c r="' . $ref . '"' . $s . '><v>' . $text . '</v></c>';
                $this->width($i, strlen($text));
            } else {
                $text = self::clean((string) $v);
                $xml .= '<c r="' . $ref . '"' . $s . ' t="inlineStr"><is><t xml:space="preserve">' . self::xml($text) . '</t></is></c>';
                $longestLine = max(array_map('mb_strlen', explode("\n", $text)));
                $this->width($i, $style === self::STYLE_HEADER ? $longestLine + 3 : $longestLine);
            }
        }
        fwrite($this->rows, $xml . '</row>');
    }

    private function width(int $col, int $chars): void
    {
        $this->widths[$col] = max($this->widths[$col] ?? 0, $chars);
    }

    /** Valid UTF-8, only characters XML allows, within Excel's cell limit. */
    private static function clean(string $s): string
    {
        $s = mb_scrub($s, 'UTF-8');
        $s = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s);
        $s = str_replace("\r\n", "\n", $s);
        return mb_strlen($s) > self::MAX_CELL_TEXT ? mb_substr($s, 0, self::MAX_CELL_TEXT - 1) . '…' : $s;
    }

    private static function xml(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
