@php
    $money = fn ($v): string => ($v < 0 ? '−$' : '$').number_format(abs((float) $v), 2);
    // Earlier invoices still owed are asked for alongside this one, but shown
    // apart from it: they are not part of its total.
    $previousBalance = $invoice->previousBalance();
    $hasPrevious = bccomp($previousBalance, '0.00', 2) === 1;
    $amountDue = $hasPrevious ? $invoice->totalDue() : $invoice->total;
    $firstName = trim(explode(' ', trim((string) ($invoice->client_snapshot['contact_name'] ?? '')))[0] ?? '');
    // Built here rather than with @if/@else inline: Blade will not compile a
    // directive that a word character butts against, so `here@else` would pass
    // straight through into the sent mail as literal text.
    $greeting = $firstName !== '' ? $firstName.', here' : 'Here';
    // The client message is printed raw below. This part is plain text, and
    // escaping would turn every apostrophe in it into &#039;.
@endphp
Invoice {{ $invoice->invoice_number }} from {{ $businessName }}

{{ $greeting }} is invoice {{ $invoice->invoice_number }} for {{ $periodLabel }}. The PDF is attached.
@if(filled($clientMessage ?? null))

{!! $clientMessage !!}
@endif

AMOUNT DUE{{ $invoice->due_on ? ' BY '.strtoupper($invoice->due_on->format('F j, Y')) : '' }}
{{ $money($amountDue) }} {{ $invoice->issue_currency }}

Billed to:      {{ $clientName }}
Billing period: {{ $periodLabel }}
@if($invoice->due_on)
Payment due:    {{ $invoice->due_on->format('F j, Y') }}
@endif
@if($hasPrevious)
This invoice:   {{ $money($invoice->balanceDue()) }} {{ $invoice->issue_currency }}
Previous owing: {{ $money($previousBalance) }} {{ $invoice->issue_currency }}
Total due:      {{ $money($amountDue) }} {{ $invoice->issue_currency }}
@else
Total:          {{ $money($invoice->total) }} {{ $invoice->issue_currency }}
@endif

View online: {{ $hostedUrl }}

Please reference {{ $invoice->invoice_number }} with payment.
@if($contactEmail)
Questions? Reply to this email or write to {{ $contactEmail }}.
@endif
@if(filled($invoice->late_fee_terms_snapshot))

{{ $invoice->late_fee_terms_snapshot }}
@endif

— {{ $businessName }}
