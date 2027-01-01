<?php
/**
 * Penagihan SPP tanpa tumpang tindih. Dipakai oleh Pembayaran Tagihan (yayasan)
 * dan Penagihan SPP (pegawai) supaya status dan riwayat pengingatnya sama.
 */
require_once __DIR__ . '/pembayaran-helper.php';
require_once __DIR__ . '/core.php';
require_once __DIR__ . '/services/WaNotificationService.php';
require_once __DIR__ . '/tagihan-link.php';

const TAGIHAN_JEDA_HARI = 3;
const TAGIHAN_MULAI_BAWAAN = '2027-01';
const TAGIHAN_POS_BAWAAN = ['Dana SPP', 'Infaq Bulanan (SPP)'];

function tagihan_pilihan_pos(): array
{
    return array_merge(PEMBAYARAN_POS_DANA, ['Infaq Bulanan (SPP)', 'Uang Asrama', 'Uang Kegiatan', 'Uang Seragam', 'Uang Buku']);
}

function tagihan_siapkan_tabel(mysqli $conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS tagihan_pengaturan (kunci VARCHAR(30) PRIMARY KEY, nilai TEXT NOT NULL)");
    $conn->query("CREATE TABLE IF NOT EXISTS tagihan_nominal_santri (santri_id INT PRIMARY KEY, nominal INT NOT NULL)");
    $conn->query("CREATE TABLE IF NOT EXISTS log_penagihan_spp (
        id INT AUTO_INCREMENT PRIMARY KEY,
        santri_id INT NOT NULL,
        bulan VARCHAR(20) NOT NULL,
        tahun VARCHAR(4) NOT NULL,
        no_wa VARCHAR(20) NOT NULL,
        status_kirim VARCHAR(50) DEFAULT 'Sent',
        created_by INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
}

function tagihan_pengaturan(mysqli $conn): array
{
    $atur = ['mulai' => TAGIHAN_MULAI_BAWAAN, 'nominal' => 0, 'pos' => TAGIHAN_POS_BAWAAN, 'otomatis' => false];
    $res = $conn->query("SELECT kunci, nilai FROM tagihan_pengaturan");
    while ($res && $r = $res->fetch_assoc()) {
        if ($r['kunci'] === 'otomatis') $atur['otomatis'] = $r['nilai'] === 'ON';
        if ($r['kunci'] === 'mulai') $atur['mulai'] = $r['nilai'];
        if ($r['kunci'] === 'nominal') $atur['nominal'] = (int)$r['nilai'];
        if ($r['kunci'] === 'pos') $atur['pos'] = json_decode($r['nilai'], true) ?: TAGIHAN_POS_BAWAAN;
    }
    return $atur;
}

/** Menyimpan pengaturan dari formulir. Nominal khusus yang dikosongkan berarti ikut nominal umum. */
function tagihan_simpan_pengaturan(mysqli $conn, array $post): void
{
    $mulai = (string)($post['mulai'] ?? '');
    if (!preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', $mulai)) {
        throw new RuntimeException('Bulan mulai tagih belum benar.');
    }
    $pos = array_values(array_intersect(tagihan_pilihan_pos(), (array)($post['pos_tagihan'] ?? [])));
    if (!$pos) {
        throw new RuntimeException('Pilih minimal satu jenis dana yang dihitung.');
    }
    $nilai = ['mulai' => $mulai, 'nominal' => (string)pembayaran_angka($post['nominal'] ?? ''), 'pos' => json_encode($pos),
        'otomatis' => ($post['otomatis'] ?? '') === 'ON' ? 'ON' : 'OFF'];
    $stmt = $conn->prepare("REPLACE INTO tagihan_pengaturan (kunci, nilai) VALUES (?, ?)");
    foreach ($nilai as $kunci => $isi) {
        $stmt->bind_param('ss', $kunci, $isi);
        $stmt->execute();
    }
    foreach ((array)($post['khusus'] ?? []) as $id => $teks) {
        $id = (int)$id;
        if (trim((string)$teks) === '') {
            $conn->query("DELETE FROM tagihan_nominal_santri WHERE santri_id = $id");
        } else {
            $nominal = min(pembayaran_angka($teks), 1000000000);
            $conn->query("REPLACE INTO tagihan_nominal_santri (santri_id, nominal) VALUES ($id, $nominal)");
        }
    }
}

/** Daftar periode [bulan, tahun] dari bulan mulai sampai bulan ini (WIB), paling lama 24 bulan. */
function tagihan_periode(string $mulai): array
{
    $zona = new DateTimeZone('Asia/Jakarta');
    $akhir = new DateTime('first day of this month 00:00', $zona);
    $awal = new DateTime($mulai . '-01 00:00', $zona);
    $periode = [];
    while ($awal <= $akhir) {
        $periode[] = [PEMBAYARAN_BULAN[(int)$awal->format('n') - 1], $awal->format('Y')];
        $awal->modify('+1 month');
    }
    return array_slice($periode, -24);
}

/**
 * Status tagihan tiap santri aktif (atau satu santri).
 * status: lunas | menunggu | diingatkan | kurang | belum. Hanya "kurang" dan "belum" boleh ditagih.
 */
function tagihan_status(mysqli $conn, ?int $santri_id = null): array
{
    $atur = tagihan_pengaturan($conn);
    $periode = tagihan_periode($atur['mulai']);
    $saring = $santri_id !== null ? " AND s.id = $santri_id" : '';

    $santri = $conn->query("SELECT s.id, s.nama_lengkap, s.kelas_sekarang, n.nominal AS nominal_khusus,
            COALESCE(NULLIF(TRIM(s.no_whatsapp_ayah), ''), NULLIF(TRIM(s.no_whatsapp_ibu), ''), NULLIF(TRIM(s.no_whatsapp_wali), ''), MAX(o.no_whatsapp)) AS no_wa,
            COALESCE(NULLIF(TRIM(s.nama_ayah), ''), NULLIF(TRIM(s.nama_ibu), ''), NULLIF(TRIM(s.nama_wali), ''), MAX(o.nama_orangtua)) AS nama_ortu
        FROM buku_induk_santri s
        LEFT JOIN santri_orangtua_link sol ON s.id = sol.santri_id
        LEFT JOIN akun_orangtua o ON sol.orangtua_id = o.id
        LEFT JOIN tagihan_nominal_santri n ON n.santri_id = s.id
        WHERE s.status_santri = 'Aktif' $saring
        GROUP BY s.id
        ORDER BY s.nama_lengkap ASC")->fetch_all(MYSQLI_ASSOC);

    $daftar_pos = implode(',', array_map(fn($p) => "'" . $conn->real_escape_string($p) . "'", $atur['pos']));
    $masuk = [];
    $res = $conn->query("SELECT santri_id, bulan, tahun, status, SUM(jumlah) AS total, COUNT(*) AS baris
        FROM pembayaran_spp
        WHERE status <> 'Ditolak' AND COALESCE(NULLIF(jenis_pembayaran, ''), 'Infaq Bulanan (SPP)') IN ($daftar_pos)
        GROUP BY santri_id, bulan, tahun, status");
    while ($res && $r = $res->fetch_assoc()) {
        $masuk[$r['santri_id']][$r['bulan'] . ' ' . $r['tahun']][$r['status']] = (int)round((float)$r['total']);
    }

    // Umur pengingat terakhir dihitung di database supaya tidak terpengaruh zona waktu server.
    $ingat = [];
    $res = $conn->query("SELECT santri_id, COUNT(*) AS kali, MIN(TIMESTAMPDIFF(HOUR, created_at, NOW())) AS jam
        FROM log_penagihan_spp GROUP BY santri_id");
    while ($res && $r = $res->fetch_assoc()) {
        $ingat[$r['santri_id']] = $r;
    }

    $hasil = [];
    foreach ($santri as $s) {
        $nominal = $s['nominal_khusus'] !== null ? (int)$s['nominal_khusus'] : $atur['nominal'];
        // Nominal khusus 0 berarti santri ini tidak ditagih (misalnya beasiswa penuh).
        $bebas = $s['nominal_khusus'] !== null && $nominal === 0;
        $tagih = [];
        $menunggu = [];
        foreach ($bebas ? [] : $periode as [$bulan, $tahun]) {
            $kunci = "$bulan $tahun";
            $bayar = $masuk[$s['id']][$kunci] ?? [];
            $sah = $bayar['Berhasil'] ?? null;
            if ($sah !== null && ($nominal === 0 || $sah >= $nominal)) {
                continue;
            }
            if (isset($bayar['Menunggu Verifikasi'])) {
                $menunggu[] = $kunci;
                continue;
            }
            $tagih[] = [
                'bulan' => $bulan,
                'tahun' => $tahun,
                'sisa' => $nominal > 0 ? $nominal - (int)$sah : 0,
                'kurang' => $sah !== null,
            ];
        }
        $jam = isset($ingat[$s['id']]) ? (int)$ingat[$s['id']]['jam'] : null;
        if (!$tagih) {
            $status = $menunggu ? 'menunggu' : 'lunas';
        } elseif ($jam !== null && $jam < TAGIHAN_JEDA_HARI * 24) {
            $status = 'diingatkan';
        } else {
            $status = in_array(true, array_column($tagih, 'kurang'), true) ? 'kurang' : 'belum';
        }
        $hasil[] = $s + [
            'status' => $status,
            'tagih' => $tagih,
            'menunggu' => $menunggu,
            'total' => array_sum(array_column($tagih, 'sisa')),
            'kali' => isset($ingat[$s['id']]) ? (int)$ingat[$s['id']]['kali'] : 0,
            'jam' => $jam,
            'bebas' => $bebas,
        ];
    }
    return $hasil;
}

function tagihan_rupiah(int $n): string
{
    return 'Rp ' . number_format($n, 0, ',', '.');
}

function tagihan_pesan(array $s, string $link = ''): string
{
    $rincian = '';
    foreach ($s['tagih'] as $t) {
        $rincian .= "- {$t['bulan']} {$t['tahun']}";
        if ($t['sisa'] > 0) {
            $rincian .= ': ' . tagihan_rupiah($t['sisa']) . ($t['kurang'] ? ' (sisa kekurangan)' : '');
        }
        $rincian .= "\n";
    }
    if ($s['total'] > 0 && count($s['tagih']) > 1) {
        $rincian .= 'Total: ' . tagihan_rupiah($s['total']) . "\n";
    }
    $ortu = trim((string)$s['nama_ortu']) !== '' ? $s['nama_ortu'] : 'Wali Santri';

    return "Assalamu'alaikum Wr. Wb. Yth. Bapak/Ibu $ortu,\n\n"
        . "Semoga Allah senantiasa melimpahkan kesehatan, keberkahan, dan kelapangan rezeki kepada keluarga.\n\n"
        . "Kami menginformasikan pengingat tagihan bulanan untuk ananda *{$s['nama_lengkap']}*:\n"
        . $rincian . "\n"
        . "Pembayaran dapat dikirimkan melalui transfer ke rekening resmi Yayasan:\n"
        . "*Bank Syariah Indonesia (BSI)*\n"
        . "*No Rekening: 7700889911*\n"
        . "*Atas Nama: Villa Quran Baron Malang*\n\n"
        . tagihan_ajakan_bukti($link)
        . "Jika Bapak/Ibu sudah mengirim bukti, silakan abaikan pesan ini.\n\n"
        . "Jazaakumullahu Khairan Katsiran.\n\n"
        . "Wassalamu'alaikum Wr. Wb.\n"
        . "-- Bendahara Yayasan Villa Quran --";
}

/** Kalimat cara mengirim bukti; bila link gagal dibuat, wali diarahkan ke Ruang Orang Tua. */
function tagihan_ajakan_bukti(string $link): string
{
    return $link === ''
        ? "Mohon kirimkan bukti transfer melalui menu Ruang Orang Tua.\n\n"
        : "Setelah transfer, kirim foto buktinya lewat link ini (tanpa login):\n$link\n"
            . "Link ini khusus untuk ananda, mohon tidak diteruskan ke orang lain.\n\n";
}

/**
 * Mengirim satu pengingat. Status dibaca ulang dari database tepat sebelum mengirim,
 * dan santri dikunci supaya dua orang tidak mengirim bersamaan.
 * $pengirim bisa diganti saat pengujian; $penyusun menentukan isi pesan.
 */
function tagihan_kirim(mysqli $conn, int $santri_id, int $user_id, ?callable $pengirim = null, ?callable $penyusun = null): array
{
    $gagal = fn($pesan) => ['status' => 'error', 'message' => $pesan];
    $kunci = 'tagih_spp_' . $santri_id;
    if ((int)$conn->query("SELECT GET_LOCK('$kunci', 0) AS k")->fetch_assoc()['k'] !== 1) {
        return $gagal('Tagihan santri ini sedang dikirim oleh orang lain.');
    }
    try {
        $s = tagihan_status($conn, $santri_id)[0] ?? null;
        if ($s === null) {
            return $gagal('Santri tidak ditemukan atau tidak aktif.');
        }
        $alasan = [
            'lunas' => 'Batal dikirim: santri ini sudah lunas.',
            'menunggu' => 'Batal dikirim: bukti bayar sudah masuk dan menunggu verifikasi.',
            'diingatkan' => 'Batal dikirim: sudah diingatkan dalam ' . TAGIHAN_JEDA_HARI . ' hari terakhir.',
        ];
        if (isset($alasan[$s['status']])) {
            return $gagal($alasan[$s['status']]);
        }
        $no_wa = WaNotificationService::formatNumber((string)$s['no_wa']);
        if (empty($no_wa)) {
            return $gagal('Nomor WhatsApp wali belum diisi.');
        }
        $pengirim ??= fn($tujuan, $isi) => WaNotificationService::send($tujuan, $isi, $conn);
        $kirim = $pengirim($no_wa, $penyusun ? $penyusun($s) : tagihan_pesan($s, tagihan_link_buat($conn, $santri_id)));
        // Bila jaringan putus setelah permintaan terkirim, pesan bisa saja sampai: tetap dicatat agar tidak dobel.
        $ragu = empty($kirim['success']) && stripos((string)($kirim['error'] ?? ''), 'Operation timed out') !== false;
        if (empty($kirim['success']) && !$ragu) {
            return $gagal('Gagal mengirim WA: ' . ($kirim['response']['reason'] ?? $kirim['error'] ?? 'layanan WA menolak'));
        }
        $catatan = $ragu ? 'Tidak Pasti' : 'Sent';
        $nomor = substr($no_wa, 0, 20);
        $stmt = $conn->prepare("INSERT INTO log_penagihan_spp (santri_id, bulan, tahun, no_wa, status_kirim, created_by) VALUES (?, ?, ?, ?, ?, ?)");
        foreach ($s['tagih'] as $t) {
            $stmt->bind_param('issssi', $santri_id, $t['bulan'], $t['tahun'], $nomor, $catatan, $user_id);
            $stmt->execute();
        }
        return $ragu
            ? $gagal('Layanan WA lambat merespons. Cek dulu di WA apakah pesan sudah terkirim.')
            : ['status' => 'success', 'message' => 'Pengingat terkirim.'];
    } finally {
        $conn->query("SELECT RELEASE_LOCK('$kunci')");
    }
}

/** Menjawab permintaan AJAX tombol kirim, lalu berhenti. */
function tagihan_tangani_kirim(mysqli $conn, int $user_id, bool $boleh = true): void
{
    header('Content-Type: application/json');
    try {
        if (!$boleh) {
            $hasil = ['status' => 'error', 'message' => 'Akses ditolak: Anda tidak berwenang menagih SPP.'];
        } elseif (!verify_csrf($_POST['_csrf_token'] ?? '')) {
            $hasil = ['status' => 'error', 'message' => 'Sesi sudah berakhir. Muat ulang halaman.'];
        } else {
            tagihan_siapkan_tabel($conn);
            $hasil = tagihan_kirim($conn, (int)($_POST['santri_id'] ?? 0), $user_id);
        }
    } catch (Throwable $e) {
        error_log('Kirim tagihan SPP: ' . $e->getMessage());
        $hasil = ['status' => 'error', 'message' => 'Pengingat gagal diproses.'];
    }
    echo json_encode($hasil);
    exit;
}
