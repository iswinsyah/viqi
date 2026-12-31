<?php
/** Tabel status tagihan. Butuh $daftar_tagihan (hasil tagihan_status) dan $url_kirim. */
if (!function_exists('tagihan_status')) { exit; }

$lencana = [
    'belum' => ['Belum bayar', 'bg-rose-100 text-rose-700'],
    'kurang' => ['Kurang bayar', 'bg-orange-100 text-orange-700'],
    'menunggu' => ['Menunggu dicek', 'bg-amber-100 text-amber-800'],
    'diingatkan' => ['Sudah diingatkan', 'bg-cyan-100 text-cyan-800'],
    'lunas' => ['Lunas', 'bg-emerald-100 text-emerald-700'],
];
$urutan = array_flip(array_keys($lencana));
usort($daftar_tagihan, fn($a, $b) => [$urutan[$a['status']], $a['nama_lengkap']] <=> [$urutan[$b['status']], $b['nama_lengkap']]);
$jumlah_status = array_count_values(array_column($daftar_tagihan, 'status'));
?>
<div class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden mb-6">
    <div class="px-6 py-4 bg-red-50 border-b border-red-100">
        <h2 class="font-bold text-red-800"><i class="fas fa-bell mr-2"></i> Status Tagihan Bulanan</h2>
        <p class="text-xs text-gray-600 mt-1">Tombol kirim hanya aktif bila santri belum lunas, tidak ada bukti yang menunggu dicek, dan belum diingatkan <?= TAGIHAN_JEDA_HARI ?> hari terakhir. Tunggakan bulan sebelumnya ikut dihitung.</p>
        <div class="flex flex-wrap gap-2 mt-3">
            <?php foreach ($lencana as $kode => [$nama, $warna]): ?>
                <span class="text-xs font-bold px-3 py-1 rounded-full <?= $warna ?>"><?= $nama ?>: <?= $jumlah_status[$kode] ?? 0 ?></span>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="overflow-x-auto p-4">
        <input type="text" id="cari-tagihan" placeholder="Cari nama santri..." class="mb-3 px-3 py-1.5 border border-gray-300 rounded-lg text-xs w-full sm:w-64">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead>
                <tr class="text-left text-xs font-bold text-gray-500 uppercase">
                    <th class="py-3 px-3">Santri</th>
                    <th class="py-3 px-3">Wali</th>
                    <th class="py-3 px-3">Yang belum lunas</th>
                    <th class="py-3 px-3">Status</th>
                    <th class="py-3 px-3 text-center">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100">
                <?php if (!$daftar_tagihan): ?>
                    <tr><td colspan="5" class="text-center py-10 text-gray-400 italic">Belum ada santri aktif.</td></tr>
                <?php endif; ?>
                <?php foreach ($daftar_tagihan as $s): [$nama_status, $warna] = $lencana[$s['status']]; ?>
                    <tr class="baris-tagihan hover:bg-gray-50">
                        <td class="py-3 px-3">
                            <div class="font-bold text-gray-900 nama-santri"><?= htmlspecialchars($s['nama_lengkap']) ?></div>
                            <div class="text-xs text-gray-500"><?= htmlspecialchars((string)$s['kelas_sekarang']) ?></div>
                        </td>
                        <td class="py-3 px-3">
                            <div><?= htmlspecialchars((string)($s['nama_ortu'] ?: 'Tidak tercatat')) ?></div>
                            <div class="text-xs font-mono text-gray-500"><?= htmlspecialchars((string)($s['no_wa'] ?: '-')) ?></div>
                        </td>
                        <td class="py-3 px-3 text-xs">
                            <?php foreach ($s['tagih'] as $t): ?>
                                <div><?= htmlspecialchars("{$t['bulan']} {$t['tahun']}") ?><?= $t['sisa'] > 0 ? ': <b>' . tagihan_rupiah($t['sisa']) . '</b>' : '' ?></div>
                            <?php endforeach; ?>
                            <?php foreach ($s['menunggu'] as $m): ?>
                                <div class="text-amber-700"><?= htmlspecialchars($m) ?>: bukti belum diverifikasi</div>
                            <?php endforeach; ?>
                            <?php if ($s['bebas']): ?><span class="text-gray-500">Tidak ditagih</span><?php elseif (!$s['tagih'] && !$s['menunggu']): ?><span class="text-gray-400">-</span><?php endif; ?>
                        </td>
                        <td class="py-3 px-3">
                            <span class="text-xs font-bold px-2 py-1 rounded-full whitespace-nowrap <?= $warna ?>"><?= $nama_status ?></span>
                            <?php if ($s['kali'] > 0): ?>
                                <div class="text-[10px] text-gray-500 mt-1">Ditagih <?= $s['kali'] ?>x, terakhir <?= $s['jam'] < 24 ? 'hari ini' : floor($s['jam'] / 24) . ' hari lalu' ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="py-3 px-3 text-center">
                            <?php if (in_array($s['status'], ['belum', 'kurang'], true) && !empty($s['no_wa'])): ?>
                                <button type="button" data-id="<?= (int)$s['id'] ?>" data-nama="<?= htmlspecialchars($s['nama_lengkap']) ?>" class="tombol-tagih bg-emerald-600 hover:bg-emerald-700 text-white px-3 py-1.5 rounded-lg text-xs font-bold whitespace-nowrap">
                                    <i class="fab fa-whatsapp mr-1"></i> Kirim Tagihan
                                </button>
                            <?php else: ?>
                                <span class="text-xs text-gray-400"><i class="fas fa-lock mr-1"></i><?= in_array($s['status'], ['belum', 'kurang'], true) ? 'Nomor WA kosong' : 'Terkunci' ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<script>
(function () {
    document.getElementById('cari-tagihan').addEventListener('input', e => {
        const cari = e.target.value.toLowerCase();
        document.querySelectorAll('.baris-tagihan').forEach(tr => {
            tr.style.display = tr.querySelector('.nama-santri').textContent.toLowerCase().includes(cari) ? '' : 'none';
        });
    });
    document.querySelectorAll('.tombol-tagih').forEach(btn => btn.addEventListener('click', () => {
        if (!confirm('Kirim tagihan WhatsApp ke wali ' + btn.dataset.nama + '?')) return;
        const awal = btn.innerHTML;
        btn.disabled = true;
        btn.textContent = 'Mengirim...';
        const data = new FormData();
        data.append('action', 'kirim_tagihan');
        data.append('santri_id', btn.dataset.id);
        data.append('_csrf_token', <?= json_encode(csrf_token()) ?>);
        fetch(<?= json_encode($url_kirim) ?>, { method: 'POST', body: data })
            .then(r => r.json())
            .then(h => {
                alert(h.message);
                if (h.status === 'success') location.reload();
                else { btn.disabled = false; btn.innerHTML = awal; }
            })
            .catch(() => { alert('Kesalahan jaringan. Muat ulang halaman untuk melihat status.'); });
    }));
})();
</script>
