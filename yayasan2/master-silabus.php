<?php
require_once 'auth.php';
require_once '../koneksi.php';
$active_menu = 'master_silabus';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Master Silabus & CP | SADIGS Yayasan</title>
    <?php require_once __DIR__ . '/../includes/ui-head.php'; ?>
</head>
<body class="bg-slate-50 font-sans antialiased text-slate-800 flex h-screen overflow-hidden">
    <?php include 'sidebar.php'; ?>
    <div class="flex-1 flex flex-col h-screen overflow-hidden">
        <header class="h-16 bg-white border-b border-slate-200/80 flex items-center justify-between px-4 md:px-8 flex-shrink-0">
            <div class="flex items-center gap-3">
                <button id="open-sidebar-yayasan2" class="text-slate-600 hover:text-[#0b8478] md:hidden p-2 rounded-xl hover:bg-slate-100">
                    <i class="fas fa-bars text-xl"></i>
                </button>
                <h2 class="font-extrabold text-slate-900 text-base md:text-lg">Master Silabus & Capaian Pembelajaran</h2>
            </div>
            <a href="index.php" class="text-xs font-bold text-slate-600 hover:text-[#0b8478] px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-teal-50 transition">
                <i class="fas fa-arrow-left mr-1"></i> Kembali
            </a>
        </header>
        <main class="flex-1 overflow-y-auto p-6 md:p-10 flex items-center justify-center pb-24">
            <div class="max-w-lg w-full bg-white rounded-3xl border border-slate-200/80 shadow-xs p-8 text-center">
                <div class="w-16 h-16 rounded-2xl bg-purple-50 text-purple-700 border border-purple-200 flex items-center justify-center text-2xl mx-auto mb-4">
                    <i class="fas fa-list-check"></i>
                </div>
                <span class="inline-block px-3 py-1 rounded-full bg-amber-50 text-amber-700 border border-amber-200 text-[11px] font-bold mb-3">
                    Terintegrasi dengan Kurikulum AI
                </span>
                <h3 class="text-lg font-extrabold text-slate-900 mb-2">Pengelolaan Silabus Terpusat di Modul CP AI</h3>
                <p class="text-xs sm:text-sm text-slate-500 leading-relaxed mb-6">
                    Penyusunan Silabus dan Capaian Pembelajaran (CP) Kurikulum Merdeka kini dikelola langsung melalui engine <strong>Capaian Pembelajaran (CP) AI</strong> agar otomatis tersinkronisasi.
                </p>
                <div class="flex flex-col sm:flex-row gap-3 justify-center">
                    <a href="kurikulum-cp.php" class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl bg-[#0b8478] hover:bg-teal-800 text-white text-xs font-bold shadow-xs transition">
                        <i class="fas fa-brain"></i> Buka Capaian Pembelajaran (CP) AI
                    </a>
                    <a href="../admin-pegawai-silabus.php" class="inline-flex items-center justify-center gap-2 px-5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-bold transition">
                        <i class="fas fa-book-open"></i> Silabus Pegawai
                    </a>
                </div>
            </div>
        </main>
    </div>
</body>
</html>
