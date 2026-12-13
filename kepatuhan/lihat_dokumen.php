<?php
/**
 * Penampil dokumen kepatuhan (hasil asesmen yang diunggah).
 */
require_once __DIR__ . '/../includes/functions.php';

if (!isLoggedIn()) {
    header('Location: ' . BASE_URL . '/auth/login.php');
    exit;
}

$idDokumen = intval($_GET['id'] ?? 0);
if ($idDokumen <= 0) {
    http_response_code(400);
    exit('Dokumen tidak valid.');
}

$stmt = $pdo->prepare("SELECT d.*, u.nama as nama_uploader
    FROM dokumen_kepatuhan d
    LEFT JOIN users u ON d.id_user = u.id_user
    WHERE d.id_dokumen = ?
    LIMIT 1");
$stmt->execute([$idDokumen]);
$doc = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$doc) {
    http_response_code(404);
    exit('Dokumen tidak ditemukan.');
}

$namaFile = basename((string) $doc['nama_file']);
$absPath = dirname(__DIR__) . '/assets/uploads/kepatuhan/' . $namaFile;
$ext = strtolower((string) ($doc['tipe_file'] ?? pathinfo($namaFile, PATHINFO_EXTENSION)));
$fileExists = is_file($absPath) && is_readable($absPath);
$serveUrl = '../api/serve_kepatuhan.php?id=' . (int) $doc['id_dokumen'];

$kategori_labels = [
    'umum'     => 'umum',
    'pppk'     => 'pppk',
    'perdes'   => 'perangkat desa',
    'kretamas' => 'kretatamas',
    'kpr'      => 'kpr',
    'cashcol'  => 'cashcoteral',
];

function kepatuhanDocxInnerHtml(DOMNode $node): string
{
    $html = '';
    foreach ($node->childNodes as $child) {
        $name = $child->localName ?? $child->nodeName;
        if ($name === 't' || $name === 'w:t') {
            $html .= htmlspecialchars($child->textContent, ENT_QUOTES, 'UTF-8');
        } elseif ($name === 'tab' || $name === 'w:tab') {
            $html .= '&nbsp;&nbsp;&nbsp;&nbsp;';
        } elseif ($name === 'br' || $name === 'cr' || $name === 'w:br' || $name === 'w:cr') {
            $html .= '<br>';
        } elseif ($name === 'r' || $name === 'w:r') {
            $inner = kepatuhanDocxInnerHtml($child);
            $bold = $italic = $underline = false;
            foreach ($child->childNodes as $rChild) {
                $rName = $rChild->localName ?? $rChild->nodeName;
                if ($rName === 'rPr' || $rName === 'w:rPr') {
                    foreach ($rChild->childNodes as $pr) {
                        $prName = $pr->localName ?? $pr->nodeName;
                        if ($prName === 'b' || $prName === 'w:b') $bold = true;
                        if ($prName === 'i' || $prName === 'w:i') $italic = true;
                        if ($prName === 'u' || $prName === 'w:u') $underline = true;
                    }
                }
            }
            if ($bold) $inner = '<strong>' . $inner . '</strong>';
            if ($italic) $inner = '<em>' . $inner . '</em>';
            if ($underline) $inner = '<u>' . $inner . '</u>';
            $html .= $inner;
        } elseif ($name === 'hyperlink' || $name === 'w:hyperlink' || $name === 'ins' || $name === 'w:ins' || $name === 'sdt' || $name === 'w:sdt' || $name === 'sdtContent' || $name === 'w:sdtContent') {
            $html .= kepatuhanDocxInnerHtml($child);
        } elseif ($child->hasChildNodes()) {
            $html .= kepatuhanDocxInnerHtml($child);
        }
    }
    return $html;
}

function kepatuhanDocxTableHtml(DOMNode $tbl): string
{
    $html = '<table class="docx-table">';
    foreach ($tbl->childNodes as $child) {
        $name = $child->localName ?? $child->nodeName;
        if ($name !== 'tr' && $name !== 'w:tr') {
            continue;
        }
        $html .= '<tr>';
        foreach ($child->childNodes as $cell) {
            $cName = $cell->localName ?? $cell->nodeName;
            if ($cName !== 'tc' && $cName !== 'w:tc') {
                continue;
            }
            $html .= '<td>' . kepatuhanDocxBlockHtml($cell) . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</table>';
    return $html;
}

function kepatuhanDocxBlockHtml(DOMNode $node): string
{
    $html = '';
    foreach ($node->childNodes as $child) {
        $name = $child->localName ?? $child->nodeName;
        if ($name === 'p' || $name === 'w:p') {
            $align = '';
            foreach ($child->childNodes as $pChild) {
                $pName = $pChild->localName ?? $pChild->nodeName;
                if ($pName === 'pPr' || $pName === 'w:pPr') {
                    foreach ($pChild->childNodes as $pr) {
                        $prName = $pr->localName ?? $pr->nodeName;
                        if (($prName === 'jc' || $prName === 'w:jc') && $pr instanceof DOMElement) {
                            $val = $pr->getAttribute('w:val') ?: $pr->getAttribute('val');
                            if (in_array($val, ['center', 'right', 'left', 'both'], true)) {
                                $align = $val === 'both' ? 'justify' : $val;
                            }
                        }
                    }
                }
            }
            $style = $align !== '' ? ' style="text-align:' . $align . ';"' : '';
            $inner = kepatuhanDocxInnerHtml($child);
            $html .= '<p' . $style . '>' . ($inner !== '' ? $inner : '&nbsp;') . '</p>';
        } elseif ($name === 'tbl' || $name === 'w:tbl') {
            $html .= kepatuhanDocxTableHtml($child);
        } elseif ($child->hasChildNodes() && $name !== 'tcPr' && $name !== 'w:tcPr' && $name !== 'tblPr' && $name !== 'w:tblPr' && $name !== 'tblGrid' && $name !== 'w:tblGrid') {
            $html .= kepatuhanDocxBlockHtml($child);
        }
    }
    return $html;
}

function kepatuhanRenderDocx(string $absPath): string
{
    if (!class_exists('ZipArchive')) {
        return '<p>Ekstensi ZipArchive tidak aktif, dokumen Word tidak dapat ditampilkan.</p>';
    }
    $zip = new ZipArchive();
    if ($zip->open($absPath) !== true) {
        return '<p>Tidak dapat membuka file Word.</p>';
    }
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();
    if ($xml === false || $xml === '') {
        return '<p>Isi dokumen tidak ditemukan.</p>';
    }

    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok = $dom->loadXML($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$ok) {
        return '<p>Struktur dokumen Word tidak dapat dibaca.</p>';
    }

    $body = null;
    foreach ($dom->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'body') as $el) {
        $body = $el;
        break;
    }
    if (!$body) {
        $bodies = $dom->getElementsByTagName('body');
        $body = $bodies->length ? $bodies->item(0) : null;
    }
    if (!$body) {
        return '<p>Isi dokumen tidak dikenali.</p>';
    }

    return kepatuhanDocxBlockHtml($body);
}

function kepatuhanRenderXlsx(string $absPath): string
{
    require_once dirname(__DIR__) . '/helpers/SimpleXlsxReader.php';
    $reader = new SimpleXlsxReader($absPath);
    $sheets = $reader->getSheetNames();
    if (empty($sheets)) {
        return '<p>File Excel kosong.</p>';
    }
    $html = '';
    foreach ($sheets as $sheetName) {
        $rows = $reader->readSheetRaw($sheetName);
        $html .= '<h3 class="sheet-title">' . htmlspecialchars((string) $sheetName, ENT_QUOTES, 'UTF-8') . '</h3>';
        $html .= '<div class="table-wrap"><table class="docx-table">';
        $maxCol = 1;
        foreach ($rows as $row) {
            if (!empty($row)) {
                $maxCol = max($maxCol, (int) max(array_keys($row)));
            }
        }
        $count = 0;
        foreach ($rows as $row) {
            if ($count++ > 300) {
                $html .= '<tr><td colspan="' . $maxCol . '">Pratinjau dibatasi 300 baris.</td></tr>';
                break;
            }
            $html .= '<tr>';
            for ($c = 1; $c <= $maxCol; $c++) {
                $html .= '<td>' . htmlspecialchars((string) ($row[$c] ?? ''), ENT_QUOTES, 'UTF-8') . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</table></div>';
    }
    return $html;
}

$previewHtml = '';
$previewError = '';
$previewMode = 'none';

if (!$fileExists) {
    $previewError = 'File fisik tidak ditemukan di server.';
} elseif (in_array($ext, ['pdf'], true)) {
    $previewMode = 'pdf';
} elseif (in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
    $previewMode = 'image';
} elseif (in_array($ext, ['doc', 'docx'], true)) {
    $previewMode = 'html';
    try {
        $previewHtml = kepatuhanRenderDocx($absPath);
        if (trim(strip_tags($previewHtml)) === '') {
            $previewError = 'Dokumen tidak memiliki teks yang dapat ditampilkan. Silakan unduh file asli.';
            $previewMode = 'none';
        }
    } catch (Throwable $e) {
        $previewError = 'Gagal menampilkan dokumen Word. Silakan unduh file asli.';
        $previewMode = 'none';
    }
} elseif (in_array($ext, ['xlsx'], true)) {
    $previewMode = 'html';
    try {
        $previewHtml = kepatuhanRenderXlsx($absPath);
    } catch (Throwable $e) {
        $previewError = 'Gagal menampilkan file Excel. Silakan unduh file asli.';
        $previewMode = 'none';
    }
} else {
    $previewError = 'Pratinjau untuk tipe file ini tidak tersedia. Silakan unduh untuk membukanya.';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lihat Dokumen — <?= htmlspecialchars($doc['judul']) ?></title>
    <link rel="stylesheet" href="../assets/style.css">
    <style>
        .viewer-wrap { background:#fff; border:1px solid #e2e8f0; border-radius:12px; overflow:hidden; }
        .viewer-meta { padding:1rem 1.25rem; border-bottom:1px solid #e2e8f0; display:flex; justify-content:space-between; gap:1rem; flex-wrap:wrap; }
        .viewer-meta h2 { margin:0 0 0.35rem; font-size:1.15rem; color:#0f172a; }
        .viewer-meta p { margin:0; color:#64748b; font-size:0.85rem; }
        .viewer-actions { display:flex; gap:0.5rem; align-items:flex-start; }
        .viewer-body { padding:1.25rem; min-height:60vh; }
        .viewer-frame { width:100%; height:80vh; border:0; background:#f8fafc; }
        .viewer-image { max-width:100%; height:auto; display:block; margin:0 auto; }
        .docx-table { width:100%; border-collapse:collapse; margin:0.75rem 0; font-size:0.9rem; }
        .docx-table td, .docx-table th { border:1px solid #cbd5e1; padding:0.4rem 0.55rem; vertical-align:top; }
        .docx-content p { margin:0.35rem 0; color:#0f172a; line-height:1.55; }
        .sheet-title { margin:1.25rem 0 0.5rem; font-size:1rem; }
        .table-wrap { overflow-x:auto; }
        .empty-preview { text-align:center; color:#64748b; padding:3rem 1rem; }
    </style>
</head>
<body>
<?php
$page_title = 'Lihat Dokumen Kepatuhan';
$page_subtitle = 'Hasil asesmen / dokumen yang diunggah oleh kepatuhan';
include __DIR__ . '/../includes/navbar.php';
?>
<div class="container">
    <?php include __DIR__ . '/../includes/page_header.inc.php'; ?>
    <div class="viewer-wrap">
        <div class="viewer-meta">
            <div>
                <h2><?= htmlspecialchars($doc['judul']) ?></h2>
                <p>
                    <?= htmlspecialchars($kategori_labels[$doc['kategori']] ?? $doc['kategori']) ?>
                    · <?= htmlspecialchars($doc['nama_uploader'] ?? 'Kepatuhan') ?>
                    · <?= date('d M Y, H:i', strtotime($doc['tanggal_upload'])) ?>
                    · <?= strtoupper(htmlspecialchars($ext)) ?>
                </p>
            </div>
            <div class="viewer-actions">
                <a href="hasil_dokumen.php" class="btn btn-secondary btn-sm">← Kembali</a>
                <a href="<?= htmlspecialchars($serveUrl) ?>" class="btn btn-primary btn-sm" download>⬇️ Unduh</a>
            </div>
        </div>
        <div class="viewer-body">
            <?php if ($previewMode === 'pdf'): ?>
                <iframe class="viewer-frame" src="<?= htmlspecialchars($serveUrl) ?>" title="Pratinjau PDF"></iframe>
            <?php elseif ($previewMode === 'image'): ?>
                <img class="viewer-image" src="<?= htmlspecialchars($serveUrl) ?>" alt="<?= htmlspecialchars($doc['judul']) ?>">
            <?php elseif ($previewMode === 'html'): ?>
                <div class="docx-content"><?= $previewHtml ?></div>
            <?php else: ?>
                <div class="empty-preview">
                    <p><?= htmlspecialchars($previewError ?: 'Dokumen tidak dapat ditampilkan.') ?></p>
                    <a href="<?= htmlspecialchars($serveUrl) ?>" class="btn btn-primary btn-sm" style="margin-top:1rem;">Unduh File</a>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
