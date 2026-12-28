<?php

namespace App\Http\Controllers;

use App\Models\DataBantuan;
use App\Models\DataPeserta;
use App\Models\Pembayaran;
use App\Models\Tagihan;
use App\Models\Ujian;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class PesertaHapusController extends Controller
{
    public function destroy(Request $request, $id)
    {
        $peserta = DataPeserta::findOrFail($id);

        if ((int) $peserta->status_paid === 1 || (int) $peserta->status_pembayaran_registrasi === 1) {
            return back()->with('error', 'Peserta ' . $peserta->nama_peserta . ' sudah lunas. Data yang sudah dibayar tidak bisa dihapus.');
        }

        $ws = $this->hapusDiSistemTagihan($peserta->no_pendaftaran);
        if (!$ws['ok']) {
            return back()->with('error', $ws['message']);
        }

        try {
            DB::transaction(function () use ($peserta) {
                $this->hapusBerkas($peserta);

                Tagihan::where('id_peserta', $peserta->id)->delete();
                Ujian::where('id_peserta', $peserta->id)->delete();
                DataBantuan::where('id_peserta', $peserta->id)->delete();

                if (Schema::hasTable('pembayaran')) {
                    $bayarIds = Pembayaran::where('peserta_id', $peserta->id)->pluck('id');
                    if ($bayarIds->isNotEmpty() && Schema::hasTable('rincian_pembayaran')) {
                        DB::table('rincian_pembayaran')->whereIn('id_pembayaran', $bayarIds)->delete();
                    }
                    Pembayaran::where('peserta_id', $peserta->id)->delete();
                }

                $idUser = $peserta->id_user;
                $peserta->delete();

                if ($idUser) {
                    User::where('id', $idUser)->where('role', 'peserta')->delete();
                }
            });
        } catch (\Throwable $e) {
            Log::error('Hapus peserta gagal', [
                'id' => $peserta->id,
                'no_pendaftaran' => $peserta->no_pendaftaran,
                'error' => $e->getMessage(),
            ]);

            return back()->with('error', 'Gagal menghapus data peserta. Silakan coba lagi.');
        }

        Log::info('Peserta dihapus admin', [
            'id' => $id,
            'nama' => $peserta->nama_peserta,
            'no_pendaftaran' => $peserta->no_pendaftaran,
        ]);

        return back()->with('success', 'Data ' . $peserta->nama_peserta . ' (' . $peserta->no_pendaftaran . ') berhasil dihapus.');
    }

    private function hapusDiSistemTagihan(?string $noPendaftaran): array
    {
        $no = trim((string) $noPendaftaran);
        if ($no === '') {
            return ['ok' => true, 'message' => 'Nomor pendaftaran kosong'];
        }

        $wsUrl = config('services.psb.ws_url');
        if (!$wsUrl) {
            return ['ok' => false, 'message' => 'Alamat web service tagihan belum diatur. Data belum dihapus.'];
        }

        try {
            $token = JWT::encode(
                ['nomor_pendaftaran' => $no],
                config('services.psb.jwt_key', '53c2f9aace5478a11815c65fcdb1a3dc29b60c3e102489384e3c1701f4355fa4'),
                'HS256'
            );

            $response = Http::timeout(15)->connectTimeout(5)->withHeaders([
                'Content-Type' => 'application/json',
            ])->post($wsUrl, [
                'token' => $token,
                'method' => 'DeletePeserta',
            ]);

            $json = $response->json() ?? [];
            $status = (int) ($json['status'] ?? $response->status());
            $message = (string) ($json['message'] ?? 'Gagal menghapus data di sistem tagihan.');

            if ($response->successful() && $status === 200) {
                return ['ok' => true, 'message' => $message];
            }

            return ['ok' => false, 'message' => $message];
        } catch (\Throwable $e) {
            Log::error('WS DeletePeserta gagal', [
                'no_pendaftaran' => $no,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'message' => 'Sistem tagihan tidak bisa dihubungi. Data belum dihapus.'];
        }
    }

    private function hapusBerkas(DataPeserta $peserta): void
    {
        $fields = ['foto', 'dokumen_kk', 'dokumen_ktp_ortu', 'dokumen_akte_kelahiran', 'dokumen_ijazah'];
        foreach ($fields as $field) {
            $path = $peserta->{$field} ?? null;
            if ($path && Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
            }
        }
    }
}
