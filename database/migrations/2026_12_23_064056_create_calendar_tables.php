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
        Schema::create('working_hours', function (Blueprint $table): void {
            $table->unsignedTinyInteger('weekday')->primary();
            $table->boolean('open');
            $table->string('starts', 5);
            $table->string('ends', 5);
        });

        Schema::create('calendar_blocks', function (Blueprint $table): void {
            $table->id();
            $table->date('first_date');
            $table->date('last_date')->nullable()->index();
            $table->boolean('weekly');
            $table->unsignedSmallInteger('start_minute');
            $table->unsignedSmallInteger('end_minute');
            $table->text('reason')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('calendar_blocks');
        Schema::dropIfExists('working_hours');
    }
};
