<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

class HrRoundRobinAssigner
{
    /**
     * Picks the next HR employeeNum in a round-robin cycle.
     *
     * @param array $activeHrEmployeeNums
     * @return string|null
     */
    public static function pickNext(array $activeHrEmployeeNums): ?string
    {
        $hrs = array_values(array_filter(array_map('strval', $activeHrEmployeeNums), fn ($v) => $v !== ''));
        sort($hrs);

        if (count($hrs) === 0) {
            return null;
        }

        return DB::transaction(function () use ($hrs) {
            $now = now();

            $state = DB::table('hr_assignment_state')->lockForUpdate()->where('id', 1)->first();

            $lastIndex = -1;
            if ($state) {
                $lastIndex = (int) ($state->last_index ?? -1);
            } else {
                DB::table('hr_assignment_state')->insert([
                    'id' => 1,
                    'last_index' => -1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $count = count($hrs);
            $nextIndex = ($lastIndex + 1) % $count;

            DB::table('hr_assignment_state')->where('id', 1)->update([
                'last_index' => $nextIndex,
                'updated_at' => $now,
            ]);

            return $hrs[$nextIndex] ?? null;
        });
    }
}
