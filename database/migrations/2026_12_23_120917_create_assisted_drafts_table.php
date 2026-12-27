<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('assisted_drafts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('administrator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('booking');
            $table->longText('payload');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->index(['administrator_id', 'booking', 'updated_at']);
            $table->index('updated_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('assisted_drafts');
    }
};
