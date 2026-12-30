<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('momo_checkouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('stock_type_id');
            $table->json('details');
            $table->unsignedInteger('amount');
            $table->string('environment');
            $table->string('status')->default('draft');
            $table->string('phone')->nullable();
            $table->string('transaction_id')->nullable()->unique();
            $table->unsignedBigInteger('sale_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('momo_checkouts');
    }
};
