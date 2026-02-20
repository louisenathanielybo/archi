<?php

namespace App\Providers;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;
use App\Models\Query; // import your Query model
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\App;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {

        if (App::environment('production')) {
        URL::forceScheme('https');
    }
        // Optional: SQL logging for debugging. Keep it local-only and avoid dumping large/binary bindings
        // (e.g., image BLOB uploads) into laravel.log.
        if (App::environment('local') && config('app.debug')) {
            DB::listen(function ($query) {
                $trace = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))
                    ->pluck('file')
                    ->filter()
                    ->take(10)
                    ->implode("\n");

                $bindings = array_map(static function ($binding) {
                    if (!is_string($binding)) {
                        return $binding;
                    }

                    $length = strlen($binding);
                    if ($length > 200) {
                        return "[omitted:{$length} bytes]";
                    }

                    if (strpos($binding, "\0") !== false) {
                        return "[binary:{$length} bytes]";
                    }

                    return $binding;
                }, $query->bindings);

                Log::debug('SQL: ' . $query->sql, [
                    'bindings' => $bindings,
                    'trace' => $trace,
                ]);
            });
        }

        // <-- ADD THIS: ensure employeeNum is valid on every Query create
        Query::creating(function (Query $model) {
            // treat both null/empty and literal 0 as "not valid"
            $emp = $model->employeeNum ?? null;
            if (empty($emp) || (string)$emp === '0') {
                if (Auth::check()) {
                    // use logged-in user's employeeNum (your schema uses employeeNum as PK)
                    $model->employeeNum = Auth::user()->employeeNum;
                } else {
                    // fallback: use a reserved system id (must exist in users table)
                    $model->employeeNum = $employeeNum; // or 'GUEST' or 'BOT' — create this user (see Option B)
                }
            }
        });
    }
}
