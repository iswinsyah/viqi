<?php
require_once 'auth.php';
require_once '../koneksi.php';

require_once __DIR__ . '/../includes/pembayaran-helper.php';
$active_menu = 'rekap_keuangan';
pembayaran_siapkan_tabel($conn);

// 0. Input pembayaran manual oleh bendahara
$input_lama = [];
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['simpan_manual'])) {
    try {
        if (!verify_csrf()) throw new RuntimeException('Sesi sudah berakhir. Muat ulang halaman lalu coba lagi.');
        $nomor = pembayaran_simpan_manual($conn, $_POST, $_FILES, __DIR__ . '/../uploads/spp');
        $_SESSION['pesan_manual'] = "Pembayaran tersimpan dengan nomor transaksi $nomor. Silakan cek mutasi bank lalu validasi.";
        header('Location: rekap-spp.php');
        exit;
    } catch (Throwable $e) {
        error_log('Input pembayaran manual: ' . $e->getMessage());
        $pesan_error = ($e instanceof RuntimeException && !($e instanceof mysqli_sql_exception)) ? $e->getMessage() : 'Pembayaran gagal disimpan.';
        $input_lama = $_POST;
    }
}
if (isset($_SESSION['pesan_manual'])) {
    $pesan_sukses = $_SESSION['pesan_manual'];
    unset($_SESSION['pesan_manual']);
}

// 1. Proses Validasi Pembayaran
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['update_status'])) {
    $id = (int)$_POST['id'];
    $status = $conn->real_escape_string($_POST['status']);
    $catatan = $conn->real_escape_string($_POST['catatan_admin']);
    
    // Satu transfer bisa terdiri dari beberapa pos dana: validasi berlaku untuk seluruh nomor transaksinya.
    $trx = $conn->query("SELECT no_transaksi FROM pembayaran_spp WHERE id = $id");
    $nomor = $trx ? (string)($trx->fetch_assoc()['no_transaksi'] ?? '') : '';
    $where = $nomor !== '' ? "no_transaksi = '" . $conn->real_escape_string($nomor) . "'" : "id = $id";
    $sql = "UPDATE pembayaran_spp SET status = '$status', catatan_admin = '$catatan' WHERE $where";
    if ($conn->query($sql)) {
        $pesan_sukses = "Validasi pembayaran berhasil diperbarui!";
    } else {
        $pesan_error = "Gagal memperbarui status: " . $conn->error;
    }
}

// 1.5 Proses Hapus Pembayaran (Khusus Super Admin/Testing)
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['hapus_pembayaran'])) {
    $id = (int)$_POST['id'];
    $sql_del = "DELETE FROM pembayaran_spp WHERE id = $id";
    if ($conn->query($sql_del)) {
        $pesan_sukses = "Data transaksi pembayaran berhasil dihapus dari database!";
    } else {
        $pesan_error = "Gagal menghapus transaksi: " . $conn->error;
    }
}

// 2. Ambil Seluruh Data Pembayaran
$sql = "SELECT p.*, s.nama_lengkap, s.kelas_sekarang, s.nis 
        FROM pembayaran_spp p 
        JOIN buku_induk_santri s ON p.santri_id = s.id 
        ORDER BY p.created_at DESC";
$result = $conn->query($sql);
$data_spp = ($result) ? $result->fetch_all(MYSQLI_ASSOC) : [];

// 3. Tab halaman, tunggakan SPP, dan janji bayar
$tab = in_array($_GET['tab'] ?? '', ['reminders', 'promises'], true) ? $_GET['tab'] : 'konfirmasi';
$bulan_sekarang = PEMBAYARAN_BULAN[(int)date('n') - 1];
$tahun_sekarang = date('Y');
require __DIR__ . '/../includes/tagihan-query.php';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pembayaran Tagihan | Panel Yayasan</title>
    <?php require_once __DIR__ . '/../includes/ui-head.php'; ?>
</head>
<body class="bg-gray-100 font-sans antialiased text-gray-800 flex h-screen overflow-hidden">
    <?php include 'sidebar.php'; ?>
    <div class="flex-1 flex flex-col h-screen overflow-hidden relative">
        <header class="h-16 bg-white shadow-sm flex items-center justify-between px-6 z-10 flex-shrink-0">
            <div class="flex items-center"><button id="open-sidebar-yayasan2" class="text-gray-500 hover:text-gray-700 md:hidden mr-4"><i class="fas fa-bars text-xl"></i></button><h2 class="font-bold text-gray-800">Pembayaran Tagihan</h2></div>
        </header>

        <main class="flex-1 overflow-x-hidden overflow-y-auto bg-gray-50 p-6">
            <?php if(isset($pesan_sukses)) echo "<div class='bg-emerald-100 text-emerald-700 px-4 py-3 rounded-lg mb-6 shadow-sm flex items-center'><i class='fas fa-check-circle mr-2'></i> $pesan_sukses</div>"; ?>
            <?php if(isset($pesan_error)) echo "<div class='bg-rose-100 text-rose-700 px-4 py-3 rounded-lg mb-6 shadow-sm'>" . htmlspecialchars($pesan_error) . "</div>"; ?>
            <div class="flex space-x-2 border-b border-gray-200 mb-6 overflow-x-auto whitespace-nowrap">
                <?php foreach ([
                    'konfirmasi' => ['fa-file-invoice-dollar', 'Konfirmasi Pembayaran', 0],
                    'reminders'  => ['fa-bell', 'Piutang & Pengingat SPP', count($overdue_santri)],
                    'promises'   => ['fa-handshake', 'Komitmen Janji Bayar', count($payment_promises)],
                ] as $key => [$ikon, $judul, $jumlah_tab]): ?>
                <a href="rekap-spp.php?tab=<?= $key ?>" class="px-4 py-2.5 text-xs border-b-2 <?= $tab === $key ? 'font-bold border-amber-600 text-amber-700' : 'font-semibold border-transparent text-gray-500 hover:text-amber-700' ?>">
                    <i class="fas <?= $ikon ?> mr-1"></i> <?= htmlspecialchars($judul) ?>
                    <?php if ($jumlah_tab > 0): ?><span class="bg-red-500 text-white text-[9px] font-bold px-1.5 py-0.5 rounded-full ml-1"><?= $jumlah_tab ?></span><?php endif; ?>
                </a>
                <?php endforeach; ?>
            </div>
            <?php if ($tab !== 'konfirmasi'): include __DIR__ . '/tab-' . $tab . '.php'; else: ?>
            <?php include __DIR__ . '/form-pembayaran-manual.php'; ?>
            
            <div class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-100 bg-amber-50"><h2 class="font-bold text-amber-800">Semua Konfirmasi Pembayaran Keuangan</h2></div>
                <div class="overflow-x-auto p-4">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-white">
                            <tr class="text-left text-xs font-bold text-gray-500 uppercase">
                                <th class="px-4 py-3">No. Transaksi</th>
                                <th class="px-4 py-3">Santri & Kelas</th>
                                <th class="px-4 py-3">Jenis Pembayaran</th>
                                <th class="px-4 py-3">Periode</th>
                                <th class="px-4 py-3">Jumlah</th>
                                <th class="px-4 py-3 text-center">Bukti</th>
                                <th class="px-4 py-3">Status Saat Ini</th>
                                <th class="px-4 py-3 text-center">Validasi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 text-sm">
                            <?php if(empty($data_spp)): ?><tr><td colspan="8" class="text-center py-10 text-gray-400 italic">Belum ada data pembayaran masuk.</td></tr><?php else: foreach($data_spp as $r): 
                                $clr = 'text-amber-600'; if($r['status']=='Berhasil') $clr='text-emerald-600'; if($r['status']=='Ditolak') $clr='text-rose-600';
                            ?>
                                <tr class="hover:bg-gray-50">
                                    <td class="px-4 py-3 font-mono text-xs"><?= htmlspecialchars($r['no_transaksi'] ?? '-') ?></td>
                                    <td class="px-4 py-3">
                                        <div class="font-bold text-gray-900"><?= htmlspecialchars($r['nama_lengkap']) ?></div>
                                        <div class="text-xs text-gray-500"><?= htmlspecialchars($r['kelas_sekarang']) ?><?= $r['nis'] ? ' · Kode ' . htmlspecialchars($r['nis']) : '' ?></div>
                                    </td>
                                    <td class="px-4 py-3">
                                        <div class="font-semibold"><?= htmlspecialchars($r['jenis_pembayaran'] ?? 'Infaq Bulanan (SPP)') ?></div>
                                        <?php if(($r['jenis_pembayaran'] ?? '') == 'lainnya'): ?><div class="text-[10px] text-gray-500 italic"><?= htmlspecialchars($r['keterangan_lainnya']) ?></div><?php endif; ?>
                                    </td>
                                    <td class="px-4 py-3"><?= htmlspecialchars($r['bulan']) ?> <?= htmlspecialchars($r['tahun']) ?></td>
                                    <td class="px-4 py-3 font-semibold">Rp <?= number_format($r['jumlah'], 0, ',', '.') ?></td>
                                    <td class="px-4 py-3 text-center"><?php if($r['bukti_transfer']): ?><a href="../uploads/spp/<?= rawurlencode($r['bukti_transfer']) ?>" target="_blank" class="text-amber-600 hover:text-amber-800"><i class="fas fa-image text-lg"></i></a><?php else: ?>-<?php endif; ?></td>
                                    <td class="px-4 py-3 font-bold <?= $clr ?>"><?= $r['status'] ?></td>
                                    <td class="px-4 py-3">
                                        <div class="flex items-center gap-2">
                                            <form action="" method="POST" class="flex items-center gap-2">
                                                <input type="hidden" name="id" value="<?= $r['id'] ?>">
                                                <select name="status" class="text-xs border rounded p-1 focus:ring-amber-500">
                                                    <option value="Menunggu Verifikasi" <?= $r['status']=='Menunggu Verifikasi'?'selected':'' ?>>Pending</option>
                                                    <option value="Berhasil" <?= $r['status']=='Berhasil'?'selected':'' ?>>Berhasil</option>
                                                    <option value="Ditolak" <?= $r['status']=='Ditolak'?'selected':'' ?>>Tolak</option>
                                                </select>
                                                <input type="text" name="catatan_admin" value="<?= htmlspecialchars($r['catatan_admin'] ?? '') ?>" placeholder="Catatan..." class="text-xs border rounded p-1 w-24">
                                                <button type="submit" name="update_status" class="bg-amber-500 text-white p-1.5 rounded hover:bg-amber-600" title="Simpan Validasi"><i class="fas fa-save"></i></button>
                                            </form>
                                            
                                            <!-- Tombol Hapus Khusus Bos -->
                                            <form action="" method="POST" onsubmit="return confirm('PERINGATAN: Yakin ingin MENGHAPUS data transaksi ini secara permanen dari database?');">
                                                <input type="hidden" name="id" value="<?= $r['id'] ?>">
                                                <button type="submit" name="hapus_pembayaran" class="bg-rose-500 text-white p-1.5 rounded hover:bg-rose-600" title="Hapus Permanen (Test Only)"><i class="fas fa-trash-alt"></i></button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>
        </main>
    </div>
    <script>
        // Kirim Pengingat WhatsApp via AJAX Fonnte
        function kirimReminder([santriId, noWa, namaSantri, namaOrtu]) {
            const row = document.getElementById('row-santri-' + santriId);
            const btn = row.querySelector('.btn-reminder');
            const originalHtml = btn.innerHTML;

            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-1"></i> Mengirim...';

            const formData = new FormData();
            formData.append('action', 'kirim_pengingat');
            formData.append('no_wa', noWa);
            formData.append('nama_santri', namaSantri);
            formData.append('nama_ortu', namaOrtu);
            formData.append('bulan', <?= json_encode($bulan_sekarang) ?>);
            formData.append('tahun', <?= json_encode($tahun_sekarang) ?>);

            fetch('pembukuan.php', {
                method: 'POST',
                body: formData
            })
            .then(res => res.json())
            .then(data => {
                if (data.status === 'success') {
                    btn.innerHTML = '<i class="fas fa-check mr-1"></i> Terkirim';
                    btn.className = "bg-emerald-500 text-white px-3 py-1.5 rounded-lg text-xs font-bold transition shadow-sm";
                } else {
                    alert('Gagal mengirim WA: ' + data.message);
                    btn.disabled = false;
                    btn.innerHTML = originalHtml;
                }
            })
            .catch(err => {
                alert('Kesalahan jaringan: ' + err);
                btn.disabled = false;
                btn.innerHTML = originalHtml;
            });
        }

        document.getElementById('open-sidebar-yayasan2').addEventListener('click', () => { document.getElementById('sidebar-yayasan2').classList.toggle('hidden'); document.getElementById('sidebar-overlay-yayasan2').classList.toggle('hidden'); }); 
        document.getElementById('sidebar-overlay-yayasan2').addEventListener('click', () => { document.getElementById('sidebar-yayasan2').classList.toggle('hidden'); document.getElementById('sidebar-overlay-yayasan2').classList.toggle('hidden'); });
    </script>
</body>
</html>