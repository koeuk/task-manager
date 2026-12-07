<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate(['per_page' => 'nullable|integer|min:1|max:100', 'unread' => 'nullable|boolean']);
        $query = AppNotification::visibleTo($request->user());
        $unread = (clone $query)->whereNull('read_at')->count();
        if ($request->boolean('unread')) {
            $query->whereNull('read_at');
        }
        $page = $query->with('invitation:id,status,expires_at')->orderByDesc('id')->paginate($data['per_page'] ?? 25);

        return response()->json([...$page->toArray(), 'unread_count' => $unread]);
    }

    public function read(Request $request, int $notification)
    {
        AppNotification::visibleTo($request->user())->findOrFail($notification)->update(['read_at' => now()]);

        return response()->json(['message' => 'Notification marked as read.']);
    }

    public function readAll(Request $request)
    {
        AppNotification::visibleTo($request->user())->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['message' => 'All notifications marked as read.']);
    }
}
