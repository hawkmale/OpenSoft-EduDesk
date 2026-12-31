<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_transactions', function (Blueprint $table): void {
            $table->string('package_name_snapshot')->nullable()->after('credit_package_id');
            $table->unsignedBigInteger('package_price_minor')->nullable()->after('package_name_snapshot');
            $table->string('package_currency_code', 3)->nullable()->after('package_price_minor');
        });
    }

    public function down(): void
    {
        Schema::table('credit_transactions', function (Blueprint $table): void {
            $table->dropColumn([
                'package_name_snapshot',
                'package_price_minor',
                'package_currency_code',
            ]);
        });
    }
};
