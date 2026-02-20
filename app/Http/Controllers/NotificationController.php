<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

class NotificationController extends Controller
{
    public function employeeIndex(Request $request)
    {
        if (!Schema::hasTable('notifications')) {
            return response()->json([
                'unread_count' => 0,
                'notifications' => [],
            ]);
        }

        $user = Auth::user();
        $onlyUnread = $request->boolean('unread', false);

        $query = $user->notifications()->latest();
        if ($onlyUnread) {
            $query = $user->unreadNotifications()->latest();
        }

        $notifications = $query->limit(50)->get()->map(function ($n) {
            $data = is_array($n->data) ? $n->data : [];
            return [
                'id' => $n->id,
                'kind' => $data['kind'] ?? null,
                'title' => $data['title'] ?? null,
                'ticket_no' => $data['ticket_no'] ?? null,
                'urgency' => $data['urgency'] ?? null,
                'unread' => $n->read_at === null,
                'created_at' => optional($n->created_at)->toISOString(),
            ];
        })->values();

        return response()->json([
            'unread_count' => $user->unreadNotifications()->count(),
            'notifications' => $notifications,
        ]);
    }

    public function hrIndex(Request $request)
    {
        if (!Schema::hasTable('notifications')) {
            return response()->json([
                'unread_counts' => [
                    'urgent' => 0,
                    'high' => 0,
                    'medium' => 0,
                    'low' => 0,
                    'all' => 0,
                ],
                'notifications' => [],
            ]);
        }

        $user = Auth::user();
        $urgency = strtolower((string) $request->query('urgency', ''));
        $onlyUnread = $request->boolean('unread', false);

        $query = $user->notifications()->latest();
        if ($onlyUnread) {
            $query = $user->unreadNotifications()->latest();
        }

        $items = $query->limit(100)->get();

        $normalizeUrgency = function ($u) {
            $u = strtolower((string) $u);
            if (in_array($u, ['urgent', 'high', 'medium', 'low'], true)) return $u;
            return null;
        };

        $filtered = $items->filter(function ($n) use ($urgency, $normalizeUrgency) {
            if ($urgency === '') return true;
            $data = is_array($n->data) ? $n->data : [];
            return $normalizeUrgency($data['urgency'] ?? null) === $urgency;
        })->take(50)->values();

        $unread = $user->unreadNotifications()->get();
        $counts = [
            'urgent' => 0,
            'high' => 0,
            'medium' => 0,
            'low' => 0,
            'all' => $unread->count(),
        ];
        foreach ($unread as $n) {
            $data = is_array($n->data) ? $n->data : [];
            $u = $normalizeUrgency($data['urgency'] ?? null);
            if ($u) $counts[$u]++;
        }

        $notifications = $filtered->map(function ($n) {
            $data = is_array($n->data) ? $n->data : [];
            return [
                'id' => $n->id,
                'kind' => $data['kind'] ?? null,
                'title' => $data['title'] ?? null,
                'ticket_no' => $data['ticket_no'] ?? null,
                'urgency' => $data['urgency'] ?? null,
                'unread' => $n->read_at === null,
                'created_at' => optional($n->created_at)->toISOString(),
            ];
        })->values();

        return response()->json([
            'unread_counts' => $counts,
            'notifications' => $notifications,
        ]);
    }

    public function markRead(Request $request, string $id)
    {
        if (!Schema::hasTable('notifications')) {
            return response()->json(['success' => true]);
        }

        $user = Auth::user();

        $notification = $user->notifications()->where('id', $id)->first();
        if (!$notification) {
            return response()->json(['success' => false], 404);
        }

        if ($notification->read_at === null) {
            $notification->markAsRead();
        }

        return response()->json(['success' => true]);
    }

    public function markAllRead(Request $request)
    {
        if (!Schema::hasTable('notifications')) {
            return response()->json(['success' => true]);
        }

        $user = Auth::user();

        $urgency = strtolower((string) $request->input('urgency', ''));
        $normalizeUrgency = function ($u) {
            $u = strtolower((string) $u);
            if (in_array($u, ['urgent', 'high', 'medium', 'low'], true)) return $u;
            return null;
        };

        $unread = $user->unreadNotifications()->get();

        if ($urgency !== '' && $normalizeUrgency($urgency)) {
            $unread = $unread->filter(function ($n) use ($urgency, $normalizeUrgency) {
                $data = is_array($n->data) ? $n->data : [];
                return $normalizeUrgency($data['urgency'] ?? null) === $urgency;
            });
        }

        foreach ($unread as $n) {
            $n->markAsRead();
        }

        return response()->json(['success' => true]);
    }
}
