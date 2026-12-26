<?php

namespace App\Http\Controllers\School\Communication;

use App\Enums\AcademicStatus;
use App\Enums\Communication\AnnouncementAudience;
use App\Enums\Communication\AnnouncementCategory;
use App\Enums\Communication\AnnouncementStatus;
use App\Enums\Communication\TemplateKey;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Communication\Announcement;
use App\Models\Communication\AnnouncementRecipient;
use App\Models\Communication\NotificationDelivery;
use App\Models\User;
use App\Services\Communication\AnnouncementService;
use App\Services\Communication\CommunicationTemplates;
use App\Services\Tenancy\SchoolContext;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 12. Writing, scheduling, publishing and archiving school announcements (announcements.manage to write,
 * announcements.publish to send). Who receives an announcement is worked out on the server from its audiences and
 * classes when it is published; the browser only ever sends the choices, never a list of people.
 */
class AnnouncementController extends Controller
{
    public function __construct(private readonly AnnouncementService $announcements) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(AnnouncementStatus::values())], 'search' => ['nullable', 'string', 'max:100']]);
        $search = trim((string) ($filters['search'] ?? ''));

        $page = Announcement::query()->with(['creator:id,name'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($search !== '', fn ($q) => $q->where('title', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->latest('id')->paginate(20)->withQueryString();

        return Inertia::render('school/communication/announcements/index', [
            'announcements' => PaginatedProps::from($page, fn (Announcement $a) => $this->row($a)),
            'filters' => ['status' => $filters['status'] ?? '', 'search' => $search],
            'statuses' => array_map(fn (AnnouncementStatus $s) => ['value' => $s->value, 'label' => $s->label()], AnnouncementStatus::cases()),
            'canCreate' => $request->user()->can(Permission::AnnouncementsManage->value),
        ]);
    }

    public function create(Request $request, CommunicationTemplates $templates): Response
    {
        return Inertia::render('school/communication/announcements/create', $this->formOptions($templates) + [
            'announcement' => null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $announcement = $this->announcements->create($request->user(), $request->validate(AnnouncementService::rules()));

        return redirect("/school/communication/announcements/{$announcement->public_id}")->with('success', 'Draft saved. Check who will receive it, then publish or schedule it.');
    }

    public function show(Request $request, Announcement $announcement): Response
    {
        $user = $request->user();
        $announcement->load(['creator:id,name', 'updater:id,name', 'publisher:id,name', 'archiver:id,name']);
        $editable = $announcement->status->editable();

        return Inertia::render('school/communication/announcements/show', [
            'announcement' => $this->row($announcement) + [
                'body' => $announcement->body,
                'audiences' => array_map(fn (AnnouncementAudience $a) => $a->label(), $announcement->audienceList()),
                'targets' => $this->targetNames($announcement),
                'publishedBy' => $announcement->publisher?->name,
                'archivedAt' => $announcement->archived_at?->toIso8601String(),
                'archivedBy' => $announcement->archiver?->name,
                'updatedBy' => $announcement->updater?->name,
            ],
            'preview' => $editable ? $this->announcements->preview($announcement) : null,
            'delivery' => $editable ? null : $this->delivery($announcement, $user),
            'can' => [
                'edit' => $editable && $user->can(Permission::AnnouncementsManage->value),
                'delete' => $announcement->status === AnnouncementStatus::Draft && $user->can(Permission::AnnouncementsManage->value),
                'publish' => $editable && $user->can(Permission::AnnouncementsPublish->value),
                'archive' => $announcement->status === AnnouncementStatus::Published && $user->can(Permission::AnnouncementsPublish->value),
                // Phase 13: publishing never texts anyone; a published announcement can be sent by bulk SMS (sms.send).
                'text' => $announcement->status === AnnouncementStatus::Published && $user->can(Permission::SmsSend->value),
            ],
        ]);
    }

    public function edit(Request $request, Announcement $announcement, CommunicationTemplates $templates): Response|RedirectResponse
    {
        if (! $announcement->status->editable()) {
            return redirect("/school/communication/announcements/{$announcement->public_id}")->with('error', 'A published or archived announcement cannot be edited.');
        }

        return Inertia::render('school/communication/announcements/edit', $this->formOptions($templates) + [
            'announcement' => [
                'id' => $announcement->public_id,
                'title' => $announcement->title,
                'body' => $announcement->body,
                'category' => $announcement->category->value,
                'is_important' => $announcement->is_important,
                'send_email' => $announcement->send_email,
                'audiences' => array_map(fn (AnnouncementAudience $a) => $a->value, $announcement->audienceList()),
                'targets' => array_map(fn (array $t) => ['class_id' => $t['class'], 'stream_id' => $t['stream']], $this->announcements->targetsOf($announcement)),
                'status' => $announcement->status->value,
            ],
        ]);
    }

    public function update(Request $request, Announcement $announcement): RedirectResponse
    {
        $this->announcements->update($request->user(), $announcement, $request->validate(AnnouncementService::rules()));

        return redirect("/school/communication/announcements/{$announcement->public_id}")->with('success', 'Announcement saved.');
    }

    public function destroy(Request $request, Announcement $announcement): RedirectResponse
    {
        $this->announcements->delete($request->user(), $announcement);

        return redirect('/school/communication/announcements')->with('success', 'Draft deleted.');
    }

    public function publish(Request $request, Announcement $announcement): RedirectResponse
    {
        $announcement = $this->announcements->publish($request->user(), $announcement);

        return back()->with('success', "Published to {$announcement->recipient_count} ".($announcement->recipient_count === 1 ? 'person' : 'people').'.');
    }

    public function schedule(Request $request, Announcement $announcement): RedirectResponse
    {
        $data = $request->validate(['publish_at' => ['required', 'date']]);
        $announcement = $this->announcements->schedule($request->user(), $announcement, $data['publish_at']);

        return back()->with('success', 'Scheduled for '.$announcement->publish_at?->format('j M Y, H:i').'.');
    }

    public function unschedule(Request $request, Announcement $announcement): RedirectResponse
    {
        $this->announcements->unschedule($request->user(), $announcement);

        return back()->with('success', 'The schedule was removed. The announcement is a draft again.');
    }

    public function archive(Request $request, Announcement $announcement): RedirectResponse
    {
        $this->announcements->archive($request->user(), $announcement);

        return back()->with('success', 'Announcement archived. Recipients no longer see it.');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Announcement $a): array
    {
        return [
            'id' => $a->public_id,
            'title' => $a->title,
            'category' => $a->category->value,
            'categoryLabel' => $a->category->label(),
            'important' => $a->is_important,
            'sendEmail' => $a->send_email,
            'status' => $a->status->value,
            'audienceLabel' => implode(', ', array_map(fn (AnnouncementAudience $x) => $x->label(), $a->audienceList())),
            'publishAt' => $a->publish_at?->toIso8601String(),
            'publishedAt' => $a->published_at?->toIso8601String(),
            'recipients' => $a->recipient_count,
            'createdBy' => $a->creator?->name,
            'createdAt' => $a->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function targetNames(Announcement $announcement): array
    {
        $targets = $this->announcements->targetsOf($announcement);
        $classes = SchoolClass::query()->whereIn('id', array_column($targets, 'class') ?: [0])->pluck('name', 'id');
        $streams = ClassStream::query()->whereIn('id', array_filter(array_column($targets, 'stream')) ?: [0])->pluck('name', 'id');

        return array_map(fn (array $t) => trim(($classes[$t['class']] ?? '').' '.($t['stream'] ? ($streams[$t['stream']] ?? '') : '')), $targets);
    }

    /**
     * Delivery of a published announcement: how many read it in the portal, and the in-app and email deliveries by
     * status (from the delivery log; a failed email is never counted as sent).
     *
     * @return array<string, mixed>
     */
    private function delivery(Announcement $announcement, User $user): array
    {
        $rows = NotificationDelivery::query()->where('source_type', $announcement->getMorphClass())->where('source_id', $announcement->getKey())
            ->selectRaw('channel, status, COUNT(*) as total')->groupBy('channel', 'status')->get();

        return [
            'recipients' => $announcement->recipient_count,
            'read' => AnnouncementRecipient::query()->where('announcement_id', $announcement->getKey())->whereNotNull('read_at')->count(),
            'channels' => $rows->groupBy('channel')->map(fn ($r) => $r->pluck('total', 'status')->map(fn ($v) => (int) $v)->all())->all(),
            'canViewLog' => $user->can(Permission::CommunicationDeliveriesView->value),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(CommunicationTemplates $templates): array
    {
        $school = app(SchoolContext::class)->schoolOrFail();
        $term = AcademicTerm::query()->where('status', AcademicStatus::Active->value)->value('name') ?? 'this term';

        return [
            'options' => [
                'categories' => array_map(fn (AnnouncementCategory $c) => ['value' => $c->value, 'label' => $c->label()], AnnouncementCategory::cases()),
                'audiences' => array_map(fn (AnnouncementAudience $a) => ['value' => $a->value, 'label' => $a->label()], AnnouncementAudience::cases()),
                'classes' => SchoolClass::query()->active()->with('streams:id,name,school_class_id')->orderBy('level')->orderBy('name')->get(['id', 'name'])
                    ->map(fn (SchoolClass $c) => ['id' => $c->id, 'name' => $c->name, 'streams' => $c->streams->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values()->all()])->all(),
                'starters' => array_map(fn (TemplateKey $k) => ['key' => $k->value, 'label' => $k->label()] + $templates->render($k, ['school_name' => $school->name, 'term_name' => $term]),
                    [TemplateKey::GeneralAnnouncement, TemplateKey::ExaminationAnnouncement]),
            ],
        ];
    }
}
