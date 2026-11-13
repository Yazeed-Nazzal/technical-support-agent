<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ViewSupportTicketRequest extends FormRequest
{
    /** Restrict each ticket workspace to its intended account roles. */
    public function authorize(): bool
    {
        return $this->routeIs('support-tickets*')
            ? in_array($this->user()?->role, ['support_agent', 'admin'], true)
            : $this->user()?->role === 'student';
    }

    /**
     * Validate list filters and pagination; staff queues never include solved tickets.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $statuses = $this->routeIs('support-tickets*') ? ['open', 'in_progress'] : ['open', 'in_progress', 'resolved', 'closed'];

        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in($statuses)],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
