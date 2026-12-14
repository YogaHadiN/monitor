<?php

namespace App\Support;

/**
 * dr. Yoga 2026-11-26: deteksi pesan WhatsApp yang JELAS berniat mendaftar / ambil antrian.
 * Hanya pesan seperti ini yg dibalas otomatis "daftar lewat Telegram"; pesan lain masuk chat admin.
 */
class NiatDaftar
{
    public static function cek(string $pesan): bool
    {
        $p = mb_strtolower(trim($pesan));
        if ($p === '') return false;
        // sunat/khitan ditangani SunatBot / admin, bukan redirect pendaftaran klinik
        if (preg_match('/sunat|khitan|sirkumsisi/u', $p)) return false;
        return (bool) preg_match(
            '/\\b(daftar|mendaftar|didaftarkan|daftarkan|pendaftaran|registrasi|antri|antre|antrian|antrean|ngantri|booking|reservasi)\\b|ambil\\s+(no|nomor|nomer)|(no|nomor|nomer)\\s+antri/u',
            $p
        );
    }
}
