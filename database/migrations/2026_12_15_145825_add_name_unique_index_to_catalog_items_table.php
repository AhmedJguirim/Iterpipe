<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE UNIQUE INDEX catalog_items_organization_id_lower_name_unique ON catalog_items (organization_id, lower(name)) WHERE deleted_at IS NULL');
    }
};
