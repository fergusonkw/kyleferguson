<?php

declare(strict_types=1);

namespace App\Models\Billing;

use App\Enums\Billing\InvoiceStatus;
use App\Models\EmailMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $business_id
 * @property int $client_id
 * @property string $invoice_number
 * @property string $period
 * @property \Illuminate\Support\Carbon $period_start
 * @property \Illuminate\Support\Carbon $period_end
 * @property \Illuminate\Support\Carbon|null $issued_on
 * @property \Illuminate\Support\Carbon|null $due_on
 * @property InvoiceStatus $status
 * @property bool $is_historical
 * @property string $issue_currency
 * @property string $subtotal
 * @property string $tax_total
 * @property string $total
 * @property string|null $supply_value_cad
 * @property string $fx_rate_snapshot
 * @property string|null $fx_rate_source
 * @property string|null $fx_rate_period
 * @property string $template_view_snapshot
 * @property string $email_template_view_snapshot
 * @property string|null $late_fee_terms_snapshot
 * @property array<string, mixed>|null $business_snapshot
 * @property array<string, mixed>|null $client_snapshot
 * @property \Illuminate\Support\Carbon|null $approved_at
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $voided_at
 * @property string $hosted_view_token
 * @property string|null $notes
 * @property string|null $client_message
 * @property-read Business $business
 * @property-read Client $client
 * @property-read Collection<int, InvoiceLine> $lines
 * @property-read Collection<int, InvoiceLine> $topLevelLines
 * @property-read Collection<int, Payment> $payments
 * @property-read Collection<int, Invoice> $linkedPreviousInvoices
 * @property-read Collection<int, InvoiceDocument> $documents
 * @property-read InvoiceDocument|null $issuedDocument
 * @property-read Collection<int, EmailMessage> $emailMessages
 *
 * @method static \Database\Factories\Billing\InvoiceFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
final class Invoice extends Model
{
    /** @use HasFactory<\Database\Factories\Billing\InvoiceFactory> */
    use HasFactory;

    /**
     * Long enough for a proper write-up of the month; short enough that the
     * invoice is still the point of the email.
     */
    public const CLIENT_MESSAGE_MAX_LENGTH = 5000;

    /** @var list<string> */
    protected $fillable = [
        'business_id',
        'client_id',
        'invoice_number',
        'period',
        'period_start',
        'period_end',
        'issued_on',
        'due_on',
        'status',
        'issue_currency',
        'subtotal',
        'tax_total',
        'total',
        'fx_rate_snapshot',
        'fx_rate_source',
        'fx_rate_period',
        'template_view_snapshot',
        'email_template_view_snapshot',
        'late_fee_terms_snapshot',
        'business_snapshot',
        'client_snapshot',
        'approved_at',
        'sent_at',
        'voided_at',
        'hosted_view_token',
        'notes',
        'client_message',
    ];

    public static function generateHostedViewToken(): string
    {
        return Str::random(64);
    }

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('display_order');
    }

    /**
     * Parent lines only — sub-items are reached through their parent.
     *
     * @return HasMany<InvoiceLine, $this>
     */
    public function topLevelLines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class)
            ->whereNull('parent_id')
            ->orderBy('display_order');
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * The earlier unpaid invoices this one listed when it was issued, settled
     * since or not. Read {@see self::previousInvoices()} for what to show.
     *
     * @return BelongsToMany<Invoice, $this>
     */
    public function linkedPreviousInvoices(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'invoice_previous_balances', 'invoice_id', 'previous_invoice_id')
            ->withPivot('balance')
            ->withTimestamps()
            ->withSum('payments', 'amount')
            ->orderBy('period');
    }

    /**
     * Every document this invoice was issued as — at approval, then once per
     * resend — oldest first.
     *
     * @return HasMany<InvoiceDocument, $this>
     */
    public function documents(): HasMany
    {
        return $this->hasMany(InvoiceDocument::class)->orderBy('id');
    }

    /**
     * The document the client most recently received.
     *
     * @return HasOne<InvoiceDocument, $this>
     */
    public function issuedDocument(): HasOne
    {
        return $this->hasOne(InvoiceDocument::class)->latestOfMany();
    }

    /**
     * Every email that carried this invoice, most recent first.
     *
     * @return MorphMany<EmailMessage, $this>
     */
    public function emailMessages(): MorphMany
    {
        return $this->morphMany(EmailMessage::class, 'related')->orderByDesc('id');
    }

    /**
     * Whether the message can still be changed on its own. Once the client has
     * been emailed it records what they were sent, so from then on it changes
     * only with a resend.
     */
    public function acceptsClientMessage(): bool
    {
        // A past invoice is recorded, never emailed, so it has no message to
        // write — until someone resends it, which carries its own.
        return $this->sent_at === null
            && $this->status !== InvoiceStatus::Void
            && ! $this->is_historical;
    }

    /**
     * Where the first email goes: the address captured with the invoice, so
     * the confirmation the operator reads and the send itself cannot disagree.
     */
    public function firstSendRecipient(): string
    {
        return $this->client_snapshot['contact_email'] ?? $this->client->contact_email;
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    public function scopeForBusiness(Builder $query, int $businessId): Builder
    {
        return $query->where('business_id', $businessId);
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNotIn('status', [InvoiceStatus::Paid, InvoiceStatus::Void]);
    }

    /**
     * Sum of live (non-voided) payments.
     *
     * Prefers an aggregate the query already loaded via `withSum('payments',
     * 'amount')`, so listing invoices costs one query rather than one sum per
     * row. Falls back to querying when nothing was preloaded, which keeps every
     * existing caller working unchanged.
     */
    public function amountPaid(): string
    {
        // Checked by key, not by null: the aggregate is null for an invoice
        // with no payments, which is an answer, not a missing value.
        $sum = array_key_exists('payments_sum_amount', $this->attributes)
            ? ($this->attributes['payments_sum_amount'] ?? 0)
            : $this->payments()->sum('amount');

        return number_format((float) $sum, 2, '.', '');
    }

    public function balanceDue(): string
    {
        return bcsub($this->total, $this->amountPaid(), 2);
    }

    public function isOverpaid(): bool
    {
        return bccomp($this->amountPaid(), $this->total, 2) === 1;
    }

    public function overpaymentAmount(): string
    {
        return $this->isOverpaid()
            ? bcsub($this->amountPaid(), $this->total, 2)
            : '0.00';
    }

    /**
     * What is owed on this invoice alone, counting a voided or overpaid one
     * as nothing.
     */
    public function amountStillOwed(): string
    {
        $balance = $this->balanceDue();

        return $this->status !== InvoiceStatus::Void && bccomp($balance, '0.00', 2) === 1
            ? $balance
            : '0.00';
    }

    /**
     * Earlier invoices to the same client that still have money on them,
     * oldest first.
     *
     * Worked out live for a draft, and from the list fixed at approval once
     * issued. Each is listed with its own balance only — never one it listed
     * in turn — so a month unpaid for a year is still counted once.
     *
     * A past invoice has none: it is entered as the original read.
     *
     * @return Collection<int, Invoice>
     */
    public function previousInvoices(): Collection
    {
        if ($this->is_historical) {
            return new Collection;
        }

        $invoices = $this->status === InvoiceStatus::Draft
            ? self::query()
                ->where('client_id', $this->client_id)
                ->where('issue_currency', $this->issue_currency)
                ->where('period', '<', $this->period)
                ->whereIn('status', InvoiceStatus::OWED)
                ->withSum('payments', 'amount')
                ->orderBy('period')
                ->get()
            : $this->linkedPreviousInvoices;

        return $invoices
            ->filter(fn (Invoice $previous): bool => bccomp($previous->amountStillOwed(), '0.00', 2) === 1)
            ->values();
    }

    /**
     * What is still owed on the earlier invoices listed on this one. For
     * showing the client only: it is not part of {@see self::$total}.
     */
    public function previousBalance(): string
    {
        return $this->previousInvoices()->reduce(
            fn (string $sum, Invoice $previous): string => bcadd($sum, $previous->amountStillOwed(), 2),
            '0.00',
        );
    }

    /**
     * Everything the client is asked to pay: this invoice's balance and the
     * earlier ones'. Never sum this across invoices — the same earlier balance
     * can appear on several.
     */
    public function totalDue(): string
    {
        return bcadd($this->balanceDue(), $this->previousBalance(), 2);
    }

    /**
     * The note the client email carries. Held with Unix line endings, and a
     * box left blank is no message rather than an empty one.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function clientMessage(): Attribute
    {
        return Attribute::make(set: function (?string $value): ?string {
            $message = trim(str_replace(["\r\n", "\r"], "\n", (string) $value));

            return $message !== '' ? $message : null;
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'issued_on' => 'date',
            'due_on' => 'date',
            'status' => InvoiceStatus::class,
            'is_historical' => 'boolean',
            'subtotal' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'total' => 'decimal:2',
            'supply_value_cad' => 'decimal:2',
            'fx_rate_snapshot' => 'decimal:8',
            'business_snapshot' => 'array',
            'client_snapshot' => 'array',
            'approved_at' => 'datetime',
            'sent_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }
}
