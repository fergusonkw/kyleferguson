<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Billing\Invoice;

/**
 * Records which earlier unpaid invoices an invoice tells the client about.
 *
 * The earlier invoices are linked, never copied in as lines. Each stays owed
 * on its own, so the new invoice's total, the receivables and the
 * small-supplier threshold all count the money once.
 *
 * A draft works its list out afresh every time it is read. Approval fixes the
 * list, so an issued invoice never starts naming invoices it did not name when
 * it was issued — only the balances move, as payments come in.
 */
final class InvoicePreviousBalances
{
    /**
     * Fix the list of earlier invoices. Call while the invoice is still a
     * draft, since that is when the list is worked out.
     */
    public function capture(Invoice $invoice): void
    {
        $invoice->linkedPreviousInvoices()->sync(
            $invoice->previousInvoices()->mapWithKeys(
                fn (Invoice $previous): array => [$previous->id => ['balance' => $previous->balanceDue()]],
            )->all(),
        );

        $invoice->unsetRelation('linkedPreviousInvoices');
    }

    /**
     * Bring the recorded balances up to date with the earlier invoices.
     *
     * @return bool whether any had moved, leaving the captured document out of date
     */
    public function refresh(Invoice $invoice): bool
    {
        $moved = false;

        foreach ($invoice->linkedPreviousInvoices()->get() as $previous) {
            $owing = $previous->amountStillOwed();

            if (bccomp($owing, (string) $previous->getRelation('pivot')->getAttribute('balance'), 2) !== 0) {
                $invoice->linkedPreviousInvoices()->updateExistingPivot($previous->id, ['balance' => $owing]);
                $moved = true;
            }
        }

        $invoice->unsetRelation('linkedPreviousInvoices');

        return $moved;
    }
}
