@extends('dashboard.template')

@section('content')
<div class="bg-white p-6 shadow rounded-lg">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-6">
        <div>
            <h1 class="text-xl font-semibold text-gray-800">Manual Pembayaran</h1>
            <p class="text-sm text-gray-500 mt-1">Bayar tagihan pendaftaran / daftar ulang secara manual (cash / BMI / transfer).</p>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-4">
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Peserta <span class="text-red-500">*</span></label>
            <div class="relative">
                <input type="text" id="cari-peserta" autocomplete="off"
                       placeholder="Ketik No. Pendaftaran / Nama..."
                       class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-green-500 focus:border-green-500">
                <input type="hidden" id="no_pendaftaran" value="">
                <div id="hasil-cari" class="absolute z-20 left-0 right-0 mt-1 bg-white border border-gray-200 rounded-lg shadow-lg max-h-60 overflow-y-auto hidden"></div>
            </div>
            <p id="info-peserta" class="text-xs text-gray-500 mt-1"></p>
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Tahun Akademik</label>
            <select id="tahun" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                <option value="all">Semua</option>
                @foreach($tahunList as $th)
                    <option value="{{ $th }}">{{ $th }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Tanggal Bayar <span class="text-red-500">*</span></label>
            <input type="text" id="tanggal" value="{{ now()->format('d-m-Y') }}"
                   placeholder="dd-mm-yyyy"
                   class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Metode Bayar <span class="text-red-500">*</span></label>
            <select id="bank" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                <option value="1140000">Manual Cash</option>
                <option value="1140001">Manual BMI</option>
                <option value="1140003">Transfer Bank Lain</option>
            </select>
        </div>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
        <p class="text-sm text-gray-600">Total sisa dipilih: <span id="total-pilih" class="font-semibold text-green-700">Rp 0</span></p>
        <div class="flex gap-2">
            <button type="button" id="btn-cari" class="bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded-lg text-sm font-medium">
                <i class="fas fa-search mr-1"></i> Cari Tagihan
            </button>
            <button type="button" id="btn-bayar" class="bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded-lg text-sm font-medium disabled:opacity-50" disabled>
                <i class="fas fa-money-bill-wave mr-1"></i> Bayar
            </button>
        </div>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full border-collapse border border-gray-300 text-sm" id="tabel-tagihan">
            <thead class="bg-green-600 text-white uppercase text-xs">
                <tr>
                    <th class="border px-3 py-2 text-center w-10">
                        <input type="checkbox" id="check-all" title="Pilih semua">
                    </th>
                    <th class="border px-3 py-2">Nama Tagihan</th>
                    <th class="border px-3 py-2">Kode</th>
                    <th class="border px-3 py-2">Periode</th>
                    <th class="border px-3 py-2">Tahun</th>
                    <th class="border px-3 py-2 text-right">Tagihan</th>
                    <th class="border px-3 py-2 text-right">Sisa</th>
                    <th class="border px-3 py-2 text-right">Nominal Bayar</th>
                </tr>
            </thead>
            <tbody id="tbody-tagihan">
                <tr>
                    <td colspan="8" class="border px-3 py-6 text-center text-gray-500">Pilih peserta lalu klik Cari Tagihan</td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
    const csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    const cariInput = document.getElementById('cari-peserta');
    const hasilCari = document.getElementById('hasil-cari');
    const noPendaftaran = document.getElementById('no_pendaftaran');
    const infoPeserta = document.getElementById('info-peserta');
    const tbody = document.getElementById('tbody-tagihan');
    const totalPilih = document.getElementById('total-pilih');
    const btnBayar = document.getElementById('btn-bayar');
    let debounceTimer = null;
    let tagihanCache = [];

    function formatRp(n) {
        return 'Rp ' + Number(n || 0).toLocaleString('id-ID');
    }

    function updateTotal() {
        let sum = 0;
        tbody.querySelectorAll('tr[data-aa]').forEach(tr => {
            const cb = tr.querySelector('.chk-tagihan');
            const nominal = tr.querySelector('.nominal-bayar');
            if (cb && cb.checked && nominal) {
                sum += parseInt(String(nominal.value).replace(/\D/g, ''), 10) || 0;
            }
        });
        totalPilih.textContent = formatRp(sum);
        btnBayar.disabled = sum <= 0;
    }

    cariInput.addEventListener('input', function () {
        clearTimeout(debounceTimer);
        const q = this.value.trim();
        noPendaftaran.value = '';
        infoPeserta.textContent = '';
        if (q.length < 2) {
            hasilCari.classList.add('hidden');
            hasilCari.innerHTML = '';
            return;
        }
        debounceTimer = setTimeout(() => {
            fetch(`{{ url('PmbMstPendaftarans/manual-pembayaran/search') }}?q=` + encodeURIComponent(q), {
                headers: { 'Accept': 'application/json' }
            })
            .then(r => r.json())
            .then(data => {
                const rows = data.results || [];
                if (!rows.length) {
                    hasilCari.innerHTML = '<div class="px-3 py-2 text-sm text-gray-500">Tidak ditemukan</div>';
                    hasilCari.classList.remove('hidden');
                    return;
                }
                hasilCari.innerHTML = rows.map(r => `
                    <button type="button" class="w-full text-left px-3 py-2 text-sm hover:bg-green-50 border-b last:border-0"
                        data-no="${r.no_pendaftaran}" data-nama="${r.nama}" data-unit="${r.unit || ''}">
                        <span class="font-medium">${r.no_pendaftaran}</span> — ${r.nama}
                        <span class="block text-xs text-gray-500">${r.unit || ''}</span>
                    </button>
                `).join('');
                hasilCari.classList.remove('hidden');
            })
            .catch(() => {
                hasilCari.innerHTML = '<div class="px-3 py-2 text-sm text-red-500">Gagal mencari</div>';
                hasilCari.classList.remove('hidden');
            });
        }, 300);
    });

    hasilCari.addEventListener('click', function (e) {
        const btn = e.target.closest('button[data-no]');
        if (!btn) return;
        noPendaftaran.value = btn.dataset.no;
        cariInput.value = btn.dataset.no + ' — ' + btn.dataset.nama;
        infoPeserta.textContent = (btn.dataset.unit || '').trim();
        hasilCari.classList.add('hidden');
    });

    document.addEventListener('click', function (e) {
        if (!hasilCari.contains(e.target) && e.target !== cariInput) {
            hasilCari.classList.add('hidden');
        }
    });

    document.getElementById('btn-cari').addEventListener('click', function () {
        const no = noPendaftaran.value;
        if (!no) {
            alert('Pilih peserta dari hasil pencarian terlebih dahulu');
            return;
        }
        tbody.innerHTML = '<tr><td colspan="8" class="border px-3 py-6 text-center text-gray-500">Memuat tagihan...</td></tr>';
        btnBayar.disabled = true;

        const tahun = document.getElementById('tahun').value;
        fetch(`{{ url('PmbMstPendaftarans/manual-pembayaran/tagihan') }}?no_pendaftaran=` + encodeURIComponent(no) + '&tahun=' + encodeURIComponent(tahun), {
            headers: { 'Accept': 'application/json' }
        })
        .then(async r => {
            const data = await r.json();
            if (!r.ok) throw new Error(data.message || 'Gagal memuat tagihan');
            return data;
        })
        .then(data => {
            tagihanCache = data.data || [];
            if (data.peserta) {
                infoPeserta.textContent = (data.peserta.unit || '') +
                    (data.peserta.status_paid ? ' · Pendaftaran: Lunas' : ' · Pendaftaran: Belum') +
                    (data.peserta.status_regis ? ' · Daful: Lunas' : ' · Daful: Belum');
            }
            if (!tagihanCache.length) {
                const dbg = data.debug || {};
                console.log('[ManualPembayaran] debug', dbg);
                const attempts = (dbg.attempts || []).map(a =>
                    `${a.method}: http=${a.http ?? '-'} ws=${a.ws_status ?? '-'} ${a.ws_message || a.error || ''} data=${a.data_count ?? '-'}`
                ).join(' | ') || '-';
                tbody.innerHTML = `<tr><td colspan="8" class="border px-3 py-6 text-center text-gray-500">
                    Tidak ada tagihan belum lunas.<br>
                    <span class="text-xs block mt-2 text-left max-w-3xl mx-auto font-mono bg-gray-50 border rounded p-2 text-gray-700 overflow-x-auto">
                        method=${dbg.method_used || '-'} · raw=${dbg.raw_row_count ?? 0} · kept=${dbg.kept ?? 0}<br>
                        ${attempts}<br>
                        sample=${dbg.raw_sample ? JSON.stringify(dbg.raw_sample) : 'null'}
                    </span>
                </td></tr>`;
                updateTotal();
                return;
            }
            tbody.innerHTML = tagihanCache.map((t, i) => {
                const disabled = !t.can_pay || !t.aa ? 'disabled' : '';
                const sisa = t.sisa || t.total || 0;
                return `
                <tr data-aa="${t.aa ?? ''}" data-nama="${t.nama_tagihan || ''}" data-kode="${t.kode_tagihan || ''}" class="hover:bg-gray-50">
                    <td class="border px-3 py-2 text-center">
                        <input type="checkbox" class="chk-tagihan" ${disabled} data-idx="${i}">
                    </td>
                    <td class="border px-3 py-2 font-medium">${t.nama_tagihan || '-'}</td>
                    <td class="border px-3 py-2">${t.kode_tagihan || '-'}</td>
                    <td class="border px-3 py-2">${t.periode || '-'}</td>
                    <td class="border px-3 py-2">${t.tahun || '-'}</td>
                    <td class="border px-3 py-2 text-right">${formatRp(t.total)}</td>
                    <td class="border px-3 py-2 text-right">${formatRp(sisa)}</td>
                    <td class="border px-3 py-2 text-right">
                        <input type="text" class="nominal-bayar border rounded px-2 py-1 w-28 text-right text-sm" value="${Number(sisa).toLocaleString('id-ID')}" ${disabled}>
                    </td>
                </tr>`;
            }).join('');
            updateTotal();
        })
        .catch(err => {
            tbody.innerHTML = `<tr><td colspan="8" class="border px-3 py-6 text-center text-red-500">${err.message}</td></tr>`;
        });
    });

    tbody.addEventListener('change', function (e) {
        if (e.target.classList.contains('chk-tagihan') || e.target.classList.contains('nominal-bayar')) {
            updateTotal();
        }
    });
    tbody.addEventListener('input', function (e) {
        if (e.target.classList.contains('nominal-bayar')) updateTotal();
    });

    document.getElementById('check-all').addEventListener('change', function () {
        tbody.querySelectorAll('.chk-tagihan:not(:disabled)').forEach(cb => {
            cb.checked = this.checked;
        });
        updateTotal();
    });

    btnBayar.addEventListener('click', function () {
        const no = noPendaftaran.value;
        const tanggal = document.getElementById('tanggal').value.trim();
        const bank = document.getElementById('bank').value;
        if (!no) return alert('Pilih peserta');
        if (!/^\d{2}-\d{2}-\d{4}$/.test(tanggal)) return alert('Format tanggal harus dd-mm-yyyy');

        const tagihan = [];
        tbody.querySelectorAll('tr[data-aa]').forEach(tr => {
            const cb = tr.querySelector('.chk-tagihan');
            if (!cb || !cb.checked) return;
            const nominal = parseInt(String(tr.querySelector('.nominal-bayar').value).replace(/\D/g, ''), 10) || 0;
            if (nominal <= 0) return;
            tagihan.push({
                aa: tr.dataset.aa,
                nominal: nominal,
                nama_tagihan: tr.dataset.nama,
                kode_tagihan: tr.dataset.kode,
            });
        });

        if (!tagihan.length) {
            alert('Pilih minimal satu tagihan dan isi nominal');
            return;
        }

        if (!confirm('Proses pembayaran manual untuk ' + tagihan.length + ' tagihan?')) return;

        btnBayar.disabled = true;
        btnBayar.textContent = 'Memproses...';

        fetch(`{{ url('PmbMstPendaftarans/manual-pembayaran/bayar') }}`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf,
            },
            body: JSON.stringify({ no_pendaftaran: no, tanggal, bank, tagihan }),
        })
        .then(async r => {
            const data = await r.json();
            if (!r.ok) throw new Error(data.message || 'Pembayaran gagal');
            return data;
        })
        .then(data => {
            alert(data.message || 'Berhasil');
            document.getElementById('btn-cari').click();
        })
        .catch(err => alert(err.message))
        .finally(() => {
            btnBayar.innerHTML = '<i class="fas fa-money-bill-wave mr-1"></i> Bayar';
            updateTotal();
        });
    });
})();
</script>
@endsection
