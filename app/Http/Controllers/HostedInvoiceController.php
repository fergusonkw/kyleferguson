<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Billing\Invoice;
use App\Services\Billing\InvoicePdfRenderer;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The client-facing invoice, reached by an unguessable token in the emailed
 * link. No login: asking a client to create an account to read an invoice is a
 * good way not to get paid.
 *
 * Only approved and issued invoices resolve. A draft or a voided invoice
 * returns 404 rather than a "not available" page, so a leaked link cannot even
 * confirm that an invoice exists for that token.
 */
final class HostedInvoiceController extends Controller
{
    /**
     * The token is the URL, so the URL must not travel. Without this, any
     * link a template ever grows — a business's website in the footer — hands
     * the full address, token included, to that site in the Referer header.
     */
    private const REFERRER_POLICY = ['Referrer-Policy' => 'no-referrer'];

    public function __construct(private readonly InvoicePdfRenderer $pdf) {}

    public function show(string $token): Response
    {
        $invoice = $this->resolve($token);

        // The same render that produces the PDF, so the page a client reads
        // and the document they download cannot disagree.
        return response($this->pdf->html($invoice, [
            'banner' => $this->banner($invoice),
            'downloadUrl' => route('invoices.hosted.pdf', $token),
        ]))->withHeaders(self::REFERRER_POLICY);
    }

    public function pdf(string $token): StreamedResponse
    {
        $invoice = $this->resolve($token);

        // The current copy, not the one captured at issue: a client
        // downloading after paying should get a document that says so.
        $contents = $this->pdf->pdf($invoice);

        return response()->streamDownload(
            fn () => print ($contents),
            $this->pdf->downloadFilename($invoice),
            ['Content-Type' => 'application/pdf', ...self::REFERRER_POLICY],
        );
    }

    private function resolve(string $token): Invoice
    {
        $invoice = Invoice::query()
            ->where('hosted_view_token', $token)
            ->with(['topLevelLines.children', 'payments', 'business', 'client'])
            ->firstOrFail();

        abort_unless($invoice->status->hasLiveClientLink(), 404);

        return $invoice;
    }

    /**
     * The payment banner, which speaks for this invoice alone, plus a word on
     * anything still owed from earlier ones — "Paid in full" over a page that
     * asks for money would otherwise read as a contradiction.
     *
     * @return array{tone: string, message: string}|null
     */
    private function banner(Invoice $invoice): ?array
    {
        $banner = $this->paymentBanner($invoice);

        // Whatever was paid here beyond this invoice's own total counts
        // towards the earlier ones.
        $earlier = $invoice->isOverpaid() ? $invoice->totalDue() : $invoice->previousBalance();

        if ($banner === null || bccomp($earlier, '0.00', 2) !== 1) {
            return $banner;
        }

        $banner['message'] .= sprintf(
            ' $%s %s is still owing from earlier invoices.',
            number_format((float) $earlier, 2),
            $invoice->issue_currency,
        );

        return $banner;
    }

    /**
     * What the client should be told about where their payment stands.
     *
     * @return array{tone: string, message: string}|null
     */
    private function paymentBanner(Invoice $invoice): ?array
    {
        $paid = $invoice->amountPaid();

        if (bccomp($paid, '0.00', 2) !== 1) {
            return $invoice->due_on !== null && $invoice->due_on->isPast()
                ? ['tone' => 'overdue', 'message' => 'This invoice was due on '.$invoice->due_on->format('F j, Y').'.']
                : null;
        }

        /** @var Carbon|null $lastPayment */
        $lastPayment = $invoice->payments->max('received_at');

        if (bccomp($paid, $invoice->total, 2) >= 0) {
            return [
                'tone' => 'paid',
                'message' => 'Paid in full'.($lastPayment !== null ? ' on '.$lastPayment->format('F j, Y') : '').'. Thank you.',
            ];
        }

        return [
            'tone' => 'partial',
            'message' => sprintf(
                'Partial payment of $%s received%s. Balance due: $%s %s.',
                number_format((float) $paid, 2),
                $lastPayment !== null ? ' on '.$lastPayment->format('F j, Y') : '',
                number_format((float) $invoice->balanceDue(), 2),
                $invoice->issue_currency,
            ),
        ];
    }
}
