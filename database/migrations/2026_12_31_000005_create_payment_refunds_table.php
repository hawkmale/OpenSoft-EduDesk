<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_refunds', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('payment_id');
            $table->unsignedInteger('invoice_id');
            $table->unsignedBigInteger('amount_minor');
            $table->date('date');
            $table->string('refund_method', 64)->nullable();
            $table->string('reference')->nullable();
            $table->text('reason');
            $table->unsignedInteger('operator_id')->nullable();
            $table->string('idempotency_key')->unique();
            $table->timestamps();

            $table->foreign('payment_id')->references('id')->on('payments')->restrictOnDelete();
            $table->foreign('invoice_id')->references('id')->on('invoices')->restrictOnDelete();
            $table->foreign('operator_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['invoice_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_refunds');
    }
};
