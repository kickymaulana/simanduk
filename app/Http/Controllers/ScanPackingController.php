<?php

namespace App\Http\Controllers;

use App\Models\Aksesori;
use App\Models\Gudang;
use App\Models\Merk;
use App\Models\Packing;
use App\Models\PergerakanStokAksesori;
use App\Models\Produk;
use App\Models\Setting;
use App\Models\Warna;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class ScanPackingController extends Controller
{
    private const AKSESORI_PACKING = [
        'Body' => ['PART-003847-IMP'],
        'Tangki' => ['PART-003848-IMP', 'PART-003849-IMP', 'PART-003850-IMP'],
    ];

    public function index()
    {
        $tampilkanGrade = Setting::boolean('tampilkan_grade_scan_packing');
        $merks = Merk::query()
            ->where('is_active', true)
            ->orderBy('merk');

        if ($tampilkanGrade) {
            $merks->with('kualitas:id,kualitas');
        }

        return Inertia::render('ScanPacking/Index', [
            'tampilkan_grade' => $tampilkanGrade,
            'merks' => $merks->get($tampilkanGrade ? ['id', 'kualitas_id', 'merk'] : ['id', 'merk']),
            'warnas' => Warna::orderBy('warna')->get(['id', 'warna']),
            'gudangs' => Gudang::where('is_active', true)->orderBy('gudang')->get(['id', 'gudang']),
            'aksesori_packing' => self::AKSESORI_PACKING,
            'aksesoris' => Aksesori::where('is_active', true)
                ->orderBy('part_number')
                ->get(['id', 'part_number', 'description', 'stok']),
        ]);
    }

    public function store(Request $request)
    {
        $request->merge([
            'qrcode_kardus' => strtoupper(trim((string) $request->qrcode_kardus)),
            'qrcode_produk' => strtoupper(trim((string) $request->qrcode_produk)),
        ]);

        $data = $request->validate([
            'qrcode_kardus' => ['required', 'string', 'regex:/\APN[A-Z0-9]{15}\z/', 'unique:packing,qrcode_kardus'],
            'qrcode_produk' => ['required', 'string', 'regex:/\ADN[0-9]{8}\z/', 'exists:produk,qrcode'],
            'jenis' => ['required', Rule::in(['Body', 'Tangki'])],
            'merk_id' => ['required', Rule::exists('merk', 'id')->where('is_active', true)],
            'warna_id' => ['required', 'exists:warna,id'],
            'gudang_id' => ['required', Rule::exists('gudang', 'id')->where('is_active', true)],
        ], [
            'qrcode_kardus.required' => 'QR kardus wajib dipindai.',
            'qrcode_kardus.regex' => 'QR kardus harus PN diikuti 15 karakter huruf atau angka.',
            'qrcode_kardus.unique' => 'QR kardus sudah pernah dipindai.',
            'qrcode_produk.required' => 'QR produk wajib dipindai.',
            'qrcode_produk.regex' => 'QR produk harus DN diikuti 8 digit angka.',
            'qrcode_produk.exists' => 'QR produk belum terdaftar.',
            'merk_id.exists' => 'Merk tidak aktif atau tidak valid.',
        ]);

        $merk = Merk::whereKey($data['merk_id'])
            ->where('is_active', true)
            ->firstOrFail();
        $tampilkanGrade = Setting::boolean('tampilkan_grade_scan_packing');

        try {
            $packing = DB::transaction(function () use ($data, $request, $merk, $tampilkanGrade) {
                $produk = Produk::where('qrcode', $data['qrcode_produk'])->lockForUpdate()->first();

                if (! $produk) {
                    throw ValidationException::withMessages(['qrcode_produk' => 'QR produk belum terdaftar.']);
                }

                if (Packing::where('produk_id', $produk->id)->exists()) {
                    throw ValidationException::withMessages(['qrcode_produk' => 'Produk sudah dipacking pada kardus lain.']);
                }

                $requiredPartNumbers = array_fill_keys(self::AKSESORI_PACKING[$data['jenis']], 1);
                $aksesoris = Aksesori::whereIn('part_number', array_keys($requiredPartNumbers))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('part_number');

                foreach ($requiredPartNumbers as $partNumber => $quantity) {
                    $aksesori = $aksesoris->get($partNumber);

                    if (! $aksesori || ! $aksesori->is_active) {
                        throw ValidationException::withMessages([
                            'accessories' => "Aksesori wajib {$partNumber} tidak tersedia atau tidak aktif.",
                        ]);
                    }

                    if ($aksesori->stok < $quantity) {
                        throw ValidationException::withMessages([
                            'accessories' => "Stok aksesori {$partNumber} tidak cukup. Tersedia: {$aksesori->stok}, kebutuhan: {$quantity}.",
                        ]);
                    }
                }

                $requiredAccessories = collect($requiredPartNumbers)->map(function (int $quantity, string $partNumber) use ($aksesoris) {
                    return ['aksesori_id' => $aksesoris->get($partNumber)->id, 'quantity' => $quantity];
                })->values()->all();

                $packing = Packing::create([
                    'qrcode_kardus' => $data['qrcode_kardus'],
                    'produk_id' => $produk->id,
                    'jenis' => $data['jenis'],
                    'kualitas_id' => $merk->kualitas_id,
                    'merk_id' => $merk->id,
                    'warna_id' => $data['warna_id'],
                    'gudang_id' => $data['gudang_id'],
                    'user_id' => $request->user()->id,
                ]);

                $packing->accessories()->createMany($requiredAccessories);

                foreach ($requiredPartNumbers as $partNumber => $quantity) {
                    $aksesori = $aksesoris->get($partNumber);
                    $stokSebelum = $aksesori->stok;
                    $stokSesudah = $stokSebelum - $quantity;

                    $aksesori->update(['stok' => $stokSesudah]);
                    $aksesori->pergerakanStok()->create([
                        'packing_id' => $packing->id,
                        'user_id' => $request->user()->id,
                        'tipe' => PergerakanStokAksesori::KELUAR_PACKING,
                        'quantity' => $quantity,
                        'stok_sebelum' => $stokSebelum,
                        'stok_sesudah' => $stokSesudah,
                        'keterangan' => "Packing {$packing->qrcode_kardus}",
                    ]);
                }

                $relations = [
                    'merk:id,merk',
                    'warna:id,warna',
                    'gudang:id,gudang',
                    'accessories.aksesori:id,part_number,description',
                ];

                if ($tampilkanGrade) {
                    $relations[] = 'kualitas:id,kualitas';
                }

                return $packing->load($relations);
            });
        } catch (QueryException $exception) {
            if (Packing::where('qrcode_kardus', $data['qrcode_kardus'])->exists()) {
                return back()->withErrors(['qrcode_kardus' => 'QR kardus sudah pernah dipindai.'])->withInput();
            }

            if (Packing::whereHas('produk', fn ($query) => $query->where('qrcode', $data['qrcode_produk']))->exists()) {
                return back()->withErrors(['qrcode_produk' => 'Produk sudah dipacking pada kardus lain.'])->withInput();
            }

            report($exception);

            return back()->withErrors(['error' => 'Data packing gagal disimpan. Silakan coba lagi.'])->withInput();
        }

        return redirect()->route('scan.packing.index')->with([
            'success' => 'Packing berhasil disimpan.',
            'scan_qr' => $packing->qrcode_kardus,
            'scan_mode' => 'Packing Berhasil',
            'scan_detail' => [
                'jenis' => $packing->jenis,
                ...($tampilkanGrade ? ['kualitas' => $packing->kualitas?->kualitas] : []),
                'merk' => $packing->merk?->merk,
                'warna' => $packing->warna?->warna,
                'gudang' => $packing->gudang?->gudang,
                'total_aksesori' => $packing->accessories->sum('quantity'),
                'accessories' => $packing->accessories->map(fn ($item) => [
                    'part_number' => $item->aksesori?->part_number,
                    'description' => $item->aksesori?->description,
                    'quantity' => $item->quantity,
                ])->values()->all(),
            ],
        ]);
    }
}
