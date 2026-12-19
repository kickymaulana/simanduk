<?php

namespace Tests\Feature;

use App\Models\Aksesori;
use App\Models\Gudang;
use App\Models\Kualitas;
use App\Models\Merk;
use App\Models\Packing;
use App\Models\PergerakanStokAksesori;
use App\Models\Produk;
use App\Models\User;
use App\Models\Warna;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ScanPackingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Kualitas $grade;

    private Merk $merk;

    private Warna $warna;

    private Gudang $gudang;

    private Aksesori $aksesoriSatu;

    private Aksesori $aksesoriDua;

    protected function setUp(): void
    {
        parent::setUp();

        URL::forceRootUrl('http://localhost');

        $this->user = User::create([
            'name' => 'Operator Packing',
            'username' => 'packing',
            'email' => 'packing@example.com',
            'password' => bcrypt('password'),
        ]);
        Produk::create(['qrcode' => 'DN00000001', 'nama' => 'Packing Product', 'jenis' => 'Body', 'status_akhir' => 'OK']);
        $this->grade = Kualitas::create(['kualitas' => 'FG']);
        $this->merk = Merk::create(['kualitas_id' => $this->grade->id, 'merk' => 'Merk A']);
        $this->warna = Warna::create(['warna' => 'Putih']);
        $this->gudang = Gudang::create(['gudang' => 'Gudang A']);
        $this->aksesoriSatu = Aksesori::create([
            'aksesori' => 'PART-003847-IMP',
            'part_number' => 'PART-003847-IMP',
            'description' => 'Seat Cover',
            'stok' => 10,
        ]);
        $this->aksesoriDua = Aksesori::create([
            'aksesori' => 'PART-003849-IMP',
            'part_number' => 'PART-003849-IMP',
            'description' => 'Baut',
            'stok' => 20,
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'qrcode_kardus' => ' pn1234567890abcde ',
            'qrcode_produk' => ' dn00000001 ',
            'jenis' => 'Body',
            'merk_id' => $this->merk->id,
            'warna_id' => $this->warna->id,
            'gudang_id' => $this->gudang->id,
            'accessories' => [
                ['aksesori_id' => $this->aksesoriSatu->id, 'quantity' => 99],
                ['aksesori_id' => $this->aksesoriDua->id, 'quantity' => 99],
            ],
        ], $overrides);
    }

    public function test_grade_is_derived_from_brand_and_fixed_body_accessory_is_stored(): void
    {
        $response = $this->actingAs($this->user)->post('/scan-packing', $this->payload([
            'kualitas_id' => 999999,
        ]));

        $response->assertRedirect(route('scan.packing.index'));
        $response->assertSessionHas('scan_qr', 'PN1234567890ABCDE');
        $response->assertSessionHas('scan_mode', 'Packing Berhasil');
        $response->assertSessionHas('scan_detail.total_aksesori', 1);
        $this->assertDatabaseHas('packing', [
            'qrcode_kardus' => 'PN1234567890ABCDE',
            'jenis' => 'Body',
            'kualitas_id' => $this->grade->id,
            'merk_id' => $this->merk->id,
            'user_id' => $this->user->id,
        ]);
        $packing = Packing::where('qrcode_kardus', 'PN1234567890ABCDE')->firstOrFail();
        $this->assertSame('DN00000001', $packing->produk->qrcode);
        $this->assertTrue($packing->produk->packing->is($packing));
        $this->assertDatabaseHas('packing_accessories', ['packing_id' => $packing->id, 'aksesori_id' => $this->aksesoriSatu->id, 'quantity' => 1]);
        $this->assertSame(9, $this->aksesoriSatu->fresh()->stok);
        $this->assertSame(20, $this->aksesoriDua->fresh()->stok);
        $this->assertDatabaseHas('pergerakan_stok_aksesori', [
            'aksesori_id' => $this->aksesoriSatu->id,
            'packing_id' => $packing->id,
            'user_id' => $this->user->id,
            'tipe' => 'KELUAR_PACKING',
            'quantity' => 1,
            'stok_sebelum' => 10,
            'stok_sesudah' => 9,
        ]);
        $this->assertDatabaseMissing('packing_accessories', ['packing_id' => $packing->id, 'aksesori_id' => $this->aksesoriDua->id]);
        $this->assertDatabaseCount('pergerakan_stok_aksesori', 1);
    }

    public function test_grade_is_hidden_from_packing_props_and_flash_while_still_saved_from_brand(): void
    {
        DB::table('settings')->where('key', 'tampilkan_grade_scan_packing')->update(['value' => '0']);

        $this->actingAs($this->user)
            ->get(route('scan.packing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tampilkan_grade', false)
                ->where('merks.0.id', $this->merk->id)
                ->where('merks.0.merk', 'Merk A')
                ->missing('merks.0.kualitas')
                ->missing('merks.0.kualitas_id'));

        $this->actingAs($this->user)
            ->post(route('scan.packing.store'), $this->payload())
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('scan_detail.kualitas');

        $this->assertDatabaseHas('packing', [
            'merk_id' => $this->merk->id,
            'kualitas_id' => $this->grade->id,
        ]);
    }

    public function test_grade_is_shown_in_packing_props_and_flash_by_default(): void
    {
        $this->actingAs($this->user)
            ->get(route('scan.packing.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('tampilkan_grade', true)
                ->where('merks.0.kualitas.kualitas', 'FG'));

        $this->actingAs($this->user)
            ->post(route('scan.packing.store'), $this->payload())
            ->assertSessionHas('scan_detail.kualitas', 'FG');
    }

    public function test_duplicate_cardboard_qr_is_rejected_case_insensitively(): void
    {
        $this->actingAs($this->user)->post('/scan-packing', $this->payload())->assertSessionHasNoErrors();

        Produk::create(['qrcode' => 'DN00000002', 'nama' => 'Other Product', 'jenis' => 'Body', 'status_akhir' => 'OK']);

        $this->actingAs($this->user)
            ->post('/scan-packing', $this->payload(['qrcode_kardus' => 'pn1234567890abcde', 'qrcode_produk' => 'DN00000002']))
            ->assertSessionHasErrors('qrcode_kardus');

        $this->assertDatabaseCount('packing', 1);
        $this->assertDatabaseCount('packing_accessories', 1);
        $this->assertDatabaseCount('pergerakan_stok_aksesori', 1);
        $this->assertSame(9, $this->aksesoriSatu->fresh()->stok);
        $this->assertSame(20, $this->aksesoriDua->fresh()->stok);
    }

    public function test_brand_automatically_sets_its_own_grade(): void
    {
        $gradeLain = Kualitas::create(['kualitas' => 'AB']);
        $merkLain = Merk::create(['kualitas_id' => $gradeLain->id, 'merk' => 'Merk B']);

        $this->actingAs($this->user)
            ->post('/scan-packing', $this->payload([
                'merk_id' => $merkLain->id,
                'kualitas_id' => $this->grade->id,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('packing', [
            'merk_id' => $merkLain->id,
            'kualitas_id' => $gradeLain->id,
        ]);
    }

    public function test_invalid_qrs_and_missing_product_never_reduce_stock(): void
    {
        $invalid = [
            ['qrcode_kardus', ''],
            ['qrcode_kardus', 'PN1234567890ABCD'],
            ['qrcode_kardus', 'PN1234567890ABCDEF'],
            ['qrcode_kardus', 'XX1234567890ABCDE'],
            ['qrcode_kardus', 'PN1234567890ABCD-'],
            ['qrcode_kardus', 'PN1234567890ABCDEPN1234567890ABCDE'],
            ['qrcode_kardus', 'PN1234567890ABCDE'."\n".'DN00000001'],
            ['qrcode_produk', ''],
            ['qrcode_produk', 'DN0000001'],
            ['qrcode_produk', 'DN000000001'],
            ['qrcode_produk', 'DN0000000A'],
            ['qrcode_produk', 'XX00000001'],
            ['qrcode_produk', 'DN00000001DN00000001'],
            ['qrcode_produk', 'DN99999999'],
        ];

        foreach ($invalid as [$field, $value]) {
            $this->actingAs($this->user)->post('/scan-packing', $this->payload([$field => $value]))
                ->assertSessionHasErrors($field);
            $this->assertDatabaseCount('packing', 0);
            $this->assertDatabaseCount('packing_accessories', 0);
            $this->assertDatabaseCount('pergerakan_stok_aksesori', 0);
            $this->assertSame(10, $this->aksesoriSatu->fresh()->stok);
            $this->assertSame(20, $this->aksesoriDua->fresh()->stok);
        }
    }

    public function test_product_cannot_be_packed_into_another_cardboard(): void
    {
        $this->actingAs($this->user)->post('/scan-packing', $this->payload())->assertSessionHasNoErrors();
        $this->post('/scan-packing', $this->payload(['qrcode_kardus' => 'PN000000000000002']))
            ->assertSessionHasErrors('qrcode_produk');

        $this->assertDatabaseCount('packing', 1);
        $this->assertDatabaseCount('packing_accessories', 1);
        $this->assertDatabaseCount('pergerakan_stok_aksesori', 1);
        $this->assertSame(9, $this->aksesoriSatu->fresh()->stok);
        $this->assertSame(20, $this->aksesoriDua->fresh()->stok);
    }

    public function test_legacy_rows_keep_null_links_and_do_not_claim_existing_products(): void
    {
        foreach (['OLD-BOX-1', 'OLD-BOX-2'] as $qr) {
            Packing::create([
                'qrcode_kardus' => $qr,
                'jenis' => 'Body',
                'kualitas_id' => $this->grade->id,
                'merk_id' => $this->merk->id,
                'warna_id' => $this->warna->id,
                'gudang_id' => $this->gudang->id,
                'user_id' => $this->user->id,
            ]);
        }

        $this->actingAs($this->user)->post('/scan-packing', $this->payload())->assertSessionHasNoErrors();
        $this->assertSame(2, Packing::whereNull('produk_id')->count());
        $this->assertDatabaseCount('packing', 3);
    }

    public function test_database_unique_constraint_prevents_duplicate_product_links(): void
    {
        $this->actingAs($this->user)->post('/scan-packing', $this->payload())->assertSessionHasNoErrors();
        $attributes = Packing::firstOrFail()->getAttributes();
        unset($attributes['id']);
        $attributes['qrcode_kardus'] = 'PN000000000000002';

        $this->expectException(QueryException::class);
        DB::table('packing')->insert($attributes);
    }

    public function test_failure_after_stock_update_rolls_back_every_write(): void
    {
        PergerakanStokAksesori::creating(function () {
            throw ValidationException::withMessages(['accessories' => 'Simulated movement failure.']);
        });

        try {
            $this->actingAs($this->user)->post('/scan-packing', $this->payload())
                ->assertSessionHasErrors('accessories');
        } finally {
            PergerakanStokAksesori::flushEventListeners();
        }

        $this->assertDatabaseCount('packing', 0);
        $this->assertDatabaseCount('packing_accessories', 0);
        $this->assertDatabaseCount('pergerakan_stok_aksesori', 0);
        $this->assertSame(10, $this->aksesoriSatu->fresh()->stok);
        $this->assertSame(20, $this->aksesoriDua->fresh()->stok);
        $this->post('/scan-packing', $this->payload())->assertSessionHasNoErrors();
    }

    public function test_packing_without_accessory_is_ignored_when_server_derives_requirements(): void
    {
        $this->actingAs($this->user)
            ->post('/scan-packing', $this->payload(['accessories' => []]))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('packing_accessories', 1);
    }

    public function test_invalid_client_accessory_is_ignored_in_favor_of_fixed_body_requirement(): void
    {
        $this->actingAs($this->user)->post('/scan-packing', $this->payload([
            'accessories' => [['aksesori_id' => 999999, 'quantity' => 999]],
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('packing', 1);
        $this->assertDatabaseHas('packing_accessories', ['aksesori_id' => $this->aksesoriSatu->id, 'quantity' => 1]);
        $this->assertDatabaseCount('packing_accessories', 1);
        $this->assertDatabaseCount('pergerakan_stok_aksesori', 1);
        $this->assertSame(9, $this->aksesoriSatu->fresh()->stok);
        $this->assertSame(20, $this->aksesoriDua->fresh()->stok);
    }

    public function test_insufficient_stock_rolls_back_entire_packing_and_keeps_qr_available(): void
    {
        $this->aksesoriSatu->update(['stok' => 0]);
        $response = $this->actingAs($this->user)->post('/scan-packing', $this->payload());

        $response->assertSessionHasErrors('accessories');
        $this->assertDatabaseCount('packing', 0);
        $this->assertDatabaseCount('packing_accessories', 0);
        $this->assertDatabaseCount('pergerakan_stok_aksesori', 0);
        $this->assertSame(0, $this->aksesoriSatu->fresh()->stok);
        $this->assertSame(20, $this->aksesoriDua->fresh()->stok);

        $this->aksesoriSatu->update(['stok' => 1]);

        $this->actingAs($this->user)
            ->post('/scan-packing', $this->payload())
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('packing', ['qrcode_kardus' => 'PN1234567890ABCDE']);
    }

    public function test_tangki_uses_three_fixed_parts_and_ignores_client_selection(): void
    {
        $first = Aksesori::create(['aksesori' => 'PART-003848-IMP', 'part_number' => 'PART-003848-IMP', 'description' => 'Tangki 1', 'stok' => 1]);
        $third = Aksesori::create(['aksesori' => 'PART-003850-IMP', 'part_number' => 'PART-003850-IMP', 'description' => 'Tangki 3', 'stok' => 1]);

        $this->actingAs($this->user)->post('/scan-packing', $this->payload([
            'jenis' => 'Tangki',
            'accessories' => [['aksesori_id' => $this->aksesoriSatu->id, 'quantity' => 999]],
        ]))->assertSessionHasNoErrors()->assertSessionHas('scan_detail.total_aksesori', 3);

        $packing = Packing::firstOrFail();
        foreach ([$first, $this->aksesoriDua, $third] as $aksesori) {
            $this->assertDatabaseHas('packing_accessories', ['packing_id' => $packing->id, 'aksesori_id' => $aksesori->id, 'quantity' => 1]);
            $this->assertDatabaseHas('pergerakan_stok_aksesori', ['packing_id' => $packing->id, 'aksesori_id' => $aksesori->id, 'quantity' => 1]);
        }
        $this->assertDatabaseCount('packing_accessories', 3);
        $this->assertDatabaseCount('pergerakan_stok_aksesori', 3);
        $this->assertSame(0, $first->fresh()->stok);
        $this->assertSame(19, $this->aksesoriDua->fresh()->stok);
        $this->assertSame(0, $third->fresh()->stok);
        $this->assertSame(10, $this->aksesoriSatu->fresh()->stok);
    }

    public function test_missing_inactive_and_empty_required_parts_never_write_packing(): void
    {
        foreach (['missing', 'inactive', 'empty'] as $case) {
            if ($case === 'inactive') {
                $this->aksesoriSatu->update(['is_active' => false]);
            }
            if ($case === 'empty') {
                $this->aksesoriSatu->update(['is_active' => true, 'stok' => 0]);
            }

            $this->actingAs($this->user)->post('/scan-packing', $this->payload(['jenis' => $case === 'missing' ? 'Tangki' : 'Body']))
                ->assertSessionHasErrors('accessories');
            $this->assertDatabaseCount('packing', 0);
            $this->assertDatabaseCount('packing_accessories', 0);
            $this->assertDatabaseCount('pergerakan_stok_aksesori', 0);
            $this->assertSame(20, $this->aksesoriDua->fresh()->stok);
        }
    }

    public function test_tangki_late_out_of_stock_part_does_not_consume_other_parts(): void
    {
        $first = Aksesori::create(['aksesori' => 'PART-003848-IMP', 'part_number' => 'PART-003848-IMP', 'description' => 'Tangki 1', 'stok' => 1]);
        $third = Aksesori::create(['aksesori' => 'PART-003850-IMP', 'part_number' => 'PART-003850-IMP', 'description' => 'Tangki 3', 'stok' => 0]);

        $this->actingAs($this->user)->post('/scan-packing', $this->payload(['jenis' => 'Tangki']))
            ->assertSessionHasErrors('accessories');
        $this->assertDatabaseCount('packing', 0);
        $this->assertDatabaseCount('packing_accessories', 0);
        $this->assertDatabaseCount('pergerakan_stok_aksesori', 0);
        $this->assertSame(1, $first->fresh()->stok);
        $this->assertSame(20, $this->aksesoriDua->fresh()->stok);
        $this->assertSame(0, $third->fresh()->stok);
    }

    public function test_failure_during_tangki_second_stock_movement_rolls_back_all_parts(): void
    {
        $first = Aksesori::create(['aksesori' => 'PART-003848-IMP', 'part_number' => 'PART-003848-IMP', 'description' => 'Tangki 1', 'stok' => 2]);
        $third = Aksesori::create(['aksesori' => 'PART-003850-IMP', 'part_number' => 'PART-003850-IMP', 'description' => 'Tangki 3', 'stok' => 2]);
        $attempts = 0;
        PergerakanStokAksesori::creating(function () use (&$attempts) {
            if (++$attempts === 2) {
                throw ValidationException::withMessages(['accessories' => 'Simulated movement failure.']);
            }
        });

        try {
            $this->actingAs($this->user)->post('/scan-packing', $this->payload(['jenis' => 'Tangki']))
                ->assertSessionHasErrors('accessories');
        } finally {
            PergerakanStokAksesori::flushEventListeners();
        }

        $this->assertDatabaseCount('packing', 0);
        $this->assertDatabaseCount('packing_accessories', 0);
        $this->assertDatabaseCount('pergerakan_stok_aksesori', 0);
        $this->assertSame(2, $first->fresh()->stok);
        $this->assertSame(20, $this->aksesoriDua->fresh()->stok);
        $this->assertSame(2, $third->fresh()->stok);
    }
}
