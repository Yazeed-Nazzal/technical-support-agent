<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendChatMessageRequest extends FormRequest
{
    /** Permit only authenticated students to invoke the student support agent. */
    public function authorize(): bool
    {
        return $this->user()?->role === 'student';
    }

    /**
     * Validate the message while keeping identity and conversation selection server-controlled.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['request_id' => ['required', 'string', 'uuid'], 'message' => ['required_without:decision', 'prohibits:decision', 'string', 'max:2000'], 'decision' => ['sometimes', 'required', 'in:approve,reject']];
    }
}
