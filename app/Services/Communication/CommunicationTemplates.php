<?php

namespace App\Services\Communication;

use App\Enums\Communication\TemplateKey;
use App\Enums\Permission;
use App\Models\Communication\CommunicationTemplate;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\Validator;

/**
 * Phase 12. The wording of school messages. Each template is plain text with {{ variable }} placeholders taken from a
 * fixed list per template (TemplateKey::variables()). Rendering replaces each placeholder with its value in a single
 * pass: values are never read as templates, and nothing in a template is executed (no Blade, PHP or HTML). Saving is
 * limited to holders of communication.templates.manage and refuses unknown placeholders and code-like syntax. A school
 * without its own wording uses the built-in text.
 */
class CommunicationTemplates
{
    use AuthorizesActions;

    private const PLACEHOLDER = '/\{\{\s*([a-z_]+)\s*\}\}/';

    /** @var array<string, CommunicationTemplate|null> */
    private array $loaded = [];

    public function __construct(private readonly SchoolContext $context, private readonly AuditLogger $audit) {}

    /**
     * @return array{subject: string, body: string, customised: bool, template: CommunicationTemplate|null}
     */
    public function get(TemplateKey $key): array
    {
        $cacheKey = $this->context->idOrFail().'.'.$key->value;
        $row = array_key_exists($cacheKey, $this->loaded)
            ? $this->loaded[$cacheKey]
            : ($this->loaded[$cacheKey] = CommunicationTemplate::query()->where('key', $key->value)->with('updater:id,name')->first());

        return [
            'subject' => $row?->subject ?? $key->defaultSubject(),
            'body' => $row?->body ?? $key->defaultBody(),
            'customised' => $row !== null,
            'template' => $row,
        ];
    }

    /**
     * @param  array<string, string|int|null>  $values
     * @return array{subject: string, body: string}
     */
    public function render(TemplateKey $key, array $values): array
    {
        $template = $this->get($key);

        return ['subject' => $this->fill($template['subject'], $key, $values), 'body' => $this->fill($template['body'], $key, $values)];
    }

    /**
     * The non-empty lines of a rendered body, for emails (each line becomes a paragraph).
     *
     * @return list<string>
     */
    public static function lines(string $body): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $body)), fn (string $line) => $line !== ''));
    }

    /**
     * Renders with sample values, for the edit page preview.
     *
     * @return array{subject: string, body: string}
     */
    public function preview(TemplateKey $key, ?string $subject = null, ?string $body = null): array
    {
        $samples = self::samples();
        $values = array_intersect_key($samples, $key->variables());

        return [
            'subject' => $this->fill($subject ?? $this->get($key)['subject'], $key, $values),
            'body' => $this->fill($body ?? $this->get($key)['body'], $key, $values),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function save(User $actor, TemplateKey $key, array $data): CommunicationTemplate
    {
        $this->authorize($actor, Permission::CommunicationTemplatesManage);
        $data = $this->validate($key, $data);

        $row = CommunicationTemplate::query()->where('key', $key->value)->first() ?? (new CommunicationTemplate)->forceFill(['key' => $key]);
        $changed = array_keys(array_filter(['subject' => $row->subject !== $data['subject'], 'body' => $row->body !== $data['body']]));
        $row->forceFill(['subject' => $data['subject'], 'body' => $data['body'], 'updated_by' => $actor->getKey()])->save();
        $this->loaded = [];

        $this->audit->record('communication.template_updated', $row, ['key' => $key->value, 'changed' => $changed], actor: $actor);

        return $row;
    }

    public function reset(User $actor, TemplateKey $key): void
    {
        $this->authorize($actor, Permission::CommunicationTemplatesManage);
        $row = CommunicationTemplate::query()->where('key', $key->value)->first();

        if ($row === null) {
            return;
        }

        $row->delete();
        $this->loaded = [];
        $this->audit->record('communication.template_reset', null, ['key' => $key->value], actor: $actor);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{subject: string, body: string}
     */
    public function validate(TemplateKey $key, array $data): array
    {
        $validator = Validator::make($data, [
            'subject' => ['required', 'string', 'max:200', 'not_regex:/[\r\n]/'],
            'body' => ['required', 'string', 'max:2000'],
        ], ['subject.not_regex' => 'The subject must be a single line.']);

        $validator->after(function ($validator) use ($key, $data) {
            foreach (['subject', 'body'] as $field) {
                $text = (string) ($data[$field] ?? '');

                if (($problem = $this->problem($key, $text)) !== null) {
                    $validator->errors()->add($field, $problem);
                }
            }
        });

        $validated = $validator->validate();

        return ['subject' => trim($validated['subject']), 'body' => trim(str_replace("\r\n", "\n", $validated['body']))];
    }

    /** Why a template text cannot be used, or null. */
    public function problem(TemplateKey $key, string $text): ?string
    {
        if (preg_match('/\{!!|!!\}|\{\{\{|@php|@\{\{|<\?|<\s*[a-z!\/]/i', $text) === 1) {
            return 'Templates are plain text: HTML, PHP and Blade syntax are not allowed.';
        }

        $allowed = array_keys($key->variables());
        preg_match_all(self::PLACEHOLDER, $text, $matches);

        foreach ($matches[1] as $name) {
            if (! in_array($name, $allowed, true)) {
                return "{{ {$name} }} is not available here. Use: ".implode(', ', array_map(fn ($v) => "{{ {$v} }}", $allowed)).'.';
            }
        }

        // Any braces left once the valid placeholders are removed are malformed placeholders.
        if (preg_match('/\{\{|\}\}/', (string) preg_replace(self::PLACEHOLDER, '', $text)) === 1) {
            return 'Write placeholders as {{ name }}, using only lower-case letters and underscores.';
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    public static function samples(): array
    {
        return [
            'school_name' => 'Bright Future School', 'recipient_name' => 'Mrs Akosua Mensah', 'student_name' => 'Ama Mensah',
            'class_name' => 'Basic 4 A', 'guardian_name' => 'Akosua Mensah', 'student_names' => 'Ama Mensah and Kojo Mensah',
            'role_name' => 'Teacher', 'date' => '15 January 2027', 'status' => 'absent', 'balance' => 'GHS 450.00',
            'invoice_count' => '2', 'due_date' => '31 January 2027', 'amount' => 'GHS 300.00', 'receipt_number' => 'RCT-00012',
            'payment_date' => '15 January 2027', 'term_name' => 'Term 2', 'examination' => 'End of Term 2 Examination',
        ];
    }

    /**
     * @param  array<string, string|int|null>  $values
     */
    private function fill(string $text, TemplateKey $key, array $values): string
    {
        $allowed = $key->variables();

        return (string) preg_replace_callback(self::PLACEHOLDER, fn (array $m) => array_key_exists($m[1], $allowed) ? (string) ($values[$m[1]] ?? '') : '', $text);
    }
}
