<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class HrAnnouncementController extends Controller
{
    public function store(Request $request)
    {
        try {
            $employeeNum = Auth::user()->employeeNum ?? null;
            if (!$employeeNum) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unauthorized. Please sign in again.'
                    ], 401);
                }
                return redirect()->route('login');
            }

            $request->validate([
                'title' => 'required|string|max:50',
                'description' => 'required|string',
                'image' => 'nullable|image|max:10240', // optional image up to 10MB
                'expiry_date' => 'nullable|date|after_or_equal:today',
            ]);

            $columns = [];
            try {
                $columns = Schema::getColumnListing('announcements');
            } catch (\Throwable $e) {
                // If schema introspection fails on some hosts, fall back to the legacy column names.
                $columns = [];
            }

            $createdAtColumn = in_array('createdAt', $columns, true)
                ? 'createdAt'
                : (in_array('created_at', $columns, true) ? 'created_at' : null);

            $isActiveColumn = in_array('isActive', $columns, true)
                ? 'isActive'
                : (in_array('is_active', $columns, true) ? 'is_active' : null);

            $employeeNumColumn = in_array('employeeNum', $columns, true)
                ? 'employeeNum'
                : (in_array('employee_num', $columns, true) ? 'employee_num' : 'employeeNum');

            $imageData = null;
            if ($request->hasFile('image')) {
                $imageData = file_get_contents($request->file('image')->getRealPath());
            }

            $payload = [
                $employeeNumColumn => $employeeNum,
                'title' => $request->title,
                'description' => $request->description,
                'image' => $imageData,
                'expiry_date' => $request->expiry_date,
            ];
            if ($createdAtColumn) {
                $payload[$createdAtColumn] = now();
            }
            if ($isActiveColumn) {
                $payload[$isActiveColumn] = 1;
            }

            DB::table('announcements')->insert($payload);

            // Return JSON for AJAX requests
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Announcement posted successfully!'
                ]);
            }

            return redirect()->back()->with('success', 'Announcement posted successfully!');
        } catch (\Illuminate\Validation\ValidationException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->validator->errors()->first()
                ], 422);
            }
            throw $e;
        } catch (QueryException $e) {
            // Common shared-hosting failures:
            // - Data too long for column 'image' (MySQL error 1406 / SQLSTATE 22001)
            // - Unknown column (1054 / SQLSTATE 42S22)
            $sqlState = $e->errorInfo[0] ?? null;
            $driverCode = $e->errorInfo[1] ?? null;

            Log::error('Announcement store DB error', [
                'sql_state' => $sqlState,
                'driver_code' => $driverCode,
                'message' => $e->getMessage(),
            ]);

            $userMessage = 'Failed to create announcement. Please try again.';
            $status = 500;

            if ($sqlState === '22001' || (int)$driverCode === 1406) {
                $userMessage = 'Image is too large for the server database. Please upload a smaller image, or run the latest DB migration to widen the announcements image column.';
                $status = 413;
            } elseif ($sqlState === '42S22' || (int)$driverCode === 1054) {
                $userMessage = 'Server database schema is out of sync. Please run migrations on the server.';
                $status = 500;
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $userMessage,
                ], $status);
            }

            return redirect()->back()->with('error', $userMessage);
        } catch (\Exception $e) {
            Log::error('Announcement store error', ['exception' => $e]);
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    // Don't return raw exception messages here; they may include non-UTF8/binary data
                    // (e.g., from DB/driver errors) and can break JSON encoding.
                    'message' => 'Failed to create announcement. Please try again.'
                ], 500);
            }
            return redirect()->back()->with('error', 'Failed to create announcement');
        }
    }
}
