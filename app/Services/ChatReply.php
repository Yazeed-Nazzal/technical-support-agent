<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;

class ChatReply
{
    public const array TYPES = ['answer', 'needs_information', 'diagnosis'];

    public const array MISSING_FIELDS = ['order_reference', 'course', 'issue_details'];

    /**
     * Normalize model output into the public contract, with a safe fallback for invalid replies.
     *
     * @param  array<array-key, mixed>  $output
     * @return array{type:string,message:string,missing_fields:list<string>}
     */
    public static function fromModel(array $output): array
    {
        $validator = Validator::make($output, [
            'type' => ['required', 'in:'.implode(',', self::TYPES)],
            'message' => ['required', 'string', 'max:2000'],
            'missing_fields' => ['present', 'array', 'list', 'max:3', 'required_if:type,needs_information', 'prohibited_unless:type,needs_information'],
            'missing_fields.*' => ['required', 'string', 'distinct', 'in:'.implode(',', self::MISSING_FIELDS)],
        ]);

        if ($validator->fails()) {
            return self::answer('ما قدرت أجهّز رد واضح. ممكن تعيد صياغة سؤالك؟');
        }

        return [
            'type' => $output['type'],
            'message' => trim($output['message']),
            'missing_fields' => $output['missing_fields'],
        ];
    }

    /**
     * Wrap a trusted message or a legacy text reply.
     *
     * @return array{type:string,message:string,missing_fields:list<string>}
     */
    public static function answer(string $message): array
    {
        return ['type' => 'answer', 'message' => $message, 'missing_fields' => []];
    }

    /**
     * Read the saved reply or older plain text without exposing raw structured payloads.
     *
     * @return array{type:string,message:string,missing_fields:list<string>}
     */
    public static function fromStored(string $reply): array
    {
        $decoded = json_decode($reply, true);

        return is_array($decoded) ? self::fromModel($decoded) : self::answer($reply);
    }
}
