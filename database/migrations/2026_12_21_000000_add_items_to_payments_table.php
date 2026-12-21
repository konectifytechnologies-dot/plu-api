<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('payments', 'items')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->json('items')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payments', 'items')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropColumn('items');
            });
        }
    }
};
