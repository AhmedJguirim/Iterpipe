<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('catalog_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('description', 255)->nullable();
            $table->decimal('unit_price', 10, 2);
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('organization_id');
        });

        DB::statement('ALTER TABLE catalog_items ADD CONSTRAINT catalog_items_unit_price_not_negative_check CHECK (unit_price >= 0)');
        DB::statement('ALTER TABLE catalog_items ADD CONSTRAINT catalog_items_tax_rate_range_check CHECK (tax_rate IS NULL OR (tax_rate >= 0 AND tax_rate <= 100))');
    }
};
