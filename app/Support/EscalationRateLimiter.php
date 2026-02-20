<?php

namespace App\Support;

use App\Models\HrInbox;
use Carbon\Carbon;

class EscalationRateLimiter
{
    public const LIMIT = 3;
    public const WINDOW_HOURS = 24;

    /**
     * @return array{allowed:bool, limit:int, remaining:int, used:int, reset_at:?string}
     */
    public static function check(?string $employeeNum, bool $isUrgent = false): array
    {
        $limit = self::LIMIT;
        $windowHours = self::WINDOW_HOURS;

        // Urgent / high-priority cases bypass the rate limit.
        if ($isUrgent) {
            return [
                'allowed' => true,
                'limit' => $limit,
                'remaining' => $limit,
                'used' => 0,
                'reset_at' => null,
            ];
        }

        $fromUser = trim((string) ($employeeNum ?? ''));
        if ($fromUser === '') $fromUser = 'GUEST';

        $now = Carbon::now();
        $windowStart = $now->copy()->subHours($windowHours);

        $used = (int) HrInbox::where('from_user', $fromUser)
            ->where('created_at', '>=', $windowStart)
            ->count();

        $remaining = max(0, $limit - $used);
        $allowed = $used < $limit;

        $resetAt = null;
        if (!$allowed) {
            $oldest = HrInbox::where('from_user', $fromUser)
                ->where('created_at', '>=', $windowStart)
                ->orderBy('created_at', 'asc')
                ->first();

            if ($oldest && $oldest->created_at) {
                $resetAt = Carbon::parse($oldest->created_at)->addHours($windowHours)->toIso8601String();
            }
        }

        return [
            'allowed' => $allowed,
            'limit' => $limit,
            'remaining' => $remaining,
            'used' => $used,
            'reset_at' => $resetAt,
        ];
    }
}
