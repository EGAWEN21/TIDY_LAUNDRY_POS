<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('reverses_payment_id')
                ->nullable()
                ->unique()
                ->after('id');
            $table->text('void_reason')->nullable()->after('payment_note');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('reverses_payment_id');
            $table->dropColumn('void_reason');
        });
    }
};
