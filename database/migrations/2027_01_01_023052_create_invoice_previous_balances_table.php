<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which earlier unpaid invoices an invoice listed when it was issued.
 *
 * A reference, not a charge: nothing here feeds an invoice's lines or totals,
 * so the money stays owed on the invoice that first billed it and is counted
 * once. `balance` is what was owing when the document was last captured; what
 * is owing now is always read from the earlier invoice itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_previous_balances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('previous_invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->decimal('balance', 14, 2);
            $table->timestamps();

            $table->unique(['invoice_id', 'previous_invoice_id'], 'invoice_previous_balances_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_previous_balances');
    }
};
