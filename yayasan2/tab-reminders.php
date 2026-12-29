            <!-- TABS CONTENT: OVERDUE SPP REMINDER -->
            <div id="tab-reminders">
                <div class="bg-white rounded-xl shadow-sm border border-gray-100 overflow-hidden flex flex-col min-h-[500px]">
                    <div class="px-6 py-4 bg-red-50 border-b border-red-100 flex justify-between items-center">
                        <div>
                            <h2 class="font-bold text-red-800"><i class="fas fa-bell mr-2 animate-bounce"></i> Daftar Wali Santri Belum Bayar SPP Bulanan</h2>
                            <p class="text-xs text-red-600 mt-1">Daftar santri aktif yang belum melunasi SPP untuk bulan <strong><?= $bulan_sekarang ?> <?= $tahun_sekarang ?></strong>.</p>
                        </div>
                        <span class="bg-red-500 text-white text-xs font-bold px-3 py-1 rounded-full"><?= count($overdue_santri) ?> Santri Terdeteksi</span>
                    </div>

                    <div class="overflow-x-auto flex-1 p-4">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead>
                                <tr class="text-left text-xs font-bold text-gray-500 uppercase tracking-wider">
                                    <th class="py-3 px-4">Nama Santri</th>
                                    <th class="py-3 px-4">Kelas</th>
                                    <th class="py-3 px-4">Nama Orang Tua</th>
                                    <th class="py-3 px-4">Nomor WhatsApp</th>
                                    <th class="py-3 px-4 text-center">Aksi Pengingat</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 text-sm">
                                <?php if(empty($overdue_santri)): ?>
                                <tr><td colspan="5" class="text-center py-10 text-gray-400 italic">Maa Syaa Allah! Semua santri aktif sudah melunasi SPP bulan ini.</td></tr>
                                <?php else: foreach($overdue_santri as $s): ?>
                                <tr id="row-santri-<?= $s['id'] ?>" class="hover:bg-gray-50">
                                    <td class="py-3 px-4 font-bold text-gray-900"><?= htmlspecialchars($s['nama_lengkap']) ?></td>
                                    <td class="py-3 px-4 font-semibold text-gray-600"><?= htmlspecialchars($s['kelas_sekarang']) ?></td>
                                    <td class="py-3 px-4"><?= htmlspecialchars($s['nama_ortu'] ?? 'Tidak Tercatat') ?></td>
                                    <td class="py-3 px-4 font-mono text-gray-600"><?= htmlspecialchars($s['no_wa'] ?? '-') ?></td>
                                    <td class="py-3 px-4 text-center">
                                        <?php if(!empty($s['no_wa'])): ?>
                                        <button onclick="kirimReminder(<?= htmlspecialchars(json_encode([(int)$s['id'], (string)$s['no_wa'], (string)$s['nama_lengkap'], (string)$s['nama_ortu']]), ENT_QUOTES) ?>)" class="btn-reminder bg-rose-100 text-rose-700 hover:bg-rose-500 hover:text-white px-3 py-1.5 rounded-lg text-xs font-bold transition shadow-sm border border-rose-200 flex items-center justify-center mx-auto">
                                            <i class="fab fa-whatsapp mr-1 text-base"></i> Kirim Pengingat WA
                                        </button>
                                        <?php else: ?>
                                        <span class="text-xs text-gray-400 italic">Nomor WA Kosong</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
