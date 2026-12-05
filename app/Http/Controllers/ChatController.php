<?php

namespace App\Http\Controllers;

use App\Http\Requests\SendChatMessageRequest;
use App\Services\ChatRequestService;
use App\Services\TicketApprovalService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class ChatController extends Controller
{
    /** Prompt the student's own conversation and return only the assistant's final text. */
    public function store(SendChatMessageRequest $request, ChatRequestService $chat, TicketApprovalService $approvals): JsonResponse
    {
        $requestId = strtolower($request->string('request_id')->toString());
        try {
            if ($request->filled('decision')) {
                $number = $approvals->decide($request->user(), $requestId, $request->string('decision')->toString());

                return response()->json(['status' => true, 'data' => ['ticket_number' => $number]]);
            }
            $reply = $chat->respond($request->user(), $request->string('request_id')->toString(), $request->string('message')->toString());
        } catch (ModelNotFoundException) {
            return response()->json(['status' => false, 'message' => 'Ticket preview not found.'], 404);
        } catch (ConflictHttpException $exception) {
            return response()->json(['status' => false, 'message' => $exception->getMessage()], 409);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['status' => false, 'message' => 'Support assistant is temporarily unavailable. Please try again.'], 503);
        }

        return response()->json(['status' => true, 'message' => 'success', 'data' => ['reply' => $reply['message'], 'assistant_reply' => $reply, 'ticket_preview' => $approvals->preview($request->user(), $requestId)]]);
    }
}
