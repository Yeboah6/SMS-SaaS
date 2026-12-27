<?php

namespace App\Services\Reports;

use App\Enums\Communication\AnnouncementStatus;
use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\DeliveryStatus;
use App\Enums\Sms\SmsDeliveryStatus;
use App\Enums\Sms\SmsMessageStatus;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Models\Academic\AcademicTerm;
use App\Models\Communication\Announcement;
use App\Models\Communication\NotificationDelivery;
use App\Models\Sms\SmsMessage;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Services\Reports\Concerns\BuildsReports;
use App\Services\Sms\SmsPresenter;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Subscriptions\SmsWalletService;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 14 communication reports, from the Phase 12 announcements and delivery log and the Phase 13 SMS wallet,
 * message log and storage records. Message contents are never shown: SMS bodies stay encrypted and out of every
 * report, and phone numbers are masked.
 *
 * Words are used as the source records use them: an e-mail is "sent" when the mailer handed it to the mail transport
 * (not proof of arrival); an SMS is "submitted" when the provider accepted it and "delivered" only when a delivery
 * report confirmed it. Included (allowance) and purchased credits are always shown apart, and storage without a
 * configured plan quota is "not configured", never unlimited.
 */
class CommunicationReports
{
    use BuildsReports;

    public function __construct(
        private readonly SmsWalletService $wallet,
        private readonly SmsPresenter $sms,
        private readonly SchoolStorageUsage $storage,
        private readonly SchoolContext $context,
    ) {}

    /** Announcements published in the period with their audience size and how many recipients have read them. */
    public function announcements(array $filters, ?array $page): array
    {
        [$from, $to, $label] = $this->range($filters, 90);
        $reads = DB::table('announcement_recipients')->where('school_id', $this->context->idOrFail())
            ->selectRaw('announcement_id, COUNT(*) as recipients, SUM(read_at IS NOT NULL) as readers')->groupBy('announcement_id');

        $query = Announcement::query()
            ->whereIn('announcements.status', [AnnouncementStatus::Published->value, AnnouncementStatus::Archived->value])
            ->whereNotNull('announcements.published_at')
            ->when($from, fn ($q) => $q->where('announcements.published_at', '>=', $from.' 00:00:00'))
            ->when($to, fn ($q) => $q->where('announcements.published_at', '<=', $to.' 23:59:59'))
            ->leftJoinSub($reads, 'reads', 'reads.announcement_id', '=', 'announcements.id')
            ->orderByDesc('announcements.published_at')
            ->select(['announcements.id', 'announcements.title', 'announcements.category', 'announcements.status', 'announcements.is_important',
                'announcements.send_email', 'announcements.published_at', 'reads.recipients', 'reads.readers']);

        $totals = (clone $query)->reorder()->toBase()->cloneWithout(['columns'])
            ->selectRaw('COUNT(*) as announcements, COALESCE(SUM(reads.recipients), 0) as recipients, COALESCE(SUM(reads.readers), 0) as readers')->first();

        return [
            'columns' => [$this->col('title', 'Announcement'), $this->col('category', 'Category'), $this->col('published', 'Published', 'datetime'),
                $this->col('recipients', 'Recipients', 'number'), $this->col('readers', 'Read', 'number'), $this->col('rate', 'Read rate', 'percent'),
                $this->col('email', 'E-mail copy'), $this->col('status', 'Status', 'status')],
            ...$this->pageOf($query, $page, fn (Announcement $a) => [
                'title' => $a->title, 'category' => $a->category?->label(), 'published' => $a->published_at?->toIso8601String(),
                'recipients' => (int) $a->getAttribute('recipients'), 'readers' => (int) $a->getAttribute('readers'),
                'rate' => $this->rate((int) $a->getAttribute('readers'), (int) $a->getAttribute('recipients')),
                'email' => $a->send_email ? 'Requested' : 'No', 'status' => $a->status?->label(),
            ]),
            'summary' => [
                ['label' => 'Announcements', 'value' => (string) (int) $totals->announcements],
                ['label' => 'Recipients', 'value' => (string) (int) $totals->recipients],
                ['label' => 'Read rate', 'value' => ($r = $this->rate((int) $totals->readers, (int) $totals->recipients)) === null ? '—' : $r.' %'],
            ],
            'period' => $this->period($from, $to, $label),
            'scope' => ['Whole school', 'Published and archived announcements'],
            'notes' => ['Read means the recipient opened the announcement in the portal.'],
        ];
    }

    /** Notification deliveries (in-app, e-mail, SMS) by channel and status. */
    public function deliveries(array $filters): array
    {
        [$from, $to, $label] = $this->range($filters, 30);
        $counts = $this->deliveryQuery($filters, $from, $to)->selectRaw('channel, status, COUNT(*) as total')->groupBy('channel', 'status')->get()
            ->groupBy(fn ($r) => $r->channel?->value);

        $rows = array_map(function (CommunicationChannel $channel) use ($counts) {
            $of = $counts[$channel->value] ?? collect();
            $row = ['channel' => $channel->label()];

            foreach (DeliveryStatus::cases() as $status) {
                $row[$status->value] = (int) $of->filter(fn ($r) => $r->status === $status)->sum('total');
            }

            $row['total'] = array_sum(array_map(fn ($s) => $row[$s->value], DeliveryStatus::cases()));
            $row['failureRate'] = $this->rate($row[DeliveryStatus::Failed->value], $row[DeliveryStatus::Sent->value] + $row[DeliveryStatus::Failed->value]);

            return $row;
        }, CommunicationChannel::cases());

        $totals = ['channel' => 'All channels'];

        foreach ([...array_map(fn ($s) => $s->value, DeliveryStatus::cases()), 'total'] as $key) {
            $totals[$key] = array_sum(array_column($rows, $key));
        }

        $totals['failureRate'] = $this->rate($totals[DeliveryStatus::Failed->value], $totals[DeliveryStatus::Sent->value] + $totals[DeliveryStatus::Failed->value]);

        return [
            'columns' => [$this->col('channel', 'Channel'), ...array_map(fn (DeliveryStatus $s) => $this->col($s->value, $s->label(), 'number'), DeliveryStatus::cases()),
                $this->col('total', 'Total', 'number'), $this->col('failureRate', 'Failure rate', 'percent')],
            'rows' => $rows,
            'totals' => $totals,
            'period' => $this->period($from, $to, $label),
            'scope' => ['Whole school'],
            'chart' => ['type' => 'bar', 'x' => 'channel', 'series' => [['key' => 'sent', 'label' => 'Sent'], ['key' => 'failed', 'label' => 'Failed']]],
            'notes' => [
                'E-mail "sent" means the mailer handed the message to the mail transport; it does not prove the message reached the inbox.',
                'Failure rate: failed over sent and failed. Skipped messages (no address, channel switched off) were never attempted.',
            ],
        ];
    }

    /** The delivery log (no message content): recipient, subject, channel, status and the recorded error. */
    public function deliveryLog(array $filters, ?array $page): array
    {
        [$from, $to, $label] = $this->range($filters, 30);
        $query = $this->deliveryQuery($filters, $from, $to)->with('user:id,name')->orderByDesc('id')
            ->select(['id', 'user_id', 'channel', 'category', 'subject', 'status', 'attempts', 'error', 'created_at', 'sent_at', 'failed_at']);

        return [
            'columns' => [$this->col('date', 'Created', 'datetime'), $this->col('recipient', 'Recipient'), $this->col('channel', 'Channel'),
                $this->col('subject', 'Subject'), $this->col('status', 'Status', 'status'), $this->col('attempts', 'Attempts', 'number'), $this->col('error', 'Error')],
            ...$this->pageOf($query, $page, fn (NotificationDelivery $d) => [
                'date' => $d->created_at?->toIso8601String(), 'recipient' => $d->user?->name ?? '—', 'channel' => $d->channel?->label(),
                'subject' => $d->subject, 'status' => $d->status?->label(), 'attempts' => (int) $d->attempts,
                'error' => $d->error ? mb_strimwidth($d->error, 0, 120, '…') : null,
            ]),
            'period' => $this->period($from, $to, $label),
            'scope' => ['Whole school'],
            'notes' => ['Message bodies are not part of the log.'],
        ];
    }

    /**
     * SMS credits by term: the included allowance received, used and expired, and purchased credits bought and used.
     * Use is charged at submission (Phase 13.1), net of credits returned for messages the provider refused.
     */
    public function smsUsage(): array
    {
        $school = $this->context->idOrFail();
        $terms = AcademicTerm::query()->with('academicYear:id,name')->orderBy('start_date')->get(['id', 'academic_year_id', 'name', 'start_date', 'end_date']);

        $allowance = SmsWalletTransaction::query()->where('type', SmsTransactionType::Allowance->value)
            ->groupBy('academic_term_id')->selectRaw('academic_term_id, SUM(credits) as credits')->pluck('credits', 'academic_term_id');
        $expired = DB::table('sms_wallet_transactions as expiry')
            ->join('sms_wallet_transactions as allowance', fn ($j) => $j->on('expiry.reference', '=', DB::raw("CONCAT('expiry:', allowance.id)"))->where('allowance.school_id', $school))
            ->where('expiry.school_id', $school)->where('expiry.type', SmsTransactionType::Expiry->value)
            ->groupBy('allowance.academic_term_id')->selectRaw('allowance.academic_term_id as term_id, -SUM(expiry.credits) as credits')->pluck('credits', 'term_id');
        $dated = DB::table('sms_wallet_transactions')
            ->join('academic_terms', fn ($j) => $j->on(DB::raw('DATE(sms_wallet_transactions.created_at)'), '>=', 'academic_terms.start_date')
                ->on(DB::raw('DATE(sms_wallet_transactions.created_at)'), '<=', 'academic_terms.end_date'))
            ->where('sms_wallet_transactions.school_id', $school)->where('academic_terms.school_id', $school)
            ->whereIn('sms_wallet_transactions.type', [SmsTransactionType::TopUp->value, SmsTransactionType::Consumption->value, SmsTransactionType::Refund->value])
            ->groupBy('academic_terms.id', 'sms_wallet_transactions.type')
            ->selectRaw('academic_terms.id as term_id, sms_wallet_transactions.type, SUM(sms_wallet_transactions.credits) as credits, SUM(sms_wallet_transactions.included_credits) as included')
            ->get()->groupBy('term_id');

        $rows = $terms->map(function (AcademicTerm $t) use ($allowance, $expired, $dated) {
            $of = ($dated[$t->id] ?? collect())->keyBy('type');
            $usedTotal = -(int) (($of[SmsTransactionType::Consumption->value]->credits ?? 0) + ($of[SmsTransactionType::Refund->value]->credits ?? 0));
            $usedIncluded = -(int) (($of[SmsTransactionType::Consumption->value]->included ?? 0) + ($of[SmsTransactionType::Refund->value]->included ?? 0));

            return [
                'term' => trim($t->name.' '.$t->academicYear?->name),
                'allowance' => (int) ($allowance[$t->id] ?? 0),
                'usedIncluded' => $usedIncluded,
                'expired' => (int) ($expired[$t->id] ?? 0),
                'bought' => (int) ($of[SmsTransactionType::TopUp->value]->credits ?? 0),
                'usedPurchased' => $usedTotal - $usedIncluded,
                'used' => $usedTotal,
            ];
        })->filter(fn ($r) => $r['allowance'] || $r['used'] || $r['bought'] || $r['expired'])->values()->all();

        $totals = ['term' => 'All terms'];

        foreach (['allowance', 'usedIncluded', 'expired', 'bought', 'usedPurchased', 'used'] as $key) {
            $totals[$key] = array_sum(array_column($rows, $key));
        }

        return [
            'columns' => [$this->col('term', 'Term'), $this->col('allowance', 'Included allowance', 'number'), $this->col('usedIncluded', 'Included used', 'number'),
                $this->col('expired', 'Included expired', 'number'), $this->col('bought', 'Purchased (top-ups)', 'number'),
                $this->col('usedPurchased', 'Purchased used', 'number'), $this->col('used', 'Total used', 'number')],
            'rows' => $rows,
            'totals' => $totals,
            'period' => $this->period(null, null, 'Every term'),
            'scope' => ['Whole school', 'SMS credits'],
            'chart' => ['type' => 'bar', 'x' => 'term', 'series' => [['key' => 'usedIncluded', 'label' => 'Included used'], ['key' => 'usedPurchased', 'label' => 'Purchased used']]],
            'notes' => [
                'Credits are charged when the provider accepts a message (submission), included credits first; credits of messages the provider refused are returned.',
                'Unused included credits expire at the end of their term. Purchased credits never expire.',
                'Top-ups and use are placed in the term whose dates include the day they happened.',
            ],
        ];
    }

    /** The SMS wallet: what was received, bought, used, returned, expired and adjusted, and what is left of each kind. */
    public function smsWallet(): array
    {
        $school = $this->context->schoolOrFail();
        $b = $this->wallet->breakdown($school);
        $entries = SmsWalletTransaction::query()->groupBy('type')->selectRaw('type, COUNT(*) as entries')->pluck('entries', 'type');

        $rows = array_map(fn (SmsTransactionType $t) => [
            'type' => $t->label(),
            'entries' => (int) ($entries[$t->value] ?? 0),
            'credits' => match ($t) {
                SmsTransactionType::Allowance => $b['included'],
                SmsTransactionType::TopUp => $b['purchased'],
                SmsTransactionType::Consumption => -$b['consumed'],
                SmsTransactionType::Refund => $b['returned'],
                SmsTransactionType::Expiry => -$b['expired'],
                SmsTransactionType::Adjustment => $b['adjusted'],
            },
        ], SmsTransactionType::cases());

        return [
            'columns' => [$this->col('type', 'Entry type'), $this->col('entries', 'Entries', 'number'), $this->col('credits', 'Credits', 'number')],
            'rows' => $rows,
            'totals' => ['type' => 'Balance', 'entries' => array_sum(array_column($rows, 'entries')), 'credits' => $b['balance']],
            'summary' => [
                ['label' => 'Balance', 'value' => (string) $b['balance']],
                ['label' => 'Included left (expires at term end)', 'value' => (string) $b['includedRemaining']],
                ['label' => 'Purchased left (never expires)', 'value' => (string) $b['purchasedRemaining']],
            ],
            'period' => $this->period(null, null, 'Since the wallet opened'),
            'scope' => ['Whole school', 'SMS wallet'],
            'notes' => ['Taken from the wallet ledger, which cannot be edited. Platform adjustments carry the reason recorded by the platform.'],
        ];
    }

    /** The wallet ledger, optionally of one entry type (top-ups, expiry, use, ...). */
    public function smsLedger(array $filters, ?array $page): array
    {
        [$from, $to, $label] = $this->range($filters);
        $query = SmsWalletTransaction::query()->with('academicTerm:id,name')
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from.' 00:00:00'))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to.' 23:59:59'))
            ->orderByDesc('id');

        return [
            'columns' => [$this->col('date', 'Date', 'datetime'), $this->col('type', 'Entry'), $this->col('credits', 'Credits', 'number'),
                $this->col('included', 'Of which included', 'number'), $this->col('balance', 'Balance after', 'number'), $this->col('term', 'Term'),
                $this->col('description', 'Description'), $this->col('expires', 'Expires', 'datetime')],
            ...$this->pageOf($query, $page, fn (SmsWalletTransaction $t) => [
                'date' => $t->created_at?->toIso8601String(), 'type' => $t->type->label(), 'credits' => $t->credits, 'included' => (int) $t->included_credits,
                'balance' => $t->balance_after, 'term' => $t->academicTerm?->name, 'description' => $t->description, 'expires' => $t->expires_at?->toIso8601String(),
            ]),
            'period' => $this->period($from, $to, $label),
            'scope' => ['Whole school', 'SMS wallet ledger'],
        ];
    }

    /** SMS messages of the period by sending status and, for submitted ones, by delivery report. */
    public function smsDelivery(array $filters): array
    {
        [$from, $to, $label] = $this->range($filters, 30);
        $counts = $this->sms->counts($this->messages($filters, $from, $to));
        $submitted = $counts['status'][SmsMessageStatus::Submitted->value];
        $rows = [];

        foreach (SmsMessageStatus::cases() as $s) {
            $rows[] = ['stage' => 'Sending', 'status' => $s->label(), 'messages' => $counts['status'][$s->value], 'share' => $this->rate($counts['status'][$s->value], array_sum($counts['status']))];
        }

        foreach (SmsDeliveryStatus::cases() as $s) {
            $rows[] = ['stage' => 'Delivery report (submitted messages)', 'status' => $s->label(), 'messages' => $counts['delivery'][$s->value], 'share' => $this->rate($counts['delivery'][$s->value], $submitted)];
        }

        $failed = $counts['status'][SmsMessageStatus::Failed->value];

        return [
            'columns' => [$this->col('stage', 'Stage'), $this->col('status', 'Status', 'status'), $this->col('messages', 'Messages', 'number'), $this->col('share', 'Share', 'percent')],
            'rows' => $rows,
            'summary' => [
                ['label' => 'Messages', 'value' => (string) array_sum($counts['status'])],
                ['label' => 'Accepted by the provider', 'value' => (string) $submitted],
                ['label' => 'Delivery confirmed', 'value' => (string) $counts['delivery'][SmsDeliveryStatus::Delivered->value]],
                ['label' => 'Failure rate', 'value' => ($r = $this->rate($failed, $failed + $submitted)) === null ? '—' : $r.' %'],
                ['label' => 'Credits used', 'value' => (string) $counts['credits']],
            ],
            'period' => $this->period($from, $to, $label),
            'scope' => ['Whole school', 'SMS messages'],
            'notes' => [
                'Submitted means the provider accepted the message; only a delivery report confirms that it reached the phone.',
                'Failure rate: messages the provider refused or that could not be sent, over those and the submitted ones.',
            ],
        ];
    }

    /** SMS messages that failed or were reported undelivered or expired. No message content; numbers are masked. */
    public function smsFailures(array $filters, ?array $page): array
    {
        [$from, $to, $label] = $this->range($filters, 30);
        $query = $this->messages($filters, $from, $to)
            ->where(fn ($q) => $q->where('status', SmsMessageStatus::Failed->value)
                ->orWhereIn('delivery_status', [SmsDeliveryStatus::Undelivered->value, SmsDeliveryStatus::Expired->value]))
            ->orderByDesc('id')
            ->select(['id', 'recipient_name', 'phone', 'category', 'status', 'delivery_status', 'failure_reason', 'credits', 'charged_credits', 'refunded_credits', 'created_at']);

        return [
            'columns' => [$this->col('date', 'Created', 'datetime'), $this->col('recipient', 'Recipient'), $this->col('phone', 'Phone'),
                $this->col('category', 'Category'), $this->col('status', 'Status', 'status'), $this->col('reason', 'Reason'),
                $this->col('charged', 'Credits charged', 'number'), $this->col('returned', 'Credits returned', 'number')],
            ...$this->pageOf($query, $page, fn (SmsMessage $m) => [
                'date' => $m->created_at?->toIso8601String(), 'recipient' => $m->recipient_name, 'phone' => $m->maskedPhone(), 'category' => $m->category?->label(),
                'status' => $m->status === SmsMessageStatus::Submitted ? $m->delivery_status?->label() : $m->status->label(),
                'reason' => $m->failure_reason, 'charged' => $m->charged_credits, 'returned' => $m->refunded_credits,
            ]),
            'period' => $this->period($from, $to, $label),
            'scope' => ['Whole school', 'SMS messages'],
            'notes' => ['Undelivered messages stay charged: credits are charged on submission and returned only when the provider refuses a message.'],
        ];
    }

    /** SMS messages and credits used per month. */
    public function smsTrend(array $filters): array
    {
        [$from, $to, $label] = $this->range($filters, 365);
        $rows = $this->messages($filters, $from, $to)
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') as month, COUNT(*) as messages,
                SUM(status = ?) as submitted, SUM(status = ?) as failed, SUM(delivery_status = ?) as delivered,
                COALESCE(SUM(charged_credits - refunded_credits), 0) as credits",
                [SmsMessageStatus::Submitted->value, SmsMessageStatus::Failed->value, SmsDeliveryStatus::Delivered->value])
            ->groupBy('month')->orderBy('month')->toBase()->get()
            ->map(fn ($r) => [
                'month' => Carbon::createFromFormat('Y-m', $r->month)->format('M Y'), 'messages' => (int) $r->messages, 'submitted' => (int) $r->submitted,
                'delivered' => (int) $r->delivered, 'failed' => (int) $r->failed, 'credits' => (int) $r->credits,
            ])->all();

        $totals = ['month' => 'Total'];

        foreach (['messages', 'submitted', 'delivered', 'failed', 'credits'] as $key) {
            $totals[$key] = array_sum(array_column($rows, $key));
        }

        return [
            'columns' => [$this->col('month', 'Month'), $this->col('messages', 'Messages', 'number'), $this->col('submitted', 'Submitted', 'number'),
                $this->col('delivered', 'Delivery confirmed', 'number'), $this->col('failed', 'Failed', 'number'), $this->col('credits', 'Credits used', 'number')],
            'rows' => $rows,
            'totals' => $totals,
            'period' => $this->period($from, $to, $label),
            'scope' => ['Whole school', 'SMS messages'],
            'chart' => ['type' => 'line', 'x' => 'month', 'series' => [['key' => 'submitted', 'label' => 'Submitted'], ['key' => 'delivered', 'label' => 'Delivery confirmed'], ['key' => 'failed', 'label' => 'Failed']]],
        ];
    }

    /** Storage used by category against the plan's storage (base plus active storage add-ons). */
    public function storage(): array
    {
        $summary = $this->storage->summary($this->context->schoolOrFail());
        $mb = fn (?int $bytes) => $bytes === null ? null : round($bytes / 1048576, 2);
        $rows = array_map(fn ($c) => [
            'category' => $c['label'], 'files' => $c['files'], 'size' => $mb($c['bytes']), 'share' => $this->rate($c['bytes'], $summary['usedBytes']),
        ], $summary['byCategory']);

        return [
            'columns' => [$this->col('category', 'Category'), $this->col('files', 'Files', 'number'), $this->col('size', 'Size (MB)', 'number'), $this->col('share', 'Share of used', 'percent')],
            'rows' => $rows,
            'totals' => ['category' => 'All files', 'files' => $summary['files'], 'size' => $mb($summary['usedBytes']), 'share' => $summary['usedBytes'] > 0 ? 100.0 : null],
            'summary' => [
                ['label' => 'Used', 'value' => $mb($summary['usedBytes']).' MB'],
                ['label' => 'Storage', 'value' => $summary['configured'] ? $mb($summary['quotaBytes']).' MB' : 'Not configured'],
                ['label' => 'Of which add-ons', 'value' => $summary['addonMb'].' MB'],
                ['label' => 'Used of storage', 'value' => $summary['percent'] === null ? '—' : $summary['percent'].' %'],
            ],
            'period' => $this->period(null, null, 'Today'),
            'scope' => ['Whole school', 'Stored files'],
            'notes' => array_values(array_filter([
                $summary['configured'] ? null : ($summary['notice'] ?? 'Storage is not configured for this school.').' Storage is never unlimited: uploads are refused until it is configured.',
                'Files count until they are deleted; hiding a file from a page does not free space.',
            ])),
        ];
    }

    private function deliveryQuery(array $filters, ?string $from, ?string $to)
    {
        return NotificationDelivery::query()
            ->when($filters['channel'] ?? null, fn ($q, $c) => $q->where('channel', $c))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from.' 00:00:00'))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to.' 23:59:59'));
    }

    private function messages(array $filters, ?string $from, ?string $to)
    {
        return SmsMessage::query()
            ->when($filters['category'] ?? null, fn ($q, $c) => $q->where('category', $c))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from.' 00:00:00'))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to.' 23:59:59'));
    }
}
