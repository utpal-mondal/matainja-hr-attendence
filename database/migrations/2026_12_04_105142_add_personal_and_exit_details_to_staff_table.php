<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->string('attendance_code', 50)->nullable()->unique()->after('employee_code');
            $table->date('date_of_birth')->nullable()->after('phone');
            $table->string('personal_email')->nullable()->after('date_of_birth');
            $table->text('present_address')->nullable()->after('personal_email');
            $table->text('permanent_address')->nullable()->after('present_address');
            $table->string('city', 100)->nullable()->after('permanent_address');
            $table->string('zip_code', 20)->nullable()->after('city');
            $table->foreignId('project_manager_id')->nullable()->after('manager_id')->constrained('staff')->nullOnDelete();
            $table->date('interview_date')->nullable()->after('project_manager_id');
            $table->time('interview_time')->nullable()->after('interview_date');
            $table->string('payment_mode', 20)->nullable()->after('employment_status');
            $table->date('release_date')->nullable()->after('payment_mode');
            $table->string('release_type', 20)->nullable()->after('release_date');
        });
    }

    public function down(): void
    {
        Schema::table('staff', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_manager_id');
            $table->dropUnique(['attendance_code']);
            $table->dropColumn([
                'attendance_code', 'date_of_birth', 'personal_email', 'present_address', 'permanent_address',
                'city', 'zip_code', 'interview_date', 'interview_time', 'payment_mode', 'release_date', 'release_type',
            ]);
        });
    }
};
