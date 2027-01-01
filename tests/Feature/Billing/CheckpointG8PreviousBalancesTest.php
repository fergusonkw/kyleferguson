<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Billing\InvoiceDocumentReason;
use App\Enums\Billing\InvoiceLineType;
use App\Enums\Billing\InvoiceStatus;
use App\Enums\Billing\PaymentMethod;
use App\Mail\Billing\ClientInvoiceMail;
use App\Models\Billing\Business;
use App\Models\Billing\Client;
use App\Models\Billing\FxRate;
use App\Models\Billing\Invoice;
use App\Models\Billing\InvoiceLine;
use App\Services\Billing\InvoiceApprover;
use App\Services\Billing\InvoiceBuilder;
use App\Services\Billing\InvoicePdfRenderer;
use App\Services\Billing\InvoiceResender;
use App\Services\Billing\PaymentRecorder;
use App\Services\Billing\ReceivablesReporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\LaravelPdf\Facades\Pdf;
use Tests\TestCase;

/**
 * Earlier unpaid invoices on a new one: asked for, never charged again.
 *
 * The new invoice points at the earlier ones and adds what they still owe to
 * the amount it asks for. Its own total never includes them, so nothing that
 * sums invoices can count the same money twice.
 */
final class CheckpointG8PreviousBalancesTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Mail::fake();
        Pdf::fake();

        $this->business = Business::factory()->create();
        $this->client = Client::factory()->for($this->business)->create(['billing_currency' => 'CAD']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function templates(): array
    {
        return [
            'default' => ['admin-v2.billing.invoices.templates.default'],
            'tracker pull' => ['admin-v2.billing.invoices.templates.tracker-pull'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function emailTemplates(): array
    {
        return [
            'default' => ['emails.invoices.default'],
            'tracker pull' => ['emails.invoices.tracker-pull'],
        ];
    }

    public function test_an_unpaid_invoice_is_asked_for_without_joining_the_new_total(): void
    {
        $this->sent('2026-07', 300);
        $august = $this->draft('2026-08', 200);

        $this->approve($august);

        $this->assertSame('200.00', $august->total);
        $this->assertSame('200.00', $august->balanceDue());
        $this->assertSame('300.00', $august->previousBalance());
        $this->assertSame('500.00', $august->totalDue());
        $this->assertSame(1, $august->lines()->count());
    }

    public function test_a_partial_payment_leaves_only_the_remainder_owing(): void
    {
        $july = $this->sent('2026-07', 300);
        $this->pay($july, '120.50');

        $august = $this->approve($this->draft('2026-08', 200));

        $this->assertSame('179.50', $august->previousBalance());
        $this->assertSame('379.50', $august->totalDue());
    }

    public function test_a_voided_payment_is_owed_again(): void
    {
        $july = $this->sent('2026-07', 300);
        $payment = app(PaymentRecorder::class)->record($july, '120.00', PaymentMethod::ETransfer);
        $august = $this->approve($this->draft('2026-08', 200));

        app(PaymentRecorder::class)->void($payment);

        $this->assertSame('300.00', $august->fresh()->previousBalance());
    }

    public function test_months_of_arrears_are_each_counted_once(): void
    {
        // August already listed July. September must add each one's own
        // balance, not August's total due.
        $this->sent('2026-07', 300);
        $this->markSent($this->approve($this->draft('2026-08', 200)));

        $september = $this->approve($this->draft('2026-09', 100));

        $this->assertSame('500.00', $september->previousBalance());
        $this->assertSame('600.00', $september->totalDue());
    }

    public function test_receivables_count_the_money_once(): void
    {
        $this->sent('2026-07', 300);
        $this->markSent($this->approve($this->draft('2026-08', 200)));

        $owed = app(ReceivablesReporter::class)->outstandingInvoices($this->business->id);

        $this->assertSame(500.0, $owed->sum(fn (Invoice $invoice): float => (float) $invoice->balanceDue()));
    }

    public function test_only_what_the_client_has_been_sent_and_still_owes_is_listed(): void
    {
        $this->sent('2026-01', 10, InvoiceStatus::Paid, paid: '10.00');
        $this->sent('2026-02', 20, InvoiceStatus::Void);
        $this->sent('2026-03', 30, InvoiceStatus::Approved);
        $this->draft('2026-04', 40);
        $this->sent('2026-05', 50)->update(['issue_currency' => 'USD']);
        $this->sent('2026-09', 90);
        $owed = $this->sent('2026-06', 60);

        $other = Client::factory()->for($this->business)->create();
        Invoice::factory()->for($this->business)->for($other)->forPeriod('2026-06')->withTotal(70)->sent()->create();

        $draft = $this->draft('2026-08', 200);

        $this->assertSame([$owed->id], $draft->previousInvoices()->pluck('id')->all());
    }

    public function test_a_draft_follows_payments_as_they_arrive(): void
    {
        $july = $this->sent('2026-07', 300);
        $draft = $this->draft('2026-08', 200);

        $this->assertSame('300.00', $draft->previousBalance());

        $this->pay($july, '300.00');

        $this->assertSame('0.00', $draft->previousBalance());
    }

    public function test_an_issued_invoice_never_gains_an_earlier_one(): void
    {
        $august = $this->approve($this->draft('2026-08', 200));

        $this->sent('2026-07', 300);

        $this->assertSame('0.00', $august->fresh()->previousBalance());
    }

    public function test_voiding_an_earlier_invoice_takes_it_off_what_is_asked_for(): void
    {
        $july = $this->sent('2026-07', 300);
        $august = $this->approve($this->draft('2026-08', 200));

        app(InvoiceApprover::class)->void($july);

        $this->assertSame('200.00', $august->fresh()->totalDue());
    }

    public function test_a_past_invoice_lists_nothing(): void
    {
        $this->sent('2026-07', 300);
        $past = $this->draft('2026-08', 200);
        $past->forceFill(['is_historical' => true])->save();

        app(InvoiceApprover::class)->recordPastIssue($past, now()->subDay());

        $this->assertSame('0.00', $past->fresh()->previousBalance());
    }

    public function test_settling_everything_on_the_new_invoice_still_nets_to_nothing(): void
    {
        // Not how it should be recorded, but the surplus becomes a credit and
        // the earlier balance stays, so the client is asked for neither twice.
        $this->sent('2026-07', 300);
        $august = $this->markSent($this->approve($this->draft('2026-08', 200)));
        $this->pay($august, '500.00');

        $this->assertSame('0.00', $august->fresh()->totalDue());

        FxRate::factory()->pair('USD', 'CAD')->forPeriod('2026-09')->withRate(1.35)->create();
        $this->draft('2026-09', 100);
        $september = app(InvoiceBuilder::class)->build($this->client, '2026-09');

        $this->assertSame('-200.00', $september->total);
        $this->assertSame('100.00', $september->totalDue());
    }

    #[DataProvider('templates')]
    public function test_the_document_shows_the_breakdown(string $template): void
    {
        $this->business->update(['invoice_template_view' => $template]);
        $july = $this->sent('2026-07', 300);
        $this->pay($july, '120.00');
        $august = $this->approve($this->draft('2026-08', 200));

        $html = app(InvoicePdfRenderer::class)->html($august);

        $this->assertStringContainsString('listed for reference, not charged again', $html);
        $this->assertMatchesRegularExpression(
            '/'.preg_quote($july->invoice_number, '/').' \(Jul 2026\).*\$300\.00.*\$120\.00.*\$180\.00.*Subtotal.*\$200\.00.*This invoice.*\$200\.00.*Previous balance.*\$180\.00.*Total Due.*\$380\.00/si',
            $html,
        );
    }

    #[DataProvider('templates')]
    public function test_a_client_who_owes_nothing_sees_no_mention_of_it(string $template): void
    {
        $this->business->update(['invoice_template_view' => $template]);
        $august = $this->approve($this->draft('2026-08', 200));

        $html = app(InvoicePdfRenderer::class)->html($august);

        $this->assertStringNotContainsString('listed for reference', $html);
        $this->assertStringNotContainsString('Previous balance', $html);
    }

    #[DataProvider('emailTemplates')]
    public function test_the_email_asks_for_the_total_due(string $template): void
    {
        $this->business->update(['email_template_view' => $template]);
        $this->sent('2026-07', 300);
        $august = $this->approve($this->draft('2026-08', 200));

        $mail = new ClientInvoiceMail($august);

        $mail->assertSeeInHtml('$500.00');
        $mail->assertSeeInHtml('Previous unpaid invoices');
        $mail->assertSeeInText('This invoice:   $200.00 CAD');
        $mail->assertSeeInText('Previous owing: $300.00 CAD');
        $mail->assertSeeInText('Total due:      $500.00 CAD');
    }

    #[DataProvider('emailTemplates')]
    public function test_the_email_is_unchanged_when_nothing_earlier_is_owed(string $template): void
    {
        $this->business->update(['email_template_view' => $template]);
        $mail = new ClientInvoiceMail($this->approve($this->draft('2026-08', 200)));

        $mail->assertDontSeeInHtml('Previous unpaid invoices');
        $mail->assertSeeInText('Total:          $200.00 CAD');
        $mail->assertDontSeeInText('Previous owing');
    }

    public function test_a_payment_between_approval_and_sending_updates_what_goes_out(): void
    {
        $july = $this->sent('2026-07', 300);
        $august = $this->approve($this->draft('2026-08', 200));
        $this->pay($july, '300.00');

        $this->actingAs($this->createAdmin())
            ->postJson(route('admin.billing.invoices.sent', $august))
            ->assertOk();

        $document = $august->issuedDocument()->firstOrFail();
        $this->assertSame(InvoiceDocumentReason::BalanceChanged, $document->reason);
        $this->assertStringNotContainsString('Previous Balance', $document->html);
        $this->assertSame(2, $august->documents()->count());
    }

    public function test_sending_with_nothing_changed_keeps_the_approved_document(): void
    {
        $this->sent('2026-07', 300);
        $august = $this->approve($this->draft('2026-08', 200));

        $this->actingAs($this->createAdmin())
            ->postJson(route('admin.billing.invoices.sent', $august))
            ->assertOk();

        $this->assertSame(1, $august->documents()->count());
    }

    public function test_a_resend_carries_current_balances_and_keeps_the_first_record(): void
    {
        $july = $this->sent('2026-07', 300);
        $august = $this->markSent($this->approve($this->draft('2026-08', 200)));
        $this->pay($july, '100.00');

        app(InvoiceResender::class)->resend($august, 'client@example.test', null);

        [$first, $second] = $august->documents()->get()->all();
        $this->assertStringContainsString('$500.00', $first->html);
        $this->assertStringContainsString('$400.00', $second->html);
        $this->assertDatabaseHas('invoice_previous_balances', [
            'invoice_id' => $august->id,
            'previous_invoice_id' => $july->id,
            'balance' => 200,
        ]);
    }

    public function test_the_client_page_does_not_say_paid_in_full_and_leave_it_there(): void
    {
        $this->sent('2026-07', 300);
        $august = $this->markSent($this->approve($this->draft('2026-08', 200)));
        $this->pay($august, '200.00');

        $this->get(route('invoices.hosted.show', $august->hosted_view_token))
            ->assertOk()
            ->assertSee('Paid in full')
            ->assertSee('$300.00 CAD is still owing from earlier invoices.');
    }

    public function test_the_operator_sees_the_earlier_invoices_apart_from_the_total(): void
    {
        $july = $this->sent('2026-07', 300);
        $august = $this->markSent($this->approve($this->draft('2026-08', 200)));

        $this->actingAs($this->createAdmin())
            ->get(route('admin.billing.invoices.show', $august))
            ->assertOk()
            ->assertSee('Previous unpaid invoices')
            ->assertSee(route('admin.billing.invoices.show', $july))
            ->assertSee('$500.00 CAD')
            ->assertSee('Apply to the oldest invoice first');
    }

    public function test_one_transfer_settles_the_oldest_invoices_first(): void
    {
        $june = $this->sent('2026-06', 75);
        $july = $this->sent('2026-07', 300);
        $this->pay($july, '120.00');
        $august = $this->markSent($this->approve($this->draft('2026-08', 200)));

        $this->postPayment($august, '455.00')
            ->assertOk()
            ->assertJsonPath('message', "Payment recorded: \$75.00 to {$june->invoice_number}, \$180.00 to {$july->invoice_number}, \$200.00 to {$august->invoice_number}.");

        foreach ([$june, $july, $august] as $invoice) {
            $this->assertSame(InvoiceStatus::Paid, $invoice->fresh()->status);
            $this->assertSame('0.00', $invoice->fresh()->balanceDue());
        }

        $part = $june->payments()->sole();
        $this->assertSame('ETR-9', $part->reference);
        $this->assertStringContainsString("Part of one \$455.00 payment split across {$june->invoice_number}, {$july->invoice_number}, {$august->invoice_number}.", $part->notes);
    }

    public function test_a_short_payment_stops_where_it_runs_out(): void
    {
        $june = $this->sent('2026-06', 75);
        $july = $this->sent('2026-07', 300);
        $august = $this->markSent($this->approve($this->draft('2026-08', 200)));

        $this->postPayment($august, '100.00')->assertOk();

        $this->assertSame(InvoiceStatus::Paid, $june->fresh()->status);
        $this->assertSame('275.00', $july->fresh()->balanceDue());
        $this->assertSame(InvoiceStatus::PartiallyPaid, $july->fresh()->status);
        $this->assertSame(0, $august->payments()->count());
        $this->assertSame('475.00', $august->fresh()->totalDue());
    }

    public function test_a_surplus_stays_on_the_invoice_it_was_entered_on(): void
    {
        $july = $this->sent('2026-07', 300);
        $august = $this->markSent($this->approve($this->draft('2026-08', 200)));

        $this->postPayment($august, '550.00')->assertOk();

        $this->assertSame('0.00', $july->fresh()->balanceDue());
        $this->assertSame('50.00', $august->fresh()->overpaymentAmount());
    }

    public function test_the_operator_can_put_it_all_on_one_invoice(): void
    {
        $july = $this->sent('2026-07', 300);
        $august = $this->markSent($this->approve($this->draft('2026-08', 200)));

        $this->postPayment($august, '200.00', oldestFirst: false)
            ->assertOk()
            ->assertJsonPath('message', 'Payment recorded. Invoice is now Paid.');

        $this->assertSame('300.00', $july->fresh()->balanceDue());
    }

    public function test_without_earlier_invoices_a_split_is_an_ordinary_payment(): void
    {
        $august = $this->markSent($this->approve($this->draft('2026-08', 200)));

        $this->postPayment($august, '200.00')->assertOk();

        $this->assertNull($august->payments()->sole()->notes);
    }

    public function test_a_split_against_a_draft_touches_nothing(): void
    {
        $july = $this->sent('2026-07', 300);

        $this->postPayment($this->draft('2026-08', 200), '500.00')->assertStatus(422);

        $this->assertSame(0, $july->payments()->count());
    }

    private function postPayment(Invoice $invoice, string $amount, bool $oldestFirst = true): TestResponse
    {
        return $this->actingAs($this->createAdmin())
            ->postJson(route('admin.billing.invoices.payments.store', $invoice), [
                'amount' => $amount,
                'method' => PaymentMethod::ETransfer->value,
                'received_at' => now()->toDateString(),
                'reference' => 'ETR-9',
                ...($oldestFirst ? ['oldest_first' => '1'] : []),
            ]);
    }

    private function sent(
        string $period,
        float $total,
        InvoiceStatus $status = InvoiceStatus::Sent,
        ?string $paid = null,
    ): Invoice {
        $invoice = Invoice::factory()
            ->for($this->business)
            ->for($this->client)
            ->forPeriod($period)
            ->withTotal($total)
            ->status($status)
            ->create();

        if ($paid !== null) {
            $this->pay($invoice, $paid);
        }

        return $invoice;
    }

    private function draft(string $period, float $total): Invoice
    {
        $invoice = Invoice::factory()
            ->for($this->business)
            ->for($this->client)
            ->forPeriod($period)
            ->withTotal($total)
            ->create();

        InvoiceLine::factory()->for($invoice)->create([
            'line_type' => InvoiceLineType::Manual,
            'amount' => $total,
        ]);

        return $invoice->refresh();
    }

    private function approve(Invoice $invoice): Invoice
    {
        return app(InvoiceApprover::class)->approve($invoice);
    }

    private function markSent(Invoice $invoice): Invoice
    {
        return app(InvoiceApprover::class)->markSent($invoice);
    }

    private function pay(Invoice $invoice, string $amount): void
    {
        app(PaymentRecorder::class)->record($invoice, $amount, PaymentMethod::ETransfer);
    }
}
