<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_packages', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->decimal('credits', 10, 2);
            $table->unsignedBigInteger('price_minor');
            $table->unsignedInteger('validity_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('credit_accounts', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('course_id');
            // A cached balance for fast reads. The transaction ledger remains the audit source of truth.
            $table->decimal('balance', 10, 2)->default(0);
            $table->timestamps();

            $table->unique(['student_id', 'course_id']);
            $table->foreign('student_id')->references('id')->on('students')->restrictOnDelete();
            $table->foreign('course_id')->references('id')->on('courses')->restrictOnDelete();
        });

        Schema::create('credit_transactions', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('credit_account_id');
            $table->unsignedInteger('credit_package_id')->nullable();
            $table->string('type', 32);
            // Positive quantities add credit; negative quantities consume it.
            $table->decimal('quantity', 10, 2);
            $table->decimal('balance_after', 10, 2);
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('idempotency_key', 100)->unique();
            $table->unsignedInteger('reversal_of_id')->nullable()->unique();
            $table->unsignedInteger('operator_id')->nullable();
            $table->string('note', 1000)->nullable();
            $table->timestamps();

            $table->foreign('credit_account_id')->references('id')->on('credit_accounts')->restrictOnDelete();
            $table->foreign('credit_package_id')->references('id')->on('credit_packages')->restrictOnDelete();
            $table->foreign('reversal_of_id')->references('id')->on('credit_transactions')->restrictOnDelete();
            $table->foreign('operator_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['source_type', 'source_id']);
            $table->index(['credit_account_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_transactions');
        Schema::dropIfExists('credit_accounts');
        Schema::dropIfExists('credit_packages');
    }
};
