<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_package_sales', function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('invoice_id');
            $table->unsignedInteger('invoice_detail_id')->unique();
            $table->unsignedInteger('credit_package_id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('course_id');
            $table->string('package_name_snapshot');
            $table->decimal('credits_snapshot', 10, 2);
            $table->unsignedBigInteger('price_minor_snapshot');
            $table->string('currency_code_snapshot', 3);
            $table->string('status', 24)->default('pending');
            $table->unsignedInteger('credit_transaction_id')->nullable()->unique();
            $table->text('review_note')->nullable();
            $table->timestamps();

            $table->foreign('invoice_id')->references('id')->on('invoices')->restrictOnDelete();
            $table->foreign('invoice_detail_id')->references('id')->on('invoice_details')->restrictOnDelete();
            $table->foreign('credit_package_id')->references('id')->on('credit_packages')->restrictOnDelete();
            $table->foreign('student_id')->references('id')->on('students')->restrictOnDelete();
            $table->foreign('course_id')->references('id')->on('courses')->restrictOnDelete();
            $table->foreign('credit_transaction_id')->references('id')->on('credit_transactions')->restrictOnDelete();
            $table->index(['invoice_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_package_sales');
    }
};
