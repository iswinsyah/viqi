<?php
/** Form Input Pembayaran Manual, dipanggil dari rekap-spp.php. */
if (!defined('PEMBAYARAN_MAKS_BUKTI')) { exit; }

$daftar_santri = [];
$res_santri = $conn->query("SELECT id, nis, nama_lengkap, kelas_sekarang, status_santri FROM buku_induk_santri ORDER BY status_santri <> 'Aktif', nama_lengkap");
if ($res_santri) $daftar_santri = $res_santri->fetch_all(MYSQLI_ASSOC);

$lama = $input_lama ?? [];
$sekarang = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
$bulan_pilih = $lama['bulan'] ?? PEMBAYARAN_BULAN[(int)$sekarang->format('n') - 1];
$tahun_pilih = $lama['tahun'] ?? $sekarang->format('Y');
$kotak = 'w-full mt-1 px-3 py-2 border rounded-lg text-sm focus:ring-2 focus:ring-amber-500';
$label = 'text-xs font-bold text-gray-500 uppercase';
?>
<details class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden mb-6" <?= $lama ? 'open' : '' ?>>
    <summary class="px-6 py-4 bg-amber-50 font-bold text-amber-800 cursor-pointer">+ Input Pembayaran Manual (diisi bendahara)</summary>
    <form method="POST" enctype="multipart/form-data" class="p-6 space-y-5" id="form-manual">
        <?= csrf_field() ?>
        <div class="grid md:grid-cols-3 gap-4">
            <label class="<?= $label ?>">Kode santri
                <input type="text" id="kode-santri" inputmode="numeric" maxlength="5" placeholder="Ketik 5 angka" class="<?= $kotak ?>">
            </label>
            <label class="<?= $label ?>">Nama santri *
                <select name="santri_id" id="santri-id" required class="<?= $kotak ?>">
                    <option value="">-- Pilih santri --</option>
                    <?php foreach ($daftar_santri as $s): ?>
                        <option value="<?= (int)$s['id'] ?>" data-kode="<?= htmlspecialchars((string)$s['nis']) ?>" data-angkatan="<?= pembayaran_angkatan($s['nis']) ?>" <?= ((int)($lama['santri_id'] ?? 0) === (int)$s['id']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($s['nama_lengkap'] . ' (' . $s['kelas_sekarang'] . ')' . ($s['status_santri'] !== 'Aktif' ? ' - ' . $s['status_santri'] : '')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label class="<?= $label ?>">Angkatan
                <input type="text" id="angkatan" readonly placeholder="Otomatis dari kode" class="<?= $kotak ?> bg-gray-50">
            </label>
        </div>
        <p id="info-kode" class="text-sm text-rose-600 font-semibold"></p>

        <div class="grid md:grid-cols-4 gap-4">
            <label class="<?= $label ?>">Untuk bulan *
                <select name="bulan" class="<?= $kotak ?>">
                    <?php foreach (PEMBAYARAN_BULAN as $b): ?><option <?= $b === $bulan_pilih ? 'selected' : '' ?>><?= $b ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="<?= $label ?>">Tahun *
                <input type="number" name="tahun" min="2020" max="2099" required value="<?= htmlspecialchars($tahun_pilih) ?>" class="<?= $kotak ?>">
            </label>
            <label class="<?= $label ?>">Tanggal transfer *
                <input type="date" name="tanggal_bayar" required value="<?= htmlspecialchars($lama['tanggal_bayar'] ?? $sekarang->format('Y-m-d')) ?>" class="<?= $kotak ?>">
            </label>
            <label class="<?= $label ?>">Jumlah transfer (Rp) *
                <input type="text" name="jumlah_transfer" id="jumlah-transfer" inputmode="numeric" required value="<?= htmlspecialchars($lama['jumlah_transfer'] ?? '') ?>" class="<?= $kotak ?> rupiah">
            </label>
        </div>

        <label class="block <?= $label ?>">Bukti transfer * (foto JPG/PNG atau PDF, maks. 5 MB)
            <input type="file" name="bukti_transfer" required accept=".jpg,.jpeg,.png,.pdf" class="<?= $kotak ?>">
        </label>

        <div>
            <div class="<?= $label ?> mb-2">Detail pembayaran (Rp)</div>
            <?php foreach (PEMBAYARAN_POS_DANA as $i => $pos): ?>
                <label class="flex items-center justify-between gap-4 py-1 border-t border-gray-100 text-sm font-semibold"><?= htmlspecialchars($pos) ?>
                    <input type="text" name="pos[<?= $i ?>]" inputmode="numeric" placeholder="0" value="<?= htmlspecialchars($lama['pos'][$i] ?? '') ?>" class="w-40 px-3 py-1.5 border rounded-lg text-right rupiah pos-dana">
                </label>
            <?php endforeach; ?>
            <div class="flex justify-between border-t-2 pt-2 font-bold text-sm"><span>Total rincian</span><span id="total-rincian">0</span></div>
            <p id="info-selisih" class="text-sm font-semibold mt-1"></p>
        </div>

        <label class="block <?= $label ?>">Catatan
            <input type="text" name="catatan" maxlength="200" value="<?= htmlspecialchars($lama['catatan'] ?? '') ?>" placeholder="Misal: bukti dikirim wali lewat WhatsApp" class="<?= $kotak ?>">
        </label>

        <?php if ($lama): ?>
        <label class="flex items-center gap-2 text-sm font-semibold text-gray-700"><input type="checkbox" name="tetap_simpan" value="1"> Tetap simpan walaupun mirip dengan yang sudah tercatat</label>
        <?php endif; ?>

        <div class="flex flex-wrap items-center justify-between gap-3">
            <span class="text-xs text-gray-500">Nomor transaksi dibuat otomatis. Masuk sebagai <b>Menunggu Verifikasi</b>.</span>
            <button type="submit" name="simpan_manual" id="tombol-simpan" class="bg-amber-500 hover:bg-amber-600 text-white font-bold rounded-lg px-5 py-2">Simpan Pembayaran</button>
        </div>
    </form>
</details>
<script>
(function () {
    const form = document.getElementById('form-manual');
    const kode = document.getElementById('kode-santri');
    const santri = document.getElementById('santri-id');
    const angka = t => parseInt(String(t).replace(/\D/g, ''), 10) || 0;
    const rp = n => n.toLocaleString('id-ID');

    function tampilSantri() {
        const o = santri.selectedOptions[0];
        kode.value = (o && o.dataset.kode) || '';
        document.getElementById('angkatan').value = (o && o.dataset.angkatan) || '';
        document.getElementById('info-kode').textContent = '';
    }
    kode.addEventListener('input', () => {
        const o = kode.value.length === 5 ? [...santri.options].find(x => x.dataset.kode === kode.value) : null;
        santri.value = o ? o.value : '';
        document.getElementById('angkatan').value = o ? o.dataset.angkatan : '';
        document.getElementById('info-kode').textContent = (kode.value.length === 5 && !o) ? 'Kode tidak ditemukan.' : '';
    });
    santri.addEventListener('change', tampilSantri);

    function hitung() {
        const total = [...form.querySelectorAll('.pos-dana')].reduce((s, i) => s + angka(i.value), 0);
        const transfer = angka(document.getElementById('jumlah-transfer').value);
        const cocok = transfer > 0 && total === transfer;
        document.getElementById('total-rincian').textContent = rp(total);
        const info = document.getElementById('info-selisih');
        info.textContent = !transfer ? 'Isi jumlah transfer, lalu rinciannya.' : cocok ? 'Cocok dengan jumlah transfer.' : 'Selisih Rp ' + rp(Math.abs(transfer - total)) + (total > transfer ? ' (rincian lebih besar).' : ' (rincian kurang).');
        info.className = 'text-sm font-semibold mt-1 ' + (cocok ? 'text-emerald-600' : 'text-rose-600');
        document.getElementById('tombol-simpan').disabled = !cocok;
        document.getElementById('tombol-simpan').style.opacity = cocok ? 1 : 0.5;
    }
    form.querySelectorAll('.rupiah').forEach(i => i.addEventListener('input', () => { i.value = angka(i.value) ? rp(angka(i.value)) : ''; hitung(); }));
    form.addEventListener('submit', () => setTimeout(() => { document.getElementById('tombol-simpan').disabled = true; }, 0));
    // Tombol yang dinonaktifkan tidak ikut terkirim, jadi nilainya disalin ke input tersembunyi.
    const tersembunyi = Object.assign(document.createElement('input'), { type: 'hidden', name: 'simpan_manual', value: '1' });
    form.appendChild(tersembunyi);
    tampilSantri();
    hitung();
})();
</script>
