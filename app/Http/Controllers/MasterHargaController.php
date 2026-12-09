<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\MasterHarga;
use App\Models\Temporary;
use App\Models\MasterRole;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use App\Models\MasterJalur;
use App\Models\MasterGelombang;
use App\Models\MasterFakultas;
use App\Models\MasterProdi;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class MasterHargaController extends Controller
{

     public function index()
    {
        $masterHarga = MasterHarga::with(['jalur', 'gelombang', 'fakultas', 'prodi'])
            ->orderBy('id')
            ->paginate(10)
            ->withQueryString();

        return view('dashboard.settings.master-harga.index', compact('masterHarga'));
    }

    public function index1(Request $request)
{
    $user = Auth::user();
    $role = $user->role;

    $normalizedRole = Str::of($role)->replace('-', ' ')->__toString();
    $roleData = MasterRole::whereRaw('LOWER(nama_role) = ?', [strtolower($normalizedRole)])->first();

    $menus = [];
    if ($roleData && $roleData->menu) {
        if (is_array($roleData->menu)) {
            $menus = array_map(fn($m) => strtolower(trim($m)), $roleData->menu);
        } else {
            $decoded = json_decode($roleData->menu, true);
            if (is_array($decoded)) {
                $menus = array_map(fn($m) => strtolower(trim($m)), $decoded);
            } else {
                $menus = explode(',', strtolower($roleData->menu));
            }
        }
    }

    $prodiIds = [];
    if ($user->prodi_id) {
        $prodiIds = is_array($user->prodi_id) ? $user->prodi_id : explode(',', $user->prodi_id);
    }

    $query = MasterHarga::with(['jalur', 'gelombang', 'fakultas', 'prodi']);

    if (!empty($prodiIds)) {
        $query->whereIn('id_prodi', $prodiIds);
    }

    $masterHarga = $query->orderBy('id')->paginate(10)->withQueryString();

    return view('dashboard-unit.settings.master-harga.index', compact('masterHarga', 'menus', 'role'));
}

    
public function create(Request $request)
{
    $jalurs = MasterJalur::where('is_active', 1)->orderBy('nama')->get();
    $gelombangs = MasterGelombang::whereDate('end', '>=', Carbon::today())
        ->orderBy('tahun')
        ->orderBy('gelombang')
        ->get();
    $fakultas = MasterFakultas::where('aktif', 1)->orderBy('fakultas')->get();

    $akuns = $this->fetchAkunsFromWs(__FUNCTION__);

    $temporary = null;
    if ($request->filled(['id_jalur','id_fakultas','id_prodi'])) {
        $temporary = Temporary::where('id_jalur', $request->id_jalur)
            ->where('id_fakultas', $request->id_fakultas)
            ->where('id_prodi', $request->id_prodi)
            ->first();
    }

    return view('dashboard.settings.master-harga.tambah',
        compact('jalurs','gelombangs','fakultas','akuns','temporary'));
}


public function getTemporaryDetail($idJalur, $idFakultas, $idProdi)
{
    $prodi = MasterFakultas::whereKey($idFakultas)->exists()
        ? MasterProdi::resolveFor((int) $idFakultas, $idProdi)
        : null;

    $temporary = $prodi ? Temporary::where('id_jalur', $idJalur)
        ->where('id_fakultas', $idFakultas)
        ->where('id_prodi', $prodi->id)
        ->first() : null;

    if ($temporary) {
        return response()->json([
            'biaya_pendaftaran' => $temporary->biaya_pendaftaran,
            'biaya_registrasi' => $temporary->biaya_registrasi,
            'detail' => $temporary->detail ?? [],
        ]);
    }

    return response()->json([
        'biaya_pendaftaran' => null,
        'biaya_registrasi' => null,
        'detail' => [],
    ]);
}


    public function getProdiByFakultas($fakultasId)
    {
        $prodis = MasterProdi::where('id_fakultas', $fakultasId)
            ->orderBy('nama')
            ->get(['id','nama']);
        return response()->json($prodis);
    }

public function edit($id)
{
    $masterHarga = MasterHarga::findOrFail($id);

    $jalurs = MasterJalur::where('is_active', 1)
        ->orWhere('id', $masterHarga->id_jalur)
        ->orderBy('nama')
        ->get();

    $today = now()->toDateString();
    $gelombangs = MasterGelombang::whereDate('end', '>=', $today)
        ->orWhere('id', $masterHarga->id_gelombang)
        ->orderBy('tahun')
        ->orderBy('gelombang')
        ->get();

    $fakultas = MasterFakultas::where('aktif', 1)
        ->orWhere('id', $masterHarga->id_fakultas)
        ->orderBy('fakultas')
        ->get();

    $akuns = $this->fetchAkunsFromWs(__FUNCTION__);

    return view('dashboard.settings.master-harga.edit', compact(
        'masterHarga',
        'jalurs',
        'gelombangs',
        'fakultas',
        'akuns'
    ));
}




public function update(Request $request, $id)
{
    $request->validate([
        'id_jalur' => 'required',
        'id_gelombang' => 'required',
        'id_fakultas' => 'required',
        'id_prodi' => 'nullable',
        'harga_final' => 'required'
    ]);

    $prodiId = MasterProdi::resolveFor(MasterFakultas::findOrFail($request->id_fakultas)->id, $request->id_prodi)->id;

    $exists = MasterHarga::where('id_jalur', $request->id_jalur)
        ->where('id_gelombang', $request->id_gelombang)
        ->where('id_fakultas', $request->id_fakultas)
        ->where('id_prodi', $prodiId)
        ->where('id', '!=', $id)
        ->exists();

    if ($exists) {
        return redirect()->back()
            ->withInput()
            ->with('error', 'Data dengan kombinasi Jalur, Tahap, Fakultas, dan Prodi tersebut sudah ada di Master Harga. Silakan periksa kembali.');
    }

    $masterHarga = MasterHarga::findOrFail($id);

    $jalur = MasterJalur::findOrFail($request->id_jalur);
    $gelombang = MasterGelombang::findOrFail($request->id_gelombang);
    $fakultas = MasterFakultas::findOrFail($request->id_fakultas);
    $prodi = MasterProdi::resolveFor($fakultas->id, $request->id_prodi);

    $hargaFinal = (int) preg_replace('/[^0-9]/', '', $request->harga_final);

    $akuns = $this->fetchAkunsFromWs(__FUNCTION__);

    $akunMap = [];
    foreach ($akuns as $akun) {
        $akunMap[$akun['KodeAkun']] = $akun['NamaAkun'];
    }

    $detail = [];
    $hargaRegistrasi = 0;
    if ($request->has('detail') && is_array($request->detail)) {
        foreach ($request->detail as $row) {
            if (!empty($row['kode']) && !empty($row['harga'])) {
                $kode = $row['kode'];
                $biaya = (int) preg_replace('/[^0-9]/', '', $row['harga']);
                $detail[] = [
                    'no_akun' => $kode,
                    'nama_tagihan' => $akunMap[$kode] ?? '-',
                    'biaya' => $biaya,
                ];
                $hargaRegistrasi += $biaya;
            }
        }
    }

    $masterHarga->update([
        'id_jalur' => $jalur->id,
        'id_gelombang' => $gelombang->id,
        'id_fakultas' => $fakultas->id,
        'id_prodi' => $prodi->id,
        'harga_final' => $hargaFinal,
        'harga_registrasi' => $hargaRegistrasi,
        'detail' => $detail,
        'nama_jalur' => $jalur->nama,
        'nama_gelombang' => $gelombang->gelombang,
        'nama_fakultas' => $fakultas->fakultas,
        'nama_prodi' => $prodi->nama,
    ]);

    Temporary::updateOrCreate(
        [
            'id_jalur' => $jalur->id,
            'id_fakultas' => $fakultas->id,
            'id_prodi' => $prodi->id,
        ],
        [
            'biaya_pendaftaran' => $hargaFinal,
            'biaya_registrasi' => $hargaRegistrasi,
            'detail' => $detail,
        ]
    );

    return redirect('PmbMstPendaftarans/setting-harga')->with('success', 'Data berhasil diperbarui');
}

public function edit1($role, $id)
{
    $user = Auth::user();
    $normalizedRole = Str::of($role)->replace('-', ' ')->__toString();
    $roleData = MasterRole::whereRaw('LOWER(nama_role) = ?', [strtolower($normalizedRole)])->first();

    $menus = [];
    if ($roleData && $roleData->menu) {
        if (is_array($roleData->menu)) {
            $menus = array_map(fn($m) => strtolower(trim($m)), $roleData->menu);
        } else {
            $decoded = json_decode($roleData->menu, true);
            if (is_array($decoded)) {
                $menus = array_map(fn($m) => strtolower(trim($m)), $decoded);
            } else {
                $menus = explode(',', strtolower($roleData->menu));
            }
        }
    }

    $masterHarga = MasterHarga::findOrFail($id);

    $jalurs = MasterJalur::where('is_active', 1)
        ->orWhere('id', $masterHarga->id_jalur)
        ->orderBy('nama')
        ->get();

    $today = now()->toDateString();
    $gelombangs = MasterGelombang::whereDate('end', '>=', $today)
        ->orWhere('id', $masterHarga->id_gelombang)
        ->orderBy('tahun')
        ->orderBy('gelombang')
        ->get();

    $fakultas = MasterFakultas::where('aktif', 1)
        ->orWhere('id', $masterHarga->id_fakultas)
        ->orderBy('fakultas')
        ->get();

    $akuns = $this->fetchAkunsFromWs(__FUNCTION__);

    return view('dashboard-unit.settings.master-harga.edit', compact(
        'masterHarga', 'jalurs', 'gelombangs', 'fakultas', 'akuns', 'menus', 'role'
    ));
}



public function update1(Request $request, $role, $id)
{
    $request->validate([
        'id_jalur' => 'required',
        'id_gelombang' => 'required',
        'id_fakultas' => 'required',
        'id_prodi' => 'nullable',
        'harga_final' => 'required'
    ]);

    $prodiId = MasterProdi::resolveFor(MasterFakultas::findOrFail($request->id_fakultas)->id, $request->id_prodi)->id;

    $exists = MasterHarga::where('id_jalur', $request->id_jalur)
        ->where('id_gelombang', $request->id_gelombang)
        ->where('id_fakultas', $request->id_fakultas)
        ->where('id_prodi', $prodiId)
        ->where('id', '!=', $id)
        ->exists();

    if ($exists) {
        return redirect()->back()
            ->withInput()
            ->with('error', 'Data dengan kombinasi Jalur, Tahap, Fakultas, dan Prodi tersebut sudah ada di Master Harga. Silakan periksa kembali.');
    }

    $masterHarga = MasterHarga::findOrFail($id);

    $jalur = MasterJalur::findOrFail($request->id_jalur);
    $gelombang = MasterGelombang::findOrFail($request->id_gelombang);
    $fakultas = MasterFakultas::findOrFail($request->id_fakultas);
    $prodi = MasterProdi::resolveFor($fakultas->id, $request->id_prodi);

    $hargaFinal = (int) preg_replace('/[^0-9]/', '', $request->harga_final);

    $akuns = $this->fetchAkunsFromWs(__FUNCTION__);

    $akunMap = [];
    foreach ($akuns as $akun) {
        $akunMap[$akun['KodeAkun']] = $akun['NamaAkun'];
    }

    $detail = [];
    $hargaRegistrasi = 0;
    if ($request->has('detail') && is_array($request->detail)) {
        foreach ($request->detail as $row) {
            if (!empty($row['kode']) && !empty($row['harga'])) {
                $kode = $row['kode'];
                $biaya = (int) preg_replace('/[^0-9]/', '', $row['harga']);
                $detail[] = [
                    'no_akun' => $kode,
                    'nama_tagihan' => $akunMap[$kode] ?? '-',
                    'biaya' => $biaya,
                ];
                $hargaRegistrasi += $biaya;
            }
        }
    }

    $masterHarga->update([
        'id_jalur' => $jalur->id,
        'id_gelombang' => $gelombang->id,
        'id_fakultas' => $fakultas->id,
        'id_prodi' => $prodi->id,
        'harga_final' => $hargaFinal,
        'harga_registrasi' => $hargaRegistrasi,
        'detail' => $detail,
        'nama_jalur' => $jalur->nama,
        'nama_gelombang' => $gelombang->gelombang,
        'nama_fakultas' => $fakultas->fakultas,
        'nama_prodi' => $prodi->nama,
    ]);

    Temporary::updateOrCreate(
        [
            'id_jalur' => $jalur->id,
            'id_fakultas' => $fakultas->id,
            'id_prodi' => $prodi->id,
        ],
        [
            'biaya_pendaftaran' => $hargaFinal,
            'biaya_registrasi' => $hargaRegistrasi,
            'detail' => $detail,
        ]
    );

    return redirect('PmbMstPendaftarans/setting-harga/' . str_replace(' ', '-', $role))
        ->with('success', 'Data berhasil diperbarui');
}



public function toggleActive($id)
{
    try {
        $harga = MasterHarga::findOrFail($id);

        $status = !$harga->active;

        // Hanya baris ini — jangan ikutkan sekolah lain hanya karena jalur+jurusan sama ("-")
        $harga->active = $status;
        $harga->save();

        Log::info('Toggle MasterHarga', [
            'id' => $id,
            'id_jalur' => $harga->id_jalur,
            'id_prodi' => $harga->id_prodi,
            'id_fakultas' => $harga->id_fakultas ?? null,
            'new_status' => $status
        ]);

        return response()->json([
            'success' => true,
            'status'  => $status
        ]);
    } catch (\Exception $e) {
        Log::error('Toggle MasterHarga gagal', [
            'id' => $id,
            'message' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ]);

        return response()->json([
            'success' => false,
            'error' => $e->getMessage()
        ], 500);
    }
}



public function store(Request $request)
{
    $request->validate([
        'id_jalur' => 'required',
        'id_gelombang' => 'required',
        'id_fakultas' => 'required',
        'id_prodi' => 'nullable',
        'harga_final' => 'required'
    ]);

    try {
        $jalur = MasterJalur::findOrFail($request->id_jalur);
        $gelombang = MasterGelombang::findOrFail($request->id_gelombang);
        $fakultas = MasterFakultas::findOrFail($request->id_fakultas);
        $prodi = MasterProdi::resolveFor($fakultas->id, $request->id_prodi);

        $hargaFinal = (int) preg_replace('/[^0-9]/', '', (string) $request->harga_final);

        $akuns = $this->fetchAkunsFromWs(__FUNCTION__);

        $akunMap = [];
        foreach ($akuns as $akun) {
            if (!empty($akun['KodeAkun'])) {
                $akunMap[$akun['KodeAkun']] = $akun['NamaAkun'] ?? '-';
            }
        }

        $detail = [];
        $hargaRegistrasi = 0;
        if ($request->has('detail') && is_array($request->detail)) {
            foreach ($request->detail as $row) {
                if (!empty($row['kode']) && isset($row['harga']) && $row['harga'] !== '') {
                    $kode = $row['kode'];
                    $biaya = (int) preg_replace('/[^0-9]/', '', (string) $row['harga']);
                    $detail[] = [
                        'no_akun' => $kode,
                        'nama_tagihan' => $akunMap[$kode] ?? '-',
                        'biaya' => $biaya,
                    ];
                    $hargaRegistrasi += $biaya;
                }
            }
        }

        MasterHarga::updateOrCreate(
            [
                'id_jalur' => $jalur->id,
                'id_gelombang' => $gelombang->id,
                'id_fakultas' => $fakultas->id,
                'id_prodi' => $prodi->id,
            ],
            [
                'harga_final' => $hargaFinal,
                'harga_registrasi' => $hargaRegistrasi,
                'detail' => $detail,
                'nama_jalur' => $jalur->nama,
                'nama_gelombang' => (string) $gelombang->gelombang,
                'nama_fakultas' => $fakultas->fakultas,
                'nama_prodi' => $prodi->nama,
                'active' => 1,
            ]
        );

        Temporary::updateOrCreate(
            [
                'id_jalur' => $jalur->id,
                'id_fakultas' => $fakultas->id,
                'id_prodi' => $prodi->id,
            ],
            [
                'biaya_pendaftaran' => $hargaFinal,
                'biaya_registrasi' => $hargaRegistrasi,
                'detail' => $detail,
            ]
        );
    } catch (\Throwable $e) {
        Log::error('master_harga.store_failed', [
            'error' => $e->getMessage(),
            'class' => get_class($e),
            'input' => $request->only(['id_jalur', 'id_gelombang', 'id_fakultas', 'id_prodi', 'harga_final']),
        ]);

        $msg = 'Data belum tersimpan. ';
        if (str_contains($e->getMessage(), 'Data too long') || str_contains($e->getMessage(), '1406')) {
            $msg .= 'Nama jalur/sekolah terlalu panjang untuk kolom database. Jalankan migrasi widen nama_jalur.';
        } else {
            $msg .= 'Silakan coba lagi atau hubungi admin.';
        }

        return redirect()->back()->withInput()->with('error', $msg);
    }

    return redirect('PmbMstPendaftarans/setting-harga')->with('success', 'Data berhasil disimpan');
}

    /**
     * Ambil daftar akun dari WS (method getUAkun) untuk dropdown Master Harga.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchAkunsFromWs(string $context = 'master-harga'): array
    {
        $wsUrl = config('services.psb.ws_url');
        $payload = [
            'method' => 'getUAkun',
            'token' => '53c2f9aace5478a11815c65fcdb1a3dc29b60c3e102489384e3c1701f4355fa4',
        ];

        Log::info('WS getUAkun REQUEST', [
            'context' => $context,
            'ws_url' => $wsUrl,
            'payload' => $payload,
            'app_url' => config('app.url'),
            'time' => now()->toDateTimeString(),
        ]);

        if (!$wsUrl) {
            Log::error('WS getUAkun: PSB_WS_URL kosong di .env', ['context' => $context]);

            return [];
        }

        $started = microtime(true);

        try {
            // http_errors=false: HTTP 500 tidak jadi exception, body tetap bisa dibaca utuh
            $client = new Client([
                'timeout' => 15,
                'connect_timeout' => 5,
                'http_errors' => false,
            ]);

            $response = $client->post($wsUrl, [
                'json' => $payload,
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ],
            ]);

            $elapsedMs = (int) round((microtime(true) - $started) * 1000);
            $httpStatus = $response->getStatusCode();
            $raw = (string) $response->getBody();
            $json = json_decode($raw, true);
            $jsonError = json_last_error_msg();

            Log::info('WS getUAkun RESPONSE', [
                'context' => $context,
                'ws_url' => $wsUrl,
                'elapsed_ms' => $elapsedMs,
                'http_status' => $httpStatus,
                'content_type' => $response->getHeaderLine('Content-Type'),
                'json_ok' => is_array($json),
                'json_error' => is_array($json) ? null : $jsonError,
                'ws_status' => is_array($json) ? ($json['status'] ?? null) : null,
                'ws_message' => is_array($json) ? ($json['message'] ?? null) : null,
                'data_count' => (is_array($json) && isset($json['data']) && is_array($json['data']))
                    ? count($json['data'])
                    : 0,
                'data_sample' => (is_array($json) && isset($json['data']) && is_array($json['data']))
                    ? array_slice($json['data'], 0, 3)
                    : null,
                'body_full' => $raw,
                'headers' => $response->getHeaders(),
            ]);

            if (is_array($json) && isset($json['data']) && is_array($json['data'])) {
                return $json['data'];
            }

            Log::error('WS getUAkun: tidak ada data akun', [
                'context' => $context,
                'http_status' => $httpStatus,
                'ws_status' => is_array($json) ? ($json['status'] ?? null) : null,
                'ws_message' => is_array($json) ? ($json['message'] ?? null) : null,
                'hint' => ((is_array($json) && ($json['status'] ?? null) == 500)
                    ? 'Pesan 500 generik di index.php WS = loadEnv gagal (.env tidak ketemu di __DIR__), ATAU fatal sebelum/sesudah itu. Cek: folder src+config lengkap, .env sejajar index.php, error.log WS.'
                    : 'WS merespons tapi tanpa key data[]. Cek tabel u_akun di DB keuangan.'),
            ]);
        } catch (\Throwable $e) {
            $elapsedMs = (int) round((microtime(true) - $started) * 1000);
            $extra = [
                'context' => $context,
                'ws_url' => $wsUrl,
                'elapsed_ms' => $elapsedMs,
                'exception_class' => get_class($e),
                'error' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ];

            if ($e instanceof RequestException && $e->hasResponse()) {
                $resp = $e->getResponse();
                $extra['http_status'] = $resp->getStatusCode();
                $extra['body_full'] = (string) $resp->getBody();
            }

            Log::error('WS getUAkun EXCEPTION', $extra);
        }

        return [];
    }

}
