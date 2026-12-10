<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbound_emails', function (Blueprint $table) {
            $table->foreignId('quote_id')->nullable()->constrained()->nullOnDelete();
            $table->index('quote_id');
        });
    }
};
