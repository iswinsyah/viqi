<?php
/** Formulir kirim bukti transfer untuk wali santri, tanpa login. Dibuka lewat link pribadi di pesan tagihan. */
require_once __DIR__ . '/koneksi.php';
require_once __DIR__ . '/includes/tagihan-spp.php';

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

pembayaran_siapkan_tabel($conn);
tagihan_siapkan_tabel($conn);
tagihan_link_siapkan_tabel($conn);

$token = $_GET['k'] ?? '';
$santri = tagihan_link_baca($conn, $token);
$pesan_error = '';

if ($santri && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // Bila kiriman melebihi batas server, PHP mengosongkan seluruh isinya.
        if (!$_POST) {
            throw new RuntimeException('Foto terlalu besar. Pilih foto lain (maksimal 5 MB).');
        }
        $nomor = tagihan_link_simpan($conn, $santri, $_POST, $_FILES, __DIR__ . '/uploads/spp');
        header('Location: bukti-bayar.php?k=' . $token . '&terkirim=' . $nomor, true, 303);
        exit;
    } catch (Throwable $e) {
        error_log('Bukti bayar wali: ' . $e->getMessage());
        $pesan_error = ($e instanceof RuntimeException && !($e instanceof mysqli_sql_exception)) ? $e->getMessage() : 'Maaf, bukti gagal disimpan. Coba lagi.';
    }
}
if (!$santri) {
    http_response_code(404);
}

$h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
$rp = fn($n) => $n > 0 ? number_format($n, 0, ',', '.') : '';
$terkirim = preg_match('/^\d{9,12}$/', (string)($_GET['terkirim'] ?? '')) ? $_GET['terkirim'] : '';

$opsi = []; // nilai => [label, jumlah]
if ($santri && !$terkirim) {
    [$pilihan, $tunggakan] = tagihan_link_periode($conn, (int)$santri['id']);
    if (count($tunggakan) > 1 && !in_array(0, $tunggakan, true)) {
        $opsi['semua'] = ['Semua tunggakan (' . count($tunggakan) . ' bulan)', array_sum($tunggakan)];
    }
    foreach ($pilihan as $nama => $jumlah) {
        $opsi[$nama] = [$nama, $jumlah];
    }
}
$periode_pilih = isset($opsi[$_POST['periode'] ?? '']) ? $_POST['periode'] : (array_key_first($opsi) ?? '');
$jumlah_isi = is_string($_POST['jumlah'] ?? null) ? $_POST['jumlah'] : ($rp($opsi[$periode_pilih][1] ?? 0) ?: '0');
// Awalnya semua 0, kecuali SPP yang terisi sebesar tagihan.
$rincian_isi = is_array($_POST['pos'] ?? null) ? $_POST['pos'] : array_replace(array_fill(0, count(PEMBAYARAN_POS_DANA), '0'), [0 => $jumlah_isi]);
$catatan_isi = is_string($_POST['catatan'] ?? null) ? $_POST['catatan'] : '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Kirim Bukti Transfer | Villa Quran</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f3f4f6;color:#111827;font:18px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
main{max-width:480px;margin:0 auto;padding:16px}
.kartu{background:#fff;border-radius:16px;padding:18px;margin-bottom:14px;box-shadow:0 1px 3px rgba(0,0,0,.08)}
h1{font-size:22px;margin:4px 0 14px;text-align:center}
.nama{font-size:21px;font-weight:700}
.kecil{font-size:15px;color:#4b5563}
label{display:block;font-weight:700;margin:14px 0 6px}
input,select{width:100%;font:inherit;padding:13px;border:2px solid #d1d5db;border-radius:12px;background:#fff;color:inherit}
.foto{display:block;border:3px dashed #059669;border-radius:14px;padding:22px 12px;text-align:center;color:#047857;font-weight:700;background:#ecfdf5;margin-top:18px;cursor:pointer}
.foto input{position:absolute;opacity:0;width:1px;height:1px}
.foto:focus-within{outline:3px solid #111827}
button{width:100%;margin-top:16px;padding:17px;border:0;border-radius:14px;background:#047857;color:#fff;font:700 21px/1 system-ui,sans-serif;cursor:pointer}
button:disabled{opacity:.6}
.pos{display:flex;align-items:center;gap:10px;margin-top:8px}
.pos label{flex:1;margin:0}
.pos input{width:55%;text-align:right;padding:10px}
#jumlah{font-weight:700;font-size:22px;text-align:right}
#jumlah[readonly]{background:#f3f4f6}
.galat{background:#fef2f2;border:2px solid #f87171;color:#991b1b;border-radius:12px;padding:12px;margin-bottom:14px;font-weight:700}
.sukses{text-align:center}
.centang{font-size:60px;color:#059669;line-height:1}
</style>
</head>
<body>
<main>
<h1>Villa Quran Baron Malang</h1>
<?php if (!$santri): ?>
    <div class="kartu sukses">
        <p><b>Link ini tidak bisa dipakai.</b></p>
        <p>Mungkin sudah kedaluwarsa atau tidak tersalin utuh. Buka lagi dari pesan tagihan terbaru, atau hubungi bendahara.</p>
    </div>
<?php elseif ($terkirim): ?>
    <div class="kartu sukses">
        <div class="centang">&#10003;</div>
        <p class="nama">Bukti sudah kami terima</p>
        <p>Atas nama <b><?= $h($santri['nama_lengkap']) ?></b><br>Nomor transaksi: <b><?= $h($terkirim) ?></b></p>
        <p>Bendahara akan mengeceknya. Jazaakumullahu khairan.</p>
    </div>
<?php else: ?>
    <div class="kartu">
        <div class="kecil">Bukti transfer untuk ananda</div>
        <div class="nama"><?= $h($santri['nama_lengkap']) ?></div>
        <div class="kecil">
            Angkatan <?= $h(pembayaran_angkatan($santri['nis']) ?: '-') ?> &middot; Kode santri <?= $h($santri['nis'] ?: '-') ?>
        </div>
    </div>
    <?php if ($pesan_error): ?><div class="galat" role="alert"><?= $h($pesan_error) ?></div><?php endif; ?>
    <form method="POST" enctype="multipart/form-data" class="kartu" id="form">
        <label for="periode" style="margin-top:0">Untuk bulan</label>
        <select name="periode" id="periode">
            <?php foreach ($opsi as $nilai => [$nama, $jumlah]): ?>
                <option value="<?= $h($nilai) ?>" data-jumlah="<?= $h($rp($jumlah)) ?>" <?= $nilai === $periode_pilih ? 'selected' : '' ?>><?= $h($nama) ?></option>
            <?php endforeach; ?>
        </select>
        <label style="margin-bottom:0">Rincian (Rp)</label>
        <div class="kecil">Kalau tidak ada, biarkan 0.</div>
        <?php foreach (PEMBAYARAN_POS_DANA as $i => $pos): ?>
            <div class="pos">
                <label for="pos<?= $i ?>"><?= $h(str_replace('Dana ', '', $pos)) ?></label>
                <input type="text" name="pos[<?= $i ?>]" id="pos<?= $i ?>" inputmode="numeric" required class="rupiah pos-dana" value="<?= $h(is_string($rincian_isi[$i] ?? null) ? $rincian_isi[$i] : '') ?>">
            </div>
        <?php endforeach; ?>

        <label for="jumlah">Jumlah yang ditransfer (Rp)</label>
        <input type="text" name="jumlah" id="jumlah" inputmode="numeric" required class="rupiah" value="<?= $h($jumlah_isi) ?>">

        <label for="catatan">Catatan (boleh kosong)</label>
        <input type="text" name="catatan" id="catatan" maxlength="200" value="<?= $h($catatan_isi) ?>">

        <label class="foto">
            <span id="nama-foto">&#128247; Pilih foto bukti transfer</span>
            <input type="file" name="bukti_transfer" id="bukti" required accept="image/jpeg,image/png,application/pdf">
        </label>

        <button type="submit" id="kirim">Kirim</button>

    </form>
    <p class="kecil" style="text-align:center">Rekening resmi: BSI 7700889911<br>a.n. Villa Quran Baron Malang</p>
    <script>
    (function () {
        var form = document.getElementById('form'), jumlah = document.getElementById('jumlah'),
            periode = document.getElementById('periode'), bukti = document.getElementById('bukti'),
            tombol = document.getElementById('kirim'), label = document.getElementById('nama-foto');
        var pos = form.querySelectorAll('.pos-dana');
        function angka(t) { return parseInt(t.replace(/\D/g, ''), 10) || 0; }
        // Jumlah dihitung otomatis dari rincian, supaya tidak perlu diketik dua kali.
        function hitung() {
            var total = 0;
            pos.forEach(function (i) { total += angka(i.value); });
            jumlah.value = total.toLocaleString('id-ID');
        }
        jumlah.readOnly = true;
        periode.addEventListener('change', function () {
            pos[0].value = periode.options[periode.selectedIndex].dataset.jumlah || '0';
            hitung();
        });
        pos.forEach(function (i) {
            // Kotak yang dikosongkan tetap kosong, supaya ditolak saat dikirim.
            i.addEventListener('input', function () {
                i.value = /\d/.test(i.value) ? angka(i.value).toLocaleString('id-ID') : '';
                i.setCustomValidity('');
                hitung();
            });
            i.addEventListener('invalid', function () { i.setCustomValidity('Isi angka. Kalau tidak ada, isi 0.'); });
            // Sekali ketuk langsung menimpa angka lama.
            i.addEventListener('focus', function () { setTimeout(function () { i.select(); }, 0); });
        });
        hitung();
        // Foto kamera HP sering lebih dari 5 MB: perkecil dulu sebelum dikirim.
        bukti.addEventListener('change', function () {
            var f = bukti.files[0];
            if (!f) return;
            label.textContent = '\u2705 Foto sudah dipilih';
            if (!/^image\/(jpeg|png)$/.test(f.type) || f.size < 1500000 || !window.DataTransfer || !window.createImageBitmap) return;
            tombol.disabled = true;
            createImageBitmap(f).then(function (g) {
                var s = Math.min(1, 1800 / Math.max(g.width, g.height)), c = document.createElement('canvas');
                c.width = Math.round(g.width * s);
                c.height = Math.round(g.height * s);
                c.getContext('2d').drawImage(g, 0, 0, c.width, c.height);
                c.toBlob(function (b) {
                    if (b && b.size < f.size) {
                        var dt = new DataTransfer();
                        dt.items.add(new File([b], 'bukti.jpg', {type: 'image/jpeg'}));
                        bukti.files = dt.files;
                    }
                    tombol.disabled = false;
                }, 'image/jpeg', 0.85);
            }).catch(function () { tombol.disabled = false; });
        });
        form.addEventListener('submit', function () {
            setTimeout(function () { tombol.disabled = true; tombol.textContent = 'Mengirim...'; }, 0);
        });
    })();
    </script>
<?php endif; ?>
</main>
</body>
</html>
