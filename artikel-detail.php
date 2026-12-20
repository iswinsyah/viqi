<?php
require_once 'koneksi.php';
require_once __DIR__ . '/includes/core.php';
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$sql = "SELECT * FROM artikel WHERE id = $id AND (status = 'publish' OR (status = 'jadwalkan' AND published_at <= NOW()))";
$result = $conn->query($sql);

if (!$result || $result->num_rows == 0) {
    http_response_code(404);
    die("<h2 style='text-align:center; padding: 50px; font-family:sans-serif;'>Artikel tidak ditemukan atau telah dihapus. <br><a href='artikel.php'>Kembali ke Blog</a></h2>");
}
$art = $result->fetch_assoc();

// Self-healing kolom views (1x per versi deploy) & tambah jumlah pembaca artikel
run_once_schema_guard('artikel_views_col', function () use ($conn) {
    $chk_v = $conn->query("SHOW COLUMNS FROM artikel LIKE 'views'");
    if ($chk_v && $chk_v->num_rows == 0) {
        @$conn->query("ALTER TABLE artikel ADD COLUMN views INT DEFAULT 0 AFTER status");
    }
});
@$conn->query("UPDATE artikel SET views = COALESCE(views, 0) + 1 WHERE id = $id");
$canonical_url = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'villaquranbaronmalang.com') . '/artikel-detail.php?id=' . $id;
$imgUrl = !empty($art['gambar_cover']) ? $art['gambar_cover'] : 'https://images.unsplash.com/photo-1585036156171-384164a8c675?ixlib=rb-4.0.3&auto=format&fit=crop&w=1200&q=80';
// Pastikan og:image menggunakan URL absolut agar thumbnail muncul di Facebook & WhatsApp
if (!empty($imgUrl) && strpos($imgUrl, 'http') !== 0) {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    $dir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    $imgUrl = $protocol . $_SERVER['HTTP_HOST'] . $dir . '/' . ltrim($imgUrl, '/');
}
$tgl_rilis = !empty($art['published_at']) ? $art['published_at'] : $art['created_at'];

// SETUP SEO METADATA
$seo_title = !empty($art['meta_title']) ? $art['meta_title'] : $art['judul'] . " | Villa Quran";
$seo_desc = !empty($art['meta_description']) ? $art['meta_description'] : mb_strimwidth(strip_tags($art['konten']), 0, 155, '...');
$seo_keywords = !empty($art['meta_keywords']) ? $art['meta_keywords'] : "pondok pesantren tahfidz terbaik di malang, pesantren tahfidz malang, pesantren tahfidz bersanad, pesantren setara smp malang, pesantren setara sma malang, pkbm paket b paket c malang, pendidikan kesetaraan resmi negara, villa quran baron malang";
?>
<!DOCTYPE html>
<html lang="id" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($seo_title) ?></title>
    <meta name="description" content="<?= htmlspecialchars($seo_desc) ?>">
    <meta name="keywords" content="<?= htmlspecialchars($seo_keywords) ?>">
    <meta name="author" content="Villa Quran Baron Malang">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="<?= htmlspecialchars($canonical_url) ?>">
    <!-- Open Graph Tags untuk memunculkan Thumbnail di WhatsApp & Facebook -->
    <meta property="og:title" content="<?= htmlspecialchars($seo_title) ?>">
    <meta property="og:description" content="<?= htmlspecialchars($seo_desc) ?>">
    <meta property="og:image" content="<?= htmlspecialchars($imgUrl) ?>">
    <meta property="og:url" content="<?= htmlspecialchars($canonical_url) ?>">
    <meta property="og:type" content="article">
    
    <!-- Twitter Card & Meta Tambahan agar Thumbnail Link menjadi BESAR saat dishare -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?= htmlspecialchars($seo_title) ?>">
    <meta name="twitter:description" content="<?= htmlspecialchars($seo_desc) ?>">
    <meta name="twitter:image" content="<?= htmlspecialchars($imgUrl) ?>">
    <link rel="stylesheet" href="assets/css/app.min.css">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <script type="application/ld+json">
    <?= json_encode([
        '@context' => 'https://schema.org',
        '@type' => 'Article',
        'headline' => $art['judul'],
        'description' => $seo_desc,
        'image' => [$imgUrl],
        'datePublished' => date('c', strtotime($tgl_rilis)),
        'author' => [
            '@type' => 'Organization',
            'name' => !empty($art['penulis']) ? $art['penulis'] : 'Villa Quran Baron Malang',
        ],
        'publisher' => [
            '@type' => 'EducationalOrganization',
            'name' => 'Sekolah Tahfidz Villa Quran Baron Malang',
            'url' => 'https://villaquranbaronmalang.com/',
        ],
        'mainEntityOfPage' => [
            '@type' => 'WebPage',
            '@id' => $canonical_url,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>
    </script>
    <style>
        /* Style dasar untuk konten artikel yang panjang agar enak dibaca */
        .artikel-konten p { margin-bottom: 1.5em; line-height: 1.8; color: #374151; font-size: 1.125rem; }
        .artikel-konten h2, .artikel-konten h3 { font-weight: bold; color: #111827; margin-top: 2em; margin-bottom: 1em; }
        .artikel-konten h2 { font-size: 1.5rem; }
        .artikel-konten ul, .artikel-konten ol { margin-left: 1.5em; margin-bottom: 1.5em; list-style-type: disc; line-height: 1.8; color: #374151; }
        
        /* Styling agar gambar di dalam artikel otomatis ke tengah, besar, dan elegan */
        .artikel-konten img { 
            display: block !important; 
            margin: 2.5em auto !important; 
            max-width: 100%; 
            height: auto; 
            border-radius: 0.75rem; 
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1), 0 4px 6px -2px rgba(0, 0, 0, 0.05); 
        }
        @font-face {
            font-family: 'Marlin Condensed';
            src: local('Marlin Condensed Bold'),
                 local('Marlin Condensed'),
                 local('MarlinCondensed'),
                 local('Marlin-Condensed'),
                 local('Marlin'),
                 local('MarlinBold'),
                 url('fonts/MarlinCondensed-Bold.ttf') format('truetype');
            font-weight: normal;
            font-style: normal;
            font-display: swap;
        }
        .font-marlin {
            font-family: 'Marlin Condensed', 'Barlow Condensed', 'Oswald', sans-serif;
        }
    </style>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@400;600;700;800;900&family=Oswald:wght@400;600;700&family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <!-- Google Tag Manager -->
    <script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
    new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
    j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
    'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
    })(window,document,'script','dataLayer','GTM-M2F9GKZG');</script>
    <!-- End Google Tag Manager -->
</head>
<body class="font-sans antialiased text-gray-800 bg-gray-50 flex flex-col min-h-screen">

    <!-- Google Tag Manager (noscript) -->
    <noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-M2F9GKZG"
    height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
    <!-- End Google Tag Manager (noscript) -->

    <header class="bg-white shadow-sm sticky top-0 z-50 border-b border-gray-100">
        <div class="max-w-4xl mx-auto px-4">
            <div class="flex justify-between items-center h-16">
            <div class="flex-shrink-0 flex items-center">
                <a href="index.html" class="flex items-center space-x-2.5 text-emerald-900 hover:text-emerald-700 transition">
                    <img src="upload/logo-villa-quran.png" alt="Logo Villa Quran Baron Malang" class="h-9 w-auto inline-block">
                    <span class="inline-block font-marlin font-bold text-xl sm:text-2xl text-emerald-900 tracking-tight uppercase">Villa Quran Baron Malang</span>
                </a>
            </div>
                <a href="artikel.php" class="text-gray-500 hover:text-emerald-600 text-sm font-medium"><i class="fas fa-arrow-left mr-1"></i> Kembali ke Blog</a>
            </div>
        </div>
    </header>

    <main class="flex-grow max-w-4xl mx-auto px-4 py-10 w-full">
        <!-- Breadcrumb SILO Navigasi -->
        <nav aria-label="Breadcrumb" class="text-xs text-gray-500 mb-4 flex items-center gap-2 flex-wrap">
            <a href="index.html" class="hover:text-emerald-700 font-semibold">Sekolah Tahfidz Malang</a>
            <span>/</span>
            <a href="artikel.php" class="hover:text-emerald-700 font-semibold">Artikel</a>
            <span>/</span>
            <span class="text-gray-700 truncate max-w-xs sm:max-w-md"><?= htmlspecialchars($art['judul']) ?></span>
        </nav>

        <article class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
            <img src="<?= htmlspecialchars($imgUrl) ?>" alt="<?= htmlspecialchars($art['judul']) ?>" class="w-full h-64 md:h-96 object-cover">
            
            <div class="p-8 md:p-12">
                <!-- Meta Data -->
                <div class="flex items-center space-x-4 mb-6">
                    <span class="bg-emerald-100 text-emerald-700 px-3 py-1 rounded-full text-xs font-bold uppercase tracking-wide"><?= htmlspecialchars($art['kategori']) ?></span>
                    <span class="text-sm text-gray-500"><i class="far fa-calendar-alt mr-1"></i> <?= date('d M Y', strtotime($tgl_rilis)) ?></span>
                    <span class="text-sm text-gray-500"><i class="far fa-user mr-1"></i> <?= htmlspecialchars($art['penulis']) ?></span>
                </div>

                <!-- Judul -->
                <h1 class="text-3xl md:text-4xl font-extrabold text-gray-900 mb-8 leading-tight"><?= htmlspecialchars($art['judul']) ?></h1>
                
                <!-- KONTROL TEXT-TO-SPEECH (TTS) -->
                <div id="tts-controls" class="fixed bottom-24 left-1/2 transform -translate-x-1/2 z-40 bg-white/90 backdrop-blur-sm shadow-2xl border border-gray-200 rounded-full p-2 flex items-center gap-2 md:static md:transform-none md:left-auto md:bottom-auto md:my-8 md:p-4 md:bg-gray-100 md:rounded-xl md:shadow-sm md:border md:gap-4" style="display: none;">
                    <button id="tts-play" class="flex items-center justify-center w-12 h-12 rounded-full bg-emerald-500 text-white hover:bg-emerald-600 transition shadow-md focus:outline-none" title="Putar Audio">
                        <i class="fas fa-play text-lg"></i>
                    </button>
                    <button id="tts-pause" class="hidden flex items-center justify-center w-12 h-12 rounded-full bg-amber-500 text-white hover:bg-amber-600 transition shadow-md focus:outline-none" title="Jeda">
                        <i class="fas fa-pause text-lg"></i>
                    </button>
                    <button id="tts-stop" class="hidden flex items-center justify-center w-12 h-12 rounded-full bg-red-500 text-white hover:bg-red-600 transition shadow-md focus:outline-none" title="Hentikan">
                        <i class="fas fa-stop text-lg"></i>
                    </button>
                    <div class="hidden md:block">
                        <p class="font-bold text-gray-800">Dengarkan Artikel</p>
                        <p class="text-sm text-gray-500">Biarkan browser membacakan untuk Anda.</p>
                    </div>
                </div>

                <!-- Konten Murni HTML dari TinyMCE -->
                <div class="artikel-konten">
                    <?= $art['konten'] ?>
                </div>

                <!-- Kotak SILO Internal Link Penguat Ranking Halaman Pilar -->
                <div class="mt-10 p-6 rounded-2xl bg-emerald-50 border border-emerald-100">
                    <h2 class="text-lg font-extrabold text-emerald-950 mb-2">Pelajari Program Unggulan Villa Quran Baron Malang</h2>
                    <p class="text-sm text-gray-700 leading-relaxed mb-4">
                        Ingin mengetahui lebih jauh tentang <a href="index.html" class="text-emerald-700 font-bold underline">Sekolah Tahfidz Malang</a> dengan sistem asrama nyaman ala villa dan ijazah kesetaraan SMP–SMA resmi negara?
                    </p>
                    <div class="flex flex-wrap gap-2.5 text-xs font-bold">
                        <a href="program.html" class="px-4 py-2 rounded-xl bg-white text-emerald-800 border border-emerald-200 hover:bg-emerald-700 hover:text-white transition">Kurikulum Solopreneur &amp; Digital Marketing</a>
                        <a href="biaya.html" class="px-4 py-2 rounded-xl bg-white text-emerald-800 border border-emerald-200 hover:bg-emerald-700 hover:text-white transition">Biaya Sekolah Tahfidz Malang</a>
                        <a href="brosur.php" class="px-4 py-2 rounded-xl bg-emerald-700 text-white hover:bg-emerald-800 transition">Buka Brosur Digital</a>
                    </div>
                </div>
            </div>
        </article>

        <!-- TOMBOL SHARE MELAYANG (FLOATING) -->
        <div class="fixed z-50 bottom-6 left-1/2 transform -translate-x-1/2 xl:top-1/2 xl:bottom-auto xl:left-8 xl:-translate-x-0 xl:-translate-y-1/2 bg-white/90 backdrop-blur shadow-2xl border border-gray-200 rounded-full px-4 py-3 xl:px-3 xl:py-4 flex flex-row xl:flex-col gap-3 items-center transition-all">
            <span class="text-[10px] font-bold text-gray-400 xl:mb-2 hidden xl:block tracking-widest" style="writing-mode: vertical-rl; transform: rotate(180deg);">BAGIKAN</span>
            <span class="text-[10px] font-bold text-gray-400 mr-1 xl:hidden">SHARE</span>
            <a id="share-wa" href="#" target="_blank" class="w-10 h-10 rounded-full bg-green-500 text-white flex items-center justify-center hover:bg-green-600 transition shadow-md hover:scale-110" title="Bagikan ke WhatsApp"><i class="fab fa-whatsapp text-lg"></i></a>
            <a id="share-fb" href="#" target="_blank" class="w-10 h-10 rounded-full bg-blue-600 text-white flex items-center justify-center hover:bg-blue-700 transition shadow-md hover:scale-110" title="Bagikan ke Facebook"><i class="fab fa-facebook-f text-lg"></i></a>
            <a id="share-tw" href="#" target="_blank" class="w-10 h-10 rounded-full bg-gray-800 text-white flex items-center justify-center hover:bg-gray-900 transition shadow-md hover:scale-110" title="Bagikan ke X/Twitter"><i class="fab fa-twitter text-lg"></i></a>
            <button id="copy-link" class="w-10 h-10 rounded-full bg-gray-200 text-gray-700 flex items-center justify-center hover:bg-gray-300 transition shadow-md hover:scale-110 focus:outline-none" title="Salin Link"><i class="fas fa-link text-lg"></i></button>
        </div>
    </main>

    <footer class="bg-gray-900 text-gray-400 py-10 mt-auto">
        <div class="max-w-4xl mx-auto px-4 text-center">
            <h2 class="text-white text-xl font-bold mb-4">Tertarik bergabung dengan Villa Quran?</h2>
            <a href="index.html#spmb" class="bg-amber-500 hover:bg-amber-600 text-teal-950 px-6 py-2 rounded-full font-bold text-sm transition shadow-md inline-block mb-6">Informasi Pendaftaran</a>
                <p class="text-xs">&copy; <span id="footer-tahun">2026</span> <span id="footer-copy-nama">Villa Quran Baron Malang</span>.</p>
        </div>
    </footer>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            // 1. Simpan/Ambil Kode Agen
            const urlParams = new URLSearchParams(window.location.search);
            const refCode = urlParams.get('ref');
            if (refCode) {
                localStorage.setItem('agen_ref', refCode);
            }
            const savedRef = localStorage.getItem('agen_ref');

            // 1.5 Auto Sinkronisasi Nama Sekolah & Tahun Copyright
            fetch('api-pengaturan.php?_=' + new Date().getTime()).then(res => res.json()).then(data => {
                if (document.getElementById('footer-tahun')) document.getElementById('footer-tahun').textContent = new Date().getFullYear();
                if (data.nama_sekolah && document.getElementById('footer-copy-nama')) document.getElementById('footer-copy-nama').textContent = data.nama_sekolah;
            if (data.logo_url) {
                document.querySelectorAll('.flex-shrink-0 a').forEach(a => {
                    a.innerHTML = `<img src="${data.logo_url}" alt="Logo Villa Quran Baron Malang" class="h-9 w-auto inline-block mr-2.5"><span class="inline-block font-marlin font-bold text-xl sm:text-2xl text-emerald-900 tracking-tight uppercase">${data.nama_sekolah || 'Villa Quran Baron Malang'}</span>`;
                });
            }
            }).catch(e => console.log('Setting error'));

            // 2. Siapkan URL Artikel + Parameter Agen (jika ada)
            let currentUrl = window.location.origin + window.location.pathname + '?id=<?= $art['id'] ?>';
            if (savedRef && savedRef !== 'organik') {
                currentUrl += '&ref=' + savedRef;
                
                // Otomatis update Address Bar agar selalu tampil nomor referalnya
                const newBrowserUrl = window.location.pathname + '?id=<?= $art['id'] ?>&ref=' + savedRef;
                window.history.replaceState(null, '', newBrowserUrl);
                
                // TAMBAHAN: Otomatis tambahkan parameter referal ke semua link yang mengarah ke web kita
                document.querySelectorAll('.artikel-konten a, header a, footer a').forEach(link => {
                    let href = link.getAttribute('href');
                    // Abaikan link telepon, email, atau anchor ke id tertentu
                    if (href && !href.startsWith('#') && !href.startsWith('mailto:') && !href.startsWith('tel:')) {
                        try {
                            let urlObj = new URL(link.href); // Gunakan link.href yang sudah dibaca absolut oleh browser
                            // Jika link tersebut mengarah ke domain web kita sendiri dan belum ada parameter ref
                            if (urlObj.hostname === window.location.hostname && !urlObj.searchParams.has('ref')) {
                                urlObj.searchParams.set('ref', savedRef);
                                link.href = urlObj.toString();
                            }
                        } catch(e) {}
                    }
                });
            }
            
            const articleTitle = <?= json_encode($art['judul']) ?>;
            const articleDesc = <?= json_encode($seo_desc) ?>;
            
            // 3. Pasang URL ke Tombol Share
            const waText = encodeURIComponent("*" + articleTitle + "*\n\n" + articleDesc + "\n\n" + currentUrl);
            document.getElementById('share-wa').href = 'https://wa.me/?text=' + waText;
            document.getElementById('share-fb').href = 'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(currentUrl);
            document.getElementById('share-tw').href = 'https://twitter.com/intent/tweet?text=' + encodeURIComponent(articleTitle) + '&url=' + encodeURIComponent(currentUrl);
            
            // 4. Tombol Copy Link
            document.getElementById('copy-link').addEventListener('click', function() {
                navigator.clipboard.writeText(currentUrl).then(() => {
                    const notif = savedRef && savedRef !== 'organik' ? '\n\n(Link sudah otomatis menyertakan nomor referal Anda: ' + savedRef + ')' : '';
                    alert('Link berhasil disalin!' + notif);
                }).catch(err => {
                    console.error('Gagal menyalin link: ', err);
                });
            });

            // --- FITUR TEXT-TO-SPEECH (TTS) ---
            const ttsPlayBtn = document.getElementById('tts-play');
            const ttsPauseBtn = document.getElementById('tts-pause');
            const ttsStopBtn = document.getElementById('tts-stop');
            const ttsControls = document.getElementById('tts-controls');
            const articleContentEl = document.querySelector('.artikel-konten');

            // Cek dukungan browser
            if ('speechSynthesis' in window && articleContentEl && ttsControls) {
                ttsControls.style.display = 'flex';
    
                let chunks = [];
                let currentChunkIndex = 0;
                let isStopped = true;
    
                // Fungsi untuk memulai atau melanjutkan pembacaan
                function playText() {
                    // Jika sedang dijeda, lanjutkan saja
                    if (speechSynthesis.paused) {
                        speechSynthesis.resume();
                        updateButtons('playing');
                        return;
                    }
                    
                    // Jika sudah berbicara, jangan lakukan apa-apa
                    if (speechSynthesis.speaking) {
                        return;
                    }
    
                    // Jika ini adalah pemutaran baru, siapkan potongan teks (paragraf, judul, list)
                    if (isStopped) {
                        const elements = articleContentEl.querySelectorAll('h2, h3, h4, p, li');
                        chunks = Array.from(elements).map(el => el.textContent.trim()).filter(text => text.length > 0);
                        currentChunkIndex = 0;
                    }
                    
                    isStopped = false;
                    speakChunk();
                }
    
                function speakChunk() {
                    if (isStopped || currentChunkIndex >= chunks.length) {
                        stopText(); // Selesai atau dihentikan manual
                        return;
                    }
    
                    const text = chunks[currentChunkIndex];
                    const utterance = new SpeechSynthesisUtterance(text);
                    utterance.lang = 'id-ID';
                    utterance.rate = 0.95;
                    utterance.pitch = 1.1;
    
                    // Pilih suara wanita (jika tersedia)
                    const voices = speechSynthesis.getVoices();
                    if (voices.length > 0) {
                        const idVoice = voices.find(v => v.lang === 'id-ID' && (v.name.includes('Gadis') || v.name.includes('Google')));
                        if (idVoice) utterance.voice = idVoice;
                    }
    
                    // Saat satu potongan selesai, otomatis lanjut ke potongan berikutnya
                    utterance.onend = () => {
                        if (!isStopped) {
                            currentChunkIndex++;
                            speakChunk(); // Panggil diri sendiri untuk paragraf selanjutnya
                        }
                    };
    
                    utterance.onerror = (e) => {
                        console.error("TTS Error:", e);
                        stopText();
                    };
    
                    speechSynthesis.speak(utterance);
                    updateButtons('playing');
                }
    
                // Fungsi untuk menjeda
                function pauseText() {
                    if (speechSynthesis.speaking) {
                        speechSynthesis.pause();
                        updateButtons('paused');
                    }
                }
    
                // Fungsi untuk menghentikan
                function stopText() {
                    isStopped = true;
                    currentChunkIndex = 0;
                    speechSynthesis.cancel();
                    updateButtons('stopped');
                }
                
                // Fungsi untuk update tampilan tombol
                function updateButtons(state) {
                    if (state === 'playing') {
                        ttsPlayBtn.classList.add('hidden');
                        ttsPauseBtn.classList.remove('hidden');
                        ttsStopBtn.classList.remove('hidden');
                    } else if (state === 'paused') {
                        ttsPlayBtn.classList.remove('hidden');
                        ttsPauseBtn.classList.add('hidden');
                        ttsStopBtn.classList.remove('hidden');
                    } else { // stopped or initial
                        ttsPlayBtn.classList.remove('hidden');
                        ttsPauseBtn.classList.add('hidden');
                        ttsStopBtn.classList.add('hidden');
                    }
                }
    
                // Pasang event listener ke tombol
                ttsPlayBtn.addEventListener('click', playText);
                ttsPauseBtn.addEventListener('click', pauseText);
                ttsStopBtn.addEventListener('click', stopText);
    
                // Pastikan audio berhenti jika pengguna pindah halaman
                window.addEventListener('beforeunload', stopText);
    
                // Panggil getVoices sekali di awal untuk memuatnya di beberapa browser
                speechSynthesis.getVoices();
                if (speechSynthesis.onvoiceschanged !== undefined) {
                    speechSynthesis.onvoiceschanged = () => speechSynthesis.getVoices();
                }
            }
        });
    </script>
    <!-- Mata AI Tracker -->
    <script src="tracker.js"></script>
</body>
</html>