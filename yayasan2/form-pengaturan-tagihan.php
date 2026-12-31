<?php
/** Pengaturan tagihan bulanan, hanya di panel Yayasan. */
if (!function_exists('tagihan_pengaturan')) { exit; }

$atur = tagihan_pengaturan($conn);
$angka = fn($n) => $n === null ? '' : number_format((int)$n, 0, ',', '.');
?>
<details class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden">
    <summary class="px-6 py-4 bg-amber-50 font-bold text-amber-800 cursor-pointer">Pengaturan tagihan (nominal dan bulan mulai)</summary>
    <form method="POST" action="rekap-spp.php?tab=reminders" class="p-6 space-y-5">
        <?= csrf_field() ?>
        <div class="grid md:grid-cols-2 gap-4">
            <label class="text-xs font-bold text-gray-500 uppercase">Nominal tagihan per bulan (semua santri)
                <input type="text" name="nominal" inputmode="numeric" value="<?= $atur['nominal'] ? $angka($atur['nominal']) : '' ?>" placeholder="Contoh: 1.200.000" class="w-full mt-1 px-3 py-2 border rounded-lg text-sm">
            </label>
            <label class="text-xs font-bold text-gray-500 uppercase">Mulai ditagih dari bulan
                <input type="month" name="mulai" required value="<?= htmlspecialchars($atur['mulai']) ?>" class="w-full mt-1 px-3 py-2 border rounded-lg text-sm">
            </label>
        </div>
        <p class="text-xs text-gray-500">Selama nominal kosong, santri dianggap lunas bila ada pembayaran yang sudah diverifikasi pada bulan itu, dan pesan WA tidak mencantumkan nominal.</p>

        <label class="flex items-start gap-2 text-sm font-bold text-gray-700"><input type="checkbox" name="otomatis" value="ON" class="mt-1" <?= $atur['otomatis'] ? 'checked' : '' ?>>
            <span>Kirim tagihan WA otomatis<span class="block text-xs font-normal text-gray-500">Tanggal 1, 3, 6, dan 10 mulai pukul 08.00, hanya bila Status Autopilot juga aktif. Yang sudah lunas, menunggu verifikasi, atau baru diingatkan dalam 3 hari dilewati.</span></span>
        </label>

        <div>
            <div class="text-xs font-bold text-gray-500 uppercase mb-2">Jenis dana yang dihitung sebagai tagihan bulanan</div>
            <div class="grid sm:grid-cols-2 md:grid-cols-3 gap-1">
                <?php foreach (tagihan_pilihan_pos() as $pos): ?>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="pos_tagihan[]" value="<?= htmlspecialchars($pos) ?>" <?= in_array($pos, $atur['pos'], true) ? 'checked' : '' ?>> <?= htmlspecialchars($pos) ?></label>
                <?php endforeach; ?>
            </div>
        </div>

        <details>
            <summary class="text-sm font-bold text-gray-700 cursor-pointer">Nominal khusus per santri (isi hanya yang berbeda; 0 = tidak ditagih)</summary>
            <div class="mt-2 max-h-80 overflow-y-auto">
                <?php foreach ($daftar_tagihan as $s): ?>
                    <label class="flex items-center justify-between gap-4 py-1 border-t border-gray-100 text-sm"><?= htmlspecialchars($s['nama_lengkap']) ?>
                        <input type="text" name="khusus[<?= (int)$s['id'] ?>]" inputmode="numeric" value="<?= $angka($s['nominal_khusus']) ?>" placeholder="ikut umum" class="w-36 px-3 py-1 border rounded-lg text-right">
                    </label>
                <?php endforeach; ?>
            </div>
        </details>

        <button type="submit" name="simpan_pengaturan" value="1" class="bg-amber-500 hover:bg-amber-600 text-white font-bold rounded-lg px-5 py-2">Simpan Pengaturan</button>
    </form>
</details>
