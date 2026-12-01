<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Work-from-home days an employee may take in a year, set by HR / Super
     * Admin (the company-wide WFH weekday is not counted against it).
     */
    public function up(): void
    {
        Schema::create('wfh_allowances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('staff_id')->constrained('staff')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->decimal('days', 5, 1)->default(0);
            $table->timestamps();
            $table->unique(['staff_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wfh_allowances');
    }
};
