<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_transfers', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('from_student_id');
            $table->unsignedInteger('to_student_id');
            $table->unsignedInteger('course_id');
            $table->unsignedInteger('from_credit_account_id');
            $table->unsignedInteger('to_credit_account_id');
            $table->decimal('quantity', 10, 2);
            $table->string('idempotency_key', 90)->unique();
            $table->unsignedInteger('transfer_out_transaction_id')->nullable()->unique();
            $table->unsignedInteger('transfer_in_transaction_id')->nullable()->unique();
            $table->unsignedInteger('transfer_out_reversal_transaction_id')->nullable()->unique();
            $table->unsignedInteger('transfer_in_reversal_transaction_id')->nullable()->unique();
            $table->string('reversal_idempotency_key', 90)->nullable()->unique();
            $table->timestamp('reversed_at')->nullable();
            $table->unsignedInteger('operator_id')->nullable();
            $table->string('note', 1000)->nullable();
            $table->timestamps();

            $table->foreign('from_student_id')->references('id')->on('students')->restrictOnDelete();
            $table->foreign('to_student_id')->references('id')->on('students')->restrictOnDelete();
            $table->foreign('course_id')->references('id')->on('courses')->restrictOnDelete();
            $table->foreign('from_credit_account_id')->references('id')->on('credit_accounts')->restrictOnDelete();
            $table->foreign('to_credit_account_id')->references('id')->on('credit_accounts')->restrictOnDelete();
            $table->foreign('transfer_out_transaction_id')->references('id')->on('credit_transactions')->restrictOnDelete();
            $table->foreign('transfer_in_transaction_id')->references('id')->on('credit_transactions')->restrictOnDelete();
            $table->foreign('transfer_out_reversal_transaction_id')->references('id')->on('credit_transactions')->restrictOnDelete();
            $table->foreign('transfer_in_reversal_transaction_id')->references('id')->on('credit_transactions')->restrictOnDelete();
            $table->foreign('operator_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['course_id', 'created_at']);
            $table->index(['from_student_id', 'created_at']);
            $table->index(['to_student_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_transfers');
    }
};
