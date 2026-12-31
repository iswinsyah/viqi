<?php
/**
 * Bantuan pencatatan pembayaran: nomor transaksi, kode santri, rincian dana,
 * dan unggah bukti transfer yang aman.
 */

const PEMBAYARAN_POS_DANA = [
    'Dana SPP',
    'Dana Makan',
    'Dana Seragam',
    'Dana Kegiatan',
    'Dana Buku dan Kitab',
    'Dana Sewa Gedung',
    'Dana Gedung',
    'Dana Akomodasi (Fasilitas)',
];

const PEMBAYARAN_BULAN = [
    'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
    'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
];

const PEMBAYARAN_MAKS_BUKTI = 5 * 1024 * 1024;

/** Menyiapkan kolom no_transaksi dan tabel penghitung nomor. Aman dipanggil berulang. */
function pembayaran_siapkan_tabel(mysqli $conn): void
{
    $kolom = $conn->query("SHOW COLUMNS FROM pembayaran_spp LIKE 'no_transaksi'");
    if ($kolom && $kolom->num_rows === 0) {
        $conn->query("ALTER TABLE pembayaran_spp ADD COLUMN no_transaksi VARCHAR(20) NULL, ADD INDEX idx_no_transaksi (no_transaksi)");
    }
    $conn->query("CREATE TABLE IF NOT EXISTS nomor_transaksi (
        tanggal CHAR(6) PRIMARY KEY,
        urut INT NOT NULL
    )");
}

/** Nomor transaksi YYMMDD + urutan harian (WIB). Nomor tidak pernah dipakai ulang. */
function pembayaran_nomor_baru(mysqli $conn): string
{
    $tanggal = (new DateTime('now', new DateTimeZone('Asia/Jakarta')))->format('ymd');
    $conn->query("INSERT INTO nomor_transaksi (tanggal, urut) VALUES ('$tanggal', LAST_INSERT_ID(1))
                  ON DUPLICATE KEY UPDATE urut = LAST_INSERT_ID(urut + 1)");
    $urut = (int)$conn->query("SELECT LAST_INSERT_ID() AS n")->fetch_assoc()['n'];
    return $tanggal . str_pad((string)$urut, 3, '0', STR_PAD_LEFT);
}

/** Angkatan dari kode santri (2 angka terakhir = tahun masuk); kosong bila belum berkode. */
function pembayaran_angkatan(?string $kode): string
{
    if (!preg_match('/^\d{3}(\d{2})$/', (string)$kode, $m)) {
        return '';
    }
    $masuk = 2000 + (int)$m[1];
    return $masuk . '/' . ($masuk + 3);
}

function pembayaran_angka($teks): int
{
    return (int)preg_replace('/\D/', '', (string)$teks);
}

/**
 * Menyimpan bukti transfer (JPG, PNG, atau PDF, maksimal 5 MB).
 * Jenis berkas dibaca dari isinya, bukan dari namanya.
 */
function pembayaran_simpan_bukti(array $file, string $folder): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Bukti transfer wajib diunggah (maksimal 5 MB).');
    }
    if ($file['size'] > PEMBAYARAN_MAKS_BUKTI) {
        throw new RuntimeException('Ukuran bukti transfer maksimal 5 MB.');
    }
    $jenis = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ekstensi = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'][$jenis] ?? null;
    if ($ekstensi === null) {
        throw new RuntimeException('Bukti transfer harus berupa foto JPG/PNG atau PDF.');
    }
    if (!is_dir($folder) && !mkdir($folder, 0755, true)) {
        throw new RuntimeException('Folder bukti transfer tidak bisa dibuat.');
    }
    $nama = 'spp_' . bin2hex(random_bytes(12)) . '.' . $ekstensi;
    if (!move_uploaded_file($file['tmp_name'], rtrim($folder, '/') . '/' . $nama)) {
        throw new RuntimeException('Bukti transfer gagal disimpan.');
    }
    return $nama;
}

/**
 * Menyimpan satu transfer dari bendahara. Setiap pos dana menjadi satu baris
 * dengan nomor transaksi yang sama, berstatus Menunggu Verifikasi.
 */
function pembayaran_simpan_manual(mysqli $conn, array $post, array $files, string $folder): string
{
    $santri_id = (int)($post['santri_id'] ?? 0);
    $cek = $conn->query("SELECT id FROM buku_induk_santri WHERE id = $santri_id");
    if ($santri_id <= 0 || !$cek || $cek->num_rows === 0) {
        throw new RuntimeException('Pilih santri terlebih dahulu.');
    }
    $bulan = (string)($post['bulan'] ?? '');
    $tahun = (string)($post['tahun'] ?? '');
    if (!in_array($bulan, PEMBAYARAN_BULAN, true) || !preg_match('/^20\d{2}$/', $tahun)) {
        throw new RuntimeException('Bulan dan tahun pembayaran belum benar.');
    }
    $tanggal = (string)($post['tanggal_bayar'] ?? '');
    $d = DateTime::createFromFormat('Y-m-d', $tanggal);
    if (!$d || $d->format('Y-m-d') !== $tanggal) {
        throw new RuntimeException('Tanggal transfer belum benar.');
    }
    $total = pembayaran_angka($post['jumlah_transfer'] ?? '');
    $rincian = [];
    foreach (PEMBAYARAN_POS_DANA as $i => $pos) {
        $nominal = pembayaran_angka($post['pos'][$i] ?? '');
        if ($nominal > 0) {
            $rincian[$pos] = $nominal;
        }
    }
    if ($total <= 0 || $total > 1000000000) {
        throw new RuntimeException('Jumlah transfer belum benar.');
    }
    if (array_sum($rincian) !== $total) {
        throw new RuntimeException('Total rincian dana harus sama dengan jumlah transfer.');
    }
    $catatan = trim((string)($post['catatan'] ?? ''));

    $kembar = $conn->query("SELECT SUM(jumlah) AS total FROM pembayaran_spp
        WHERE santri_id = $santri_id AND bulan = '$bulan' AND tahun = '$tahun' AND tanggal_bayar = '$tanggal' AND status <> 'Ditolak'
        GROUP BY COALESCE(no_transaksi, id) HAVING total = $total LIMIT 1");
    if ($kembar && $kembar->num_rows > 0 && empty($post['tetap_simpan'])) {
        throw new RuntimeException('Sepertinya dobel: transfer santri ini dengan bulan, tanggal, dan jumlah yang sama sudah tercatat. Bila memang transfer kedua, centang "Tetap simpan" lalu unggah lagi buktinya.');
    }

    $bukti = pembayaran_simpan_bukti($files['bukti_transfer'] ?? [], $folder);
    $conn->begin_transaction();
    try {
        $nomor = pembayaran_nomor_baru($conn);
        $stmt = $conn->prepare("INSERT INTO pembayaran_spp
            (santri_id, jenis_pembayaran, bulan, tahun, jumlah, tanggal_bayar, bukti_transfer, status, catatan_admin, no_transaksi)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'Menunggu Verifikasi', ?, ?)");
        if (!$stmt) {
            throw new RuntimeException('Pembayaran gagal disimpan.');
        }
        foreach ($rincian as $pos => $nominal) {
            $stmt->bind_param('isssissss', $santri_id, $pos, $bulan, $tahun, $nominal, $tanggal, $bukti, $catatan, $nomor);
            if (!$stmt->execute()) {
                throw new RuntimeException('Pembayaran gagal disimpan.');
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        @unlink(rtrim($folder, '/') . '/' . $bukti);
        throw $e;
    }
    return $nomor;
}
