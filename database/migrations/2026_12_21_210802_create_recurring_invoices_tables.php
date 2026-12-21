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
        Schema::create('recurring_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->noActionOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->noActionOnDelete();
            $table->foreignId('deal_id')->nullable()->constrained()->nullOnDelete();
            $table->string('currency', 3);
            $table->unsignedSmallInteger('payment_terms')->default(30);
            $table->decimal('default_tax_rate', 5, 2)->default(0);
            $table->string('tax_exempt_note', 500)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedSmallInteger('day_of_month');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->unsignedSmallInteger('max_invoices')->nullable();
            $table->unsignedInteger('invoices_created')->default(0);
            $table->date('next_issue_on');
            $table->timestamp('paused_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('organization_id');
            $table->index('contact_id');
            $table->index('company_id');
            $table->index('deal_id');
            $table->index('next_issue_on');
        });

        DB::statement('ALTER TABLE recurring_invoices ADD CONSTRAINT recurring_invoices_billed_party_check CHECK (num_nonnulls(company_id, contact_id) >= 1)');
        DB::statement('ALTER TABLE recurring_invoices ADD CONSTRAINT recurring_invoices_day_of_month_check CHECK (day_of_month BETWEEN 1 AND 31)');
        DB::statement('ALTER TABLE recurring_invoices ADD CONSTRAINT recurring_invoices_ends_on_check CHECK (ends_on IS NULL OR ends_on >= starts_on)');
        DB::statement('ALTER TABLE recurring_invoices ADD CONSTRAINT recurring_invoices_next_issue_on_check CHECK (next_issue_on >= starts_on)');
        DB::statement('ALTER TABLE recurring_invoices ADD CONSTRAINT recurring_invoices_max_invoices_check CHECK (max_invoices IS NULL OR max_invoices >= 1)');
        DB::statement('ALTER TABLE recurring_invoices ADD CONSTRAINT recurring_invoices_invoices_created_check CHECK (invoices_created >= 0)');
        DB::statement('ALTER TABLE recurring_invoices ADD CONSTRAINT recurring_invoices_payment_terms_check CHECK (payment_terms BETWEEN 0 AND 365)');
        DB::statement('ALTER TABLE recurring_invoices ADD CONSTRAINT recurring_invoices_default_tax_rate_range_check CHECK (default_tax_rate >= 0 AND default_tax_rate <= 100)');

        Schema::create('recurring_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recurring_invoice_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('description', 255);
            $table->decimal('quantity', 10, 2);
            $table->decimal('unit_price', 10, 2);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->timestamps();

            $table->unique(['recurring_invoice_id', 'position']);
            $table->index('organization_id');
        });

        DB::statement('ALTER TABLE recurring_invoice_lines ADD CONSTRAINT recurring_invoice_lines_quantity_positive_check CHECK (quantity > 0)');
        DB::statement('ALTER TABLE recurring_invoice_lines ADD CONSTRAINT recurring_invoice_lines_unit_price_not_negative_check CHECK (unit_price >= 0)');
        DB::statement('ALTER TABLE recurring_invoice_lines ADD CONSTRAINT recurring_invoice_lines_position_positive_check CHECK (position >= 1)');
        DB::statement('ALTER TABLE recurring_invoice_lines ADD CONSTRAINT recurring_invoice_lines_tax_rate_range_check CHECK (tax_rate >= 0 AND tax_rate <= 100)');

        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('recurring_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->date('recurring_period')->nullable();

            $table->unique(['recurring_invoice_id', 'recurring_period']);
        });

        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_recurring_period_present_check CHECK (recurring_invoice_id IS NULL OR recurring_period IS NOT NULL)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_recurring_period_month_check CHECK (recurring_period IS NULL OR extract(day from recurring_period) = 1)');
    }
};
