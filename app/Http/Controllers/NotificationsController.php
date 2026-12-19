<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationsController extends Controller
{
    /** The signed-in user's latest notifications, newest first. */
    public function index(Request $request): JsonResponse
    {
        return response()->json($request->user()->notifications()->limit(50)->get()->map(fn ($notification) => [
            'id' => $notification->id,
            'title' => $notification->data['title'],
            'text' => $notification->data['text'],
            'url' => $notification->data['url'],
            'read' => $notification->read_at !== null,
            'sent_at' => $notification->created_at->toIso8601String(),
        ]));
    }

    public function markRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(null, 204);
    }
}
