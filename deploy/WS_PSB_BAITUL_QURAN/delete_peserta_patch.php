<?php
/**
 * Patch untuk WS_PSB_BAITUL_QURAN/index.php
 * -------------------------------------------------
 * 1. Tambahkan fungsi deletePeserta() sebelum switch ($metode)
 * 2. Tambahkan case DeletePeserta di switch ($metode)
 *
 * Dipakai menu admin PMB untuk menghapus peserta double yang belum bayar.
 * Jika sudah ada pembayaran atau transaksi, hapus ditolak.
 */

/*
Salin fungsi deletePeserta() dari ws/index.php lokal,
lalu di switch ($metode) tambahkan:

    case 'DeletePeserta':
        if (!$token) {
            http_response_code(422);
            header('Content-Type: application/json');
            echo json_encode(["status" => 422, "message" => 'Token tidak ditemukan']);
            exit;
        }
        deletePeserta();
        break;
*/
