<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('tools', function (Blueprint $table) {
            $table->decimal('deposit', 8, 2);
            $table->index('status');
        });
        DB::table('tools')->where('price', '>', 100)->update(['deposit' => 20]);
    }

    public function down(): void
    {
        Schema::table('tools', function (Blueprint $table) {
            $table->dropColumn('deposit');
        });
    }
};
