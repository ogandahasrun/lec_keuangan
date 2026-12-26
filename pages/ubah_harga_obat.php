<?php
// Pastikan file tidak diakses langsung tanpa login
if (!isset($_SESSION['username'])) {
    header("Location: login.php");
    exit;
}

// Cek hak akses: Admin Utama (tabel `admin`) atau `hak_akses.keuangan = '1'`
$is_allowed = false;
if (function_exists('cekRoleAksesKeuangan')) {
    $akses_cek = cekRoleAksesKeuangan($koneksi, $_SESSION['username']);
    $is_allowed = $akses_cek['allowed'];
} else {
    $stmtAdm = $koneksi->prepare("SELECT 1 FROM admin WHERE aes_decrypt(usere, 'nur') = ? LIMIT 1");
    if ($stmtAdm) {
        $stmtAdm->bind_param("s", $_SESSION['username']);
        $stmtAdm->execute();
        $resAdm = $stmtAdm->get_result();
        if ($resAdm && $resAdm->num_rows > 0) $is_allowed = true;
        $stmtAdm->close();
    }
    if (!$is_allowed) {
        $stmtHak = $koneksi->prepare("SELECT 1 FROM hak_akses WHERE nik = ? AND keuangan = '1' LIMIT 1");
        if ($stmtHak) {
            $stmtHak->bind_param("s", $_SESSION['username']);
            $stmtHak->execute();
            $resHak = $stmtHak->get_result();
            if ($resHak && $resHak->num_rows > 0) $is_allowed = true;
            $stmtHak->close();
        }
    }
}

if (!$is_allowed) {
    echo '<div class="page-header">';
    echo '<h1 class="page-title">Akses Ditolak</h1>';
    echo '<p class="page-subtitle">Anda tidak memiliki izin untuk membuka halaman Ubah Harga Obat.</p>';
    echo '</div>';
    echo '<div class="content-card" style="border-color: var(--danger); color: #feb2b2;">';
    echo '<i class="fas fa-lock" style="margin-right:8px;"></i> Halaman ini hanya dapat diakses oleh <strong>Admin Utama</strong> atau pegawai dengan hak akses <strong>Keuangan</strong> (<code>hak_akses.keuangan = 1</code>).';
    echo '</div>';
    return;
}

// Helper format Rupiah
if (!function_exists('formatRpObat')) {
    function formatRpObat($val): string {
        return 'Rp ' . number_format((float)$val, 0, ',', '.');
    }
}

// Helper IP klien untuk trackersql
if (!function_exists('getClientIpTracker')) {
    function getClientIpTracker(): string {
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($parts[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '127.0.0.1';
    }
}

// CSRF Token
if (empty($_SESSION['csrf_ubah_harga_obat'])) {
    $_SESSION['csrf_ubah_harga_obat'] = bin2hex(random_bytes(32));
}

// Filter parameter GET
$q              = trim($_GET['q'] ?? '');
$tgl_awal       = $_GET['tgl_awal'] ?? date('Y-m-d', strtotime('-7 days'));
$tgl_akhir      = $_GET['tgl_akhir'] ?? date('Y-m-d');
$semua_tanggal  = isset($_GET['semua_tanggal']) && $_GET['semua_tanggal'] === '1';
$status_lanjut  = $_GET['status_lanjut'] ?? '';
$kd_pj          = $_GET['kd_pj'] ?? '';
$status_bayar   = $_GET['status_bayar'] ?? 'Belum Bayar';
$selected_nr    = trim($_GET['no_rawat'] ?? '');

// Susun query string filter agar tetap terjaga saat pilih pasien / setelah simpan
$filter_params = [
    'page'          => 'ubah_harga_obat',
    'q'             => $q,
    'tgl_awal'      => $tgl_awal,
    'tgl_akhir'     => $tgl_akhir,
    'status_lanjut' => $status_lanjut,
    'kd_pj'         => $kd_pj,
    'status_bayar'  => $status_bayar,
];
if ($semua_tanggal) {
    $filter_params['semua_tanggal'] = '1';
}

// =========================================================================
// PROSES POST: SIMPAN PERUBAHAN HARGA OBAT
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'simpan_harga') {
    $post_nr    = trim($_POST['no_rawat'] ?? '');
    $csrf_post  = $_POST['csrf_token'] ?? '';
    $keterangan = trim($_POST['keterangan'] ?? '');
    $keterangan = preg_replace('/\s+/', ' ', $keterangan);
    $items      = $_POST['items'] ?? [];

    // Redirect target (pertahankan filter)
    $redirect_params = $filter_params;
    if ($post_nr !== '') {
        $redirect_params['no_rawat'] = $post_nr;
    }
    $redirect_url = 'index.php?' . http_build_query($redirect_params);

    if (!hash_equals($_SESSION['csrf_ubah_harga_obat'], $csrf_post)) {
        $_SESSION['flash_ubah_harga'] = [
            'type' => 'danger',
            'msg'  => 'Sesi formulir tidak valid atau sudah digunakan (CSRF). Silakan muat ulang halaman dan coba lagi.'
        ];
        header("Location: " . $redirect_url);
        exit;
    }

    if ($post_nr === '') {
        $_SESSION['flash_ubah_harga'] = [
            'type' => 'danger',
            'msg'  => 'Nomor rawat tidak valid.'
        ];
        header("Location: " . $redirect_url);
        exit;
    }

    if (mb_strlen($keterangan) < 3) {
        $_SESSION['flash_ubah_harga'] = [
            'type' => 'danger',
            'msg'  => 'Keterangan / alasan perubahan harga wajib diisi (minimal 3 karakter).'
        ];
        header("Location: " . $redirect_url);
        exit;
    }

    if (mb_strlen($keterangan) > 300) {
        $keterangan = mb_substr($keterangan, 0, 300);
    }

    if (!is_array($items) || count($items) === 0) {
        $_SESSION['flash_ubah_harga'] = [
            'type' => 'danger',
            'msg'  => 'Tidak ada data obat yang dikirimkan.'
        ];
        header("Location: " . $redirect_url);
        exit;
    }

    // Validasi awal semua nilai numerik sebelum membuka transaksi
    $parsed_items = [];
    foreach ($items as $idx => $item) {
        $tgl_perawatan = $item['tgl_perawatan'] ?? '';
        $jam           = $item['jam'] ?? '';
        $kode_brng     = $item['kode_brng'] ?? '';
        $no_batch      = $item['no_batch'] ?? '';
        $no_faktur     = $item['no_faktur'] ?? '';

        $raw_biaya     = str_replace(',', '.', trim((string)($item['biaya_obat'] ?? '')));
        $raw_embalase  = str_replace(',', '.', trim((string)($item['embalase'] ?? '0')));
        $raw_tuslah    = str_replace(',', '.', trim((string)($item['tuslah'] ?? '0')));

        if ($tgl_perawatan === '' || $jam === '' || $kode_brng === '') {
            $_SESSION['flash_ubah_harga'] = [
                'type' => 'danger',
                'msg'  => 'Kunci identifikasi item obat tidak lengkap pada baris ke-' . ((int)$idx + 1) . '.'
            ];
            header("Location: " . $redirect_url);
            exit;
        }

        if (!is_numeric($raw_biaya) || !is_numeric($raw_embalase) || !is_numeric($raw_tuslah)) {
            $_SESSION['flash_ubah_harga'] = [
                'type' => 'danger',
                'msg'  => 'Nilai harga, embalase, atau tuslah harus berupa angka yang valid pada item ' . htmlspecialchars($kode_brng) . '.'
            ];
            header("Location: " . $redirect_url);
            exit;
        }

        $biaya_baru    = round((float)$raw_biaya, 2);
        $embalase_baru = round((float)$raw_embalase, 2);
        $tuslah_baru   = round((float)$raw_tuslah, 2);

        if ($biaya_baru < 0 || $embalase_baru < 0 || $tuslah_baru < 0) {
            $_SESSION['flash_ubah_harga'] = [
                'type' => 'danger',
                'msg'  => 'Nilai harga, embalase, dan tuslah tidak boleh bernilai negatif pada item ' . htmlspecialchars($kode_brng) . '.'
            ];
            header("Location: " . $redirect_url);
            exit;
        }

        $parsed_items[] = [
            'tgl_perawatan' => $tgl_perawatan,
            'jam'           => $jam,
            'kode_brng'     => $kode_brng,
            'no_batch'      => $no_batch,
            'no_faktur'     => $no_faktur,
            'biaya_obat'    => $biaya_baru,
            'embalase'      => $embalase_baru,
            'tuslah'        => $tuslah_baru,
        ];
    }

    // Mulai transaksi atomik dengan penguncian baris (FOR UPDATE)
    $koneksi->begin_transaction();
    try {
        // 1. Validasi ulang status bayar + cek nota & piutang secara berlapis
        $stmtCek = $koneksi->prepare("
            SELECT rp.no_rawat, rp.status_bayar,
                   (SELECT COUNT(*) FROM nota_jalan nj WHERE nj.no_rawat = rp.no_rawat) AS ada_nota_jalan,
                   (SELECT COUNT(*) FROM nota_inap ni WHERE ni.no_rawat = rp.no_rawat) AS ada_nota_inap,
                   (SELECT COUNT(*) FROM piutang_pasien pp WHERE pp.no_rawat = rp.no_rawat) AS ada_piutang
            FROM reg_periksa rp
            WHERE rp.no_rawat = ?
            FOR UPDATE
        ");
        if (!$stmtCek) {
            throw new Exception('Gagal menyiapkan pengecekan status pasien.');
        }
        $stmtCek->bind_param("s", $post_nr);
        $stmtCek->execute();
        $resCek = $stmtCek->get_result();
        $rowStatus = $resCek ? $resCek->fetch_assoc() : null;
        $stmtCek->close();

        if (!$rowStatus) {
            throw new Exception('Data registrasi pasien tidak ditemukan.');
        }

        $alasan_tolak = [];
        if ($rowStatus['status_bayar'] !== 'Belum Bayar') {
            $alasan_tolak[] = "status pasien sudah '" . $rowStatus['status_bayar'] . "'";
        }
        if ((int)$rowStatus['ada_nota_jalan'] > 0) {
            $alasan_tolak[] = 'sudah tercatat di nota_jalan';
        }
        if ((int)$rowStatus['ada_nota_inap'] > 0) {
            $alasan_tolak[] = 'sudah tercatat di nota_inap';
        }
        if ((int)$rowStatus['ada_piutang'] > 0) {
            $alasan_tolak[] = 'sudah tercatat di piutang_pasien';
        }

        if (!empty($alasan_tolak)) {
            throw new Exception('Perubahan ditolak karena ' . implode(', ', $alasan_tolak) . '.');
        }

        // 2. Siapkan statement SELECT (lock item), UPDATE, dan INSERT trackersql
        $stmtGetItem = $koneksi->prepare("
            SELECT h_beli, biaya_obat, jml, embalase, tuslah, total
            FROM detail_pemberian_obat
            WHERE tgl_perawatan = ? AND jam = ? AND no_rawat = ? AND kode_brng = ? AND no_batch = ? AND no_faktur = ?
            FOR UPDATE
        ");
        $stmtUpdate = $koneksi->prepare("
            UPDATE detail_pemberian_obat
            SET biaya_obat = ?, embalase = ?, tuslah = ?, total = ?
            WHERE tgl_perawatan = ? AND jam = ? AND no_rawat = ? AND kode_brng = ? AND no_batch = ? AND no_faktur = ?
        ");
        $stmtLog = $koneksi->prepare("
            INSERT INTO trackersql (tanggal, sqle, usere)
            VALUES (NOW(), ?, ?)
        ");

        if (!$stmtGetItem || !$stmtUpdate || !$stmtLog) {
            throw new Exception('Gagal menyiapkan query pembaruan atau log trackersql.');
        }

        $client_ip     = getClientIpTracker();
        $usere_log     = substr($_SESSION['username'], 0, 20);
        $updated_count = 0;
        $below_hpp_cnt = 0;
        $sum_lama_chg  = 0.0;
        $sum_baru_chg  = 0.0;

        foreach ($parsed_items as $it) {
            $stmtGetItem->bind_param(
                "ssssss",
                $it['tgl_perawatan'],
                $it['jam'],
                $post_nr,
                $it['kode_brng'],
                $it['no_batch'],
                $it['no_faktur']
            );
            $stmtGetItem->execute();
            $resItem = $stmtGetItem->get_result();
            $existing = $resItem ? $resItem->fetch_assoc() : null;

            if (!$existing) {
                throw new Exception("Item obat {$it['kode_brng']} ({$it['tgl_perawatan']} {$it['jam']}) tidak ditemukan atau sudah dihapus.");
            }

            $h_beli_lama   = (float)($existing['h_beli'] ?? 0);
            $biaya_lama    = (float)($existing['biaya_obat'] ?? 0);
            $jml           = (float)($existing['jml'] ?? 0);
            $embalase_lama = (float)($existing['embalase'] ?? 0);
            $tuslah_lama   = (float)($existing['tuslah'] ?? 0);
            $total_lama    = (float)($existing['total'] ?? 0);

            $biaya_baru    = $it['biaya_obat'];
            $embalase_baru = $it['embalase'];
            $tuslah_baru   = $it['tuslah'];
            $total_baru    = round(($biaya_baru * $jml) + $embalase_baru + $tuslah_baru, 2);

            $berubah = (
                abs($biaya_baru - $biaya_lama) > 0.001 ||
                abs($embalase_baru - $embalase_lama) > 0.001 ||
                abs($tuslah_baru - $tuslah_lama) > 0.001 ||
                abs($total_baru - $total_lama) > 0.001
            );

            if (!$berubah) {
                continue;
            }

            // Eksekusi UPDATE hanya pada item yang benar-benar berubah
            $stmtUpdate->bind_param(
                "ddddssssss",
                $biaya_baru,
                $embalase_baru,
                $tuslah_baru,
                $total_baru,
                $it['tgl_perawatan'],
                $it['jam'],
                $post_nr,
                $it['kode_brng'],
                $it['no_batch'],
                $it['no_faktur']
            );
            if (!$stmtUpdate->execute()) {
                throw new Exception("Gagal memperbarui obat {$it['kode_brng']}: " . $stmtUpdate->error);
            }

            // Susun log terstruktur ke trackersql beserta keterangan
            $sqle_log = sprintf(
                "%s [UBAH_HARGA_OBAT] update detail_pemberian_obat set biaya_obat=%s, embalase=%s, tuslah=%s, total=%s where tgl_perawatan='%s' and jam='%s' and no_rawat='%s' and kode_brng='%s' and no_batch='%s' and no_faktur='%s' | LAMA: biaya_obat=%s, embalase=%s, tuslah=%s, total=%s | KET: %s",
                $client_ip,
                $biaya_baru,
                $embalase_baru,
                $tuslah_baru,
                $total_baru,
                str_replace("'", "\\'", $it['tgl_perawatan']),
                str_replace("'", "\\'", $it['jam']),
                str_replace("'", "\\'", $post_nr),
                str_replace("'", "\\'", $it['kode_brng']),
                str_replace("'", "\\'", $it['no_batch']),
                str_replace("'", "\\'", $it['no_faktur']),
                $biaya_lama,
                $embalase_lama,
                $tuslah_lama,
                $total_lama,
                $keterangan
            );

            $stmtLog->bind_param("ss", $sqle_log, $usere_log);
            if (!$stmtLog->execute()) {
                throw new Exception("Gagal mencatat log ke trackersql: " . $stmtLog->error);
            }

            $updated_count++;
            $sum_lama_chg += $total_lama;
            $sum_baru_chg += $total_baru;
            if ($h_beli_lama > 0 && $biaya_baru < $h_beli_lama) {
                $below_hpp_cnt++;
            }
        }

        $stmtGetItem->close();
        $stmtUpdate->close();
        $stmtLog->close();

        if ($updated_count === 0) {
            $koneksi->rollback();
            $_SESSION['flash_ubah_harga'] = [
                'type' => 'info',
                'msg'  => 'Tidak ada perubahan harga, embalase, atau tuslah yang dilakukan.'
            ];
            header("Location: " . $redirect_url);
            exit;
        }

        $koneksi->commit();
        // Rotasi CSRF token setelah transaksi berhasil
        $_SESSION['csrf_ubah_harga_obat'] = bin2hex(random_bytes(32));

        $selisih = $sum_baru_chg - $sum_lama_chg;
        $selisih_label = ($selisih < 0)
            ? 'berkurang ' . formatRpObat(abs($selisih))
            : 'bertambah ' . formatRpObat($selisih);
        $extra_warn = $below_hpp_cnt > 0
            ? " (Catatan: {$below_hpp_cnt} item diset di bawah harga beli.)"
            : '';

        $_SESSION['flash_ubah_harga'] = [
            'type' => 'success',
            'msg'  => "Berhasil memperbarui {$updated_count} item obat untuk No. Rawat {$post_nr} — total item berubah {$selisih_label}. Perubahan & keterangan telah dicatat ke trackersql.{$extra_warn}"
        ];
        header("Location: " . $redirect_url);
        exit;

    } catch (Exception $e) {
        $koneksi->rollback();
        $_SESSION['flash_ubah_harga'] = [
            'type' => 'danger',
            'msg'  => $e->getMessage()
        ];
        header("Location: " . $redirect_url);
        exit;
    }
}

// Ambil flash message jika ada
$flash = $_SESSION['flash_ubah_harga'] ?? null;
unset($_SESSION['flash_ubah_harga']);

// =========================================================================
// DATA PENJAB UNTUK DROPDOWN FILTER
// =========================================================================
$list_pj = [];
$res_pj = mysqli_query($koneksi, "SELECT kd_pj, png_jawab FROM penjab ORDER BY png_jawab ASC");
if ($res_pj) {
    while ($r_pj = mysqli_fetch_assoc($res_pj)) {
        $list_pj[] = $r_pj;
    }
}

// =========================================================================
// QUERY DAFTAR PASIEN YANG MEMILIKI OBAT
// =========================================================================
$where = ["1=1"];
$bind_types = "";
$bind_vals  = [];

if (!$semua_tanggal) {
    $where[] = "rp.tgl_registrasi BETWEEN ? AND ?";
    $bind_types .= "ss";
    $bind_vals[] = $tgl_awal;
    $bind_vals[] = $tgl_akhir;
}

if ($status_bayar === 'Belum Bayar' || $status_bayar === 'Sudah Bayar') {
    $where[] = "rp.status_bayar = ?";
    $bind_types .= "s";
    $bind_vals[] = $status_bayar;
}

if ($status_lanjut === 'Ralan' || $status_lanjut === 'Ranap') {
    $where[] = "rp.status_lanjut = ?";
    $bind_types .= "s";
    $bind_vals[] = $status_lanjut;
}

if ($kd_pj !== '') {
    $where[] = "rp.kd_pj = ?";
    $bind_types .= "s";
    $bind_vals[] = $kd_pj;
}

if ($q !== '') {
    $where[] = "(rp.no_rawat LIKE ? OR rp.no_rkm_medis LIKE ? OR p.nm_pasien LIKE ?)";
    $like_q = '%' . $q . '%';
    $bind_types .= "sss";
    $bind_vals[] = $like_q;
    $bind_vals[] = $like_q;
    $bind_vals[] = $like_q;
}

$sql_pasien = "
    SELECT
        rp.no_rawat,
        rp.tgl_registrasi,
        rp.jam_reg,
        rp.no_rkm_medis,
        p.nm_pasien,
        rp.status_lanjut,
        rp.status_bayar,
        pj.png_jawab,
        COUNT(dpo.kode_brng) AS jml_item,
        SUM(dpo.total) AS total_obat,
        (nj.no_rawat IS NOT NULL) AS ada_nota_jalan,
        (ni.no_rawat IS NOT NULL) AS ada_nota_inap,
        (pp.no_rawat IS NOT NULL) AS ada_piutang
    FROM reg_periksa rp
    STRAIGHT_JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
    STRAIGHT_JOIN penjab pj ON rp.kd_pj = pj.kd_pj
    STRAIGHT_JOIN detail_pemberian_obat dpo ON dpo.no_rawat = rp.no_rawat
    LEFT JOIN nota_jalan nj ON nj.no_rawat = rp.no_rawat
    LEFT JOIN nota_inap ni ON ni.no_rawat = rp.no_rawat
    LEFT JOIN piutang_pasien pp ON pp.no_rawat = rp.no_rawat
    WHERE " . implode(" AND ", $where) . "
    GROUP BY
        rp.no_rawat, rp.tgl_registrasi, rp.jam_reg, rp.no_rkm_medis,
        p.nm_pasien, rp.status_lanjut, rp.status_bayar, pj.png_jawab,
        nj.no_rawat, ni.no_rawat, pp.no_rawat
    ORDER BY rp.tgl_registrasi DESC, rp.jam_reg DESC, rp.no_rawat DESC
    LIMIT 100
";

$list_pasien = [];
$stmtList = $koneksi->prepare($sql_pasien);
if ($stmtList) {
    if ($bind_types !== '') {
        $stmtList->bind_param($bind_types, ...$bind_vals);
    }
    $stmtList->execute();
    $resList = $stmtList->get_result();
    if ($resList) {
        while ($rowP = $resList->fetch_assoc()) {
            $list_pasien[] = $rowP;
        }
    }
    $stmtList->close();
}

// =========================================================================
// QUERY DETAIL PASIEN & OBAT JIKA ADA no_rawat DIPILIH
// =========================================================================
$detail_pasien = null;
$detail_obat   = [];
$bisa_edit     = false;
$alasan_kunci  = [];

if ($selected_nr !== '') {
    $stmtDetailP = $koneksi->prepare("
        SELECT
            rp.no_rawat,
            rp.tgl_registrasi,
            rp.jam_reg,
            rp.no_rkm_medis,
            p.nm_pasien,
            rp.status_lanjut,
            rp.status_bayar,
            rp.stts,
            pj.kd_pj,
            pj.png_jawab,
            pl.nm_poli,
            dk.nm_dokter,
            (SELECT COUNT(*) FROM nota_jalan nj WHERE nj.no_rawat = rp.no_rawat) AS ada_nota_jalan,
            (SELECT COUNT(*) FROM nota_inap ni WHERE ni.no_rawat = rp.no_rawat) AS ada_nota_inap,
            (SELECT COUNT(*) FROM piutang_pasien pp WHERE pp.no_rawat = rp.no_rawat) AS ada_piutang
        FROM reg_periksa rp
        INNER JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
        INNER JOIN penjab pj ON rp.kd_pj = pj.kd_pj
        LEFT JOIN poliklinik pl ON rp.kd_poli = pl.kd_poli
        LEFT JOIN dokter dk ON rp.kd_dokter = dk.kd_dokter
        WHERE rp.no_rawat = ?
        LIMIT 1
    ");
    if ($stmtDetailP) {
        $stmtDetailP->bind_param("s", $selected_nr);
        $stmtDetailP->execute();
        $resDP = $stmtDetailP->get_result();
        $detail_pasien = $resDP ? $resDP->fetch_assoc() : null;
        $stmtDetailP->close();
    }

    if ($detail_pasien) {
        if ($detail_pasien['status_bayar'] !== 'Belum Bayar') {
            $alasan_kunci[] = "Status registrasi sudah '" . $detail_pasien['status_bayar'] . "'";
        }
        if ((int)$detail_pasien['ada_nota_jalan'] > 0) {
            $alasan_kunci[] = 'Sudah memiliki nota di nota_jalan';
        }
        if ((int)$detail_pasien['ada_nota_inap'] > 0) {
            $alasan_kunci[] = 'Sudah memiliki nota di nota_inap';
        }
        if ((int)$detail_pasien['ada_piutang'] > 0) {
            $alasan_kunci[] = 'Sudah tercatat di piutang_pasien';
        }
        $bisa_edit = empty($alasan_kunci);

        $stmtObat = $koneksi->prepare("
            SELECT
                dpo.tgl_perawatan,
                dpo.jam,
                dpo.no_rawat,
                dpo.kode_brng,
                dpo.h_beli,
                dpo.biaya_obat,
                dpo.jml,
                dpo.embalase,
                dpo.tuslah,
                dpo.total,
                dpo.status,
                dpo.kd_bangsal,
                dpo.no_batch,
                dpo.no_faktur,
                b.nm_bangsal,
                db.nama_brng,
                db.kode_sat,
                db.dasar,
                db.h_beli AS master_h_beli,
                db.ralan,
                db.kelas1,
                db.kelas2,
                db.kelas3,
                db.utama,
                db.vip,
                db.vvip,
                db.karyawan
            FROM detail_pemberian_obat dpo
            INNER JOIN databarang db ON dpo.kode_brng = db.kode_brng
            LEFT JOIN bangsal b ON dpo.kd_bangsal = b.kd_bangsal
            WHERE dpo.no_rawat = ?
            ORDER BY dpo.tgl_perawatan ASC, dpo.jam ASC, db.nama_brng ASC
        ");
        if ($stmtObat) {
            $stmtObat->bind_param("s", $selected_nr);
            $stmtObat->execute();
            $resObat = $stmtObat->get_result();
            if ($resObat) {
                while ($rowO = $resObat->fetch_assoc()) {
                    $detail_obat[] = $rowO;
                }
            }
            $stmtObat->close();
        }
    }
}
?>

<style>
.uho-alert {
    padding: 14px 18px;
    border-radius: 10px;
    margin-bottom: 20px;
    font-size: 14px;
    display: flex;
    align-items: flex-start;
    gap: 12px;
    line-height: 1.5;
}
.uho-alert-success {
    background: rgba(56, 161, 105, 0.15);
    border: 1px solid rgba(56, 161, 105, 0.5);
    color: #9ae6b4;
}
.uho-alert-danger {
    background: rgba(229, 62, 62, 0.15);
    border: 1px solid rgba(229, 62, 62, 0.5);
    color: #feb2b2;
}
.uho-alert-warning {
    background: rgba(236, 201, 75, 0.15);
    border: 1px solid rgba(236, 201, 75, 0.5);
    color: #faf089;
}
.uho-alert-info {
    background: rgba(66, 153, 225, 0.15);
    border: 1px solid rgba(66, 153, 225, 0.5);
    color: #90cdf4;
}

.uho-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
}
.uho-badge-green  { background: rgba(56, 161, 105, 0.2); color: #68d391; border: 1px solid rgba(56, 161, 105, 0.4); }
.uho-badge-red    { background: rgba(229, 62, 62, 0.2); color: #fc8181; border: 1px solid rgba(229, 62, 62, 0.4); }
.uho-badge-amber  { background: rgba(236, 201, 75, 0.2); color: #f6e05e; border: 1px solid rgba(236, 201, 75, 0.4); }
.uho-badge-blue   { background: rgba(66, 153, 225, 0.2); color: #63b3ed; border: 1px solid rgba(66, 153, 225, 0.4); }
.uho-badge-purple { background: rgba(159, 122, 234, 0.2); color: #b794f4; border: 1px solid rgba(159, 122, 234, 0.4); }

.uho-patient-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 14px;
    padding: 16px;
    background: rgba(0, 0, 0, 0.2);
    border: 1px solid var(--border);
    border-radius: 12px;
    margin-bottom: 18px;
}
.uho-info-label {
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: 0.5px;
    color: var(--text-muted);
    margin-bottom: 4px;
}
.uho-info-value {
    font-size: 14px;
    font-weight: 600;
    color: var(--text-main);
}

.uho-toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    align-items: flex-end;
    padding: 14px 16px;
    background: rgba(255, 20, 147, 0.05);
    border: 1px solid rgba(255, 20, 147, 0.25);
    border-radius: 12px;
    margin-bottom: 18px;
}
.uho-toolbar-group {
    display: flex;
    align-items: flex-end;
    gap: 8px;
    flex-wrap: wrap;
}

.uho-num-input {
    width: 115px;
    padding: 7px 10px;
    background: var(--background);
    border: 1px solid var(--border);
    border-radius: 6px;
    color: var(--text-main);
    font-size: 13px;
    text-align: right;
    font-variant-numeric: tabular-nums;
}
.uho-num-input:focus {
    outline: none;
    border-color: var(--primary);
    box-shadow: 0 0 0 2px rgba(255, 20, 147, 0.25);
}
.uho-num-input:disabled {
    opacity: 0.6;
    cursor: not-allowed;
}
.uho-num-input.is-changed {
    border-color: var(--primary);
    background: rgba(255, 20, 147, 0.1);
}
.uho-num-input.is-below-hpp {
    border-color: #ecc94b;
    background: rgba(236, 201, 75, 0.12);
}

.uho-row-changed {
    background: rgba(255, 20, 147, 0.06) !important;
}
.uho-row-changed td:first-child {
    box-shadow: inset 3px 0 0 var(--primary);
}
.uho-subtext {
    display: block;
    font-size: 11px;
    color: var(--text-muted);
    margin-top: 3px;
}
.uho-hpp-warn {
    display: none;
    margin-top: 4px;
    font-size: 11px;
    font-weight: 600;
    color: #f6e05e;
}
.uho-hpp-warn.show {
    display: inline-flex;
    align-items: center;
    gap: 4px;
}

.uho-summary-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 14px;
    margin-top: 18px;
    margin-bottom: 18px;
}
.uho-summary-box {
    background: rgba(0, 0, 0, 0.22);
    border: 1px solid var(--border);
    border-radius: 10px;
    padding: 14px 16px;
}
.uho-summary-box .label {
    font-size: 12px;
    color: var(--text-muted);
    margin-bottom: 6px;
}
.uho-summary-box .val {
    font-size: 20px;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}

.uho-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 8px;
}
.uho-chip {
    padding: 5px 11px;
    border-radius: 999px;
    background: rgba(255, 255, 255, 0.06);
    border: 1px solid var(--border);
    color: var(--text-muted);
    font-size: 12px;
    cursor: pointer;
    transition: all 0.15s ease;
}
.uho-chip:hover {
    border-color: var(--primary);
    color: var(--text-main);
    background: rgba(255, 20, 147, 0.12);
}

.uho-btn-xs {
    padding: 4px 8px;
    font-size: 11px;
    border-radius: 6px;
    border: 1px solid var(--border);
    background: var(--background);
    color: var(--text-muted);
    cursor: pointer;
    transition: all 0.15s ease;
}
.uho-btn-xs:hover {
    border-color: var(--primary);
    color: var(--text-main);
}
.uho-table-tight th,
.uho-table-tight td {
    padding: 10px 10px;
    font-size: 13px;
    vertical-align: top;
}
.uho-text-right {
    text-align: right !important;
    font-variant-numeric: tabular-nums;
}
</style>

<div class="page-header">
    <h1 class="page-title"><i class="fas fa-tags" style="color: var(--primary); margin-right: 10px;"></i>Ubah Harga Obat Pasien</h1>
    <p class="page-subtitle">Penyesuaian harga obat, embalase, dan tuslah pada <code>detail_pemberian_obat</code> khusus pasien berstatus <strong>Belum Bayar</strong>. Setiap perubahan dicatat ke <code>trackersql</code>.</p>
</div>

<?php if ($flash): ?>
    <div class="uho-alert uho-alert-<?= htmlspecialchars($flash['type']) ?>">
        <i class="fas <?= $flash['type'] === 'success' ? 'fa-check-circle' : ($flash['type'] === 'danger' ? 'fa-exclamation-circle' : 'fa-info-circle') ?>" style="margin-top:2px; font-size:16px;"></i>
        <div><?= htmlspecialchars($flash['msg']) ?></div>
    </div>
<?php endif; ?>

<!-- ======================================================================= -->
<!-- PANEL DETAIL & EDIT HARGA OBAT (JIKA PASIEN SUDAH DIPILIH)              -->
<!-- ======================================================================= -->
<?php if ($selected_nr !== ''): ?>
    <div class="content-card" id="panel-detail-obat" style="border-color: rgba(255, 20, 147, 0.4);">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
            <div>
                <h2 style="font-size:18px; font-weight:700; margin-bottom:4px;">
                    Detail Pemberian Obat — <?= htmlspecialchars($selected_nr) ?>
                </h2>
                <span style="font-size:13px; color:var(--text-muted);">
                    Perubahan hanya mengubah harga jual/embalase/tuslah &amp; total; kolom <code>h_beli</code> (HPP) tidak diubah.
                </span>
            </div>
            <a href="index.php?<?= htmlspecialchars(http_build_query($filter_params)) ?>" class="btn btn-secondary" style="padding:8px 14px; font-size:13px;">
                <i class="fas fa-times"></i> Tutup Detail
            </a>
        </div>

        <?php if (!$detail_pasien): ?>
            <div class="uho-alert uho-alert-danger">
                <i class="fas fa-exclamation-triangle"></i>
                <div>Nomor rawat <strong><?= htmlspecialchars($selected_nr) ?></strong> tidak ditemukan pada tabel <code>reg_periksa</code>.</div>
            </div>
        <?php else: ?>
            <!-- Info Pasien -->
            <div class="uho-patient-grid">
                <div>
                    <div class="uho-info-label">No. Rawat</div>
                    <div class="uho-info-value"><?= htmlspecialchars($detail_pasien['no_rawat']) ?></div>
                </div>
                <div>
                    <div class="uho-info-label">Pasien (No. RM)</div>
                    <div class="uho-info-value"><?= htmlspecialchars($detail_pasien['nm_pasien']) ?> <span style="color:var(--text-muted); font-weight:400;">(<?= htmlspecialchars($detail_pasien['no_rkm_medis']) ?>)</span></div>
                </div>
                <div>
                    <div class="uho-info-label">Tgl Registrasi</div>
                    <div class="uho-info-value"><?= htmlspecialchars($detail_pasien['tgl_registrasi']) ?> <?= htmlspecialchars(substr($detail_pasien['jam_reg'] ?? '', 0, 5)) ?></div>
                </div>
                <div>
                    <div class="uho-info-label">Jenis &amp; Poli / Dokter</div>
                    <div class="uho-info-value">
                        <span class="uho-badge <?= $detail_pasien['status_lanjut'] === 'Ranap' ? 'uho-badge-purple' : 'uho-badge-blue' ?>">
                            <?= htmlspecialchars($detail_pasien['status_lanjut']) ?>
                        </span>
                        <span style="font-size:12px; color:var(--text-muted); display:block; margin-top:4px; font-weight:400;">
                            <?= htmlspecialchars($detail_pasien['nm_poli'] ?: '-') ?> / <?= htmlspecialchars($detail_pasien['nm_dokter'] ?: '-') ?>
                        </span>
                    </div>
                </div>
                <div>
                    <div class="uho-info-label">Penanggung Jawab</div>
                    <div class="uho-info-value"><?= htmlspecialchars($detail_pasien['png_jawab']) ?></div>
                </div>
                <div>
                    <div class="uho-info-label">Status Pembayaran</div>
                    <div class="uho-info-value">
                        <?php if ($bisa_edit): ?>
                            <span class="uho-badge uho-badge-green"><i class="fas fa-unlock"></i> Belum Bayar (Bisa Edit)</span>
                        <?php else: ?>
                            <span class="uho-badge uho-badge-red"><i class="fas fa-lock"></i> Terkunci</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <?php if (!$bisa_edit): ?>
                <div class="uho-alert uho-alert-danger">
                    <i class="fas fa-lock" style="margin-top:2px;"></i>
                    <div>
                        <strong>Harga obat tidak dapat diubah</strong> karena: <?= htmlspecialchars(implode('; ', $alasan_kunci)) ?>. Data ditampilkan dalam mode baca saja (read-only).
                    </div>
                </div>
            <?php endif; ?>

            <?php if (empty($detail_obat)): ?>
                <div class="uho-alert uho-alert-info">
                    <i class="fas fa-info-circle"></i>
                    <div>Pasien ini belum memiliki data pemberian obat pada tabel <code>detail_pemberian_obat</code>.</div>
                </div>
            <?php else: ?>
                <form method="POST" action="index.php?<?= htmlspecialchars(http_build_query(array_merge($filter_params, ['no_rawat' => $selected_nr]))) ?>" id="formUbahHarga">
                    <input type="hidden" name="action" value="simpan_harga">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_ubah_harga_obat']) ?>">
                    <input type="hidden" name="no_rawat" value="<?= htmlspecialchars($detail_pasien['no_rawat']) ?>">

                    <?php if ($bisa_edit): ?>
                        <!-- Alat Bantu Ubah Cepat -->
                        <div class="uho-toolbar">
                            <div class="uho-toolbar-group">
                                <div>
                                    <label class="form-label" style="font-size:12px; margin-bottom:4px;">Diskon Semua Harga Obat (%)</label>
                                    <input type="number" id="massDiskonPct" class="form-control" style="width:120px; padding:7px 10px;" min="0" max="100" step="0.5" placeholder="Misal: 20">
                                </div>
                                <button type="button" class="btn btn-secondary" style="padding:8px 12px; font-size:13px;" onclick="terapkanDiskonMassal()">
                                    <i class="fas fa-percent"></i> Terapkan Diskon
                                </button>
                            </div>

                            <div class="uho-toolbar-group">
                                <div>
                                    <label class="form-label" style="font-size:12px; margin-bottom:4px;">Terapkan Preset Harga (<code>databarang</code>)</label>
                                    <select id="massPresetHarga" class="form-control" style="width:190px; padding:7px 10px;">
                                        <option value="">-- Pilih Preset Harga --</option>
                                        <option value="h_beli">Harga Beli Pemberian (h_beli)</option>
                                        <option value="dasar">Harga Dasar (dasar)</option>
                                        <option value="karyawan">Harga Karyawan (karyawan)</option>
                                        <option value="ralan">Harga Ralan (ralan)</option>
                                        <option value="kelas3">Harga Kelas 3</option>
                                        <option value="kelas2">Harga Kelas 2</option>
                                        <option value="kelas1">Harga Kelas 1</option>
                                    </select>
                                </div>
                                <button type="button" class="btn btn-secondary" style="padding:8px 12px; font-size:13px;" onclick="terapkanPresetMassal()">
                                    <i class="fas fa-magic"></i> Terapkan
                                </button>
                            </div>

                            <div class="uho-toolbar-group" style="margin-left:auto;">
                                <button type="button" class="btn btn-secondary" style="padding:8px 12px; font-size:13px;" onclick="nolkanEmbalaseTuslah()">
                                    <i class="fas fa-eraser"></i> Nolkan Embalase &amp; Tuslah
                                </button>
                                <button type="button" class="btn btn-secondary" style="padding:8px 12px; font-size:13px;" onclick="resetSemuaBaris()">
                                    <i class="fas fa-undo"></i> Reset Asli
                                </button>
                            </div>
                        </div>
                    <?php endif; ?>

                    <!-- Tabel Item Obat -->
                    <div class="table-responsive" style="max-height: 55vh;">
                        <table class="table-custom uho-table-tight" id="tabelDetailObat">
                            <thead>
                                <tr>
                                    <th style="width:40px;">No</th>
                                    <th>Waktu &amp; Lokasi</th>
                                    <th>Obat (<code>databarang</code>)</th>
                                    <th class="uho-text-right">Qty</th>
                                    <th class="uho-text-right">Ref. H. Beli</th>
                                    <th class="uho-text-right">Harga Satuan (<code>biaya_obat</code>)</th>
                                    <th class="uho-text-right">Embalase</th>
                                    <th class="uho-text-right">Tuslah</th>
                                    <th class="uho-text-right">Subtotal (<code>total</code>)</th>
                                    <?php if ($bisa_edit): ?>
                                        <th style="width:95px; text-align:center;">Aksi</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $grand_total_lama = 0.0;
                                foreach ($detail_obat as $i => $ob):
                                    $h_beli   = (float)($ob['h_beli'] ?? 0);
                                    $biaya    = (float)($ob['biaya_obat'] ?? 0);
                                    $jml      = (float)($ob['jml'] ?? 0);
                                    $embalase = (float)($ob['embalase'] ?? 0);
                                    $tuslah   = (float)($ob['tuslah'] ?? 0);
                                    $total    = (float)($ob['total'] ?? 0);
                                    $grand_total_lama += $total;
                                    $is_below_init = ($h_beli > 0 && $biaya < $h_beli);
                                ?>
                                <tr class="uho-obat-row"
                                    data-idx="<?= $i ?>"
                                    data-jml="<?= htmlspecialchars((string)$jml) ?>"
                                    data-h-beli="<?= htmlspecialchars((string)$h_beli) ?>"
                                    data-dasar="<?= htmlspecialchars((string)((float)($ob['dasar'] ?? 0))) ?>"
                                    data-karyawan="<?= htmlspecialchars((string)((float)($ob['karyawan'] ?? 0))) ?>"
                                    data-ralan="<?= htmlspecialchars((string)((float)($ob['ralan'] ?? 0))) ?>"
                                    data-kelas1="<?= htmlspecialchars((string)((float)($ob['kelas1'] ?? 0))) ?>"
                                    data-kelas2="<?= htmlspecialchars((string)((float)($ob['kelas2'] ?? 0))) ?>"
                                    data-kelas3="<?= htmlspecialchars((string)((float)($ob['kelas3'] ?? 0))) ?>"
                                    data-orig-biaya="<?= htmlspecialchars((string)$biaya) ?>"
                                    data-orig-embalase="<?= htmlspecialchars((string)$embalase) ?>"
                                    data-orig-tuslah="<?= htmlspecialchars((string)$tuslah) ?>"
                                    data-orig-total="<?= htmlspecialchars((string)$total) ?>">
                                    <td>
                                        <?= $i + 1 ?>
                                        <!-- Kunci primer lengkap (6 kolom bersama no_rawat) -->
                                        <input type="hidden" name="items[<?= $i ?>][tgl_perawatan]" value="<?= htmlspecialchars($ob['tgl_perawatan']) ?>">
                                        <input type="hidden" name="items[<?= $i ?>][jam]" value="<?= htmlspecialchars($ob['jam']) ?>">
                                        <input type="hidden" name="items[<?= $i ?>][kode_brng]" value="<?= htmlspecialchars($ob['kode_brng']) ?>">
                                        <input type="hidden" name="items[<?= $i ?>][no_batch]" value="<?= htmlspecialchars($ob['no_batch']) ?>">
                                        <input type="hidden" name="items[<?= $i ?>][no_faktur]" value="<?= htmlspecialchars($ob['no_faktur']) ?>">
                                    </td>
                                    <td style="white-space:nowrap;">
                                        <div><?= htmlspecialchars($ob['tgl_perawatan']) ?></div>
                                        <span class="uho-subtext"><?= htmlspecialchars($ob['jam']) ?> • <?= htmlspecialchars($ob['status'] ?? '-') ?></span>
                                        <?php if (!empty($ob['nm_bangsal'])): ?>
                                            <span class="uho-subtext"><?= htmlspecialchars($ob['nm_bangsal']) ?></span>
                                        <?php endif; ?>
                                        <?php if ($ob['no_batch'] !== '' || $ob['no_faktur'] !== ''): ?>
                                            <span class="uho-subtext">Batch: <?= htmlspecialchars($ob['no_batch'] ?: '-') ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-weight:600;"><?= htmlspecialchars($ob['nama_brng']) ?></div>
                                        <span class="uho-subtext">
                                            <code><?= htmlspecialchars($ob['kode_brng']) ?></code> • <?= htmlspecialchars($ob['kode_sat'] ?? '-') ?>
                                        </span>
                                    </td>
                                    <td class="uho-text-right" style="font-weight:600;">
                                        <?= rtrim(rtrim(number_format($jml, 2, ',', '.'), '0'), ',') ?>
                                    </td>
                                    <td class="uho-text-right" style="white-space:nowrap;">
                                        <div><?= formatRpObat($h_beli) ?></div>
                                        <span class="uho-subtext">Dasar: <?= formatRpObat($ob['dasar'] ?? 0) ?></span>
                                    </td>
                                    <td class="uho-text-right">
                                        <input type="number"
                                               step="any"
                                               min="0"
                                               name="items[<?= $i ?>][biaya_obat]"
                                               class="uho-num-input uho-input-biaya <?= $is_below_init ? 'is-below-hpp' : '' ?>"
                                               value="<?= htmlspecialchars((string)$biaya) ?>"
                                               <?= $bisa_edit ? '' : 'disabled' ?>
                                               required>
                                        <span class="uho-subtext uho-orig-biaya-label" style="display:none;">Asli: <?= formatRpObat($biaya) ?></span>
                                        <span class="uho-hpp-warn <?= $is_below_init ? 'show' : '' ?>">
                                            <i class="fas fa-exclamation-triangle"></i> Di bawah H. Beli
                                        </span>
                                    </td>
                                    <td class="uho-text-right">
                                        <input type="number"
                                               step="any"
                                               min="0"
                                               name="items[<?= $i ?>][embalase]"
                                               class="uho-num-input uho-input-embalase"
                                               style="width:95px;"
                                               value="<?= htmlspecialchars((string)$embalase) ?>"
                                               <?= $bisa_edit ? '' : 'disabled' ?>
                                               required>
                                        <span class="uho-subtext uho-orig-embalase-label" style="display:none;">Asli: <?= formatRpObat($embalase) ?></span>
                                    </td>
                                    <td class="uho-text-right">
                                        <input type="number"
                                               step="any"
                                               min="0"
                                               name="items[<?= $i ?>][tuslah]"
                                               class="uho-num-input uho-input-tuslah"
                                               style="width:95px;"
                                               value="<?= htmlspecialchars((string)$tuslah) ?>"
                                               <?= $bisa_edit ? '' : 'disabled' ?>
                                               required>
                                        <span class="uho-subtext uho-orig-tuslah-label" style="display:none;">Asli: <?= formatRpObat($tuslah) ?></span>
                                    </td>
                                    <td class="uho-text-right" style="white-space:nowrap;">
                                        <div class="uho-row-total" style="font-weight:700;"><?= formatRpObat($total) ?></div>
                                        <span class="uho-subtext uho-row-diff"></span>
                                    </td>
                                    <?php if ($bisa_edit): ?>
                                        <td style="text-align:center; white-space:nowrap;">
                                            <button type="button" class="uho-btn-xs" title="Set harga satuan ke Harga Beli (h_beli)" onclick="setBarisKeHpp(<?= $i ?>)">= H.Beli</button>
                                            <button type="button" class="uho-btn-xs" title="Kembalikan baris ini ke nilai asli" onclick="resetBaris(<?= $i ?>)"><i class="fas fa-undo"></i></button>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Ringkasan Perubahan Live -->
                    <div class="uho-summary-grid">
                        <div class="uho-summary-box">
                            <div class="label">Total Obat Awal</div>
                            <div class="val" id="sumTotalLama"><?= formatRpObat($grand_total_lama) ?></div>
                        </div>
                        <div class="uho-summary-box">
                            <div class="label">Total Obat Setelah Diubah</div>
                            <div class="val" id="sumTotalBaru" style="color: var(--primary);"><?= formatRpObat($grand_total_lama) ?></div>
                        </div>
                        <div class="uho-summary-box">
                            <div class="label">Selisih Perubahan</div>
                            <div class="val" id="sumSelisih">Rp 0</div>
                            <span class="uho-subtext" id="sumPersen">0%</span>
                        </div>
                        <div class="uho-summary-box">
                            <div class="label">Status Item</div>
                            <div class="val" id="sumItemBerubah" style="font-size:17px;">0 item diubah</div>
                            <span class="uho-subtext" id="sumWarnHpp" style="color:#f6e05e;"></span>
                        </div>
                    </div>

                    <?php if ($bisa_edit): ?>
                        <!-- Peringatan Dinamis Jika Ada Item < H. Beli -->
                        <div class="uho-alert uho-alert-warning" id="bannerWarnHpp" style="display:none;">
                            <i class="fas fa-exclamation-triangle" style="margin-top:2px; font-size:16px;"></i>
                            <div id="bannerWarnHppText"></div>
                        </div>

                        <!-- Keterangan & Tombol Simpan -->
                        <div style="background: rgba(0,0,0,0.18); border:1px solid var(--border); border-radius:12px; padding:16px;">
                            <div class="form-group" style="margin-bottom:12px;">
                                <label class="form-label" for="inputKeterangan" style="color:var(--text-main);">
                                    Keterangan / Alasan Perubahan <span style="color:var(--danger);">*</span>
                                    <span style="font-weight:400; color:var(--text-muted); font-size:12px;">(Wajib diisi — akan dicatat di <code>trackersql</code>)</span>
                                </label>
                                <input type="text"
                                       id="inputKeterangan"
                                       name="keterangan"
                                       class="form-control"
                                       maxlength="300"
                                       placeholder="Contoh: Keringanan biaya pasien tidak mampu atas persetujuan manajemen"
                                       required>
                                <div class="uho-chips">
                                    <button type="button" class="uho-chip" onclick="isiKeterangan('Keringanan pasien tidak mampu')">Keringanan pasien tidak mampu</button>
                                    <button type="button" class="uho-chip" onclick="isiKeterangan('Diskon karyawan / keluarga')">Diskon karyawan / keluarga</button>
                                    <button type="button" class="uho-chip" onclick="isiKeterangan('Koreksi tarif obat pasien')">Koreksi tarif obat pasien</button>
                                    <button type="button" class="uho-chip" onclick="isiKeterangan('Kebijakan / persetujuan manajemen')">Kebijakan / persetujuan manajemen</button>
                                </div>
                            </div>

                            <div style="display:flex; justify-content:flex-end; align-items:center; gap:12px; flex-wrap:wrap;">
                                <span style="font-size:12px; color:var(--text-muted);">
                                    <i class="fas fa-shield-alt"></i> Status bayar akan diverifikasi ulang di server saat penyimpanan.
                                </span>
                                <button type="submit" class="btn btn-primary" id="btnSimpanHarga" style="height:42px; padding:0 24px;">
                                    <i class="fas fa-save"></i> Simpan Perubahan Harga
                                </button>
                            </div>
                        </div>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
<?php endif; ?>

<!-- ======================================================================= -->
<!-- PANEL FILTER & DAFTAR PASIEN                                            -->
<!-- ======================================================================= -->
<div class="content-card">
    <h2 style="font-size:17px; font-weight:700; margin-bottom:14px;">Cari Pasien</h2>
    <form method="GET" action="index.php" style="display:grid; grid-template-columns: repeat(auto-fit, minmax(175px, 1fr)); gap:14px; margin-bottom:18px; align-items:end;">
        <input type="hidden" name="page" value="ubah_harga_obat">

        <div class="form-group" style="margin:0; grid-column: span 2;">
            <label class="form-label" for="q">No. Rawat / No. RM / Nama Pasien</label>
            <input type="text" id="q" name="q" class="form-control" value="<?= htmlspecialchars($q) ?>" placeholder="Ketik no. rawat, no. RM, atau nama pasien...">
        </div>

        <div class="form-group" style="margin:0;">
            <label class="form-label" for="tgl_awal">Tgl Registrasi Awal</label>
            <input type="date" id="tgl_awal" name="tgl_awal" class="form-control" value="<?= htmlspecialchars($tgl_awal) ?>">
        </div>

        <div class="form-group" style="margin:0;">
            <label class="form-label" for="tgl_akhir">Tgl Registrasi Akhir</label>
            <input type="date" id="tgl_akhir" name="tgl_akhir" class="form-control" value="<?= htmlspecialchars($tgl_akhir) ?>">
        </div>

        <div class="form-group" style="margin:0;">
            <label class="form-label" for="status_bayar">Status Bayar</label>
            <select id="status_bayar" name="status_bayar" class="form-control">
                <option value="Belum Bayar" <?= $status_bayar === 'Belum Bayar' ? 'selected' : '' ?>>Belum Bayar (Default)</option>
                <option value="Semua" <?= $status_bayar === 'Semua' ? 'selected' : '' ?>>Semua Status</option>
                <option value="Sudah Bayar" <?= $status_bayar === 'Sudah Bayar' ? 'selected' : '' ?>>Sudah Bayar (Read-only)</option>
            </select>
        </div>

        <div class="form-group" style="margin:0;">
            <label class="form-label" for="status_lanjut">Jenis Perawatan</label>
            <select id="status_lanjut" name="status_lanjut" class="form-control">
                <option value="">-- Semua --</option>
                <option value="Ralan" <?= $status_lanjut === 'Ralan' ? 'selected' : '' ?>>Ralan</option>
                <option value="Ranap" <?= $status_lanjut === 'Ranap' ? 'selected' : '' ?>>Ranap</option>
            </select>
        </div>

        <div class="form-group" style="margin:0;">
            <label class="form-label" for="kd_pj">Penanggung Jawab</label>
            <select id="kd_pj" name="kd_pj" class="form-control">
                <option value="">-- Semua Penjab --</option>
                <?php foreach ($list_pj as $pj): ?>
                    <option value="<?= htmlspecialchars($pj['kd_pj']) ?>" <?= $kd_pj === $pj['kd_pj'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($pj['png_jawab']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group" style="margin:0; display:flex; align-items:center; gap:8px; height:42px;">
            <input type="checkbox" id="semua_tanggal" name="semua_tanggal" value="1" <?= $semua_tanggal ? 'checked' : '' ?> style="width:16px; height:16px; accent-color: var(--primary);">
            <label for="semua_tanggal" style="font-size:13px; color:var(--text-muted); cursor:pointer;">Abaikan rentang tanggal</label>
        </div>

        <div style="display:flex; gap:8px;">
            <button type="submit" class="btn btn-primary" style="height:42px;">
                <i class="fas fa-search"></i> Cari
            </button>
            <a href="index.php?page=ubah_harga_obat" class="btn btn-secondary" style="height:42px;">
                <i class="fas fa-redo"></i> Reset
            </a>
        </div>
    </form>

    <div style="font-size:13px; color:var(--text-muted); margin-bottom:12px;">
        Menampilkan <strong><?= count($list_pasien) ?></strong> pasien yang memiliki pemberian obat (maks. 100 data terbaru). Centang <em>Abaikan rentang tanggal</em> jika mencari pasien Ranap yang registrasi di luar rentang tanggal.
    </div>

    <div class="table-responsive">
        <table class="table-custom uho-table-tight">
            <thead>
                <tr>
                    <th>No. Rawat</th>
                    <th>Tgl Reg</th>
                    <th>No. RM</th>
                    <th>Nama Pasien</th>
                    <th>Jenis</th>
                    <th>Penjab</th>
                    <th class="uho-text-right">Jml Obat</th>
                    <th class="uho-text-right">Total Obat</th>
                    <th>Status</th>
                    <th style="text-align:center;">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($list_pasien)): ?>
                    <tr>
                        <td colspan="10" style="text-align:center; padding:28px; color:var(--text-muted);">
                            Tidak ditemukan pasien dengan pemberian obat sesuai filter.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($list_pasien as $ps):
                        $terkunci_nota = ((int)$ps['ada_nota_jalan'] > 0 || (int)$ps['ada_nota_inap'] > 0 || (int)$ps['ada_piutang'] > 0);
                        $row_editable  = ($ps['status_bayar'] === 'Belum Bayar' && !$terkunci_nota);
                        $is_selected   = ($ps['no_rawat'] === $selected_nr);
                        $link_detail   = 'index.php?' . http_build_query(array_merge($filter_params, ['no_rawat' => $ps['no_rawat']])) . '#panel-detail-obat';
                    ?>
                    <tr style="<?= $is_selected ? 'background: rgba(255, 20, 147, 0.12);' : '' ?>">
                        <td style="white-space:nowrap; font-weight:600;"><?= htmlspecialchars($ps['no_rawat']) ?></td>
                        <td style="white-space:nowrap;"><?= htmlspecialchars($ps['tgl_registrasi']) ?></td>
                        <td style="white-space:nowrap;"><?= htmlspecialchars($ps['no_rkm_medis']) ?></td>
                        <td><?= htmlspecialchars($ps['nm_pasien']) ?></td>
                        <td>
                            <span class="uho-badge <?= $ps['status_lanjut'] === 'Ranap' ? 'uho-badge-purple' : 'uho-badge-blue' ?>">
                                <?= htmlspecialchars($ps['status_lanjut']) ?>
                            </span>
                        </td>
                        <td><?= htmlspecialchars($ps['png_jawab']) ?></td>
                        <td class="uho-text-right"><?= (int)$ps['jml_item'] ?></td>
                        <td class="uho-text-right" style="font-weight:600; white-space:nowrap;"><?= formatRpObat($ps['total_obat']) ?></td>
                        <td style="white-space:nowrap;">
                            <?php if ($row_editable): ?>
                                <span class="uho-badge uho-badge-green"><i class="fas fa-unlock"></i> Belum Bayar</span>
                            <?php elseif ($ps['status_bayar'] === 'Belum Bayar' && $terkunci_nota): ?>
                                <span class="uho-badge uho-badge-amber" title="Status Belum Bayar tetapi sudah tercatat di nota/piutang"><i class="fas fa-lock"></i> Ada Nota/Piutang</span>
                            <?php else: ?>
                                <span class="uho-badge uho-badge-red"><i class="fas fa-lock"></i> Sudah Bayar</span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center; white-space:nowrap;">
                            <a href="<?= htmlspecialchars($link_detail) ?>" class="btn <?= $row_editable ? 'btn-primary' : 'btn-secondary' ?>" style="padding:6px 12px; font-size:12px;">
                                <i class="fas <?= $row_editable ? 'fa-edit' : 'fa-eye' ?>"></i>
                                <?= $row_editable ? 'Ubah Harga' : 'Lihat' ?>
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
(function() {
    const form = document.getElementById('formUbahHarga');
    if (!form) return;

    function formatRp(num) {
        const rounded = Math.round(num);
        const sign = rounded < 0 ? '-' : '';
        return sign + 'Rp ' + Math.abs(rounded).toLocaleString('id-ID');
    }

    function parseNum(val) {
        const n = parseFloat(String(val).replace(',', '.'));
        return isNaN(n) || n < 0 ? 0 : n;
    }

    function recalcAll() {
        const rows = document.querySelectorAll('.uho-obat-row');
        let totalLama = 0;
        let totalBaru = 0;
        let changedCount = 0;
        let belowHppCount = 0;

        rows.forEach(row => {
            const jml          = parseFloat(row.dataset.jml) || 0;
            const hBeli        = parseFloat(row.dataset.hBeli) || 0;
            const origBiaya    = parseFloat(row.dataset.origBiaya) || 0;
            const origEmbalase = parseFloat(row.dataset.origEmbalase) || 0;
            const origTuslah   = parseFloat(row.dataset.origTuslah) || 0;
            const origTotal    = parseFloat(row.dataset.origTotal) || 0;

            const inBiaya    = row.querySelector('.uho-input-biaya');
            const inEmbalase = row.querySelector('.uho-input-embalase');
            const inTuslah   = row.querySelector('.uho-input-tuslah');

            const biaya    = parseNum(inBiaya.value);
            const embalase = parseNum(inEmbalase.value);
            const tuslah   = parseNum(inTuslah.value);
            const subtotal = Math.round(((biaya * jml) + embalase + tuslah) * 100) / 100;

            totalLama += origTotal;
            totalBaru += subtotal;

            const biayaChg    = Math.abs(biaya - origBiaya) > 0.001;
            const embalaseChg = Math.abs(embalase - origEmbalase) > 0.001;
            const tuslahChg   = Math.abs(tuslah - origTuslah) > 0.001;
            const rowChg      = biayaChg || embalaseChg || tuslahChg || Math.abs(subtotal - origTotal) > 0.001;
            const belowHpp    = (hBeli > 0 && biaya < hBeli);

            if (rowChg) changedCount++;
            if (belowHpp) belowHppCount++;

            row.classList.toggle('uho-row-changed', rowChg);
            inBiaya.classList.toggle('is-changed', biayaChg && !belowHpp);
            inBiaya.classList.toggle('is-below-hpp', belowHpp);
            inEmbalase.classList.toggle('is-changed', embalaseChg);
            inTuslah.classList.toggle('is-changed', tuslahChg);

            const lblBiaya    = row.querySelector('.uho-orig-biaya-label');
            const lblEmbalase = row.querySelector('.uho-orig-embalase-label');
            const lblTuslah   = row.querySelector('.uho-orig-tuslah-label');
            if (lblBiaya) lblBiaya.style.display = biayaChg ? 'block' : 'none';
            if (lblEmbalase) lblEmbalase.style.display = embalaseChg ? 'block' : 'none';
            if (lblTuslah) lblTuslah.style.display = tuslahChg ? 'block' : 'none';

            const warnEl = row.querySelector('.uho-hpp-warn');
            if (warnEl) warnEl.classList.toggle('show', belowHpp);

            const totEl = row.querySelector('.uho-row-total');
            if (totEl) totEl.textContent = formatRp(subtotal);

            const diffEl = row.querySelector('.uho-row-diff');
            if (diffEl) {
                const diff = subtotal - origTotal;
                if (Math.abs(diff) > 0.5) {
                    diffEl.textContent = (diff > 0 ? '+' : '') + formatRp(diff);
                    diffEl.style.color = diff < 0 ? '#68d391' : '#fc8181';
                } else {
                    diffEl.textContent = '';
                }
            }
        });

        const selisih = totalBaru - totalLama;
        const pct = totalLama > 0 ? ((selisih / totalLama) * 100) : 0;

        document.getElementById('sumTotalLama').textContent = formatRp(totalLama);
        document.getElementById('sumTotalBaru').textContent = formatRp(totalBaru);

        const selEl = document.getElementById('sumSelisih');
        selEl.textContent = (selisih > 0 ? '+' : '') + formatRp(selisih);
        selEl.style.color = selisih < 0 ? '#68d391' : (selisih > 0 ? '#fc8181' : 'var(--text-main)');

        document.getElementById('sumPersen').textContent = (pct > 0 ? '+' : '') + pct.toFixed(1) + '% dari total awal';
        document.getElementById('sumItemBerubah').textContent = changedCount + ' item diubah';

        const warnSummary = document.getElementById('sumWarnHpp');
        const bannerWarn  = document.getElementById('bannerWarnHpp');
        const bannerText  = document.getElementById('bannerWarnHppText');

        if (belowHppCount > 0) {
            warnSummary.textContent = belowHppCount + ' item di bawah H. Beli';
            if (bannerWarn && bannerText) {
                bannerWarn.style.display = 'flex';
                bannerText.innerHTML = '<strong>Peringatan Harga Beli:</strong> Terdapat <strong>' + belowHppCount + ' item obat</strong> dengan harga satuan di bawah harga beli (<code>h_beli</code>). Perubahan tetap dapat disimpan apabila sudah sesuai kebijakan/persetujuan.';
            }
        } else {
            warnSummary.textContent = 'Semua harga ≥ H. Beli';
            warnSummary.style.color = 'var(--text-muted)';
            if (bannerWarn) bannerWarn.style.display = 'none';
        }

        if (belowHppCount > 0) {
            warnSummary.style.color = '#f6e05e';
        }

        form.dataset.changedCount = String(changedCount);
        form.dataset.belowHppCount = String(belowHppCount);
        form.dataset.totalLama = String(totalLama);
        form.dataset.totalBaru = String(totalBaru);
    }

    // Bind live recalculation
    form.querySelectorAll('.uho-num-input').forEach(inp => {
        inp.addEventListener('input', recalcAll);
    });

    // Global helper functions untuk tombol toolbar & aksi baris
    window.terapkanDiskonMassal = function() {
        const pctInput = document.getElementById('massDiskonPct');
        const pct = parseFloat(pctInput.value);
        if (isNaN(pct) || pct < 0 || pct > 100) {
            alert('Masukkan persentase diskon antara 0 sampai 100.');
            return;
        }
        document.querySelectorAll('.uho-obat-row').forEach(row => {
            const origBiaya = parseFloat(row.dataset.origBiaya) || 0;
            const baru = Math.round(origBiaya * (1 - pct / 100));
            row.querySelector('.uho-input-biaya').value = baru;
        });
        recalcAll();
    };

    window.terapkanPresetMassal = function() {
        const preset = document.getElementById('massPresetHarga').value;
        if (!preset) {
            alert('Pilih preset harga terlebih dahulu.');
            return;
        }
        const datasetMap = {
            h_beli: 'hBeli',
            dasar: 'dasar',
            karyawan: 'karyawan',
            ralan: 'ralan',
            kelas1: 'kelas1',
            kelas2: 'kelas2',
            kelas3: 'kelas3'
        };
        const key = datasetMap[preset];
        document.querySelectorAll('.uho-obat-row').forEach(row => {
            const val = parseFloat(row.dataset[key]) || 0;
            row.querySelector('.uho-input-biaya').value = val;
        });
        recalcAll();
    };

    window.nolkanEmbalaseTuslah = function() {
        document.querySelectorAll('.uho-obat-row').forEach(row => {
            row.querySelector('.uho-input-embalase').value = 0;
            row.querySelector('.uho-input-tuslah').value = 0;
        });
        recalcAll();
    };

    window.resetSemuaBaris = function() {
        document.querySelectorAll('.uho-obat-row').forEach(row => {
            row.querySelector('.uho-input-biaya').value    = row.dataset.origBiaya;
            row.querySelector('.uho-input-embalase').value = row.dataset.origEmbalase;
            row.querySelector('.uho-input-tuslah').value   = row.dataset.origTuslah;
        });
        recalcAll();
    };

    window.setBarisKeHpp = function(idx) {
        const row = document.querySelector('.uho-obat-row[data-idx="' + idx + '"]');
        if (!row) return;
        row.querySelector('.uho-input-biaya').value = row.dataset.hBeli;
        recalcAll();
    };

    window.resetBaris = function(idx) {
        const row = document.querySelector('.uho-obat-row[data-idx="' + idx + '"]');
        if (!row) return;
        row.querySelector('.uho-input-biaya').value    = row.dataset.origBiaya;
        row.querySelector('.uho-input-embalase').value = row.dataset.origEmbalase;
        row.querySelector('.uho-input-tuslah').value   = row.dataset.origTuslah;
        recalcAll();
    };

    window.isiKeterangan = function(teks) {
        const inp = document.getElementById('inputKeterangan');
        if (inp) {
            inp.value = teks;
            inp.focus();
        }
    };

    // Konfirmasi sebelum submit
    form.addEventListener('submit', function(e) {
        recalcAll();
        const changedCount  = parseInt(form.dataset.changedCount || '0', 10);
        const belowHppCount = parseInt(form.dataset.belowHppCount || '0', 10);
        const totalLama     = parseFloat(form.dataset.totalLama || '0');
        const totalBaru     = parseFloat(form.dataset.totalBaru || '0');
        const ket           = (document.getElementById('inputKeterangan')?.value || '').trim();

        if (changedCount === 0) {
            e.preventDefault();
            alert('Belum ada harga, embalase, atau tuslah yang diubah.');
            return;
        }
        if (ket.length < 3) {
            e.preventDefault();
            alert('Keterangan / alasan perubahan wajib diisi (minimal 3 karakter).');
            document.getElementById('inputKeterangan')?.focus();
            return;
        }

        const selisih = totalBaru - totalLama;
        let msg = 'Konfirmasi Simpan Perubahan Harga Obat:\n\n';
        msg += '- Item diubah : ' + changedCount + ' item\n';
        msg += '- Total awal  : ' + formatRp(totalLama) + '\n';
        msg += '- Total baru  : ' + formatRp(totalBaru) + '\n';
        msg += '- Selisih     : ' + (selisih > 0 ? '+' : '') + formatRp(selisih) + '\n';
        msg += '- Keterangan  : ' + ket + '\n';
        if (belowHppCount > 0) {
            msg += '\nPERINGATAN: Terdapat ' + belowHppCount + ' item dengan harga di bawah Harga Beli (h_beli)!\n';
        }
        msg += '\nLanjutkan simpan perubahan?';

        if (!confirm(msg)) {
            e.preventDefault();
        }
    });

    // Hitung awal saat halaman dimuat
    recalcAll();
})();
</script>
