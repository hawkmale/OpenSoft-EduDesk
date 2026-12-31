<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_exceptions', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('attendance_id')->unique();
            $table->unsignedInteger('credit_account_id');
            $table->decimal('requested_quantity', 10, 2);
            $table->string('reason', 255);
            $table->string('status', 20)->default('open');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->foreign('attendance_id')->references('id')->on('attendances')->restrictOnDelete();
            $table->foreign('credit_account_id')->references('id')->on('credit_accounts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_exceptions');
    }
};
