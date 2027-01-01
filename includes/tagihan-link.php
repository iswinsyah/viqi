<?php
/**
 * Link pribadi per santri untuk mengirim bukti transfer tanpa login.
 * Token acak 128 bit; yang disimpan di database hanya sidiknya (SHA-256), jadi tidak perlu kunci rahasia.
 */
require_once __DIR__ . '/pembayaran-helper.php';

const TAGIHAN_LINK_HARI = 45;
const TAGIHAN_LINK_MAKS_KIRIM = 10;

function tagihan_link_siapkan_tabel(mysqli $conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS tagihan_link (
        token_hash CHAR(64) PRIMARY KEY,
        santri_id INT NOT NULL,
        berlaku_sampai DATETIME NOT NULL,
        kiriman INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_santri (santri_id)
    )");
}

/** Alamat web resmi. Sengaja tidak diambil dari header Host, yang bisa dipalsukan. */
function tagihan_alamat_web(): string
{
    return rtrim(defined('APP_URL') ? APP_URL : 'https://www.villaquranbaronmalang.com', '/');
}

/** Membuat link baru. Mengembalikan string kosong bila gagal, supaya pesan tetap bisa dikirim tanpa link. */
function tagihan_link_buat(mysqli $conn, int $santri_id): string
{
    tagihan_link_siapkan_tabel($conn);
    $token = bin2hex(random_bytes(16));
    $hash = hash('sha256', $token);
    $hari = TAGIHAN_LINK_HARI;
    $stmt = $conn->prepare("INSERT INTO tagihan_link (token_hash, santri_id, berlaku_sampai) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL $hari DAY))");
    if (!$stmt) {
        return '';
    }
    $stmt->bind_param('si', $hash, $santri_id);
    return $stmt->execute() ? tagihan_alamat_web() . '/bukti-bayar.php?k=' . $token : '';
}

/** Santri pemilik link, atau null bila link salah, kedaluwarsa, atau santri sudah tidak aktif. */
function tagihan_link_baca(mysqli $conn, $token): ?array
{
    if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    $hash = hash('sha256', $token);
    $stmt = $conn->prepare("SELECT s.id, s.nama_lengkap, s.nis, s.kelas_sekarang, l.token_hash, l.kiriman
        FROM tagihan_link l JOIN buku_induk_santri s ON s.id = l.santri_id
        WHERE l.token_hash = ? AND l.berlaku_sampai > NOW() AND s.status_santri = 'Aktif'");
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('s', $hash);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

/**
 * Pilihan periode di formulir: "Bulan Tahun" => sisa tagihan (0 bila nominal belum diatur).
 * Bila tidak ada tunggakan, ditawarkan bulan ini dan bulan depan yang belum dibayar.
 * @return array{0: array<string,int>, 1: array<string,int>} [semua pilihan, yang benar-benar tertunggak]
 */
function tagihan_link_periode(mysqli $conn, int $santri_id): array
{
    $s = tagihan_status($conn, $santri_id)[0] ?? null;
    $tunggakan = [];
    foreach ($s['tagih'] ?? [] as $t) {
        $tunggakan["{$t['bulan']} {$t['tahun']}"] = (int)$t['sisa'];
    }
    $pilihan = $tunggakan;
    $atur = tagihan_pengaturan($conn);
    $nominal = isset($s['nominal_khusus']) ? (int)$s['nominal_khusus'] : $atur['nominal'];
    $bulan_ini = new DateTime('first day of this month 00:00', new DateTimeZone('Asia/Jakarta'));
    foreach ([0, 1] as $maju) {
        $d = (clone $bulan_ini)->modify("+$maju month");
        $bulan = PEMBAYARAN_BULAN[(int)$d->format('n') - 1];
        $tahun = $d->format('Y');
        $ada = $conn->query("SELECT 1 FROM pembayaran_spp WHERE santri_id = $santri_id AND bulan = '$bulan' AND tahun = '$tahun' AND status <> 'Ditolak' LIMIT 1");
        if (!isset($pilihan["$bulan $tahun"]) && $ada && $ada->num_rows === 0) {
            $pilihan["$bulan $tahun"] = $nominal;
        }
    }
    return [$pilihan, $tunggakan];
}

/**
 * Menyimpan kiriman wali ke antrean verifikasi. Tidak menyentuh jurnal.
 * Pilihan "semua" membagi jumlah transfer ke bulan tertunggak, mulai dari yang terlama.
 */
function tagihan_link_simpan(mysqli $conn, array $santri, array $post, array $files, string $folder): string
{
    $santri_id = (int)$santri['id'];
    $kunci = 'bukti_wali_' . $santri_id;
    if ((int)$conn->query("SELECT GET_LOCK('$kunci', 10) AS k")->fetch_assoc()['k'] !== 1) {
        throw new RuntimeException('Kiriman sebelumnya masih diproses. Tunggu sebentar.');
    }
    try {
        [$pilihan, $tunggakan] = tagihan_link_periode($conn, $santri_id);

        // Semua pos wajib berisi angka (0 bila tidak ada).
        $isian = [];
        foreach (PEMBAYARAN_POS_DANA as $i => $pos) {
            $teks = is_string($post['pos'][$i] ?? null) ? trim($post['pos'][$i]) : '';
            if (!preg_match('/^\d[\d.]*$/', $teks)) {
                throw new RuntimeException('Kotak ' . str_replace('Dana ', '', $pos) . ' belum diisi angka. Kalau tidak ada, isi 0.');
            }
            $isian[$pos] = pembayaran_angka($teks);
        }
        $total = pembayaran_angka(is_string($post['jumlah'] ?? null) ? $post['jumlah'] : '');
        if ($total <= 0) {
            throw new RuntimeException('Jumlahnya masih 0. Isi uang yang ditransfer, misalnya di kotak SPP.');
        }
        if ($total > 100000000) {
            throw new RuntimeException('Jumlahnya terlalu besar. Periksa lagi angkanya.');
        }
        if (array_sum($isian) !== $total) {
            throw new RuntimeException('Angka di rincian belum sama dengan jumlah yang ditransfer. Periksa lagi.');
        }

        $periode = (string)(is_string($post['periode'] ?? null) ? $post['periode'] : '');
        $atur = tagihan_pengaturan($conn);
        // Kotak SPP dicatat sebagai jenis yang ikut dihitung oleh penagihan.
        $pos_utama = in_array('Dana SPP', $atur['pos'], true) ? 'Dana SPP' : $atur['pos'][0];
        $rincian = [];
        foreach ($isian as $pos => $nominal) {
            if ($nominal > 0) {
                $rincian[$pos === 'Dana SPP' ? $pos_utama : $pos] = $nominal;
            }
        }
        $baris = []; // [bulan, tahun, jenis, jumlah]
        if ($periode === 'semua' && count($tunggakan) > 1 && !in_array(0, $tunggakan, true)) {
            if (array_keys($rincian) !== [$pos_utama]) {
                throw new RuntimeException('Untuk "Semua tunggakan", isi kotak SPP saja, yang lain 0. Bayar yang lain? Pilih satu bulan.');
            }
            $sisa_uang = $total;
            $terakhir = array_key_last($tunggakan);
            foreach ($tunggakan as $nama => $tagihan) {
                $bagian = $nama === $terakhir ? $sisa_uang : min($tagihan, $sisa_uang);
                if ($bagian > 0) {
                    [$bulan, $tahun] = explode(' ', $nama);
                    $baris[] = [$bulan, $tahun, $pos_utama, $bagian];
                    $sisa_uang -= $bagian;
                }
            }
        } elseif (isset($pilihan[$periode])) {
            [$bulan, $tahun] = explode(' ', $periode);
            foreach ($rincian as $jenis => $nominal) {
                $baris[] = [$bulan, $tahun, $jenis, $nominal];
            }
        } else {
            throw new RuntimeException('Pembayaran bulan ini sudah kami terima atau pilihannya berubah. Periksa lagi bulan yang dipilih.');
        }

        // Kiriman yang sama persis dan belum ditolak dianggap dobel.
        [$bulan, $tahun] = $baris[0];
        $jumlah_awal = array_sum(array_map(fn($b) => $b[0] === $bulan && $b[1] === $tahun ? $b[3] : 0, $baris));
        $kembar = $conn->query("SELECT SUM(jumlah) AS total FROM pembayaran_spp
            WHERE santri_id = $santri_id AND bulan = '$bulan' AND tahun = '$tahun' AND status = 'Menunggu Verifikasi'
            GROUP BY COALESCE(no_transaksi, id) HAVING total = $jumlah_awal LIMIT 1");
        if ($kembar && $kembar->num_rows > 0) {
            throw new RuntimeException('Bukti untuk bulan dan jumlah ini sudah kami terima dan sedang dicek. Tidak perlu dikirim lagi.');
        }

        $bukti = pembayaran_simpan_bukti($files['bukti_transfer'] ?? [], $folder);
        // Jatah kiriman per link (hanya berkas yang sah yang dihitung), supaya link yang bocor tidak bisa membanjiri antrean.
        $hash = $conn->real_escape_string($santri['token_hash']);
        $conn->query("UPDATE tagihan_link SET kiriman = kiriman + 1 WHERE token_hash = '$hash' AND kiriman < " . TAGIHAN_LINK_MAKS_KIRIM);
        if ($conn->affected_rows !== 1) {
            @unlink(rtrim($folder, '/') . '/' . $bukti);
            throw new RuntimeException('Link ini sudah terlalu sering dipakai. Silakan hubungi bendahara.');
        }

        $tanggal = (new DateTime('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
        $catatan = trim(is_string($post['catatan'] ?? null) ? $post['catatan'] : '');
        $catatan = 'Dikirim wali lewat link.' . ($catatan !== '' ? ' ' . mb_substr($catatan, 0, 200) : '');

        $conn->begin_transaction();
        try {
            $nomor = pembayaran_nomor_baru($conn);
            $stmt = $conn->prepare("INSERT INTO pembayaran_spp
                (santri_id, jenis_pembayaran, bulan, tahun, jumlah, tanggal_bayar, bukti_transfer, status, catatan_admin, no_transaksi)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'Menunggu Verifikasi', ?, ?)");
            if (!$stmt) {
                throw new RuntimeException('Maaf, bukti gagal disimpan. Coba lagi.');
            }
            foreach ($baris as [$bln, $thn, $jenis, $jumlah]) {
                $stmt->bind_param('isssissss', $santri_id, $jenis, $bln, $thn, $jumlah, $tanggal, $bukti, $catatan, $nomor);
                if (!$stmt->execute()) {
                    throw new RuntimeException('Maaf, bukti gagal disimpan. Coba lagi.');
                }
            }
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            @unlink(rtrim($folder, '/') . '/' . $bukti);
            throw $e;
        }
        return $nomor;
    } finally {
        $conn->query("SELECT RELEASE_LOCK('$kunci')");
    }
}
