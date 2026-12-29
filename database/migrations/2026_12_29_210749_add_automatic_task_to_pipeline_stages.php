<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pipeline_stages', function (Blueprint $table) {
            $table->string('task_title')->nullable();
            $table->string('task_type', 20)->default('follow_up');
            $table->unsignedSmallInteger('task_due_in_days')->default(3);
        });

        DB::statement('ALTER TABLE pipeline_stages ADD CONSTRAINT pipeline_stages_task_due_in_days_check CHECK (task_due_in_days BETWEEN 1 AND 365)');

        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('created_by_stage_id')->nullable()->constrained('pipeline_stages')->nullOnDelete();
        });
    }
};
