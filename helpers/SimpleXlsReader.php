<?php
/**
 * SimpleXlsReader
 *
 * Standalone, zero-dependency legacy Excel (.xls) Reader for PHP.
 * Supports:
 * - Binary BIFF8 / BIFF5 (.xls inside OLE2 Compound File Binary Format)
 * - SpreadsheetML 2003 XML saved as .xls
 * - HTML table saved as .xls
 * - OpenXML (.xlsx) accidentally saved with .xls extension (delegates to SimpleXlsxReader)
 *
 * Exposes the same sheet/table API as SimpleXlsxReader.
 */
require_once __DIR__ . '/SimpleXlsxReader.php';

class SimpleXlsReader
{
    private $sheets = []; // [sheetName => [rowNum(1-based) => [colNum(1-based) => val]]]
    private $sheetOrder = []; // ordered list of sheet names
    private $codepage = 1252;

    public function __construct(string $filePath)
    {
        if (!is_file($filePath)) {
            throw new Exception("File tidak ditemukan: $filePath");
        }

        $data = @file_get_contents($filePath);
        if ($data === false) {
            throw new Exception("File Excel (.xls) tidak dapat dibaca: $filePath");
        }
        if (strlen($data) < 8) {
            throw new Exception("File Excel (.xls) kosong atau rusak.");
        }

        $sig8 = substr($data, 0, 8);
        $sig4 = substr($data, 0, 4);

        // 1. OpenXML (.xlsx) disguised as .xls (ZIP magic PK\x03\x04)
        if ($sig4 === "PK\x03\x04") {
            $xlsx = new SimpleXlsxReader($filePath);
            foreach ($xlsx->getSheetNames() as $name) {
                $this->sheetOrder[] = $name;
                $this->sheets[$name] = $xlsx->readSheetRaw($name);
            }
            return;
        }

        // 2. OLE2 Compound File Binary Format (classic .xls)
        if ($sig8 === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            $this->parseOle2Biff($data);
            return;
        }

        // 3. SpreadsheetML 2003 XML or HTML table saved as .xls
        $trimmed = ltrim($data);
        if (stripos($trimmed, '<Workbook') !== false || (stripos($trimmed, '<?xml') === 0 && stripos($trimmed, 'Workbook') !== false)) {
            $this->parseSpreadsheetMlXml($data);
            return;
        }

        if (stripos($trimmed, '<html') !== false || stripos($trimmed, '<table') !== false) {
            $this->parseHtmlTable($data);
            return;
        }

        throw new Exception("Format file .xls tidak dikenali. Pastikan file adalah Microsoft Excel (.xls / .xlsx) yang valid.");
    }

    public function getSheetNames(): array
    {
        return $this->sheetOrder;
    }

    public function hasSheet(string $sheetName): bool
    {
        $search = mb_strtoupper(trim($sheetName));
        foreach ($this->sheetOrder as $name) {
            if (mb_strtoupper(trim($name)) === $search) {
                return true;
            }
        }
        return false;
    }

    public function isSheetHidden(string $sheetName): bool
    {
        return false;
    }

    public function getRefErrors(string $sheetName): array
    {
        return [];
    }

    public function readSheetRaw(string $sheetName): array
    {
        $search = mb_strtoupper(trim($sheetName));
        foreach ($this->sheetOrder as $name) {
            if (mb_strtoupper(trim($name)) === $search) {
                return $this->sheets[$name] ?? [];
            }
        }
        return [];
    }

    public function readSheetTable(string $sheetName, int $headerRow = 1, int $dataStartRow = 3): array
    {
        $rawRows = $this->readSheetRaw($sheetName);
        if (empty($rawRows) || !isset($rawRows[$headerRow])) {
            return [];
        }

        $headers = [];
        foreach ($rawRows[$headerRow] as $colNum => $hVal) {
            $hKey = SimpleXlsxReader::normalizeHeaderKey((string) $hVal);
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

            if ($hasAnyValue) {
                $rowObj['_row_num'] = $rNum;
                $result[] = $rowObj;
            }
        }

        return $result;
    }

    // =========================================================================
    // OLE2 / CFBF + BIFF8 PARSER
    // =========================================================================

    private function parseOle2Biff(string $data): void
    {
        $len = strlen($data);
        if ($len < 512) {
            throw new Exception("Header OLE2 file .xls tidak valid.");
        }

        $sectorShift = unpack('v', substr($data, 0x1E, 2))[1];
        $miniSectorShift = unpack('v', substr($data, 0x20, 2))[1];
        $sectorSize = 1 << $sectorShift; // typically 512 or 4096
        $miniSectorSize = 1 << $miniSectorShift; // typically 64

        $dirFirstSector = $this->readInt32($data, 0x30);
        $miniCutoff = unpack('V', substr($data, 0x38, 4))[1];
        $miniFatFirstSector = $this->readInt32($data, 0x3C);
        $difatFirstSector = $this->readInt32($data, 0x44);
        $difatCount = unpack('V', substr($data, 0x48, 4))[1];

        // 1. Read DIFAT -> FAT sector IDs (first 109 entries in header at 0x4C)
        $fatSectors = [];
        for ($i = 0; $i < 109; $i++) {
            $sid = $this->readInt32($data, 0x4C + ($i * 4));
            if ($sid >= 0) {
                $fatSectors[] = $sid;
            }
        }

        $difatSid = $difatFirstSector;
        $difatGuard = 0;
        while ($difatSid >= 0 && $difatGuard < $difatCount + 10) {
            $difatGuard++;
            $off = 512 + ($difatSid * $sectorSize);
            if ($off + $sectorSize > $len) {
                break;
            }
            $entriesPerSector = ($sectorSize / 4) - 1;
            for ($i = 0; $i < $entriesPerSector; $i++) {
                $sid = $this->readInt32($data, $off + ($i * 4));
                if ($sid >= 0) {
                    $fatSectors[] = $sid;
                }
            }
            $difatSid = $this->readInt32($data, $off + ($entriesPerSector * 4));
        }

        // 2. Build FAT table
        $fat = [];
        foreach ($fatSectors as $fSid) {
            $off = 512 + ($fSid * $sectorSize);
            if ($off + $sectorSize > $len) {
                continue;
            }
            $count = intdiv($sectorSize, 4);
            $chunk = unpack("V{$count}", substr($data, $off, $sectorSize));
            foreach ($chunk as $v) {
                // Convert unsigned 32-bit to signed int32
                $fat[] = ($v >= 0x80000000) ? ($v - 0x100000000) : $v;
            }
        }

        // Helper to read sector chain
        $readStream = function (int $startSid, int $streamSize = -1) use ($data, $fat, $sectorSize, $len): string {
            $out = '';
            $sid = $startSid;
            $visited = [];
            while ($sid >= 0 && !isset($visited[$sid])) {
                $visited[$sid] = true;
                $off = 512 + ($sid * $sectorSize);
                if ($off + $sectorSize > $len) {
                    $out .= substr($data, $off);
                    break;
                }
                $out .= substr($data, $off, $sectorSize);
                $sid = $fat[$sid] ?? -2;
            }
            if ($streamSize >= 0 && strlen($out) > $streamSize) {
                return substr($out, 0, $streamSize);
            }
            return $out;
        };

        // 3. Read Directory stream
        $dirBytes = $readStream($dirFirstSector);
        $dirEntries = intdiv(strlen($dirBytes), 128);
        $rootEntry = null;
        $workbookEntry = null;

        for ($i = 0; $i < $dirEntries; $i++) {
            $entry = substr($dirBytes, $i * 128, 128);
            $nameLen = unpack('v', substr($entry, 0x40, 2))[1];
            $rawName = $nameLen >= 2 ? substr($entry, 0, min(64, $nameLen - 2)) : '';
            $name = @mb_convert_encoding($rawName, 'UTF-8', 'UTF-16LE');
            $type = ord($entry[0x42]); // 5=root, 2=stream
            $startSid = $this->readInt32($entry, 0x74);
            $sizeLow = unpack('V', substr($entry, 0x78, 4))[1];

            if ($type === 5 && $rootEntry === null) {
                $rootEntry = ['start' => $startSid, 'size' => $sizeLow];
            }
            if ($type === 2 && in_array(strtolower(trim($name)), ['workbook', 'book'], true)) {
                $workbookEntry = ['start' => $startSid, 'size' => $sizeLow];
            }
        }

        if (!$workbookEntry) {
            throw new Exception("Stream Workbook tidak ditemukan di dalam file .xls.");
        }

        // 4. Extract Workbook stream (handle MiniStream if size < miniCutoff)
        if ($workbookEntry['size'] < $miniCutoff && $rootEntry && $miniFatFirstSector >= 0) {
            $miniStream = $readStream($rootEntry['start'], $rootEntry['size']);
            $miniFatBytes = $readStream($miniFatFirstSector);
            $miniFatCount = intdiv(strlen($miniFatBytes), 4);
            $miniFat = [];
            if ($miniFatCount > 0) {
                $chunk = unpack("V{$miniFatCount}", $miniFatBytes);
                foreach ($chunk as $v) {
                    $miniFat[] = ($v >= 0x80000000) ? ($v - 0x100000000) : $v;
                }
            }
            $wbBytes = '';
            $msid = $workbookEntry['start'];
            $visited = [];
            while ($msid >= 0 && !isset($visited[$msid])) {
                $visited[$msid] = true;
                $wbBytes .= substr($miniStream, $msid * $miniSectorSize, $miniSectorSize);
                $msid = $miniFat[$msid] ?? -2;
            }
            $wbBytes = substr($wbBytes, 0, $workbookEntry['size']);
        } else {
            $wbBytes = $readStream($workbookEntry['start'], $workbookEntry['size']);
        }

        if (strlen($wbBytes) < 4) {
            throw new Exception("Isi stream Workbook pada file .xls kosong.");
        }

        $this->parseBiffRecords($wbBytes);
    }

    private function parseBiffRecords(string $wb): void
    {
        // First pass: merge CONTINUE records logically for SST, and scan workbook globals
        $records = $this->splitBiffRecords($wb);
        if (empty($records)) {
            throw new Exception("Tidak ada record BIFF yang terbaca dari file .xls.");
        }

        $sst = [];
        $boundSheets = []; // [['offset' => int, 'name' => string]]
        $biffVersion = 8;

        // Parse Workbook Globals (first BOF .. EOF)
        $inGlobals = false;
        foreach ($records as $idx => $rec) {
            $opcode = $rec['op'];
            $payload = $rec['data'];

            if ($opcode === 0x0809) { // BOF
                $ver = strlen($payload) >= 2 ? unpack('v', substr($payload, 0, 2))[1] : 0x0600;
                $type = strlen($payload) >= 4 ? unpack('v', substr($payload, 2, 2))[1] : 0x0005;
                $biffVersion = ($ver >= 0x0600) ? 8 : 5;
                if ($type === 0x0005) {
                    $inGlobals = true;
                    continue;
                }
                if ($inGlobals) {
                    break;
                }
            }

            if (!$inGlobals) {
                continue;
            }

            if ($opcode === 0x000A) { // EOF
                break;
            }

            if ($opcode === 0x0042 && strlen($payload) >= 2) { // CODEPAGE
                $this->codepage = unpack('v', substr($payload, 0, 2))[1];
            } elseif ($opcode === 0x0085 && strlen($payload) >= 8) { // BOUNDSHEET
                $offset = unpack('V', substr($payload, 0, 4))[1];
                $visibility = ord($payload[4]);
                $sheetType = ord($payload[5]);
                // 0x00 = worksheet
                if ($sheetType === 0x00) {
                    $name = $this->readBiffShortString($payload, 6, $biffVersion);
                    $boundSheets[] = [
                        'offset' => $offset,
                        'name' => trim($name),
                        'visible' => ($visibility === 0)
                    ];
                }
            } elseif ($opcode === 0x00FC) { // SST
                $sst = $this->parseSstRecord($rec['chunks'] ?? [$payload]);
            }
        }

        if (empty($boundSheets)) {
            // Fallback: scan all worksheet substreams sequentially
            $boundSheets[] = ['offset' => 0, 'name' => 'Sheet1', 'visible' => true];
        }

        // Parse each worksheet substream by offset
        foreach ($boundSheets as $bsIdx => $bs) {
            $sheetName = $bs['name'] !== '' ? $bs['name'] : ('Sheet' . ($bsIdx + 1));
            $startOffset = $bs['offset'];

            // Slice records starting from $startOffset
            $rows = [];
            $started = false;
            $lastFormulaRow = null;
            $lastFormulaCol = null;

            foreach ($records as $rec) {
                if ($startOffset > 0 && $rec['pos'] < $startOffset) {
                    continue;
                }
                $op = $rec['op'];
                $d = $rec['data'];

                if ($op === 0x0809) { // BOF
                    if (!$started) {
                        $started = true;
                        continue;
                    } else {
                        break;
                    }
                }
                if (!$started) {
                    continue;
                }
                if ($op === 0x000A) { // EOF
                    break;
                }

                // Cell records
                if ($op === 0x00FD && strlen($d) >= 10) { // LABELSST
                    $r = unpack('v', substr($d, 0, 2))[1] + 1;
                    $c = unpack('v', substr($d, 2, 2))[1] + 1;
                    $sstIdx = unpack('V', substr($d, 6, 4))[1];
                    $rows[$r][$c] = $sst[$sstIdx] ?? '';
                } elseif (($op === 0x0204 || $op === 0x00D6) && strlen($d) >= 8) { // LABEL / RSTRING
                    $r = unpack('v', substr($d, 0, 2))[1] + 1;
                    $c = unpack('v', substr($d, 2, 2))[1] + 1;
                    $strLen = unpack('v', substr($d, 6, 2))[1];
                    $str = $this->decodeBiff8StringAt($d, 8, $strLen, $biffVersion);
                    $rows[$r][$c] = $str;
                } elseif ($op === 0x0203 && strlen($d) >= 14) { // NUMBER
                    $r = unpack('v', substr($d, 0, 2))[1] + 1;
                    $c = unpack('v', substr($d, 2, 2))[1] + 1;
                    $num = unpack('d', substr($d, 6, 8))[1];
                    $rows[$r][$c] = $this->formatNumeric($num);
                } elseif ($op === 0x027E && strlen($d) >= 10) { // RK
                    $r = unpack('v', substr($d, 0, 2))[1] + 1;
                    $c = unpack('v', substr($d, 2, 2))[1] + 1;
                    $num = $this->decodeRk(substr($d, 6, 4));
                    $rows[$r][$c] = $this->formatNumeric($num);
                } elseif ($op === 0x00BD && strlen($d) >= 10) { // MULRK
                    $r = unpack('v', substr($d, 0, 2))[1] + 1;
                    $cFirst = unpack('v', substr($d, 2, 2))[1] + 1;
                    $cLast = unpack('v', substr($d, -2, 2))[1] + 1;
                    $pos = 4;
                    for ($c = $cFirst; $c <= $cLast; $c++) {
                        if ($pos + 6 > strlen($d) - 2) {
                            break;
                        }
                        $num = $this->decodeRk(substr($d, $pos + 2, 4));
                        $rows[$r][$c] = $this->formatNumeric($num);
                        $pos += 6;
                    }
                } elseif ($op === 0x0205 && strlen($d) >= 8) { // BOOLERR
                    $r = unpack('v', substr($d, 0, 2))[1] + 1;
                    $c = unpack('v', substr($d, 2, 2))[1] + 1;
                    $val = ord($d[6]);
                    $isErr = ord($d[7]);
                    $rows[$r][$c] = $isErr ? '' : ($val ? '1' : '0');
                } elseif (($op === 0x0006 || $op === 0x0406) && strlen($d) >= 14) { // FORMULA
                    $r = unpack('v', substr($d, 0, 2))[1] + 1;
                    $c = unpack('v', substr($d, 2, 2))[1] + 1;
                    $resBytes = substr($d, 6, 8);
                    $lastFormulaRow = $r;
                    $lastFormulaCol = $c;

                    // Check if cached result is special (string/bool/error/empty): bytes 6..7 == 0xFFFF
                    $marker = unpack('v', substr($resBytes, 6, 2))[1];
                    if ($marker === 0xFFFF) {
                        $tag = ord($resBytes[0]);
                        if ($tag === 0x00) {
                            // String result follows in next STRING (0x0207) record
                            $rows[$r][$c] = '';
                        } elseif ($tag === 0x01) {
                            $rows[$r][$c] = ord($resBytes[2]) ? '1' : '0';
                        } else {
                            // Error (0x02) or Empty (0x03)
                            $rows[$r][$c] = '';
                        }
                    } else {
                        $num = unpack('d', $resBytes)[1];
                        $rows[$r][$c] = $this->formatNumeric($num);
                    }
                } elseif ($op === 0x0207 && $lastFormulaRow !== null) { // STRING (formula cached string)
                    $str = $this->readBiffLongString($d, 0, $biffVersion);
                    $rows[$lastFormulaRow][$lastFormulaCol] = $str;
                    $lastFormulaRow = null;
                    $lastFormulaCol = null;
                } else {
                    if ($op !== 0x003C) { // not CONTINUE
                        $lastFormulaRow = null;
                        $lastFormulaCol = null;
                    }
                }
            }

            $this->sheetOrder[] = $sheetName;
            $this->sheets[$sheetName] = $rows;
        }
    }

    private function splitBiffRecords(string $wb): array
    {
        $records = [];
        $len = strlen($wb);
        $pos = 0;

        while ($pos + 4 <= $len) {
            $op = unpack('v', substr($wb, $pos, 2))[1];
            $rlen = unpack('v', substr($wb, $pos + 2, 2))[1];
            $data = ($rlen > 0 && $pos + 4 + $rlen <= $len) ? substr($wb, $pos + 4, $rlen) : '';

            if ($op === 0x003C && !empty($records)) { // CONTINUE
                $lastIdx = count($records) - 1;
                if (!isset($records[$lastIdx]['chunks'])) {
                    $records[$lastIdx]['chunks'] = [$records[$lastIdx]['data']];
                }
                $records[$lastIdx]['chunks'][] = $data;
            } else {
                $records[] = [
                    'pos' => $pos,
                    'op' => $op,
                    'data' => $data,
                    'chunks' => [$data]
                ];
            }
            $pos += 4 + $rlen;
        }

        return $records;
    }

    /**
     * Parse BIFF8 Shared String Table across SST + CONTINUE chunks
     */
    private function parseSstRecord(array $chunks): array
    {
        if (empty($chunks) || strlen($chunks[0]) < 8) {
            return [];
        }

        $totalUnique = unpack('V', substr($chunks[0], 4, 4))[1];
        $chunkIdx = 0;
        $pos = 8;
        $strings = [];

        $advanceChunk = function () use (&$chunks, &$chunkIdx, &$pos): bool {
            $chunkIdx++;
            $pos = 0;
            return isset($chunks[$chunkIdx]);
        };

        $readBytes = function (int $n) use (&$chunks, &$chunkIdx, &$pos, $advanceChunk): string {
            $out = '';
            while ($n > 0) {
                if (!isset($chunks[$chunkIdx])) {
                    break;
                }
                $avail = strlen($chunks[$chunkIdx]) - $pos;
                if ($avail <= 0) {
                    if (!$advanceChunk()) {
                        break;
                    }
                    continue;
                }
                $take = min($n, $avail);
                $out .= substr($chunks[$chunkIdx], $pos, $take);
                $pos += $take;
                $n -= $take;
            }
            return $out;
        };

        for ($i = 0; $i < $totalUnique; $i++) {
            // Ensure we have at least 3 bytes for charCount + flags
            if (!isset($chunks[$chunkIdx])) {
                break;
            }
            if ($pos >= strlen($chunks[$chunkIdx])) {
                if (!$advanceChunk()) {
                    break;
                }
            }

            $hdr = $readBytes(3);
            if (strlen($hdr) < 3) {
                break;
            }
            $charCount = unpack('v', substr($hdr, 0, 2))[1];
            $flags = ord($hdr[2]);
            $isUtf16 = ($flags & 0x01) !== 0;
            $hasExt = ($flags & 0x04) !== 0;
            $hasRich = ($flags & 0x08) !== 0;

            $richRuns = 0;
            if ($hasRich) {
                $richBytes = $readBytes(2);
                if (strlen($richBytes) === 2) {
                    $richRuns = unpack('v', $richBytes)[1];
                }
            }
            $extSize = 0;
            if ($hasExt) {
                $extBytes = $readBytes(4);
                if (strlen($extBytes) === 4) {
                    $extSize = unpack('V', $extBytes)[1];
                }
            }

            // Read characters (handling CONTINUE boundary flag byte!)
            $text = '';
            $remaining = $charCount;
            while ($remaining > 0) {
                if (!isset($chunks[$chunkIdx])) {
                    break;
                }
                $avail = strlen($chunks[$chunkIdx]) - $pos;
                if ($avail <= 0) {
                    if (!$advanceChunk()) {
                        break;
                    }
                    // On CONTINUE boundary inside string data, first byte is new compression flag!
                    $contFlag = ord($chunks[$chunkIdx][$pos]);
                    $pos++;
                    $isUtf16 = ($contFlag & 0x01) !== 0;
                    $avail = strlen($chunks[$chunkIdx]) - $pos;
                }

                $bytesPerChar = $isUtf16 ? 2 : 1;
                $charsPossible = intdiv($avail, $bytesPerChar);
                if ($charsPossible <= 0) {
                    if (!$advanceChunk()) {
                        break;
                    }
                    continue;
                }
                $takeChars = min($remaining, $charsPossible);
                $takeBytes = $takeChars * $bytesPerChar;
                $slice = substr($chunks[$chunkIdx], $pos, $takeBytes);
                $pos += $takeBytes;
                $remaining -= $takeChars;

                if ($isUtf16) {
                    $text .= @mb_convert_encoding($slice, 'UTF-8', 'UTF-16LE');
                } else {
                    $text .= $this->convertCodepage($slice);
                }
            }

            // Skip rich formatting runs (4 bytes each) & asian phonetic ext
            if ($richRuns > 0) {
                $readBytes($richRuns * 4);
            }
            if ($extSize > 0) {
                $readBytes($extSize);
            }

            $strings[] = $text;
        }

        return $strings;
    }

    private function readBiffShortString(string $buf, int $offset, int $biffVersion): string
    {
        if ($offset >= strlen($buf)) {
            return '';
        }
        $len = ord($buf[$offset]);
        $offset++;
        if ($biffVersion >= 8 && $offset < strlen($buf)) {
            $flags = ord($buf[$offset]);
            $offset++;
            $isUtf16 = ($flags & 0x01) !== 0;
            $bytes = substr($buf, $offset, $len * ($isUtf16 ? 2 : 1));
            return $isUtf16 ? @mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE') : $this->convertCodepage($bytes);
        }
        return $this->convertCodepage(substr($buf, $offset, $len));
    }

    private function readBiffLongString(string $buf, int $offset, int $biffVersion): string
    {
        if ($offset + 2 > strlen($buf)) {
            return '';
        }
        $len = unpack('v', substr($buf, $offset, 2))[1];
        $offset += 2;
        if ($biffVersion >= 8 && $offset < strlen($buf)) {
            $flags = ord($buf[$offset]);
            $offset++;
            $isUtf16 = ($flags & 0x01) !== 0;
            $bytes = substr($buf, $offset, $len * ($isUtf16 ? 2 : 1));
            return $isUtf16 ? @mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE') : $this->convertCodepage($bytes);
        }
        return $this->convertCodepage(substr($buf, $offset, $len));
    }

    private function decodeBiff8StringAt(string $buf, int $offset, int $charLen, int $biffVersion): string
    {
        if ($biffVersion >= 8 && $offset < strlen($buf)) {
            $flags = ord($buf[$offset]);
            $offset++;
            $isUtf16 = ($flags & 0x01) !== 0;
            $bytes = substr($buf, $offset, $charLen * ($isUtf16 ? 2 : 1));
            return $isUtf16 ? @mb_convert_encoding($bytes, 'UTF-8', 'UTF-16LE') : $this->convertCodepage($bytes);
        }
        return $this->convertCodepage(substr($buf, $offset, $charLen));
    }

    private function decodeRk(string $bytes4): float
    {
        $rk = unpack('V', $bytes4)[1];
        $div100 = ($rk & 0x01) !== 0;
        $isInt = ($rk & 0x02) !== 0;

        if ($isInt) {
            // Signed 30-bit integer shifted right by 2
            $signed = ($rk >= 0x80000000) ? ($rk - 0x100000000) : $rk;
            $val = (float) ($signed >> 2);
        } else {
            // Top 30 bits of IEEE-754 double
            $masked = $rk & 0xFFFFFFFC;
            $dblBytes = "\x00\x00\x00\x00" . pack('V', $masked);
            $val = unpack('d', $dblBytes)[1];
        }

        return $div100 ? ($val / 100.0) : $val;
    }

    private function formatNumeric(float $num): string
    {
        if (is_nan($num) || is_infinite($num)) {
            return '';
        }
        if (abs($num - round($num)) < 1e-9 && abs($num) < 1e15) {
            return (string) ((int) round($num));
        }
        return rtrim(rtrim(sprintf('%.10F', $num), '0'), '.');
    }

    private function convertCodepage(string $raw): string
    {
        $cp = ($this->codepage === 1252 || $this->codepage === 0) ? 'Windows-1252' : ('CP' . $this->codepage);
        $conv = @mb_convert_encoding($raw, 'UTF-8', $cp);
        return $conv !== false ? $conv : $raw;
    }

    private function readInt32(string $buf, int $offset): int
    {
        $v = unpack('V', substr($buf, $offset, 4))[1];
        return ($v >= 0x80000000) ? ($v - 0x100000000) : $v;
    }

    // =========================================================================
    // SPREADSHEETML 2003 XML (.xls) PARSER
    // =========================================================================

    private function parseSpreadsheetMlXml(string $xmlStr): void
    {
        $xml = @simplexml_load_string($xmlStr, 'SimpleXMLElement', LIBXML_COMPACT | LIBXML_NOERROR);
        if (!$xml) {
            throw new Exception("File XML Spreadsheet (.xls) tidak valid.");
        }

        $nsSs = 'urn:schemas-microsoft-com:office:spreadsheet';
        $worksheets = $xml->children($nsSs)->Worksheet ?? $xml->Worksheet ?? [];
        if (empty($worksheets)) {
            throw new Exception("Tidak ada Worksheet di dalam file XML (.xls).");
        }

        foreach ($worksheets as $ws) {
            $attrs = $ws->attributes($nsSs);
            $name = trim((string) ($attrs['Name'] ?? $ws['Name'] ?? ('Sheet' . (count($this->sheetOrder) + 1))));
            $rows = [];
            $table = $ws->children($nsSs)->Table ?? $ws->Table;
            if ($table) {
                $rIdx = 1;
                $rowEls = $table->children($nsSs)->Row ?? $table->Row ?? [];
                foreach ($rowEls as $r) {
                    $rAttrs = $r->attributes($nsSs);
                    if (isset($rAttrs['Index'])) {
                        $rIdx = (int) $rAttrs['Index'];
                    }
                    $cIdx = 1;
                    $cellEls = $r->children($nsSs)->Cell ?? $r->Cell ?? [];
                    foreach ($cellEls as $c) {
                        $cAttrs = $c->attributes($nsSs);
                        if (isset($cAttrs['Index'])) {
                            $cIdx = (int) $cAttrs['Index'];
                        }
                        $dataEl = $c->children($nsSs)->Data ?? $c->Data ?? null;
                        $val = $dataEl ? trim((string) $dataEl) : '';
                        if ($val !== '') {
                            $rows[$rIdx][$cIdx] = $val;
                        }
                        $mergeAcross = isset($cAttrs['MergeAcross']) ? (int) $cAttrs['MergeAcross'] : 0;
                        $cIdx += 1 + $mergeAcross;
                    }
                    $rIdx++;
                }
            }
            $this->sheetOrder[] = $name;
            $this->sheets[$name] = $rows;
        }
    }

    // =========================================================================
    // HTML TABLE (.xls) PARSER
    // =========================================================================

    private function parseHtmlTable(string $html): void
    {
        if (!class_exists('DOMDocument')) {
            throw new Exception("Ekstensi DOMDocument tidak tersedia untuk membaca HTML .xls.");
        }
        $dom = new DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $tables = $dom->getElementsByTagName('table');
        $rows = [];
        $rIdx = 1;
        foreach ($tables as $tbl) {
            foreach ($tbl->getElementsByTagName('tr') as $tr) {
                $cIdx = 1;
                foreach ($tr->childNodes as $cell) {
                    if (!in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                        continue;
                    }
                    $val = trim(preg_replace('/\s+/', ' ', $cell->textContent ?? ''));
                    if ($val !== '') {
                        $rows[$rIdx][$cIdx] = $val;
                    }
                    $cIdx++;
                }
                $rIdx++;
            }
        }
        $this->sheetOrder[] = 'Sheet1';
        $this->sheets['Sheet1'] = $rows;
    }
}
