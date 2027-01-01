<?php
/**
 * Penagihan lewat cron-agent.php. Status, kunci, dan riwayat pengingatnya sama dengan
 * tombol kirim manual (includes/tagihan-spp.php).
 */
require_once __DIR__ . '/tagihan-spp.php';

function tagihan_otomatis_aktif(mysqli $conn): bool
{
    tagihan_siapkan_tabel($conn);
    return tagihan_pengaturan($conn)['otomatis'];
}

/** Isi pesan menurut tahap penagihan (tanggal 01, 03, 06, atau 10). */
function tagihan_pesan_tahap(mysqli $conn, array $s, string $tahap, string $app_url): string
{
    $id = (int)$s['id'];
    $res = $conn->query("SELECT sisa_uang_masuk FROM buku_induk_santri WHERE id = $id");
    $cicilan = $res ? (int)($res->fetch_assoc()['sisa_uang_masuk'] ?? 0) : 0;

    $rincian = '';
    foreach ($s['tagih'] as $t) {
        $rincian .= "- SPP Bulanan periode {$t['bulan']} {$t['tahun']}";
        if ($t['sisa'] > 0) {
            $rincian .= ': ' . tagihan_rupiah($t['sisa']) . ($t['kurang'] ? ' (sisa kekurangan)' : '');
        }
        $rincian .= "\n";
    }
    if ($cicilan > 0) {
        $rincian .= '- Cicilan Uang Masuk (Sisa tagihan: ' . tagihan_rupiah($cicilan) . ")\n";
    }

    $ortu = trim((string)$s['nama_ortu']) !== '' ? $s['nama_ortu'] : 'Wali Santri';
    $salam = "Assalamu'alaikum Wr. Wb. Yth. Bapak/Ibu $ortu,\n\n";
    $nama = "*{$s['nama_lengkap']}*";
    $penutup = "Jazaakumullahu Khairan.\n-- Bendahara Yayasan Villa Quran --";

    $ajakan = tagihan_ajakan_bukti(tagihan_link_buat($conn, $id));

    switch ($tahap) {
        case '03':
            return $salam
                . "Mohon konfirmasinya terkait pembayaran tagihan ananda $nama:\n" . $rincian . "\n"
                . "Hingga hari ini kami belum mencatat konfirmasi pembayaran tersebut. Jika Bapak/Ibu sudah melakukan transfer, mohon kirim buktinya agar segera kami verifikasi.\n\n"
                . "Jika belum, pembayaran dapat ditransfer ke *BSI Rekening 7700889911 a.n. Villa Quran Baron Malang*.\n\n"
                . $ajakan
                . $penutup;
        case '06':
            return $salam
                . "Pengingat ulang terkait konfirmasi pembayaran tagihan ananda $nama:\n" . $rincian . "\n"
                . "Mohon dibantu untuk melunasi kewajiban tersebut sebelum pertengahan bulan demi kelancaran operasional pendidikan santri. Pembayaran dapat dikirim ke *BSI 7700889911 a.n. Villa Quran Baron Malang*.\n\n"
                . "Jika Bapak/Ibu mengalami kendala, silakan hubungi bagian keuangan Yayasan untuk berkonsultasi.\n\n"
                . $ajakan
                . $penutup;
        case '10':
            $link = $app_url . '/konfirmasi-janji-bayar.php?s=' . $id . '&t=' . md5($id . 'viqi_billing_secret');
            return $salam
                . "Mohon maaf mengganggu waktu Bapak/Ibu. Terkait kewajiban tagihan ananda $nama:\n" . $rincian . "\n"
                . "Hingga tanggal 10 ini pembayaran belum lunas. Agar kami dapat menjadwalkan kebutuhan anggaran Yayasan, bolehkah kami mengetahui perkiraan tanggal Bapak/Ibu dapat melunasi tagihan tersebut?\n\n"
                . "Silakan isi tanggal perkiraan bayar melalui link konfirmasi berikut:\n" . $link . "\n\n"
                . $ajakan
                . "Terima kasih banyak atas perhatian dan kerja samanya.\n-- Bendahara Yayasan Villa Quran --";
        default:
            return $salam
                . "Semoga Allah SWT melimpahkan kesehatan dan berkah bagi keluarga.\n\n"
                . "Kami menginformasikan bahwa tagihan keuangan untuk ananda $nama kelas *{$s['kelas_sekarang']}* telah diterbitkan:\n" . $rincian . "\n"
                . "Mohon dapat menyalurkan pembayaran melalui transfer ke rekening resmi Yayasan:\n"
                . "*Bank Syariah Indonesia (BSI)*\n*No Rekening: 7700889911*\n*Atas Nama: Villa Quran Baron Malang*\n\n"
                . $ajakan
                . "Abaikan pesan ini jika baru saja mengirim bukti.\n\n"
                . $penutup;
    }
}

/**
 * $sambung mengembalikan koneksi database yang masih hidup; $catat menulis log.
 * $pengirim bisa diganti saat pengujian.
 */
function tagihan_jalankan_otomatis(callable $sambung, string $tahap, string $app_url, callable $catat, ?callable $pengirim = null, bool $jeda = true): array
{
    $hitung = ['terkirim' => 0, 'dilewati' => 0, 'gagal' => 0];
    $conn = $sambung();
    tagihan_siapkan_tabel($conn);

    foreach (tagihan_status($conn) as $s) {
        if (!in_array($s['status'], ['belum', 'kurang'], true)) {
            $hitung['dilewati']++;
            continue;
        }
        try {
            $conn = $sambung();
            $hasil = tagihan_kirim($conn, (int)$s['id'], 0, $pengirim,
                fn(array $terbaru) => tagihan_pesan_tahap($conn, $terbaru, $tahap, $app_url));
        } catch (Throwable $e) {
            $hasil = ['status' => 'error', 'message' => $e->getMessage()];
        }
        if ($hasil['status'] === 'success') {
            $hitung['terkirim']++;
            $catat("-> Penagihan tahap $tahap terkirim untuk {$s['nama_lengkap']}");
        } else {
            $hitung['gagal']++;
            $catat("-> {$s['nama_lengkap']}: {$hasil['message']}");
        }
        // Jeda acak antarkirim untuk menghindari blokir spam
        if ($jeda) {
            sleep(rand(1, 3));
        }
    }
    return $hitung;
}
