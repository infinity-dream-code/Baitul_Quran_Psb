<?php
/**
 * Patch WS hapus peserta double.
 * File production yang harus diganti: WS_PSB_BAITUL_QURAN/index.php
 * Sumber lengkap yang sudah benar: ws/index.php di project PMB.
 *
 * Yang wajib ada di index.php WS:
 * 1. fungsi deletePeserta()
 * 2. case 'DeletePeserta' di switch ($metode)
 *
 * Cek cepat setelah upload:
 * POST {"method":"DeletePeserta"} tanpa token
 * harus menjawab "Token tidak ditemukan"
 * kalau menjawab "Metode 'DeletePeserta' tidak valid", file WS belum terpasang.
 */
