<?php

namespace App\Http\Requests\Platform;

use App\Enums\SupportTicketCategory;
use App\Enums\SupportTicketPriority;
use App\Models\Platform\SupportTicket;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSupportTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', SupportTicket::class);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:5000'],
            'category' => ['required', Rule::enum(SupportTicketCategory::class)],
            'priority' => ['required', Rule::enum(SupportTicketPriority::class)],
            'school' => ['nullable', 'string', 'size:26'],
            'assigned_to' => ['nullable', 'integer'],
        ];
    }
}
