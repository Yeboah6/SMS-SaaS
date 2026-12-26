<?php

namespace App\Http\Controllers\School\Sms;

use App\Enums\Communication\AnnouncementAudience;
use App\Enums\Communication\AnnouncementStatus;
use App\Enums\Communication\MessageCategory;
use App\Enums\Permission;
use App\Enums\Sms\SmsMessageStatus;
use App\Http\Controllers\Controller;
use App\Models\Academic\SchoolClass;
use App\Models\Communication\Announcement;
use App\Models\Sms\SmsBatch;
use App\Models\Sms\SmsMessage;
use App\Services\Communication\AnnouncementService;
use App\Services\Sms\BulkSmsService;
use App\Services\Sms\SmsDispatcher;
use App\Services\Sms\SmsPresenter;
use App\Services\Tenancy\SchoolContext;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 13. Bulk SMS (sms.send on every route). The browser sends only the category, audiences, classes, title and
 * text; BulkSmsService works out the recipients, the segments and the cost on the server, both for the preview and
 * again on confirmation (with the preview token). A send is queued, never sent inside the request.
 */
class BulkSmsController extends Controller
{
    public function __construct(private readonly BulkSmsService $bulk, private readonly SchoolContext $context) {}

    public function index(SmsPresenter $sms): Response
    {
        $page = SmsBatch::query()->with('creator:id,name')->latest('id')->paginate(20)->withQueryString();

        return Inertia::render('school/sms/bulk/index', [
            'batches' => PaginatedProps::from($page, fn (SmsBatch $b) => $sms->batchRow($b)),
        ]);
    }

    public function create(Request $request, SmsDispatcher $dispatcher, SmsPresenter $sms, AnnouncementService $announcements): Response
    {
        return $this->form($this->prefill($request, $announcements), null, $dispatcher, $sms);
    }

    /** Posted to the create URL, so a reload of the page shows the empty form again. */
    public function preview(Request $request, SmsDispatcher $dispatcher, SmsPresenter $sms): Response
    {
        $input = $this->input($request);

        return $this->form($input, $this->bulk->preview($request->user(), $input), $dispatcher, $sms);
    }

    public function store(Request $request): RedirectResponse
    {
        $token = (string) $request->validate(['token' => ['required', 'string', 'size:64']])['token'];
        $batch = $this->bulk->confirm($request->user(), $this->input($request), $token);

        return redirect("/school/sms/bulk/{$batch->public_id}")->with('success', "Queued for {$batch->recipient_count} ".Str::plural('number', $batch->recipient_count).'. Progress shows below.');
    }

    public function show(SmsBatch $batch, SmsPresenter $sms): Response
    {
        $batch->load('creator:id,name');
        $messages = SmsMessage::query()->where('sms_batch_id', $batch->getKey());
        $problems = (clone $messages)->whereIn('status', [SmsMessageStatus::Failed->value, SmsMessageStatus::Skipped->value])
            ->latest('id')->paginate(30)->withQueryString();

        return Inertia::render('school/sms/bulk/show', [
            'batch' => $sms->batchRow($batch) + [
                'body' => $batch->body,
                'audiences' => array_map(fn (string $a) => AnnouncementAudience::from($a)->label(), $batch->audiences ?? []),
                'classes' => $this->targetNames($batch->targets ?? []),
            ],
            'counts' => $sms->counts($messages),
            'problems' => PaginatedProps::from($problems, fn (SmsMessage $m) => $sms->messageRow($m, false)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $preview
     */
    private function form(array $input, ?array $preview, SmsDispatcher $dispatcher, SmsPresenter $sms): Response
    {
        $school = $this->context->schoolOrFail();

        return Inertia::render('school/sms/bulk/create', [
            'input' => $input,
            'preview' => $preview,
            'unavailable' => $dispatcher->unavailableReason($school),
            'wallet' => $sms->wallet($school),
            'options' => [
                'categories' => array_map(fn (string $c) => ['value' => $c, 'label' => MessageCategory::from($c)->label()], BulkSmsService::CATEGORIES),
                'audiences' => array_map(fn (AnnouncementAudience $a) => ['value' => $a->value, 'label' => $a->label()], AnnouncementAudience::cases()),
                'classes' => SchoolClass::query()->active()->with('streams:id,name,school_class_id')->orderBy('level')->orderBy('name')->get(['id', 'name'])
                    ->map(fn (SchoolClass $c) => ['id' => $c->id, 'name' => $c->name, 'streams' => $c->streams->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values()->all()])->all(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function input(Request $request): array
    {
        return $request->only(['category', 'title', 'body', 'audiences', 'targets']);
    }

    /**
     * Starting a text from a published announcement fills in its title, text and audience (people who may manage
     * announcements only). Everything is checked again on preview and confirmation.
     *
     * @return array<string, mixed>
     */
    private function prefill(Request $request, AnnouncementService $announcements): array
    {
        $blank = ['category' => 'announcements', 'title' => '', 'body' => '', 'audiences' => [], 'targets' => []];
        $id = $request->query('announcement');
        $user = $request->user();

        if (! is_string($id) || $id === '' || ! ($user->can(Permission::AnnouncementsManage->value) || $user->can(Permission::AnnouncementsPublish->value))) {
            return $blank;
        }

        $announcement = Announcement::query()->where('public_id', $id)->where('status', AnnouncementStatus::Published->value)->first();

        if ($announcement === null) {
            return $blank;
        }

        return [
            'category' => 'announcements',
            'title' => Str::limit($announcement->title, 150, ''),
            'body' => Str::limit($announcement->title.': '.$announcement->body, 900),
            'audiences' => array_map(fn (AnnouncementAudience $a) => $a->value, $announcement->audienceList()),
            'targets' => array_map(fn (array $t) => ['class_id' => $t['class'], 'stream_id' => $t['stream']], $announcements->targetsOf($announcement)),
        ];
    }

    /**
     * @param  array<int, array{class: int, stream: int|null}>  $targets
     * @return array<int, string>
     */
    private function targetNames(array $targets): array
    {
        if ($targets === []) {
            return [];
        }

        $classes = SchoolClass::query()->whereIn('id', array_column($targets, 'class'))->with('streams:id,name,school_class_id')->get(['id', 'name'])->keyBy('id');

        return array_map(function (array $t) use ($classes) {
            $class = $classes[$t['class']] ?? null;
            $stream = $t['stream'] ? $class?->streams->firstWhere('id', $t['stream']) : null;

            return trim(($class?->name ?? 'Class').($stream ? ' '.$stream->name : ''));
        }, $targets);
    }
}
