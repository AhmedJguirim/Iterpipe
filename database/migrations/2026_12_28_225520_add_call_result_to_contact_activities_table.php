<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contact_activities', function (Blueprint $table) {
            $table->string('call_result', 20)->nullable();
        });
    }
};
