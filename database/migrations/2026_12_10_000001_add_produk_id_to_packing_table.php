<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packing', function (Blueprint $table) {
            $table->foreignId('produk_id')->nullable()->unique()->constrained('produk')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('packing', function (Blueprint $table) {
            $table->dropForeign('packing_produk_id_foreign');
            $table->dropUnique('packing_produk_id_unique');
            $table->dropColumn('produk_id');
        });
    }
};
