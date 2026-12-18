<?php
/**
 * Helper kepatuhan persetujuan Peraturan Pegawai (berlaku wajib mulai 1 Januari 2027 untuk Musyrif/Musyrifah).
 */

function get_peraturan_compliance_status($conn, int $ustadz_id, array $user_roles): array
{
    $enforced = (date('Y-m-d') >= '2027-01-01');
    $normalized_roles = array_values(array_filter(array_map(function ($r) {
        return str_replace([" ", "'"], ["_", ""], strtolower(trim((string)$r)));
    }, $user_roles)));

    $is_super = ($ustadz_id === 9999) || in_array('super_admin', $normalized_roles, true);
    $is_musyrif_group = !$is_super && (in_array('musyrif', $normalized_roles, true) || in_array('musyrifah', $normalized_roles, true));

    $result = [
        'is_musyrif' => $is_musyrif_group,
        'enforced' => $enforced,
        'total_rules' => 0,
        'approved_count' => 0,
        'pending_count' => 0,
        'locked' => false,
    ];

    if (!$conn || $ustadz_id <= 0 || $ustadz_id === 9999) {
        return $result;
    }

    $role_keywords = [
        'kepala_sekolah' => ['kepala sekolah'],
        'sekretaris_sekolah' => ['sekretaris sekolah'],
        'bendahara_sekolah' => ['bendahara sekolah'],
        'admin_sekolah' => ['admin sekolah', 'staf administrasi', 'tata usaha', 'administrasi', 'keuangan sekolah'],
        'kepala_mahad' => ["kepala ma'had", 'kepala mahad'],
        'kepala_asrama' => ['kepala asrama', 'mudir', 'ka asrama'],
        'musyrif' => ['musyrif', 'musyrifah'],
        'musyrifah' => ['musyrifah', 'musyrif'],
        'ustadz' => ['ustadz', 'guru pengampu', 'pengajar', 'guru'],
        'tutor' => ['tutor', 'tentor', 'pendamping'],
        'trainer' => ['trainer', 'pelatih', 'instruktur'],
    ];

    $res_rules = @$conn->query("SELECT id, jabatan, COALESCE(versi, 1) AS versi FROM peraturan_pegawai");
    if (!$res_rules) {
        return $result;
    }

    $matched = [];
    while ($row = $res_rules->fetch_assoc()) {
        $jabatan_lower = strtolower($row['jabatan'] ?? '');
        $match = false;
        if (
            $is_super ||
            str_contains($jabatan_lower, 'semua pegawai') ||
            str_contains($jabatan_lower, 'seluruh pegawai') ||
            str_contains($jabatan_lower, 'anti-fake gps')
        ) {
            $match = true;
        } else {
            foreach ($normalized_roles as $role) {
                $keywords = $role_keywords[$role] ?? [$role];
                foreach ($keywords as $kw) {
                    if ($kw !== '' && str_contains($jabatan_lower, strtolower($kw))) {
                        $match = true;
                        break 2;
                    }
                }
            }
        }
        if ($match) {
            $matched[] = $row;
        }
    }

    $result['total_rules'] = count($matched);
    if (empty($matched)) {
        return $result;
    }

    $acks = [];
    $res_ack = @$conn->query("SELECT peraturan_id, versi FROM peraturan_pegawai_persetujuan WHERE ustadz_id = $ustadz_id");
    if ($res_ack) {
        while ($ra = $res_ack->fetch_assoc()) {
            $acks[(int)$ra['peraturan_id'] . '_' . (int)$ra['versi']] = true;
        }
    }

    foreach ($matched as $m) {
        $key = (int)$m['id'] . '_' . (int)$m['versi'];
        if (isset($acks[$key])) {
            $result['approved_count']++;
        } else {
            $result['pending_count']++;
        }
    }

    $result['locked'] = ($is_musyrif_group && $enforced && $result['pending_count'] > 0);
    return $result;
}
