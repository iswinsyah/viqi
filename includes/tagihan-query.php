<?php
/** Data tunggakan SPP bulan berjalan dan komitmen janji bayar. Butuh $conn, $bulan_sekarang, $tahun_sekarang. */

// 5. Query Overdue SPP (Santri Aktif belum bayar bulan ini)
$sql_overdue = "
    SELECT s.id, s.nama_lengkap, s.kelas_sekarang, 
           COALESCE(s.no_whatsapp_ayah, s.no_whatsapp_ibu, s.no_whatsapp_wali, MAX(o.no_whatsapp)) as no_wa,
           COALESCE(s.nama_ayah, s.nama_ibu, s.nama_wali, GROUP_CONCAT(DISTINCT o.nama_orangtua)) as nama_ortu
    FROM buku_induk_santri s
    LEFT JOIN santri_orangtua_link sol ON s.id = sol.santri_id
    LEFT JOIN akun_orangtua o ON sol.orangtua_id = o.id
    LEFT JOIN pembayaran_spp p ON s.id = p.santri_id 
        AND p.bulan = '$bulan_sekarang' 
        AND p.tahun = '$tahun_sekarang' 
        AND p.status = 'Berhasil'
    WHERE s.status_santri = 'Aktif' 
      AND p.id IS NULL
    GROUP BY s.id
    ORDER BY s.nama_lengkap ASC";
$res_overdue = $conn->query($sql_overdue);
$overdue_santri = ($res_overdue) ? $res_overdue->fetch_all(MYSQLI_ASSOC) : [];

// 7. Query Janji Pembayaran Wali Santri (Komitmen Pembayaran)
$sql_promises = "
    SELECT kjb.*, s.nama_lengkap, s.kelas_sekarang,
           COALESCE(s.no_whatsapp_ayah, s.no_whatsapp_ibu, s.no_whatsapp_wali, MAX(o.no_whatsapp)) as no_wa
    FROM keuangan_janji_bayar kjb
    JOIN buku_induk_santri s ON kjb.santri_id = s.id
    LEFT JOIN santri_orangtua_link sol ON s.id = sol.santri_id
    LEFT JOIN akun_orangtua o ON sol.orangtua_id = o.id
    GROUP BY kjb.id
    ORDER BY kjb.tanggal_janji ASC, kjb.id DESC";
$res_promises = $conn->query($sql_promises);
$payment_promises = ($res_promises) ? $res_promises->fetch_all(MYSQLI_ASSOC) : [];
