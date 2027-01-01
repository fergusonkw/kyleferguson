<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Billing;

use App\Enums\Billing\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\StorePaymentRequest;
use App\Models\Billing\Invoice;
use App\Models\Billing\Payment;
use App\Services\Billing\PaymentRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Throwable;

final class PaymentController extends Controller
{
    public function __construct(private readonly PaymentRecorder $recorder) {}

    public function store(StorePaymentRequest $request, Invoice $invoice): JsonResponse
    {
        $validated = $request->validated();

        $details = [
            'invoice' => $invoice,
            'amount' => (string) $validated['amount'],
            'method' => PaymentMethod::from($validated['method']),
            'receivedAt' => Carbon::parse($validated['received_at']),
            'reference' => $validated['reference'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'recordedBy' => $request->user(),
        ];

        try {
            $payments = $request->boolean('oldest_first')
                ? $this->recorder->recordOldestFirst(...$details)
                : collect([$this->recorder->record(...$details)]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $fresh = $invoice->fresh();

        return response()->json([
            'success' => true,
            'message' => $this->recordedMessage($fresh, $payments),
            'status' => $fresh->status->value,
            'balance' => $fresh->balanceDue(),
        ]);
    }

    public function destroy(Request $request, Invoice $invoice, Payment $payment): JsonResponse
    {
        $this->authorize('recordPayment', $invoice);

        if ($payment->invoice_id !== $invoice->id) {
            return response()->json(['success' => false, 'message' => 'That payment belongs to another invoice.'], 404);
        }

        try {
            $this->recorder->void(
                payment: $payment,
                reason: $request->string('reason')->trim()->value() ?: null,
                voidedBy: $request->user(),
            );
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $fresh = $invoice->fresh();

        return response()->json([
            'success' => true,
            'message' => 'Payment voided. Invoice is now '.$fresh->status->label().'.',
        ]);
    }

    /**
     * @param  Collection<int, Payment>  $payments
     */
    private function recordedMessage(Invoice $invoice, Collection $payments): string
    {
        // Spelled out whenever any of it went to an earlier invoice, since
        // that money does not show on the page the operator is looking at.
        if ($payments->every(fn (Payment $payment): bool => $payment->invoice_id === $invoice->id)) {
            return 'Payment recorded. Invoice is now '.$invoice->status->label().'.';
        }

        return 'Payment recorded: '.$payments
            ->map(fn (Payment $payment): string => sprintf(
                '$%s to %s',
                number_format((float) $payment->amount, 2),
                $payment->invoice->invoice_number,
            ))
            ->implode(', ').'.';
    }
}
