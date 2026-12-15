<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Вага готової страви на ту саму закладку, що й base_weight_g.
 * У власних («Інд») стравах base_weight_g — сума сирих продуктів, тож кухня
 * не бачила, скільки має важити готовий бокс. Порожньо = не зважували.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dishes', function (Blueprint $table) {
            $table->unsignedInteger('ready_weight_g')->nullable()->after('base_weight_g');
        });
    }

    public function down(): void
    {
        Schema::table('dishes', function (Blueprint $table) {
            $table->dropColumn('ready_weight_g');
        });
    }
};
