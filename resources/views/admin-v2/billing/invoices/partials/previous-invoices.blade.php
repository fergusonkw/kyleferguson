{{-- Earlier invoices this one reminds the client of. Kept out of the Lines card
     because they are not charges on this invoice. --}}
<x-admin-v2.card title="Previous unpaid invoices" class="mt-5">
    <p class="text-sm text-default-500 mb-3">
        Shown to the client for reference and added to the amount they are asked to pay.
        Not part of this invoice's total.
    </p>

    <div class="overflow-x-auto">
        <table class="table w-full">
            <thead>
                <tr>
                    <th>Invoice</th>
                    <th>Due</th>
                    <th class="text-end">Billed</th>
                    <th class="text-end">Paid</th>
                    <th class="text-end">Owing</th>
                </tr>
            </thead>
            <tbody>
                @foreach($previousInvoices as $previous)
                    <tr>
                        <td>
                            <a href="{{ route('admin.billing.invoices.show', $previous) }}" class="font-medium text-primary">{{ $previous->invoice_number }}</a>
                            <span class="text-xs text-default-400">{{ \App\Services\Billing\BillingPeriod::label($previous->period) }}</span>
                        </td>
                        <td>{{ $previous->due_on?->format('M j, Y') ?? '—' }}</td>
                        <td class="text-end">{{ $money($previous->total) }}</td>
                        <td class="text-end">{{ $money($previous->amountPaid()) }}</td>
                        <td class="text-end font-medium">{{ $money($previous->balanceDue()) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="4" class="text-end text-default-500">Previous balance</td>
                    <td class="text-end font-medium">{{ $money($invoice->previousBalance()) }}</td>
                </tr>
                <tr>
                    <td colspan="4" class="text-end font-semibold">Total due, with this invoice</td>
                    <td class="text-end font-semibold">{{ $money($invoice->totalDue()) }} {{ $invoice->issue_currency }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
</x-admin-v2.card>
