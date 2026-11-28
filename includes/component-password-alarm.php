<?php
/**
 * includes/component-password-alarm.php
 * Komponen Alarm Berbahaya Berkedip Warna Merah untuk Akun yang Belum Mengganti Password Default.
 * Tampil pada Santri, Walisantri, dan Pegawai yang masih memakai password standar (123456 / default).
 * Otomatis hilang permanen ketika user telah berhasil mengganti password.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($conn) || !($conn instanceof mysqli)) {
    require_once __DIR__ . '/../koneksi.php';
}

// 1. Cek Apakah User Sedang Menggunakan Password Default
function cek_apakah_user_pakai_password_default($conn) {
    if (!$conn) return false;

    // Lewatkan Akun Super Admin Master
    $app_uid = (int)($_SESSION['app_user_id'] ?? 0);
    $ust_id = (int)($_SESSION['ustadz_id'] ?? 0);
    $app_uname = strtolower(trim($_SESSION['app_username'] ?? ''));

    if ($ust_id === 9999 || in_array($app_uname, ['winsyah', 'viqi'])) {
        return false;
    }

    // A. Cek dari tabel app_users jika ada session app_user_id
    if ($app_uid > 0) {
        $q_app = $conn->query("SELECT password, is_default_password, username FROM app_users WHERE id = $app_uid LIMIT 1");
        if ($q_app && $r_app = $q_app->fetch_assoc()) {
            $pass = $r_app['password'] ?? '';
            $u_name = $r_app['username'] ?? '';
            $is_def = isset($r_app['is_default_password']) ? (int)$r_app['is_default_password'] : null;

            if ($is_def === 1) return true;
            if ($is_def === 0) return false;
            if ($pass === '123456' || password_verify('123456', $pass) || empty($pass) || $pass === $u_name) {
                return true;
            }
            return false;
        }
    }

    // B. Cek dari tabel akun_ustadz (Pegawai / Asatidz)
    if ($ust_id > 0) {
        $q_u = $conn->query("SELECT password, is_default_password, username FROM akun_ustadz WHERE id = $ust_id LIMIT 1");
        if ($q_u && $r_u = $q_u->fetch_assoc()) {
            $pass = $r_u['password'] ?? '';
            $u_name = $r_u['username'] ?? '';
            $is_def = isset($r_u['is_default_password']) ? (int)$r_u['is_default_password'] : null;

            if ($is_def === 1) return true;
            if ($is_def === 0) return false;
            if ($pass === '123456' || password_verify('123456', $pass) || empty($pass) || $pass === $u_name) {
                return true;
            }
            return false;
        }
    }

    // C. Cek dari tabel buku_induk_santri (Santri)
    $santri_id = (int)($_SESSION['santri_id'] ?? 0);
    if ($santri_id > 0) {
        $q_s = $conn->query("SELECT password, is_default_password, username, nisn FROM buku_induk_santri WHERE id = $santri_id LIMIT 1");
        if ($q_s && $r_s = $q_s->fetch_assoc()) {
            $pass = $r_s['password'] ?? '';
            $u_name = $r_s['username'] ?? ($r_s['nisn'] ?? '');
            $is_def = isset($r_s['is_default_password']) ? (int)$r_s['is_default_password'] : null;

            if ($is_def === 1) return true;
            if ($is_def === 0) return false;
            if ($pass === '123456' || password_verify('123456', $pass) || empty($pass) || $pass === $u_name) {
                return true;
            }
            return false;
        }
    }

    // D. Cek dari tabel akun_orangtua (Wali Santri)
    $ortu_id = (int)($_SESSION['orangtua_id'] ?? 0);
    if ($ortu_id > 0) {
        $q_o = $conn->query("SELECT password, is_default_password, username FROM akun_orangtua WHERE id = $ortu_id LIMIT 1");
        if ($q_o && $r_o = $q_o->fetch_assoc()) {
            $pass = $r_o['password'] ?? '';
            $u_name = $r_o['username'] ?? '';
            $is_def = isset($r_o['is_default_password']) ? (int)$r_o['is_default_password'] : null;

            if ($is_def === 1) return true;
            if ($is_def === 0) return false;
            if ($pass === '123456' || password_verify('123456', $pass) || empty($pass) || $pass === $u_name) {
                return true;
            }
            return false;
        }
    }

    return false;
}

$is_need_change_password = cek_apakah_user_pakai_password_default($conn);

if ($is_need_change_password):
?>
<!-- STYLE KHUSUS ALARM BAHAYA BERKEDIP MERAH -->
<style>
@keyframes alarmPulseGlow {
    0%, 100% {
        box-shadow: 0 0 15px rgba(239, 68, 68, 0.7), 0 0 30px rgba(220, 38, 38, 0.4);
        border-color: #f87171;
    }
    50% {
        box-shadow: 0 0 25px rgba(220, 38, 38, 0.95), 0 0 45px rgba(185, 28, 28, 0.6);
        border-color: #fef08a;
    }
}
.alarm-danger-blink {
    animation: alarmPulseGlow 1.4s infinite ease-in-out;
}
</style>

<!-- BANNER ALARM BAHAYA BERKEDIP (AKUN MASIH PAKAI PASSWORD DEFAULT) -->
<div id="alarm-ganti-password-bar" class="w-full bg-gradient-to-r from-red-700 via-rose-600 to-red-800 text-white px-4 py-3.5 shadow-2xl relative z-40 border-b-2 alarm-danger-blink transition-all duration-500">
    <div class="max-w-7xl mx-auto flex flex-col md:flex-row items-center justify-between gap-3 text-center md:text-left">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-2xl bg-white/20 backdrop-blur-xs border border-white/30 flex items-center justify-center flex-shrink-0 shadow-inner">
                <i class="fas fa-triangle-exclamation text-yellow-300 text-xl animate-bounce"></i>
            </div>
            <div>
                <div class="flex items-center justify-center md:justify-start gap-2">
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-black uppercase tracking-wider bg-yellow-400 text-red-950 flex items-center gap-1">
                        <i class="fas fa-siren-on animate-pulse"></i> Bahaya: Akun Belum Aman
                    </span>
                    <span class="text-xs font-black text-yellow-200">Password Bawaan (123456) Terdeteksi!</span>
                </div>
                <p class="text-xs text-white/95 font-medium mt-0.5 leading-snug">
                    Akun Anda sangat rentan dimasuki orang lain. Segera ganti ke password rahasia baru Anda demi melindungi kerahasiaan data pribadi & privasi.
                </p>
            </div>
        </div>

        <div class="flex items-center gap-2 flex-shrink-0">
            <button type="button" onclick="bukaModalGantiPasswordCepat()" class="px-5 py-2.5 bg-yellow-400 hover:bg-yellow-300 text-red-950 font-black text-xs rounded-xl shadow-lg hover:shadow-xl transition-all duration-200 active:scale-95 flex items-center gap-2 cursor-pointer border border-yellow-200">
                <i class="fas fa-key text-sm"></i>
                <span>Ganti Password Sekarang</span>
            </button>
        </div>
    </div>
</div>

<!-- MODAL POPUP GANTI PASSWORD CEPAT -->
<div id="modal-ganti-password-cepat" class="fixed inset-0 z-50 overflow-y-auto hidden" aria-labelledby="modal-pwd-title" role="dialog" aria-modal="true">
    <div class="flex items-center justify-center min-h-screen pt-4 px-4 pb-20 text-center sm:block sm:p-0">
        <div class="fixed inset-0 bg-slate-950/80 backdrop-blur-xs transition-opacity" onclick="tutupModalGantiPasswordCepat()"></div>
        <span class="hidden sm:inline-block sm:align-middle sm:h-screen">&#8203;</span>

        <div class="inline-block align-bottom bg-white rounded-3xl text-left overflow-hidden shadow-2xl transform transition-all sm:my-8 sm:align-middle sm:max-w-md sm:w-full border border-slate-200 relative">
            <!-- Header Modal -->
            <div class="bg-gradient-to-r from-red-700 via-rose-600 to-red-800 px-6 py-5 text-white flex items-center justify-between border-b border-red-500/50">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 rounded-2xl bg-white/20 border border-white/30 flex items-center justify-center text-yellow-300 text-xl shadow-inner">
                        <i class="fas fa-shield-keyhole"></i>
                    </div>
                    <div>
                        <h3 class="text-base font-black text-white" id="modal-pwd-title">
                            Ganti Password Akun Anda
                        </h3>
                        <p class="text-[11px] text-red-100 font-medium">
                            Matikan Alarm Bahaya & Amankan Privasi Akun
                        </p>
                    </div>
                </div>
                <button type="button" onclick="tutupModalGantiPasswordCepat()" class="text-white/80 hover:text-white p-1 rounded-lg hover:bg-white/10 transition">
                    <i class="fas fa-times text-lg"></i>
                </button>
            </div>

            <!-- Body Formulir -->
            <form id="form-ganti-password-cepat" onsubmit="submitGantiPasswordCepat(event)" class="p-6 space-y-4">
                <div id="pwd-error-alert" class="hidden bg-rose-50 border border-rose-200 text-rose-800 px-3.5 py-2.5 rounded-xl text-xs flex items-center gap-2">
                    <i class="fas fa-circle-exclamation text-rose-600 flex-shrink-0 text-sm"></i>
                    <span id="pwd-error-text">Terjadi kesalahan.</span>
                </div>

                <div class="bg-amber-50 border border-amber-200/80 rounded-2xl p-3 text-xs text-amber-900 flex items-start gap-2.5">
                    <i class="fas fa-info-circle text-amber-600 text-sm mt-0.5 flex-shrink-0"></i>
                    <p class="leading-relaxed">
                        Gunakan minimal <strong>6 karakter</strong> kombinasi huruf dan angka. Jangan gunakan <code>123456</code> atau nama username Anda lagi.
                    </p>
                </div>

                <!-- Input Password Baru -->
                <div>
                    <label class="block text-xs font-black text-slate-700 mb-1">
                        Password Baru <span class="text-rose-500">*</span>
                    </label>
                    <div class="relative">
                        <input type="password" id="input-pwd-baru" required minlength="6" placeholder="Masukkan password baru..."
                               class="w-full pl-3.5 pr-10 py-2.5 text-xs border border-slate-300 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-rose-500 focus:border-rose-500 transition font-medium">
                        <button type="button" onclick="toggleLihatPassword('input-pwd-baru', 'icon-eye-1')" class="absolute right-3 top-2.5 text-slate-400 hover:text-slate-600">
                            <i class="fas fa-eye" id="icon-eye-1"></i>
                        </button>
                    </div>
                </div>

                <!-- Input Konfirmasi Password Baru -->
                <div>
                    <label class="block text-xs font-black text-slate-700 mb-1">
                        Ulangi Password Baru <span class="text-rose-500">*</span>
                    </label>
                    <div class="relative">
                        <input type="password" id="input-pwd-konfirmasi" required minlength="6" placeholder="Ketik ulang password baru..."
                               class="w-full pl-3.5 pr-10 py-2.5 text-xs border border-slate-300 rounded-xl bg-slate-50 focus:bg-white focus:ring-2 focus:ring-rose-500 focus:border-rose-500 transition font-medium">
                        <button type="button" onclick="toggleLihatPassword('input-pwd-konfirmasi', 'icon-eye-2')" class="absolute right-3 top-2.5 text-slate-400 hover:text-slate-600">
                            <i class="fas fa-eye" id="icon-eye-2"></i>
                        </button>
                    </div>
                </div>

                <!-- Footer Modal -->
                <div class="pt-3 border-t border-slate-150 flex items-center justify-end gap-2.5">
                    <button type="button" onclick="tutupModalGantiPasswordCepat()" class="px-4 py-2.5 rounded-xl border border-slate-300 text-slate-600 font-bold text-xs hover:bg-slate-100 transition">
                        Nanti Saja
                    </button>
                    <button type="submit" id="btn-submit-pwd" class="px-5 py-2.5 rounded-xl bg-gradient-to-r from-red-600 to-rose-600 hover:from-red-700 hover:to-rose-700 text-white font-black text-xs shadow-md transition active:scale-95 flex items-center gap-2 cursor-pointer">
                        <i class="fas fa-lock-check" id="btn-pwd-icon"></i>
                        <span id="btn-pwd-text">Simpan & Matikan Alarm</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- SCRIPT PENGENDALI ALARM & GANTI PASSWORD -->
<script>
function bukaModalGantiPasswordCepat() {
    const modal = document.getElementById('modal-ganti-password-cepat');
    if (modal) {
        modal.classList.remove('hidden');
        const inp = document.getElementById('input-pwd-baru');
        if (inp) inp.focus();
    }
}

function tutupModalGantiPasswordCepat() {
    const modal = document.getElementById('modal-ganti-password-cepat');
    if (modal) modal.classList.add('hidden');
}

function toggleLihatPassword(fieldId, iconId) {
    const fld = document.getElementById(fieldId);
    const ico = document.getElementById(iconId);
    if (!fld || !ico) return;
    if (fld.type === 'password') {
        fld.type = 'text';
        ico.className = 'fas fa-eye-slash';
    } else {
        fld.type = 'password';
        ico.className = 'fas fa-eye';
    }
}

function submitGantiPasswordCepat(e) {
    e.preventDefault();
    const p1 = document.getElementById('input-pwd-baru').value.trim();
    const p2 = document.getElementById('input-pwd-konfirmasi').value.trim();
    const alertBox = document.getElementById('pwd-error-alert');
    const alertText = document.getElementById('pwd-error-text');
    const btn = document.getElementById('btn-submit-pwd');
    const btnText = document.getElementById('btn-pwd-text');
    const btnIcon = document.getElementById('btn-pwd-icon');

    if (alertBox) alertBox.classList.add('hidden');

    if (p1.length < 6) {
        if (alertBox && alertText) {
            alertText.innerText = 'Password minimal harus 6 karakter!';
            alertBox.classList.remove('hidden');
        }
        return;
    }

    if (p1 !== p2) {
        if (alertBox && alertText) {
            alertText.innerText = 'Password baru dan konfirmasi password tidak cocok!';
            alertBox.classList.remove('hidden');
        }
        return;
    }

    if (p1 === '123456') {
        if (alertBox && alertText) {
            alertText.innerText = 'Dilarang menggunakan 123456 lagi! Buatlah password baru yang unik.';
            alertBox.classList.remove('hidden');
        }
        return;
    }

    // Tampilkan Spinner Loading
    btn.disabled = true;
    const origText = btnText ? btnText.innerText : 'Simpan';
    if (btnText) btnText.innerText = 'Menyimpan...';
    if (btnIcon) btnIcon.className = 'fas fa-spinner fa-spin';

    const fd = new FormData();
    fd.append('password_baru', p1);
    fd.append('password_konfirmasi', p2);

    fetch('api-ganti-password.php', {
        method: 'POST',
        body: fd
    })
    .then(r => r.json())
    .then(data => {
        if (data.status === 'success') {
            tutupModalGantiPasswordCepat();

            // 1. HILANGKAN ALARM BERKEDIP DENGAN ANIMASI FADE OUT
            const alarmBar = document.getElementById('alarm-ganti-password-bar');
            if (alarmBar) {
                alarmBar.style.transition = 'all 0.6s ease';
                alarmBar.style.opacity = '0';
                alarmBar.style.transform = 'translateY(-20px)';
                setTimeout(() => alarmBar.remove(), 600);
            }

            // 2. Tampilkan Notifikasi Sukses Hijau Elegan
            alert('🎉 ' + data.message);
        } else {
            if (alertBox && alertText) {
                alertText.innerText = data.message || 'Gagal menyimpan password.';
                alertBox.classList.remove('hidden');
            }
            btn.disabled = false;
            if (btnText) btnText.innerText = origText;
            if (btnIcon) btnIcon.className = 'fas fa-lock-check';
        }
    })
    .catch(err => {
        if (alertBox && alertText) {
            alertText.innerText = 'Terjadi kesalahan koneksi server.';
            alertBox.classList.remove('hidden');
        }
        btn.disabled = false;
        if (btnText) btnText.innerText = origText;
        if (btnIcon) btnIcon.className = 'fas fa-lock-check';
    });
}
</script>
<?php endif; ?>
