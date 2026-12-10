<?php
/**
 * SimpleXlsxReader
 * 
 * Standalone, lightweight, zero-dependency OpenXML (.xlsx) Reader for PHP.
 * Works with native PHP ZipArchive & SimpleXML / XMLReader.
 * Designed for PT. BPR Bank Wonosobo (Perseroda).
 */
class SimpleXlsxReader
{
    private $zip;
    private $sharedStrings = [];
    private $sheetMap = []; // [sheetName => sheetXmlPath]
    private $sheetStates = []; // [sheetName => 'visible'|'hidden'|'veryHidden']
    private $refErrors = []; // [sheetName => ['H10', ...]]

    public function __construct(string $filePath)
    {
        if (!file_exists($filePath)) {
            throw new Exception("File tidak ditemukan: $filePath");
        }

        if (!class_exists('ZipArchive')) {
            throw new Exception("Ekstensi PHP ZipArchive tidak aktif.");
        }

        $this->zip = new ZipArchive();
        $res = $this->zip->open($filePath);
        if ($res !== true) {
            throw new Exception("Gagal membuka file Excel (.xlsx). Kode error: $res");
        }

        $this->parseSharedStrings();
        $this->parseWorkbook();
    }

    public function __destruct()
    {
        if ($this->zip) {
            $this->zip->close();
        }
    }

    /**
     * Membaca tabel sharedStrings.xml
     */
    private function parseSharedStrings(): void
    {
        $content = $this->zip->getFromName('xl/sharedStrings.xml');
        if (!$content) {
            return;
        }

        $xml = simplexml_load_string($content, 'SimpleXMLElement', LIBXML_COMPACT | LIBXML_NOERROR);
        if (!$xml) {
            return;
        }

        foreach ($xml->si as $si) {
            if (isset($si->t)) {
                $this->sharedStrings[] = (string) $si->t;
            } elseif (isset($si->r)) {
                $text = '';
                foreach ($si->r as $r) {
                    $text .= (string) $r->t;
                }
                $this->sharedStrings[] = $text;
            } else {
                $this->sharedStrings[] = '';
            }
        }
    }

    /**
     * Memetakan nama sheet ke file XML-nya
     */
    private function parseWorkbook(): void
    {
        $wbXml = $this->zip->getFromName('xl/workbook.xml');
        $wbRelsXml = $this->zip->getFromName('xl/_rels/workbook.xml.rels');

        if (!$wbXml) {
            throw new Exception("File Excel tidak valid (xl/workbook.xml tidak ditemukan).");
        }

        // Parse relations
        $rels = [];
        if ($wbRelsXml) {
            $relsDoc = simplexml_load_string($wbRelsXml, 'SimpleXMLElement', LIBXML_COMPACT | LIBXML_NOERROR);
            if ($relsDoc) {
                foreach ($relsDoc->Relationship as $rel) {
                    $rId = (string) $rel['Id'];
                    $target = ltrim((string) $rel['Target'], '/');
                    if (strpos($target, 'xl/') !== 0) {
                        $target = 'xl/' . $target;
                    }
                    $rels[$rId] = $target;
                }
            }
        }

        $wbDoc = simplexml_load_string($wbXml, 'SimpleXMLElement', LIBXML_COMPACT | LIBXML_NOERROR);
        if (!$wbDoc || !isset($wbDoc->sheets->sheet)) {
            throw new Exception("Struktur sheet pada file Excel tidak valid.");
        }

        $idx = 1;
        foreach ($wbDoc->sheets->sheet as $s) {
            $name = (string) $s['name'];
            $rId = '';
            $rAttrs = $s->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            if (isset($rAttrs['id'])) {
                $rId = (string) $rAttrs['id'];
            }
            if ($rId === '') {
                $rAttrs2 = $s->attributes('r', true);
                if (isset($rAttrs2['id'])) {
                    $rId = (string) $rAttrs2['id'];
                }
            }
            
            $targetPath = $rels[$rId] ?? "xl/worksheets/sheet{$idx}.xml";
            $trimmedName = trim($name);
            $this->sheetMap[$trimmedName] = ltrim($targetPath, '/');
            $state = strtolower(trim((string) $s['state']));
            $this->sheetStates[$trimmedName] = $state !== '' ? $state : 'visible';
            $idx++;
        }
    }

    /**
     * Mengambil daftar nama sheet yang ada di file Excel
     */
    public function getSheetNames(): array
    {
        return array_keys($this->sheetMap);
    }

    /**
     * Memeriksa apakah sheet tertentu ada (case-insensitive check)
     */
    public function hasSheet(string $sheetName): bool
    {
        $search = mb_strtoupper(trim($sheetName));
        foreach (array_keys($this->sheetMap) as $name) {
            if (mb_strtoupper(trim($name)) === $search) {
                return true;
            }
        }
        return false;
    }

    /**
     * Memeriksa apakah sheet berstatus hidden / veryHidden pada workbook
     */
    public function isSheetHidden(string $sheetName): bool
    {
        $search = mb_strtoupper(trim($sheetName));
        foreach ($this->sheetStates as $name => $state) {
            if (mb_strtoupper(trim($name)) === $search) {
                return in_array($state, ['hidden', 'veryhidden'], true);
            }
        }
        return false;
    }

    /**
     * Daftar referensi sel yang memiliki error #REF! pada sheet terakhir dibaca
     */
    public function getRefErrors(string $sheetName): array
    {
        $search = mb_strtoupper(trim($sheetName));
        foreach ($this->refErrors as $name => $cells) {
            if (mb_strtoupper(trim($name)) === $search) {
                return $cells;
            }
        }
        return [];
    }

    /**
     * Membaca seluruh data dalam sheet dalam bentuk matriks 2D (baris dan kolom index 1-based)
     */
    public function readSheetRaw(string $sheetName): array
    {
        $actualName = null;
        $search = mb_strtoupper(trim($sheetName));
        foreach ($this->sheetMap as $name => $path) {
            if (mb_strtoupper(trim($name)) === $search) {
                $actualName = $name;
                break;
            }
        }

        if (!$actualName || !isset($this->sheetMap[$actualName])) {
            return [];
        }

        $sheetXml = $this->zip->getFromName($this->sheetMap[$actualName]);
        if (!$sheetXml) {
            return [];
        }

        $doc = simplexml_load_string($sheetXml, 'SimpleXMLElement', LIBXML_COMPACT | LIBXML_NOERROR);
        if (!$doc || !isset($doc->sheetData->row)) {
            return [];
        }

        $rows = [];
        foreach ($doc->sheetData->row as $r) {
            $rowNum = (int) $r['r'];
            $rowData = [];

            foreach ($r->c as $c) {
                $cellRef = (string) $c['r'];
                $colLetters = preg_replace('/[0-9]/', '', $cellRef);
                $colNum = $this->colLetterToNumber($colLetters);

                $rawStr = isset($c->v) ? (string) $c->v : '';
                if ((string) $c['t'] === 'e' && strtoupper(trim($rawStr)) === '#REF!') {
                    $this->refErrors[$actualName][] = $cellRef;
                } elseif (isset($c->f) && stripos((string) $c->f, '#REF!') !== false) {
                    $this->refErrors[$actualName][] = $cellRef;
                }

                $val = $this->parseCellValue($c);
                $rowData[$colNum] = $val;
            }

            if (!empty($rowData)) {
                $rows[$rowNum] = $rowData;
            }
        }

        return $rows;
    }

    /**
     * Membaca sheet berformat tabel dengan baris header.
     * Mengembalikan array of associative arrays [ [ 'header_key' => 'val', ... ], ... ]
     * 
     * @param string $sheetName
     * @param int $headerRow Baris letak nama header (default 1)
     * @param int $dataStartRow Baris mulai data (default 3 untuk template dengan 2 baris header)
     */
    public function readSheetTable(string $sheetName, int $headerRow = 1, int $dataStartRow = 3): array
    {
        $rawRows = $this->readSheetRaw($sheetName);
        if (empty($rawRows) || !isset($rawRows[$headerRow])) {
            return [];
        }

        // Build header mapping
        $headers = [];
        foreach ($rawRows[$headerRow] as $colNum => $hVal) {
            $hKey = self::normalizeHeaderKey((string) $hVal);
            if ($hKey !== '') {
                $headers[$colNum] = $hKey;
            }
        }

        if (empty($headers)) {
            return [];
        }

        $result = [];
        foreach ($rawRows as $rNum => $cells) {
            if ($rNum < $dataStartRow) {
                continue;
            }

            $rowObj = [];
            $hasAnyValue = false;

            foreach ($headers as $colNum => $hKey) {
                $val = $cells[$colNum] ?? null;
                if ($val !== null && trim((string) $val) !== '') {
                    $hasAnyValue = true;
                }
                $rowObj[$hKey] = $val !== null ? trim((string) $val) : '';
            }

            // Simpan baris hanya jika ada data yang diisi
            if ($hasAnyValue) {
                $rowObj['_row_num'] = $rNum;
                $result[] = $rowObj;
            }
        }

        return $result;
    }

    /**
     * Membaca nilai dari elemen sel OpenXML
     */
    private function parseCellValue($c)
    {
        $type = (string) $c['t'];
        $val = isset($c->v) ? (string) $c->v : '';

        // Error cell (#REF!, #DIV/0!, #VALUE!, #NAME?, #N/A, #NUM!)
        if ($type === 'e') {
            return '';
        }

        // Shared string lookup
        if ($type === 's') {
            $idx = (int) $val;
            $str = $this->sharedStrings[$idx] ?? '';
            return self::cleanCellErrorToken($str);
        }

        // Inline string (supports <is><t> and rich <is><r><t>)
        if ($type === 'inlineStr' && isset($c->is)) {
            if (isset($c->is->t)) {
                return self::cleanCellErrorToken((string) $c->is->t);
            }
            if (isset($c->is->r)) {
                $text = '';
                foreach ($c->is->r as $r) {
                    $text .= (string) $r->t;
                }
                return self::cleanCellErrorToken($text);
            }
        }

        // Formula string result
        if ($type === 'str') {
            return self::cleanCellErrorToken($val);
        }

        // Boolean
        if ($type === 'b') {
            return $val === '1';
        }

        return self::cleanCellErrorToken($val);
    }

    /**
     * Bersihkan token error Excel (#REF!, #N/A, NaN, dll) menjadi string kosong
     */
    public static function cleanCellErrorToken(string $val): string
    {
        $trimmed = trim($val);
        if (in_array(strtoupper($trimmed), ['#REF!', '#DIV/0!', '#VALUE!', '#NAME?', '#N/A', '#NUM!', '#NULL!', 'NAN'], true)) {
            return '';
        }
        return $val;
    }

    /**
     * Buka file Excel (.xlsx atau .xls) secara otomatis berdasarkan signature/ekstensi
     */
    public static function openSpreadsheet(string $filePath)
    {
        if (!is_file($filePath)) {
            throw new Exception("File Excel tidak ditemukan.");
        }
        $fh = @fopen($filePath, 'rb');
        if ($fh === false) {
            throw new Exception("File Excel tidak dapat dibaca.");
        }
        $magic = fread($fh, 8);
        fclose($fh);
        if (substr($magic, 0, 4) === "PK\x03\x04") {
            return new self($filePath);
        }
        require_once __DIR__ . '/SimpleXlsReader.php';
        return new SimpleXlsReader($filePath);
    }

    /**
     * Konversi kode kolom huruf (A, B, ..., Z, AA, AB) ke angka (1-based)
     */
    private function colLetterToNumber(string $col): int
    {
        $col = strtoupper($col);
        $len = strlen($col);
        $num = 0;
        for ($i = 0; $i < $len; $i++) {
            $num = $num * 26 + (ord($col[$i]) - 64);
        }
        return $num;
    }

    /**
     * Normalisasi nama header kolom:
     * Menghapus spasi ekstra, tanda baca, huruf kecil, ganti spasi dengan underscore
     */
    public static function normalizeHeaderKey(string $header): string
    {
        $header = trim($header);
        $header = strtolower($header);
        $header = preg_replace('/[^\w\s]/', '', $header);
        $header = preg_replace('/\s+/', '_', $header);
        return trim($header, '_');
    }

    /**
     * Helper untuk konversi serial number tanggal Excel atau teks tanggal ke format YYYY-MM-DD
     */
    public static function parseDateValue($val): ?string
    {
        if ($val === null || trim((string) $val) === '') {
            return null;
        }

        $str = trim((string) $val);
        if (self::cleanCellErrorToken($str) === '') {
            return null;
        }

        // Jika format sudah YYYY-MM-DD
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $str, $m)) {
            if (checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return "{$m[1]}-{$m[2]}-{$m[3]}";
            }
        }

        // Jika format DD/MM/YYYY atau DD-MM-YYYY
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})/', $str, $m)) {
            $d = (int) $m[1];
            $mo = (int) $m[2];
            $y = (int) $m[3];
            if (checkdate($mo, $d, $y)) {
                return sprintf('%04d-%02d-%02d', $y, $mo, $d);
            }
        }

        // Jika format teks bulan Indonesia (misal: 17 Juni 1963 / 24 Nov 2026)
        $bulanMap = [
            'januari' => 1, 'jan' => 1, 'februari' => 2, 'feb' => 2,
            'maret' => 3, 'mar' => 3, 'april' => 4, 'apr' => 4,
            'mei' => 5, 'may' => 5, 'juni' => 6, 'jun' => 6,
            'juli' => 7, 'jul' => 7, 'agustus' => 8, 'agu' => 8, 'ags' => 8, 'aug' => 8,
            'september' => 9, 'sep' => 9, 'oktober' => 10, 'okt' => 10, 'oct' => 10,
            'november' => 11, 'nov' => 11, 'desember' => 12, 'des' => 12, 'dec' => 12,
        ];
        if (preg_match('/^(\d{1,2})[\s\-]+([a-zA-Z]+)[\s\-]+(\d{4})$/', $str, $m)) {
            $moKey = strtolower($m[2]);
            if (isset($bulanMap[$moKey])) {
                $d = (int) $m[1];
                $mo = $bulanMap[$moKey];
                $y = (int) $m[3];
                if (checkdate($mo, $d, $y)) {
                    return sprintf('%04d-%02d-%02d', $y, $mo, $d);
                }
            }
        }

        // Jika angka serial Excel (misal 1000 s/d 100000)
        if (is_numeric($str) && (float) $str > 1000 && (float) $str < 100000) {
            $days = (int) floor((float) $str);
            // Excel epoch dimulai 1899-12-30 karena bug tahun kabisat 1900
            $unixTimestamp = ($days - 25569) * 86400;
            return gmdate('Y-m-d', $unixTimestamp);
        }

        // Fallback strtotime
        $ts = strtotime($str);
        if ($ts && $ts > 0) {
            return date('Y-m-d', $ts);
        }

        return null;
    }

    /**
     * Helper untuk membersihkan nilai nominal uang menjadi float
     * Mendukung angka mentah OpenXML/BIFF8 (mis. 2666765.6425823057, 1.5E-2)
     * maupun format teks Rupiah/US (Rp 55.000.000, Rp 108,815,000, 55.000.000,50).
     */
    public static function parseCurrencyValue($val): float
    {
        if ($val === null) {
            return 0.0;
        }
        if (is_int($val) || is_float($val)) {
            return is_nan((float) $val) ? 0.0 : (float) $val;
        }

        $str = trim((string) $val);
        if ($str === '' || self::cleanCellErrorToken($str) === '') {
            return 0.0;
        }

        // Jika sudah numeric standar (termasuk float desimal '.' atau scientific notation seperti 1.5E-2)
        if (is_numeric($str)) {
            return (float) $str;
        }

        // Buang prefix mata uang (Rp, IDR, $, spasi, simbol non-numerik kecuali .,+-)
        $str = preg_replace('/[^\d\.,\-]/', '', $str);
        if ($str === '' || $str === '-') {
            return 0.0;
        }

        $hasDot = strpos($str, '.') !== false;
        $hasComma = strpos($str, ',') !== false;

        if ($hasDot && $hasComma) {
            // Tentukan pemisah desimal berdasarkan posisi terakhir
            if (strrpos($str, ',') > strrpos($str, '.')) {
                // Format Indonesia/Eropa: 55.000.000,50
                $str = str_replace('.', '', $str);
                $str = str_replace(',', '.', $str);
            } else {
                // Format US/Excel: 108,815,000.50
                $str = str_replace(',', '', $str);
            }
        } elseif ($hasComma) {
            // Jika koma dipakai sebagai pemisah ribuan (mis. 108,815,000 atau 23,750,000)
            if (preg_match('/^\-?\d{1,3}(,\d{3})+$/', $str)) {
                $str = str_replace(',', '', $str);
            } else {
                $str = str_replace(',', '.', $str);
            }
        } elseif ($hasDot) {
            // Jika titik dipakai sebagai pemisah ribuan Indonesia (mis. 55.000.000 atau 1.500)
            if (preg_match('/^\-?\d{1,3}(\.\d{3})+$/', $str)) {
                $str = str_replace('.', '', $str);
            }
        }

        return is_numeric($str) ? (float) $str : 0.0;
    }
}
