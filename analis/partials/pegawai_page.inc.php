<?php
/**
 * Halaman form analis untuk PPPK / Perangkat Desa (tanpa tab usaha).
 * Variabel dari input.php: $jenis_pekerjaan, $form_banner_title, $catatan_revisi_display,
 * $edit_id_pengajuan, $prefill_json. Wajib set $pegawai_tipe_save sebelum include.
 */
if (!isset($pegawai_tipe_save) || !in_array($pegawai_tipe_save, ['pppk', 'perangkat_desa'], true)) {
    $pegawai_tipe_save = 'pppk';
}
$FORM_BANNER = $form_banner_title ?? '';
$CATATAN_REVISI_UI = $catatan_revisi_display ?? '';
$EDIT_ID_PENGAJUAN = isset($edit_id_pengajuan) ? (int) $edit_id_pengajuan : 0;
$PREFILL_JSON_OUT = $prefill_json ?? 'null';

/** @var array $RPC_CONFIG */
/** @var float $RPC_PERSEN_MAKS */
/** @var string $RPC_DASAR_LABEL */
/** @var string $RPC_AS_OF_DATE */
include __DIR__ . '/pegawai_head_raw.inc.php';
?>

<body>
    <?php
    $page_title = 'Input Analisa Kredit (' . strtoupper(str_replace('_', ' ', $pegawai_tipe_save)) . ')';
    $page_subtitle = $FORM_BANNER !== '' ? $FORM_BANNER : 'Formulir analisa pengajuan kredit';
    include __DIR__ . '/../../includes/navbar.php';
    ?>

    <div class="container form-content">
        <?php include __DIR__ . '/../../includes/page_header.inc.php'; ?>
        <div style="display:flex; justify-content:space-between; align-items:center; gap:0.75rem; flex-wrap:wrap;">
            <div style="display:flex; align-items:center; gap:0.75rem; flex-wrap:wrap;">
                <button type="button" class="btn btn-secondary" onclick="if (document.referrer) { history.back(); } else { window.location.href = '../dashboard.php'; }">← Kembali</button>
            </div>
            <a href="riwayat.php" class="btn btn-secondary">Lihat Riwayat</a>
        </div>

        <?php if ($FORM_BANNER !== ''): ?>
            <div
                style="margin-top:1rem;padding:0.85rem 1.1rem;background:#eff6ff;border:1px solid #93c5fd;border-radius:10px;color:#1e3a5f;font-size:0.95rem;">
                <strong><?= htmlspecialchars($FORM_BANNER) ?></strong>
            </div>
        <?php endif; ?>

        <?php if ($CATATAN_REVISI_UI !== ''): ?>
            <div
                style="margin-top:1rem;padding:1rem 1.15rem;background:#fffbeb;border:1px solid #fde68a;border-radius:10px;color:#78350f;font-size:0.92rem;line-height:1.5;">
                <strong>Catatan revisi / penolakan dari atasan:</strong><br>
                <?= nl2br(htmlspecialchars($CATATAN_REVISI_UI)) ?>
            </div>
        <?php endif; ?>

        <?php if (empty($RPC_CONFIG['id_parameter'])): ?>
            <div style="margin-top:1rem;padding:0.85rem 1.1rem;background:#fefce8;border:1px solid #fef08a;border-radius:10px;color:#854d0e;font-size:0.95rem;">
                <strong>&#9888; Peringatan Parameter Belum Ada/Aktif:</strong> Sistem menggunakan logika fallback standar (<?= $RPC_PERSEN_MAKS ?>% × <?= $RPC_DASAR_LABEL ?>) karena parameter pengajuan <strong><?= htmlspecialchars($jenis_pekerjaan ?? $pegawai_tipe_save) ?></strong> ini belum dikonfigurasi / disetujui.
            </div>
        <?php else: ?>
            <div style="margin-top:1rem;padding:0.85rem 1.1rem;background:#f0fdfa;border:1px solid #5eead4;border-radius:10px;color:#134e4a;font-size:0.95rem;">
                <strong>&#10004; Repayment Parameter Tersinkronisasi:</strong> Menggunakan dasar <strong><?= $RPC_PERSEN_MAKS ?>% × <?= $RPC_DASAR_LABEL ?></strong> (As-of: <?= htmlspecialchars($RPC_AS_OF_DATE) ?>). <?= !empty($RPC_CONFIG['locked']) ? '<strong>[TERKUNCI]</strong>' : '' ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($active_revisions)): ?>
        <div style="background:#fee2e2; border:1px solid #ef4444; border-radius:8px; padding:1.5rem; margin-bottom:1.5rem;">
            <h3 style="color:#b91c1c; margin-top:0; font-size:1.1rem; display:flex; align-items:center; gap:8px;">
                <svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0zM12 9v4m0 4h.01"></path></svg>
                ANALISA MEMERLUKAN REVISI
            </h3>
            <ul style="color:#991b1b; padding-left:1.5rem; margin-bottom:1rem; line-height:1.6;">
            <?php foreach($active_revisions as $rev): ?>
                <li>
                    <strong><?= htmlspecialchars(strtoupper($rev['tab_name'])) ?></strong> 
                    <?= $rev['field_name'] ? ' - <span>' . htmlspecialchars($rev['field_name']) . '</span>' : '' ?><br/>
                    <i>"<?= nl2br(htmlspecialchars($rev['revision_note'])) ?>"</i>
                </li>
            <?php endforeach; ?>
            </ul>
            <p style="margin:0;">
                <a href="#tab-<?= htmlspecialchars(strtolower($active_revisions[0]['tab_name'])) ?>" style="background:#dc2626; color:#fff; padding:8px 16px; border-radius:6px; text-decoration:none; display:inline-block; font-weight:bold; font-size:0.9rem;">
                    Lanjutkan Revisi &rarr;
                </a>
            </p>
        </div>
        <?php endif; ?>

        <?php
        if (!function_exists('renderTabBadgePegawai')) {
            function renderTabBadgePegawai($tabKey, $checkpoints) {
                $status = $checkpoints[$tabKey] ?? 'DRAFT';
                if ($status === 'APPROVED') return ' <span style="color:#16a34a; margin-left:4px;" title="Sudah Benar / Approved">&#10004;</span>';
                if ($status === 'REVISION') return ' <span style="color:#dc2626; margin-left:4px;" title="Perlu Revisi">&#9888;</span>';
                if ($status === 'FIXED') return ' <span style="color:#ca8a04; margin-left:4px;" title="Sedang Diperbaiki">&#10000;</span>';
                if ($status === 'FILLED') return ' <span style="color:#2563eb; margin-left:4px;" title="Terisi">&#9679;</span>';
                return '';
            }
        }
        $chk = $checkpoints ?? [];
        ?>
        <div class="form-stepper">
            <a href="#tab-pemohon" class="nav-link-step active" data-target="tab-pemohon">1. Data Pribadi<?= renderTabBadgePegawai('pemohon', $chk) ?></a>
            <a href="#tab-penghasilan" class="nav-link-step" data-target="tab-penghasilan">2. Analisa<?= renderTabBadgePegawai('penghasilan', $chk) ?></a>
            <a href="#tab-struktur" class="nav-link-step" data-target="tab-struktur">3. Struktur Kredit<?= renderTabBadgePegawai('struktur', $chk) ?></a>
            <a href="#tab-agunan" class="nav-link-step" data-target="tab-agunan">4. Agunan<?= renderTabBadgePegawai('agunan', $chk) ?></a>
            <a href="#tab-6c" class="nav-link-step" data-target="tab-6c">5. Analisa 6C<?= renderTabBadgePegawai('6c', $chk) ?></a>
            <a href="#tab-scoring" class="nav-link-step" data-target="tab-scoring">6. Review & Submit<?= renderTabBadgePegawai('scoring', $chk) ?></a>
        </div>

        <form method="POST" enctype="multipart/form-data" onsubmit="return false;">
            <input type="hidden" id="id_pengajuan" name="id_pengajuan"
                value="<?= $EDIT_ID_PENGAJUAN > 0 ? (int) $EDIT_ID_PENGAJUAN : '' ?>">
            <input type="hidden" name="jenis_pekerjaan" id="jenis_pekerjaan_hidden"
                value="<?= htmlspecialchars($jenis_pekerjaan ?? 'umum', ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="angsuran_diajukan" value="0">

            <div class="form-area">
                <?php if (isset($success)): ?>
                    <div style="background:#dcfce7; color:#166534; padding:1rem; margin-bottom:1.5rem; border-radius:8px;">
                        &#10004; <?= $success ?></div>
                <?php endif; ?>
                <?php if (isset($error)): ?>
                    <div style="background:#fee2e2; color:#991b1b; padding:1rem; margin-bottom:1.5rem; border-radius:8px;">
                        &#9888; <?= $error ?></div>
                <?php endif; ?>

                <?php include __DIR__ . '/tab_pemohon_pegawai.inc.php'; ?>

                <?php
                if ($pegawai_tipe_save === 'pppk') {
                    include __DIR__ . '/tab_penghasilan_pppk_improved.inc.php';
                } else {
                    include __DIR__ . '/tab_penghasilan_desa_improved.inc.php';
                }
                ?>
                
                <?php include __DIR__ . '/tabs_kredit_lanjutan.inc.php'; ?>
            </div>
        </form>
    </div>
    <script>
        window.__ANALIS_PREFILL__ = <?= $PREFILL_JSON_OUT ?>;
    </script>
    <script>
        (function () {
            function escSel(s) {
                return String(s).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
            }
            function setId(id, value) {
                if (value === null || value === undefined) return;
                var el = document.getElementById(id);
                if (el) el.value = value;
            }
            function setField(name, value) {
                if (value === null || value === undefined) return;
                var el = document.querySelector('form [name="' + escSel(name) + '"]');
                if (!el || el.type === 'file') return;
                el.value = value;
            }
            function normalizeJenisSlug(value) {
                return String(value || '')
                    .trim()
                    .toLowerCase()
                    .replace(/[_\s]+/g, ' ');
            }

            document.addEventListener('DOMContentLoaded', function () {
                var P = window.__ANALIS_PREFILL__;
                if (!P || !P.pengajuan) return;
                var pg = P.pengajuan;
                var jenis = normalizeJenisSlug(pg.jenis_pekerjaan || '');

                Object.keys(pg).forEach(function (k) {
                    if (k.indexOf('[') !== -1) return;
                    setField(k, pg[k]);
                });
                var selStat = document.querySelector('select[name="status_perkawinan"]');
                if (selStat && pg.status_perkawinan) selStat.value = pg.status_perkawinan;
                if (typeof togglePasangan === 'function' && selStat) togglePasangan(selStat.value);

                var marker = normalizeJenisSlug(pg.nama_usaha || '');

                if (jenis === 'pppk' || marker.indexOf('pppk') !== -1) {
                    setId('pppk_no_sk', pg.bidang_usaha || pg.pppk_agunan_no_sk || '');
                    setId('pppk_gaji', pg.omset_per_bulan);
                    setId('pppk_biaya_hidup', pg.biaya_operasional);
                    // Tanggal kontrak (stored in lama_usaha & departemen_bagian for backward compat)
                    if (pg.lama_usaha) setId('pppk_tgl_awal', pg.lama_usaha);
                    if (pg.departemen_bagian) setId('pppk_tgl_akhir', pg.departemen_bagian);
                    if (pg.lama_usaha && pg.departemen_bagian) {
                        setTimeout(function() {
                            if (typeof calculateSisaMasaKerja === 'function') calculateSisaMasaKerja();
                        }, 100);
                    }
                    // Prefill angsuran Bank Wonosobo (total cicilan lain)
                    var totalAngsuranLama = parseFloat(pg.cicilan_lain) || 0;
                    if (totalAngsuranLama > 0) {
                        setTimeout(function() {
                            if (typeof pppkAddAngsuran === 'function') {
                                pppkAddAngsuran();
                                var nominalInput = document.querySelector('.pppk-angsuran-nominal');
                                if (nominalInput) {
                                    nominalInput.value = totalAngsuranLama;
                                    if (typeof pppkUpdateTotalAngsuran === 'function') pppkUpdateTotalAngsuran();
                                }
                            }
                        }, 200);
                    }
                } else if (jenis.indexOf('perangkat desa') !== -1 || marker.indexOf('perangkat desa') !== -1) {
                    var jabatan = pg.jabatan || '';
                    setId('desk_jabatan', jabatan);
                    setId('desk_jaminan', pg.bidang_usaha);
                    // Tanggal kontrak (stored in lama_usaha & departemen_bagian)
                    if (pg.lama_usaha) setId('desk_tgl_mulai', pg.lama_usaha);
                    
                    // Set tanggal akhir untuk semua jabatan
                    if (pg.departemen_bagian) setId('desk_tgl_akhir', pg.departemen_bagian);
                    if (pg.lama_usaha || (pg.departemen_bagian && jabatan)) {
                        setTimeout(function() {
                            if (typeof toggleDesaJabatanFields === 'function') toggleDesaJabatanFields();
                            if (typeof calculateSisaMasaJabatan === 'function') calculateSisaMasaJabatan();
                        }, 100);
                    }
                    // Prefill angsuran Bank Wonosobo (total cicilan lain)
                    var totalAngsuranLamaDesa = parseFloat(pg.cicilan_lain) || 0;
                    if (totalAngsuranLamaDesa > 0) {
                        setTimeout(function() {
                            if (typeof desaAddAngsuran === 'function') {
                                desaAddAngsuran();
                                var nominalInput = document.querySelector('.desa-angsuran-nominal');
                                var namaInput = document.querySelector('.desa-angsuran-nama');
                                if (namaInput && !namaInput.value) {
                                    namaInput.value = 'ANGSURAN LAMA';
                                }
                                if (nominalInput) {
                                    nominalInput.value = totalAngsuranLamaDesa;
                                    if (typeof formatDesaCurrencyInput === 'function') formatDesaCurrencyInput(nominalInput);
                                    if (typeof desaUpdateTotalAngsuran === 'function') desaUpdateTotalAngsuran();
                                }
                            }
                        }, 200);
                    }
                    var om = parseFloat(pg.omset_per_bulan) || 0;
                    var tamb = parseFloat(pg.cashflow_usaha) || 0;
                    var biayaHidup = parseFloat(pg.biaya_hidup) || 0;
                    
                    var tetap = Math.round(Math.max(0, om - tamb));
                    var tambahan = Math.round(tamb);
                    
                    setId('desk_penghasilan_tetap', tetap);
                    setId('desk_tambahan_penghasilan', tambahan);
                    setId('desk_biaya_hidup', biayaHidup);
                    
                    setTimeout(function() {
                        ['desk_penghasilan_tetap', 'desk_tambahan_penghasilan', 'desk_biaya_hidup'].forEach(function(id) {
                            var el = document.getElementById(id);
                            if (el && typeof formatDesaCurrencyInput === 'function') {
                                formatDesaCurrencyInput(el);
                            }
                        });
                    }, 150);
                }

                if (P.neraca && P.neraca.aktiva_kas != null) {
                    setField('neraca_kas', P.neraca.aktiva_kas);
                    setField('neraca_bank', P.neraca.aktiva_tabungan);
                    setField('neraca_tanah', P.neraca.aktiva_tanah);
                    setField('neraca_kendaraan', P.neraca.aktiva_kendaraan);
                    setField('neraca_stok', P.neraca.aktiva_stok);
                    setField('neraca_lain', P.neraca.aktiva_lainnya);
                    setField('neraca_hutang_bank', P.neraca.pasiva_hutang_bank);
                    setField('neraca_hutang_lain', P.neraca.pasiva_hutang_lain);
                    setField('neraca_modal', P.neraca.pasiva_modal);
                }
                if (P.analisa_5c) {
                    var a = P.analisa_5c;
                    setField('score_character', a.character_score);
                    setField('score_capacity', a.capacity_score);
                    setField('score_capital', a.capital_score);
                    setField('score_condition', a.condition_score);
                    setField('score_collateral', a.collateral_score);
                    setField('score_constraint', a.constraint_score);
                    setField('catatan_5c', a.catatan_5c);
                    setField('catatan_character', a.catatan_character);
                    setField('catatan_capacity', a.catatan_capacity);
                    setField('catatan_capital', a.catatan_capital);
                    setField('catatan_collateral', a.catatan_collateral);
                    setField('catatan_condition', a.catatan_condition);
                    setField('catatan_constraint', a.catatan_constraint_risk);
                    if (a.rekomendasi) {
                        var rs = document.querySelector('select[name="rekomendasi_6c"]');
                        if (rs) rs.value = a.rekomendasi;
                    }
                }
                (P.jaminan_tanah || []).forEach(function (row) {
                    if (typeof addAgunan === 'function') {
                        addAgunan('tanah_bangunan');
                        var idx = agunanCounter - 1;
                        var card = document.getElementById('agunan-card-' + idx);
                        if (!card) return;
                        var setN = function (nm, v) {
                            if (v == null) return;
                            var inp = card.querySelector('[name="' + nm + '"]');
                            if (inp) inp.value = v;
                        };
                        setN('luas_tanah[]', row.luas_tanah);
                        setN('harga_tanah_sppt[]', row.harga_tanah_sppt);
                        setN('harga_tanah_pasar[]', row.harga_tanah_pasar);
                        setN('luas_bangunan[]', row.luas_bangunan);
                        setN('luas_bangunan_2[]', row.luas_bangunan_2);
                        setN('harga_bangunan_m2[]', row.harga_bangunan_m2);
                        setN('nomor_surat[]', row.nomor_surat);
                        setN('atas_nama[]', row.atas_nama);
                        setN('alamat[]', row.alamat_agunan);
                        var ks = card.querySelector('select[name="kategori_agunan[]"]');
                        if (ks && row.kategori_agunan) ks.value = row.kategori_agunan;
                        var js = card.querySelector('select[name="jenis_surat[]"]');
                        if (js && row.jenis_surat) js.value = row.jenis_surat;
                        if (typeof calcAgunanTanah === 'function') calcAgunanTanah(idx);
                    }
                });
                (P.jaminan_kendaraan || []).forEach(function (row) {
                    if (typeof addAgunan === 'function') {
                        addAgunan('kendaraan');
                        var idx = agunanCounter - 1;
                        var card = document.getElementById('agunan-card-' + idx);
                        if (!card) return;
                        var setN = function (nm, v) {
                            if (v == null) return;
                            var inp = card.querySelector('[name="' + nm + '"]');
                            if (inp) inp.value = v;
                        };
                        setN('merk[]', row.merk);
                        setN('tipe[]', row.tipe);
                        setN('tahun[]', row.tahun_pembuatan);
                        setN('nopol[]', row.no_polisi);
                        setN('norangka[]', row.no_rangka);
                        setN('nomesin[]', row.no_mesin);
                        setN('bpkb_nama[]', row.nama_pemilik);
                        setN('nilai_pasar[]', row.nilai_pasar);
                        if (typeof calcAgunanKendaraan === 'function') calcAgunanKendaraan(idx);
                    }
                });
                if (typeof calcStruktur === 'function') calcStruktur();
                if (typeof calc6C === 'function') calc6C();
                if (typeof recalcAgunanTotals === 'function') recalcAgunanTotals();
                if (typeof updateScoringSummary === 'function') updateScoringSummary();
            });
        })();
    </script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const isRevisiMode = <?= json_encode(isset($st) && ($st === 'revisi' || $st === 'revisi_diajukan')) ?>;
    const checkpoints = <?= isset($checkpoints_json) ? $checkpoints_json : '{}' ?>;
    if (isRevisiMode) {
        const tabs = document.querySelectorAll('.tab-content');
        tabs.forEach(tab => {
            const tabId = tab.id.replace('tab-', '');
            const status = checkpoints[tabId] || 'DRAFT';
            if (status !== 'REVISION' && status !== 'FIXED') {
                const elements = tab.querySelectorAll('input, select, textarea, button:not(.nav-link-step)');
                elements.forEach(el => {
                    if(!el.classList.contains('accordion-btn')) {
                        el.disabled = true; el.style.opacity = '0.7'; el.style.cursor = 'not-allowed';
                    }
                });
                const header = tab.querySelector('.tab-title') || tab.querySelector('h3');
                if (header) {
                    header.innerHTML += ' <span style="font-size:0.8rem; background:#e2e8f0; color:#475569; padding:2px 8px; border-radius:12px; margin-left:10px; vertical-align:middle;">&lang; TERKUNCI &rang;</span>';
                }
            }
        });
    }
});
</script>
