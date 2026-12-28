<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('reviews')) {
            Schema::create('reviews', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('appointment_id')->unique()->constrained('appointments')->cascadeOnDelete();
                $table->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete();
                $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
                $table->string('client_name', 120);
                $table->string('service_name', 200)->nullable();
                $table->unsignedTinyInteger('rating'); // 1 a 5 estrellas
                $table->text('comment')->nullable();
                $table->boolean('is_public')->default(true);
                $table->boolean('is_featured')->default(false);
                $table->timestamps();

                $table->index(['tenant_id', 'is_public', 'rating']);
                $table->index(['tenant_id', 'service_id', 'is_public']);
                $table->index(['tenant_id', 'is_featured', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
