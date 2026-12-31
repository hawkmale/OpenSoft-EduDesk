<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_credit_states', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('attendance_id')->unique();
            $table->unsignedInteger('active_transaction_id')->nullable();
            $table->timestamps();

            // Keep the attendance and its financial link available for audit.
            $table->foreign('attendance_id')->references('id')->on('attendances')->restrictOnDelete();
            $table->foreign('active_transaction_id')->references('id')->on('credit_transactions')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_credit_states');
    }
};
