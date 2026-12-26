<?php

namespace App\Http\Controllers\School\Communication;

use App\Enums\Communication\TemplateKey;
use App\Http\Controllers\Controller;
use App\Services\Communication\CommunicationTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 12. The wording of the school's messages (communication.templates.manage). Templates are plain text with
 * placeholders from a fixed list per template; HTML, PHP and Blade syntax are refused and nothing is ever executed.
 */
class TemplateController extends Controller
{
    public function __construct(private readonly CommunicationTemplates $templates) {}

    public function index(): Response
    {
        return Inertia::render('school/communication/templates/index', [
            'templates' => array_map(function (TemplateKey $key) {
                $current = $this->templates->get($key);

                return [
                    'key' => $key->value,
                    'label' => $key->label(),
                    'kind' => $key->kind(),
                    'description' => $key->description(),
                    'subject' => $current['subject'],
                    'customised' => $current['customised'],
                    'updatedBy' => $current['template']?->updater?->name,
                    'updatedAt' => $current['template']?->updated_at?->toIso8601String(),
                ];
            }, TemplateKey::cases()),
        ]);
    }

    public function edit(string $template): Response
    {
        $key = TemplateKey::tryFrom($template) ?? abort(404);
        $current = $this->templates->get($key);

        return Inertia::render('school/communication/templates/edit', [
            'template' => [
                'key' => $key->value,
                'label' => $key->label(),
                'kind' => $key->kind(),
                'description' => $key->description(),
                'subject' => $current['subject'],
                'body' => $current['body'],
                'customised' => $current['customised'],
                'defaultSubject' => $key->defaultSubject(),
                'defaultBody' => $key->defaultBody(),
                'variables' => collect($key->variables())->map(fn ($description, $name) => ['name' => $name, 'description' => $description])->values()->all(),
                'samples' => array_intersect_key(CommunicationTemplates::samples(), $key->variables()),
            ],
        ]);
    }

    public function update(Request $request, string $template): RedirectResponse
    {
        $key = TemplateKey::tryFrom($template) ?? abort(404);
        $this->templates->save($request->user(), $key, $request->only(['subject', 'body']));

        return redirect('/school/communication/templates')->with('success', "{$key->label()} saved.");
    }

    public function destroy(Request $request, string $template): RedirectResponse
    {
        $key = TemplateKey::tryFrom($template) ?? abort(404);
        $this->templates->reset($request->user(), $key);

        return redirect('/school/communication/templates')->with('success', "{$key->label()} is back to the standard wording.");
    }
}
