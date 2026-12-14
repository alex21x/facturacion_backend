<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS restaurant');

        Schema::create('restaurant.kitchen_printers', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('name', 120);
            $table->string('kitchen_code', 40);
            $table->string('connection_type', 20)->default('NETWORK');
            $table->string('host', 255)->nullable();
            $table->unsignedInteger('port')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->timestampsTz();

            $table->index(['company_id', 'branch_id', 'kitchen_code']);
        });

        Schema::create('restaurant.product_kitchen_assignments', function (Blueprint $table): void {
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('printer_id');
            $table->string('kitchen_code', 40);
            $table->timestampsTz();

            $table->unique(['company_id', 'product_id']);
            $table->index(['company_id', 'printer_id']);
        });

        Schema::create('restaurant.print_jobs', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('document_id');
            $table->unsignedBigInteger('printer_id');
            $table->string('kitchen_code', 40);
            $table->json('payload');
            $table->string('status', 20)->default('QUEUED');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('available_at')->nullable();
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('printed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestampsTz();

            $table->unique(['company_id', 'document_id', 'printer_id']);
            $table->index(['company_id', 'branch_id', 'status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant.print_jobs');
        Schema::dropIfExists('restaurant.product_kitchen_assignments');
        Schema::dropIfExists('restaurant.kitchen_printers');
    }
};
