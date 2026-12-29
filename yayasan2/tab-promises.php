            <!-- TABS CONTENT: PAYMENT COMMITMENTS (JANJI BAYAR) -->
            <div id="tab-promises">
                <div class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden flex flex-col min-h-[500px]">
                    <div class="px-6 py-4 bg-amber-50 border-b border-amber-100 flex justify-between items-center">
                        <div>
                            <h2 class="font-bold text-amber-800"><i class="fas fa-handshake mr-2"></i> Komitmen Janji Pembayaran Wali Santri</h2>
                            <p class="text-xs text-amber-600 mt-1">Daftar janji pembayaran SPP & Uang Masuk yang diinput langsung oleh orang tua/wali santri dari pesan WhatsApp.</p>
                        </div>
                        <span class="bg-amber-600 text-white text-xs font-bold px-3 py-1 rounded-full"><?= count($payment_promises) ?> Komitmen Tercatat</span>
                    </div>

                    <div class="overflow-x-auto flex-1 p-4">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead>
                                <tr class="text-left text-xs font-bold text-gray-500 uppercase tracking-wider">
                                    <th class="py-3 px-4">Nama Santri</th>
                                    <th class="py-3 px-4">Kelas</th>
                                    <th class="py-3 px-4">Periode Tagihan</th>
                                    <th class="py-3 px-4">Tanggal Janji Bayar</th>
                                    <th class="py-3 px-4">Catatan Wali Santri</th>
                                    <th class="py-3 px-4 text-center">Status</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 text-sm">
                                <?php if(empty($payment_promises)): ?>
                                <tr><td colspan="6" class="text-center py-10 text-gray-400 italic">Belum ada komitmen janji pembayaran yang diinput oleh wali santri.</td></tr>
                                <?php else: foreach($payment_promises as $p): ?>
                                <tr class="hover:bg-gray-50">
                                    <td class="py-3 px-4 font-bold text-gray-900"><?= htmlspecialchars($p['nama_lengkap']) ?></td>
                                    <td class="py-3 px-4 font-semibold text-gray-600"><?= htmlspecialchars($p['kelas_sekarang']) ?></td>
                                    <td class="py-3 px-4 font-medium text-amber-800"><?= htmlspecialchars($p['bulan']) ?> <?= htmlspecialchars($p['tahun']) ?></td>
                                    <td class="py-3 px-4 font-mono font-bold text-indigo-700">
                                        <?= date('d/m/Y', strtotime($p['tanggal_janji'])) ?>
                                        <?php 
                                        $hari_sisa = (strtotime($p['tanggal_janji']) - strtotime(date('Y-m-d'))) / 86400;
                                        if ($hari_sisa < 0) {
                                            echo ' <span class="bg-red-100 text-red-700 text-[10px] px-2 py-0.5 rounded font-sans">Terlewat</span>';
                                        } elseif ($hari_sisa == 0) {
                                            echo ' <span class="bg-amber-100 text-amber-700 text-[10px] px-2 py-0.5 rounded font-sans animate-pulse">Hari ini!</span>';
                                        } else {
                                            echo ' <span class="bg-emerald-100 text-emerald-700 text-[10px] px-2 py-0.5 rounded font-sans">' . ceil($hari_sisa) . ' hari lagi</span>';
                                        }
                                        ?>
                                    </td>
                                    <td class="py-3 px-4 text-xs text-gray-600 max-w-xs truncate" title="<?= htmlspecialchars($p['catatan']) ?>"><?= htmlspecialchars($p['catatan'] ?: '-') ?></td>
                                    <td class="py-3 px-4 text-center">
                                        <span class="px-2.5 py-1 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">
                                            Menunggu Pelunasan
                                        </span>
                                    </td>
                                </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
