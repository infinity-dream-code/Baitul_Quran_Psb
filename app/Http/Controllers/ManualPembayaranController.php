<?php

namespace App\Http\Controllers;

use App\Models\DataPeserta;
use App\Models\MasterGelombang;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ManualPembayaranController extends Controller
{
    /** Biaya admin yang ditambahkan di nominal bayar (tampilan teller). */
    public const BIAYA_ADMIN = 2000;

    private function jwtKey(): string
    {
        return config('services.psb.jwt_key', '53c2f9aace5478a11815c65fcdb1a3dc29b60c3e102489384e3c1701f4355fa4');
    }

    /** Hanya TAGIHAN_PENDAFTARAN (bukan daftar ulang). */
    private function isTagihanPendaftaran(?string $nama): bool
    {
        $upper = strtoupper(trim((string) $nama));
        if ($upper === '') {
            return false;
        }
        if (str_contains($upper, 'ULANG') || str_contains($upper, 'DAFUL')) {
            return false;
        }

        return $upper === 'TAGIHAN_PENDAFTARAN' || str_contains($upper, 'PENDAFTARAN');
    }

    private function wsUrl(): ?string
    {
        return config('services.psb.ws_url');
    }

    public function index()
    {
        $tahunList = MasterGelombang::query()
            ->whereNotNull('tahun')
            ->distinct()
            ->orderByDesc('tahun')
            ->pluck('tahun');

        return view('dashboard.settings.manual-pembayaran.index', compact('tahunList'));
    }

    /** Select2 / autocomplete: cari peserta by no pendaftaran / nama */
    public function searchPeserta(Request $request)
    {
        $q = trim((string) $request->get('q', ''));
        if ($q === '') {
            return response()->json(['results' => []]);
        }

        $rows = DataPeserta::query()
            ->where(function ($w) use ($q) {
                $w->where('no_pendaftaran', 'like', "%{$q}%")
                    ->orWhere('nama_peserta', 'like', "%{$q}%");
            })
            ->orderBy('nama_peserta')
            ->limit(30)
            ->get(['id', 'no_pendaftaran', 'nama_peserta', 'fakultas', 'prodi', 'status_paid', 'status_pembayaran_registrasi']);

        return response()->json([
            'results' => $rows->map(fn ($p) => [
                'id' => $p->no_pendaftaran,
                'text' => trim($p->no_pendaftaran . ' — ' . $p->nama_peserta),
                'no_pendaftaran' => $p->no_pendaftaran,
                'nama' => $p->nama_peserta,
                'unit' => trim(($p->fakultas ?? '') . ' ' . ($p->prodi ?? '')),
                'status_paid' => (int) $p->status_paid,
                'status_regis' => (int) $p->status_pembayaran_registrasi,
            ]),
        ]);
    }

    /** Ambil tagihan belum lunas via WS (CekTagihan / GetTagihanBelumLunas) */
    public function getTagihan(Request $request)
    {
        $no = trim((string) $request->get('no_pendaftaran', ''));
        if ($no === '') {
            return response()->json(['message' => 'Pilih peserta terlebih dahulu'], 422);
        }

        $peserta = DataPeserta::where('no_pendaftaran', $no)->first();
        if (!$peserta) {
            return response()->json(['message' => 'Peserta tidak ditemukan di data PMB'], 404);
        }

        $wsUrl = $this->wsUrl();
        if (!$wsUrl) {
            return response()->json(['message' => 'PSB_WS_URL belum dikonfigurasi'], 500);
        }

        try {
            $fetched = $this->fetchUnpaidBills($no, $request->get('tahun'), true);
            $items = $fetched['items'];
            $debug = $fetched['debug'];
        } catch (\Throwable $e) {
            Log::error('manual-pembayaran.getTagihan.failed', [
                'no_pendaftaran' => $no,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'message' => 'Gagal mengambil tagihan: ' . $e->getMessage(),
                'debug' => ['exception' => $e->getMessage()],
            ], 422);
        }

        $total = collect($items)->sum('sisa');

        Log::info('manual-pembayaran.getTagihan.result', [
            'no_pendaftaran' => $no,
            'item_count' => count($items),
            'total_sisa' => $total,
            'debug' => $debug,
        ]);

        return response()->json([
            'success' => true,
            'peserta' => [
                'no_pendaftaran' => $peserta->no_pendaftaran,
                'nama' => $peserta->nama_peserta,
                'unit' => trim(($peserta->fakultas ?? '') . ' / ' . ($peserta->prodi ?? '')),
                'status_paid' => (int) $peserta->status_paid,
                'status_regis' => (int) $peserta->status_pembayaran_registrasi,
            ],
            'biaya_admin' => self::BIAYA_ADMIN,
            'total_sisa' => $total,
            'data' => $items,
            'debug' => $debug,
        ]);
    }

    /** Bayar manual (WS ManualBayar) lalu sync status lokal */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'no_pendaftaran' => ['required', 'string'],
            'tanggal' => ['required', 'date_format:d-m-Y'],
            'bank' => ['required', 'in:1140000,1140001,1140003'],
            'tagihan' => ['required', 'array', 'min:1'],
            'tagihan.*.aa' => ['required'],
            'tagihan.*.nominal' => ['required', 'integer', 'min:1'],
            'tagihan.*.nama_tagihan' => ['nullable', 'string'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => $validator->errors()->first() ?: 'Periksa form pembayaran',
                'errors' => $validator->errors(),
            ], 422);
        }

        $no = $request->input('no_pendaftaran');
        $peserta = DataPeserta::where('no_pendaftaran', $no)->first();
        if (!$peserta) {
            return response()->json(['message' => 'Peserta tidak ditemukan'], 404);
        }

        $wsUrl = $this->wsUrl();
        if (!$wsUrl) {
            return response()->json(['message' => 'PSB_WS_URL belum dikonfigurasi'], 500);
        }

        $tagihanRows = [];
        foreach ((array) $request->input('tagihan', []) as $row) {
            $nama = (string) ($row['nama_tagihan'] ?? '');
            if (!$this->isTagihanPendaftaran($nama)) {
                return response()->json([
                    'message' => 'Manual Pembayaran hanya untuk TAGIHAN_PENDAFTARAN. Tagihan lain tidak diizinkan.',
                ], 422);
            }
            // Nominal ke WS = sisa tagihan (tanpa biaya admin)
            $tagihanRows[] = [
                'aa' => $row['aa'],
                'nominal' => (int) ($row['nominal_tagihan'] ?? $row['nominal']),
                'nama_tagihan' => $nama,
                'kode_tagihan' => $row['kode_tagihan'] ?? null,
            ];
        }

        $payload = [
            'nomor_pendaftaran' => $no,
            'tanggal' => $request->input('tanggal'),
            'bank' => $request->input('bank'),
            'tagihan' => array_values($tagihanRows),
            'user' => optional(auth()->user())->username ?? optional(auth()->user())->name ?? 'admin-pmb',
        ];

        $token = JWT::encode($payload, $this->jwtKey(), 'HS256');

        Log::info('manual-pembayaran.store.start', [
            'no_pendaftaran' => $no,
            'bank' => $payload['bank'],
            'count' => count($payload['tagihan']),
        ]);

        try {
            $response = Http::timeout(30)
                ->connectTimeout(8)
                ->withHeaders(['Content-Type' => 'application/json'])
                ->post($wsUrl, [
                    'token' => $token,
                    'method' => 'ManualBayar',
                ]);
        } catch (\Throwable $e) {
            Log::error('manual-pembayaran.store.ws_unreachable', ['error' => $e->getMessage()]);
            return response()->json(['message' => 'WS tidak dapat diakses: ' . $e->getMessage()], 500);
        }

        $result = $response->json();
        if (!$response->successful() || (int) ($result['status'] ?? 0) !== 200) {
            $msg = $result['message'] ?? ('Pembayaran gagal (HTTP ' . $response->status() . ')');
            Log::warning('manual-pembayaran.store.ws_rejected', [
                'body' => $response->body(),
            ]);
            return response()->json(['message' => $msg], 422);
        }

        $this->syncLocalStatus($peserta, $payload['tagihan'], $request->input('tanggal'));

        $totalBayar = collect($payload['tagihan'])->sum('nominal');

        return response()->json([
            'success' => true,
            'message' => 'Tagihan berhasil dibayar. Total: Rp ' . number_format($totalBayar, 0, ',', '.'),
            'data' => $result['data'] ?? null,
        ]);
    }

    /**
     * @return array{items: array, debug: array}|array
     */
    private function fetchUnpaidBills(string $noPendaftaran, $tahun = null, bool $withDebug = false)
    {
        $wsUrl = $this->wsUrl();
        $payloadJwt = [
            'nomor_pendaftaran' => $noPendaftaran,
            'tahun' => $tahun && $tahun !== 'all' ? $tahun : null,
        ];
        $token = JWT::encode($payloadJwt, $this->jwtKey(), 'HS256');

        $debug = [
            'ws_url' => $wsUrl,
            'no_pendaftaran' => $noPendaftaran,
            'tahun' => $payloadJwt['tahun'],
            'attempts' => [],
            'method_used' => null,
            'raw_row_count' => 0,
            'raw_sample' => null,
            'skipped' => [],
            'kept' => 0,
        ];

        Log::info('manual-pembayaran.fetch.start', [
            'ws_url' => $wsUrl,
            'no_pendaftaran' => $noPendaftaran,
            'tahun' => $payloadJwt['tahun'],
        ]);

        // Prefer method detail (punya AA + nominal); fallback CekTagihan
        $methods = ['GetTagihanBelumLunas', 'CekTagihan'];
        $rows = null;
        $lastError = null;
        $methodUsed = null;

        foreach ($methods as $method) {
            $attempt = ['method' => $method];
            try {
                $response = Http::timeout(15)
                    ->connectTimeout(6)
                    ->withHeaders(['Content-Type' => 'application/json'])
                    ->post($wsUrl, [
                        'token' => $token,
                        'method' => $method,
                    ]);

                $body = $response->body();
                $json = $response->json();
                $attempt['http'] = $response->status();
                $attempt['body_preview'] = mb_substr((string) $body, 0, 1500);

                Log::info('manual-pembayaran.fetch.ws_response', [
                    'method' => $method,
                    'http' => $response->status(),
                    'body' => mb_substr((string) $body, 0, 3000),
                ]);

                if (!$response->successful()) {
                    $lastError = 'HTTP ' . $response->status();
                    $attempt['error'] = $lastError;
                    $debug['attempts'][] = $attempt;
                    continue;
                }

                $status = (int) ($json['status'] ?? 0);
                $msg = (string) ($json['message'] ?? '');
                $attempt['ws_status'] = $status;
                $attempt['ws_message'] = $msg;
                $attempt['data_type'] = gettype($json['data'] ?? null);
                $attempt['data_count'] = is_array($json['data'] ?? null) ? count($json['data']) : null;

                if ($status === 422 && (
                    str_contains(strtolower($msg), 'tidak valid')
                    || str_contains(strtolower($msg), 'metode')
                )) {
                    $lastError = $msg;
                    $attempt['error'] = $lastError;
                    $debug['attempts'][] = $attempt;
                    continue;
                }
                if ($status !== 200) {
                    $lastError = $msg ?: 'Gagal ambil tagihan';
                    $attempt['error'] = $lastError;
                    $debug['attempts'][] = $attempt;
                    continue;
                }

                $rows = $json['data'] ?? [];
                $methodUsed = $method;
                $debug['attempts'][] = $attempt;
                $debug['method_used'] = $method;
                break;
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                $attempt['error'] = $lastError;
                $debug['attempts'][] = $attempt;
                Log::warning('manual-pembayaran.fetch.ws_exception', [
                    'method' => $method,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($rows === null) {
            Log::error('manual-pembayaran.fetch.all_failed', [
                'no_pendaftaran' => $noPendaftaran,
                'last_error' => $lastError,
                'attempts' => $debug['attempts'],
            ]);
            throw new \RuntimeException($lastError ?: 'Gagal mengambil tagihan dari WS');
        }

        if (!is_array($rows)) {
            Log::warning('manual-pembayaran.fetch.data_not_array', [
                'type' => gettype($rows),
                'value' => $rows,
            ]);
            return $withDebug ? ['items' => [], 'debug' => $debug] : [];
        }

        // Normalisasi nested list
        if (isset($rows[0]) && is_array($rows[0]) && isset($rows[0][0])) {
            $rows = $rows[0];
        }

        $debug['raw_row_count'] = count($rows);
        $debug['raw_sample'] = $rows[0] ?? null;

        $items = [];
        foreach ($rows as $idx => $row) {
            if (!is_array($row)) {
                $debug['skipped'][] = ['index' => $idx, 'reason' => 'not_array'];
                continue;
            }

            $nama = $row['NamaTagihan'] ?? $row['nama_tagihan'] ?? $row['BILLNM'] ?? '-';

            // Manual Pembayaran PMB: hanya TAGIHAN_PENDAFTARAN
            if (!$this->isTagihanPendaftaran($nama)) {
                $debug['skipped'][] = ['index' => $idx, 'nama' => $nama, 'reason' => 'bukan_tagihan_pendaftaran'];
                continue;
            }

            $hasAmount = isset($row['TotalTagihan']) || isset($row['BILLAM']) || isset($row['SisaTagihan'])
                || isset($row['PAYMENTLEFT']) || isset($row['nominal']);
            $billAm = (int) ($row['TotalTagihan'] ?? $row['BILLAM'] ?? $row['nominal'] ?? 0);
            $billPaid = (int) ($row['TotalBayar'] ?? $row['BILLPAID'] ?? $row['terbayar'] ?? 0);
            // Jangan percaya PAYMENTLEFT mentah: di DB sering 0 meski belum bayar.
            // Sisa yang benar = BILLAM - BILLPAID.
            $sisaHitung = max(0, $billAm - $billPaid);
            $sisaWs = isset($row['SisaTagihan']) ? (int) $row['SisaTagihan'] : (isset($row['PAYMENTLEFT']) ? (int) $row['PAYMENTLEFT'] : null);
            $sisa = $sisaHitung > 0 ? $sisaHitung : (int) ($sisaWs ?? 0);
            $status = (string) ($row['StatusBayar'] ?? $row['PAIDST'] ?? '');
            $aa = $row['AA'] ?? $row['aa'] ?? $row['IdTagihan'] ?? null;
            $kode = $row['KodeTagihan'] ?? $row['BILLCD'] ?? '-';
            $bta = $row['TahunTagihan'] ?? $row['BTA'] ?? $row['tahun'] ?? null;

            // Sudah lunas → skip
            if ($status === '1') {
                $debug['skipped'][] = ['index' => $idx, 'nama' => $nama, 'reason' => 'status_paid_1', 'row' => $row];
                continue;
            }
            // Lunas secara angka (sudah dibayar penuh)
            if ($billAm > 0 && $billPaid >= $billAm) {
                $debug['skipped'][] = ['index' => $idx, 'nama' => $nama, 'reason' => 'fully_paid_by_amount', 'row' => $row];
                continue;
            }
            // Status kosong + tanpa nominal sama sekali → skip baris sampah
            if ($status === '' && !$hasAmount && $nama === '-') {
                $debug['skipped'][] = ['index' => $idx, 'reason' => 'empty_row', 'row' => $row];
                continue;
            }

            if ($tahun && $tahun !== 'all' && $bta && (string) $bta !== (string) $tahun) {
                $debug['skipped'][] = ['index' => $idx, 'nama' => $nama, 'reason' => 'tahun_mismatch', 'bta' => $bta];
                continue;
            }

            // Jika belum lunas (PAIDST=0) tapi PAYMENTLEFT di DB = 0 → pakai BILLAM - BILLPAID
            $displaySisa = $sisa > 0 ? $sisa : ($billAm > 0 ? max(0, $billAm - $billPaid) : 0);

            $canCicil = $this->resolveCanCicil($nama, $row);

            $items[] = [
                'aa' => $aa,
                'nama_tagihan' => $nama,
                'kode_tagihan' => $kode,
                'periode' => $row['PeriodeTagihan'] ?? $row['BILLAC'] ?? '-',
                'tahun' => $bta ?? '-',
                'total' => $billAm,
                'terbayar' => $billPaid,
                'sisa' => $displaySisa,
                'biaya_admin' => self::BIAYA_ADMIN,
                'nominal_bayar' => $displaySisa + self::BIAYA_ADMIN,
                'can_cicil' => false, // TAGIHAN_PENDAFTARAN selalu lunas
                'can_pay' => $aa !== null && $aa !== '' && $displaySisa > 0,
            ];
        }

        $debug['kept'] = count($items);
        $debug['method_used'] = $methodUsed;

        Log::info('manual-pembayaran.fetch.parsed', [
            'method_used' => $methodUsed,
            'raw_row_count' => $debug['raw_row_count'],
            'kept' => $debug['kept'],
            'skipped_count' => count($debug['skipped']),
            'raw_sample' => $debug['raw_sample'],
        ]);

        return $withDebug ? ['items' => $items, 'debug' => $debug] : $items;
    }

    /**
     * Boleh cicil? Sama konsep SIKEU: scctbill.isINSTALLABLE / mst_tagihan.isINSTALLMENT.
     * Tagihan PMB (PENDAFTARAN / PENDAFTARAN_ULANG) default tidak boleh dicicil.
     */
    private function resolveCanCicil(string $namaTagihan, array $row): bool
    {
        $flag = $row['BisaCicil'] ?? $row['isINSTALLABLE'] ?? $row['can_cicil'] ?? null;
        if ($flag !== null && $flag !== '') {
            return (int) $flag === 1;
        }

        $upper = strtoupper(trim($namaTagihan));
        // Tagihan proses PMB: harus lunas
        if (str_contains($upper, 'PENDAFTARAN') || str_contains($upper, 'DAFUL') || str_contains($upper, 'REGISTRASI')) {
            return false;
        }

        return false;
    }

    private function syncLocalStatus(DataPeserta $peserta, array $tagihanRows, string $tanggalDmy): void
    {
        $tgl = \Carbon\Carbon::createFromFormat('d-m-Y', $tanggalDmy)->startOfDay();
        $names = collect($tagihanRows)
            ->pluck('nama_tagihan')
            ->filter()
            ->map(fn ($n) => strtoupper((string) $n));

        $update = [];

        $isDaftar = $names->contains(fn ($n) => str_contains($n, 'PENDAFTARAN') && !str_contains($n, 'ULANG'));
        $isDaful = $names->contains(fn ($n) => str_contains($n, 'ULANG') || str_contains($n, 'DAFUL') || str_contains($n, 'REGISTRASI'));

        // Jika nama tidak ikut terkirim, cek ulang via WS setelah bayar
        if (!$isDaftar && !$isDaful) {
            try {
                $paidCheck = $this->fetchUnpaidBills($peserta->no_pendaftaran);
                // jika tidak ada TAGIHAN_PENDAFTARAN tersisa → anggap daftar lunas
                $hasDaftar = collect($paidCheck)->contains(fn ($i) => str_contains(strtoupper($i['nama_tagihan']), 'PENDAFTARAN') && !str_contains(strtoupper($i['nama_tagihan']), 'ULANG'));
                $hasDaful = collect($paidCheck)->contains(fn ($i) => str_contains(strtoupper($i['nama_tagihan']), 'ULANG'));
                if (!$hasDaftar) {
                    $isDaftar = true;
                }
                if (!$hasDaful && (int) $peserta->status_pembayaran_registrasi !== 1) {
                    // jangan set daful lunas hanya karena kosong — hanya jika sebelumnya ada di request
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }

        if ($isDaftar) {
            $update['status_paid'] = 1;
            $update['tgl_bayar_daftar'] = $tgl;
        }
        if ($isDaful) {
            $update['status_pembayaran_registrasi'] = 1;
            $update['tgl_bayar_regis'] = $tgl;
        }

        if (!empty($update)) {
            $peserta->update($update);
        }
    }
}
