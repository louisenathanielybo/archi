<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Models\User;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Str;
use App\Http\Middleware\TrackLastSeen;

class AdminController extends Controller
{
    public function index(Request $request)
    {
        $admin = Auth::user();

        // Get sort parameters
        $ticketsSort = $request->get('tickets_sort', 'created_at');
        $ticketsDir = $request->get('tickets_dir', 'desc');
        $feedbackSort = $request->get('feedback_sort', 'timeStamp');
        $feedbackDir = $request->get('feedback_dir', 'desc');
        $interactionsSort = $request->get('interactions_sort', 'questionTime');
        $interactionsDir = $request->get('interactions_dir', 'desc');
        $flagsSort = $request->get('flags_sort', 'timeStamp');
        $flagsDir = $request->get('flags_dir', 'desc');

        // Delete expired announcements
        DB::table('announcements')
            ->where('expiry_date', '<', now()->toDateString())
            ->whereNotNull('expiry_date')
            ->delete();

        // Existing code...
        $kb = DB::table('knowledge_base')->orderBy('id', 'desc')->get();
        $announcements = DB::table('announcements')->orderBy('id', 'desc')->get();
        $feedback = DB::table('feedback')->orderBy('feedbackID', 'desc')->get();
        $flags = DB::table('flaggedresponse')->orderBy('flaggedID', 'desc')->get();
        // Get flagged count for KPI
        $flaggedCount = DB::table('flaggedresponse')->count();
        
        // 🆕 GET HR_INBOX DATA FOR CHATBOT TICKETS - all data for client-side pagination
        $ticketsForKPI = DB::table('hr_inbox')->get(); // For KPI calculations
        $ticketsSortColumn = in_array($ticketsSort, ['ticket_no', 'from_user', 'category', 'priority', 'status', 'created_at']) ? $ticketsSort : 'created_at';
        $tickets = DB::table('hr_inbox')
            ->select('*')
            ->orderBy($ticketsSortColumn, $ticketsDir)
            ->get();
        
        // Get all tickets data for JavaScript (date, priority, status)
        $allTicketsData = DB::table('hr_inbox')
            ->select(
                DB::raw('DATE(created_at) as ticket_date'),
                'priority',
                'status'
            )
            ->get();
        
        // Calculate ticket KPIs
        $totalTickets = $ticketsForKPI->count();
        $unresolvedTickets = $ticketsForKPI->whereIn('status', ['Open', 'Replied', 'Waiting for HR'])->count();
        $resolvedTickets = $ticketsForKPI->where('status', 'Resolved')->count();
        $expiredTickets = $ticketsForKPI->where('is_expired', true)->whereIn('status', ['Open', 'Replied', 'Waiting for HR'])->count();

        // Calculate most frequent category
        $categoryCounts = $ticketsForKPI->groupBy('category')->map(function($group) {
            return $group->count();
        });
        $mostFrequentCategory = null;
        $mostFrequentCategoryCount = 0;
        if ($categoryCounts->isNotEmpty()) {
            $mostFrequentCategory = $categoryCounts->keys()->first();
            $mostFrequentCategoryCount = $categoryCounts->first();
            foreach ($categoryCounts as $category => $count) {
                if ($count > $mostFrequentCategoryCount) {
                    $mostFrequentCategory = $category;
                    $mostFrequentCategoryCount = $count;
                }
            }
        }

        // 🆕 Calculate week-over-week changes for ticket statistics
        $lastWeekStart = now()->subWeek()->startOfWeek();
        $lastWeekEnd = now()->subWeek()->endOfWeek();
        $thisWeekStart = now()->startOfWeek();
        
        $lastWeekTickets = DB::table('hr_inbox')
            ->whereBetween('created_at', [$lastWeekStart, $lastWeekEnd])
            ->get();
        $thisWeekTickets = DB::table('hr_inbox')
            ->where('created_at', '>=', $thisWeekStart)
            ->get();
            
        $lastWeekTotal = $lastWeekTickets->count();
        $thisWeekTotal = $thisWeekTickets->count();
        $lastWeekUnresolved = $lastWeekTickets->whereIn('status', ['Open', 'Replied', 'Waiting for HR'])->count();
        $thisWeekUnresolved = $thisWeekTickets->whereIn('status', ['Open', 'Replied', 'Waiting for HR'])->count();
        $lastWeekResolved = $lastWeekTickets->where('status', 'Resolved')->count();
        $thisWeekResolved = $thisWeekTickets->where('status', 'Resolved')->count();
        
        $totalTicketsChange = $thisWeekTotal - $lastWeekTotal;
        $unresolvedTicketsChange = $thisWeekUnresolved - $lastWeekUnresolved;
        $resolvedTicketsChange = $thisWeekResolved - $lastWeekResolved;

        // 🆕 NEW: Get data for dashboard KPIs
        $activeUsers = DB::table('users')->where('status', 'Active')->count();
        
        // Bot-resolved queries (queries handled by bot, not escalated)
        $botResolvedQueries = DB::table('queries')->where('handledBy', 'Bot')->count();
        
        $escalatedQueries = $totalTickets; // All tickets are escalated queries
        $pendingQueries = $ticketsForKPI->whereIn('status', ['Open', 'Replied', 'Waiting for HR'])->count(); // Pending = all unresolved tickets
        $ticketResolvedQueries = $ticketsForKPI->where('status', 'Resolved')->count(); // Resolved tickets
        
        // Resolved = Bot-resolved queries + Resolved tickets
        $resolvedQueries = $botResolvedQueries + $ticketResolvedQueries;
        
        // Total Interactions = Bot-resolved + All escalated queries (tickets)
        $totalInteractions = $botResolvedQueries + $escalatedQueries;
        
        // 🆕 NEW: Get data for resolution chart
        $escalatedCount = $escalatedQueries;
        
        // 🆕 NEW: Get feedback data for feedback tab with pagination
        $feedbackSortColumn = in_array($feedbackSort, ['feedbackID', 'rating', 'timeStamp']) ? $feedbackSort : 'timeStamp';
        

        $feedbackData = DB::table('feedback')
            ->join('users', 'feedback.employeeNum', '=', 'users.employeeNum')
            ->select('feedback.*', 'users.firstName', 'users.lastName')
            ->orderBy('feedback.' . $feedbackSortColumn, $feedbackDir)
            ->get()
            ->map(function($feedback) {
                $feedback->formatted_date = \Carbon\Carbon::parse($feedback->timeStamp)->format('Y-m-d');
                return $feedback;
            });

        // 🆕 NEW: Get data for performance tab - all interactions for client-side pagination
        $interactionsSortColumn = in_array($interactionsSort, ['question', 'questionTime', 'isEscalated', 'response_time_seconds']) ? $interactionsSort : 'questionTime';
        $recentInteractions = DB::table('queries')
            ->join('users', 'queries.employeeNum', '=', 'users.employeeNum')
            ->select('queries.*', 'users.firstName', 'users.lastName', 
                DB::raw('TIMESTAMPDIFF(MICROSECOND, queries.questionTime, IFNULL(queries.responseTime, queries.questionTime)) / 1000000.0 as response_time_seconds'));
        
        // Handle response_time_seconds sorting (calculated column)
        if ($interactionsSort === 'response_time_seconds') {
            $recentInteractions = $recentInteractions
                ->orderBy(DB::raw('TIMESTAMPDIFF(MICROSECOND, queries.questionTime, IFNULL(queries.responseTime, queries.questionTime))'), $interactionsDir)
                ->get();
        } else {
            $recentInteractions = $recentInteractions
                ->orderBy('queries.' . $interactionsSortColumn, $interactionsDir)
                ->get();
        }

        // Get all interactions data for JavaScript (date + response time only)
        // Include a flag to identify if response time is valid (not equal to question time)
        // Combine queries (bot interactions) with tickets (escalated interactions)
        // Only include bot-handled queries to match dashboard's totalInteractions calculation
        $queryInteractions = DB::table('queries')
            ->where('handledBy', 'Bot')
            ->select(
                DB::raw("DATE_FORMAT(questionTime, '%Y-%m-%d') as query_date"),
                DB::raw('TIMESTAMPDIFF(MICROSECOND, questionTime, IFNULL(responseTime, questionTime)) / 1000000.0 as response_time_seconds'),
                DB::raw('CASE WHEN responseTime IS NOT NULL AND responseTime != questionTime THEN 1 ELSE 0 END as has_valid_response_time'),
                DB::raw("'query' as interaction_type")
            );
        
        $ticketInteractions = DB::table('hr_inbox')
            ->select(
                DB::raw("DATE_FORMAT(created_at, '%Y-%m-%d') as query_date"),
                DB::raw('0 as response_time_seconds'),
                DB::raw('0 as has_valid_response_time'),
                DB::raw("'ticket' as interaction_type")
            );
        
        $allInteractionsData = $queryInteractions->unionAll($ticketInteractions)->get();

        $flagsSortColumn = in_array($flagsSort, ['flaggedID', 'reasonID', 'timeStamp', 'status']) ? $flagsSort : 'timeStamp';
        
        $flaggedResponses = DB::table('flaggedresponse')
            ->join('users', 'flaggedresponse.employeeNum', '=', 'users.employeeNum')
            ->join('queries', 'flaggedresponse.queryID', '=', 'queries.queryID')
            ->select('flaggedresponse.*', 'users.firstName', 'users.lastName', 'queries.question', 'queries.response as bot_response')
            ->orderBy('flaggedresponse.' . $flagsSortColumn, $flagsDir)
            ->get();

        // Calculate average response time from bot queries with actual response time data
        // Only include queries where responseTime differs from questionTime
        $avgResponseTime = DB::table('queries')
            ->where('handledBy', 'Bot')
            ->whereNotNull('responseTime')
            ->whereRaw('responseTime != questionTime')
            ->select(DB::raw('AVG(TIMESTAMPDIFF(MICROSECOND, questionTime, responseTime) / 1000000.0) as avg_seconds'))
            ->value('avg_seconds') ?? 0;

        // Get users with pagination and search (exclude archived accounts)
        $search = request('search', '');
        $users = DB::table('users')
            ->select('employeeNum', 'email', 'firstName', 'lastName', 'middleName', 'role', 'sex', 'age', 'profile_picture', 'about', 'status', 'dob', 'last_seen_at')
            ->where('is_archived', false) // Exclude archived accounts
            ->when($search, function($query, $search) {
                return $query->where(function($q) use ($search) {
                    $q->where('employeeNum', 'like', "%{$search}%")
                      ->orWhere('firstName', 'like', "%{$search}%")
                      ->orWhere('lastName', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('role', 'like', "%{$search}%");
                });
            })
            ->orderBy('employeeNum', 'asc')
            ->paginate(20, ['*'], 'accounts_page');
        
        // 🆕 Add online status to each user
        $users->getCollection()->transform(function ($user) {
            $user->is_online = TrackLastSeen::isUserOnline($user->employeeNum);
            return $user;
        });

        // 🆕 Get Most Asked Topics from queries and tickets tables
        $mostAskedTopics = $this->calculateMostAskedTopics(DB::table('queries'), DB::table('hr_inbox'));

        // Get active tab from URL parameter, session, or default to dashboard
        $active_tab = $request->get('active_tab', 'dashboard');
        
        // Store in session for form submissions
        session(['active_tab' => $active_tab]);

        return view('admin.admin_dashboard', compact(
            'admin', 'kb', 'announcements', 'feedback', 'flags', 'users', 'search', 
            'active_tab', 'tickets', 'totalTickets', 'unresolvedTickets', 'resolvedTickets', 'expiredTickets',
            'totalTicketsChange', 'unresolvedTicketsChange', 'resolvedTicketsChange',
            'mostFrequentCategory', 'mostFrequentCategoryCount',
            'activeUsers', 'totalInteractions', 'escalatedQueries',
            'resolvedQueries', 'pendingQueries', 'escalatedCount',
            'feedbackData', 'recentInteractions', 'flaggedResponses', 'mostAskedTopics', 'avgResponseTime',
            'allInteractionsData', 'allTicketsData',
            'ticketsSort', 'ticketsDir', 'feedbackSort', 'feedbackDir', 
            'interactionsSort', 'interactionsDir', 'flagsSort', 'flagsDir',
            'flaggedCount'
        ));
    }

    // Add new KB entry
    public function addKnowledge(Request $request)
    {
        $request->validate([
            'question' => 'required|string',
            'answer' => 'required|string',
        ]);

        DB::table('knowledge_base')->insert([
            'question' => $request->question,
            'answer' => $request->answer,
        ]);

        return redirect()->route('admin.dashboard')->with('success', 'Knowledge entry added successfully!');
    }

    // Delete KB entry
    public function deleteKnowledge($id)
    {
        DB::table('knowledge_base')->where('id', $id)->delete();
        return redirect()->route('admin.dashboard')->with('success', 'Entry deleted successfully!');
    }

    // Add announcement
    public function addAnnouncement(Request $request)
    {
        $request->validate([
            'title' => 'required|string',
            'content' => 'required|string',
        ]);

        DB::table('announcements')->insert([
            'title' => $request->title,
            'content' => $request->content,
        ]);

        return redirect()->route('admin.dashboard')->with('success', 'Announcement published!');
    }

    // Delete announcement
    public function deleteAnnouncement($id)
    {
        DB::table('announcements')->where('id', $id)->delete();
        return redirect()->route('admin.dashboard')->with('success', 'Announcement deleted!');
    }

    // Update Profile (picture + about)
    public function updateProfile(Request $request)
    {
        $admin = Auth::user();

        $wantsJson = $request->ajax() || $request->wantsJson();

        // Check if this is a password change request
        if ($request->filled('change_password')) {
            // Validate password change
            $validator = Validator::make($request->all(), [
                'current_password' => 'required',
                'password' => 'required|min:8|confirmed',
            ]);

            if ($validator->fails()) {
                if ($wantsJson) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Validation failed',
                        'errors' => $validator->errors(),
                    ], 422);
                }
                return redirect()->to(route('admin.dashboard') . '#account-settings')
                    ->withErrors($validator)
                    ->with('active_tab', 'account-settings');
            }

            // Verify current password
            if (!Hash::check($request->current_password, $admin->password)) {
                if ($wantsJson) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Current password is incorrect.',
                    ], 422);
                }
                return redirect()->to(route('admin.dashboard') . '#account-settings')
                    ->with('error', 'Current password is incorrect.')
                    ->with('active_tab', 'account-settings');
            }

            // Update password
            DB::table('users')
                ->where('employeeNum', $admin->employeeNum)
                ->update(['password' => Hash::make($request->password)]);

            if ($wantsJson) {
                return response()->json([
                    'success' => true,
                    'message' => 'Password changed successfully!',
                ]);
            }

            return redirect()->to(route('admin.dashboard') . '#account-settings')
                ->with('success', 'Password changed successfully!')
                ->with('active_tab', 'account-settings');
        }

        // Handle regular profile update
        $data = [];
        
        // Handle profile picture upload
        if ($request->hasFile('profile_picture')) {
            $file = $request->file('profile_picture');
            if (!$file->isValid()) {
                if ($wantsJson) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Upload failed: invalid file upload (check PHP upload limits).',
                    ], 422);
                }
                return redirect()->to(route('admin.dashboard') . '#account-settings')
                    ->with('error', 'Upload failed: invalid file upload (check PHP upload limits).')
                    ->with('active_tab', 'account-settings');
            }

            $uploadsDir = public_path('uploads');
            try {
                if (!File::exists($uploadsDir)) {
                    File::makeDirectory($uploadsDir, 0775, true);
                }
            } catch (\Throwable $e) {
                Log::error('Failed to create uploads dir: ' . $e->getMessage());
                if ($wantsJson) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Upload failed: server cannot create the uploads folder.',
                    ], 500);
                }
                return redirect()->to(route('admin.dashboard') . '#account-settings')
                    ->with('error', 'Upload failed: server cannot create the uploads folder.')
                    ->with('active_tab', 'account-settings');
            }

            if (!is_dir($uploadsDir) || !is_writable($uploadsDir)) {
                Log::error('Uploads dir not writable', ['dir' => $uploadsDir]);
                if ($wantsJson) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Upload failed: uploads folder is not writable on the server.',
                    ], 500);
                }
                return redirect()->to(route('admin.dashboard') . '#account-settings')
                    ->with('error', 'Upload failed: uploads folder is not writable on the server.')
                    ->with('active_tab', 'account-settings');
            }

            $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
            $filename = (string) Str::uuid() . '.' . $ext;

            try {
                $file->move($uploadsDir, $filename);
            } catch (\Throwable $e) {
                Log::error('Admin profile picture move failed: ' . $e->getMessage());
                if ($wantsJson) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Upload failed while saving the file on the server.',
                    ], 500);
                }
                return redirect()->to(route('admin.dashboard') . '#account-settings')
                    ->with('error', 'Upload failed while saving the file on the server.')
                    ->with('active_tab', 'account-settings');
            }

            $data['profile_picture'] = $filename;
        }

        // Handle other profile fields
        if ($request->filled('firstName')) {
            $data['firstName'] = $request->firstName;
        }
        
        if ($request->filled('lastName')) {
            $data['lastName'] = $request->lastName;
        }
        
        if ($request->has('middleName')) {
            $data['middleName'] = $request->middleName;
        }
        
        if ($request->filled('email')) {
            // Check if email is unique (excluding current user)
            $existingEmail = DB::table('users')
                ->where('email', $request->email)
                ->where('employeeNum', '!=', $admin->employeeNum)
                ->first();
                
            if ($existingEmail) {
                if ($wantsJson) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Email already in use.',
                    ], 422);
                }
                return redirect()->to(route('admin.dashboard') . '#account-settings')
                    ->with('error', 'Email already in use.')
                    ->with('active_tab', 'account-settings');
            }
            
            $data['email'] = $request->email;
        }
        
        if ($request->filled('dob')) {
            $birthDate = \Carbon\Carbon::parse($request->dob);
            $age = $birthDate->diffInYears(now());
            $data['dob'] = $birthDate->format('Y-m-d');
            $data['age'] = $age;
        }
        
        if ($request->filled('sex')) {
            $data['sex'] = $request->sex;
        }

        if ($request->has('about')) {
            $data['about'] = $request->about;
        }

        if (!empty($data)) {
            DB::table('users')->where('employeeNum', $admin->employeeNum)->update($data);
        }

        if ($wantsJson) {
            $fresh = DB::table('users')->where('employeeNum', $admin->employeeNum)->first();
            return response()->json([
                'success' => true,
                'message' => 'Profile updated successfully!',
                'user' => [
                    'employeeNum' => $fresh->employeeNum ?? null,
                    'firstName' => $fresh->firstName ?? null,
                    'middleName' => $fresh->middleName ?? null,
                    'lastName' => $fresh->lastName ?? null,
                    'email' => $fresh->email ?? null,
                    'sex' => $fresh->sex ?? null,
                    'dob' => $fresh->dob ?? null,
                    'age' => $fresh->age ?? null,
                    'about' => $fresh->about ?? null,
                    'profile_picture_url' => isset($fresh->profile_picture) && $fresh->profile_picture
                        ? asset('uploads/' . $fresh->profile_picture)
                        : null,
                ],
            ]);
        }

        return redirect()->to(route('admin.dashboard') . '#account-settings')
            ->with('success', 'Profile updated successfully!')
            ->with('active_tab', 'account-settings');
    }

    // 🆕 CREATE ACCOUNT - Updated to work with users table
    public function createAccount(Request $request)
    {
        $minBirth = now()->subYears(65)->format('Y-m-d'); // Earliest acceptable (oldest user 65)
        $maxBirth = now()->subYears(18)->format('Y-m-d'); // Latest acceptable (youngest user 18)
        $validator = Validator::make($request->all(), [
            'employeeNum' => 'required|unique:users',
            'email' => 'required|email|unique:users',
            'password' => 'required|min:8|confirmed',
            'firstName' => 'required|string|max:255',
            'lastName' => 'required|string|max:255',
            'middleName' => 'nullable|string|max:255',
            'role' => 'required|in:Employee,HR',
            'sex' => 'required|in:Male,Female',
            'dob' => 'required|date|after_or_equal:'.$minBirth.'|before_or_equal:'.$maxBirth,
            'about' => 'nullable|string|max:255',
            'status' => 'required|in:Active,Deactivated'
        ]);

        if ($validator->fails()) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }
            return redirect()->route('admin.dashboard')
                ->withErrors($validator)
                ->withInput()
                ->with('active_tab', 'account-management');
        }

        try {
            // Compute age from dob
            $birthDate = \Carbon\Carbon::parse($request->dob);
            $age = $birthDate->diffInYears(now());
            DB::table('users')->insert([
                'employeeNum' => $request->employeeNum,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'firstName' => $request->firstName,
                'lastName' => $request->lastName,
                'middleName' => $request->middleName,
                'role' => $request->role,
                'sex' => $request->sex,
                'age' => $age,
                'dob' => $birthDate->format('Y-m-d'),
                'about' => $request->about,
                'status' => $request->status,
                'profile_picture' => 'default.png'
            ]);

            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Account created successfully!'
                ]);
            }
            return redirect()->route('admin.dashboard')
                ->with('success', 'Account created successfully!')
                ->with('active_tab', 'account-management');
            
        } catch (\Exception $e) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to create account: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->route('admin.dashboard')
                ->withErrors(['error' => 'Failed to create account: ' . $e->getMessage()])
                ->withInput()
                ->with('active_tab', 'account-management');
        }
    }

    public function updateAccount(Request $request, $employeeNum)
    {
        \Log::info('Update account request:', [
            'employeeNum' => $employeeNum, 
            'data' => $request->all()
        ]);
        
        // Check if the account being edited is an admin (and not the current user)
        $targetUser = DB::table('users')->where('employeeNum', $employeeNum)->first();
        if ($targetUser && $targetUser->role === 'Admin' && $targetUser->employeeNum != Auth::user()->employeeNum) {
            return redirect()->route('admin.dashboard')
                ->with('error', 'You cannot edit other admin accounts.')
                ->with('active_tab', 'account-management');
        }
        
        // 🆕 Prevent deactivating an online user
        if ($request->status === 'Deactivated' && $targetUser && $targetUser->status === 'Active') {
            if (TrackLastSeen::isUserOnline($employeeNum)) {
                \Log::warning('Attempt to deactivate online user:', ['employeeNum' => $employeeNum]);
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Cannot deactivate this account because the user is currently online. Please wait until they log out.'
                    ], 422);
                }
                return redirect()->route('admin.dashboard')
                    ->with('error', 'Cannot deactivate this account because the user is currently online. Please wait until they log out.')
                    ->with('active_tab', 'account-management');
            }
        }
        
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|unique:users,email,' . $employeeNum . ',employeeNum',
            'firstName' => 'required|string|max:255',
            'lastName' => 'required|string|max:255',
            'middleName' => 'nullable|string|max:255',
            'role' => 'required|in:Employee,HR',
            'sex' => 'required|in:Male,Female',
            'dob' => 'nullable|date|after_or_equal:'.now()->subYears(65)->format('Y-m-d').'|before_or_equal:'.now()->subYears(18)->format('Y-m-d'),
            'about' => 'nullable|string|max:255',
            'status' => 'required|in:Active,Deactivated'
        ]);

        if ($validator->fails()) {
            \Log::warning('Validation failed:', ['errors' => $validator->errors()]);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }
            return redirect()->route('admin.dashboard')
                ->withErrors($validator)
                ->withInput()
                ->with('active_tab', 'account-management');
        }

        try {
            $updatePayload = [
                'email' => $request->email,
                'firstName' => $request->firstName,
                'lastName' => $request->lastName,
                'middleName' => $request->middleName,
                'role' => $request->role,
                'sex' => $request->sex,
                'about' => $request->about,
                'status' => $request->status
            ];
            if ($request->filled('dob')) {
                $birthDate = \Carbon\Carbon::parse($request->dob);
                $updatePayload['age'] = $birthDate->diffInYears(now());
                $updatePayload['dob'] = $birthDate->format('Y-m-d');
            }
            $updated = DB::table('users')->where('employeeNum', $employeeNum)->update($updatePayload);

            if ($updated) {
                \Log::info('Account updated successfully:', ['employeeNum' => $employeeNum]);
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Account updated successfully!'
                    ]);
                }
                return redirect()->route('admin.dashboard')
                    ->with('success', 'Account updated successfully!')
                    ->with('active_tab', 'account-management');
            } else {
                \Log::warning('No rows updated:', ['employeeNum' => $employeeNum]);
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'No changes were made or user not found.'
                    ]);
                }
                return redirect()->route('admin.dashboard')
                    ->with('error', 'No changes were made or user not found.')
                    ->with('active_tab', 'account-management');
            }
            
        } catch (\Exception $e) {
            \Log::error('Failed to update account:', [
                'employeeNum' => $employeeNum,
                'error' => $e->getMessage()
            ]);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to update account: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->route('admin.dashboard')
                ->with('error', 'Failed to update account: ' . $e->getMessage())
                ->withInput()
                ->with('active_tab', 'account-management');
        }
    }

    // 🆕 DELETE (ARCHIVE) ACCOUNT - Updated to archive instead of delete
    public function deleteAccount(Request $request, $employeeNum)
    {
        \Log::info('Archiving account:', ['employeeNum' => $employeeNum]);
        
        // Prevent admin from deleting their own account
        if ($employeeNum == Auth::user()->employeeNum) {
            \Log::warning('Attempt to delete own account:', ['employeeNum' => $employeeNum]);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'You cannot delete your own account.'
                ], 422);
            }
            return redirect()->route('admin.dashboard')
                ->with('error', 'You cannot delete your own account.')
                ->with('active_tab', 'account-management');
        }
        
        // 🆕 Prevent archiving an online user
        if (TrackLastSeen::isUserOnline($employeeNum)) {
            \Log::warning('Attempt to archive online user:', ['employeeNum' => $employeeNum]);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot archive this account because the user is currently online. Please wait until they log out.'
                ], 422);
            }
            return redirect()->route('admin.dashboard')
                ->with('error', 'Cannot archive this account because the user is currently online. Please wait until they log out.')
                ->with('active_tab', 'account-management');
        }

        try {
            $user = DB::table('users')->where('employeeNum', $employeeNum)->first();
            
            if (!$user) {
                \Log::warning('User not found for archiving:', ['employeeNum' => $employeeNum]);
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'User not found.'
                    ], 404);
                }
                return redirect()->route('admin.dashboard')
                    ->with('error', 'User not found.')
                    ->with('active_tab', 'account-management');
            }

            // Prevent admin from deleting other admins
            if ($user->role === 'Admin') {
                \Log::warning('Attempt to delete another admin:', ['employeeNum' => $employeeNum]);
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You cannot delete admin accounts.'
                    ], 422);
                }
                return redirect()->route('admin.dashboard')
                    ->with('error', 'You cannot delete admin accounts.')
                    ->with('active_tab', 'account-management');
            }

            // Archive the account and deactivate it to prevent login
            $archived = DB::table('users')
                ->where('employeeNum', $employeeNum)
                ->update([
                    'is_archived' => true,
                    'status' => 'Deactivated'
                ]);
            
            if ($archived) {
                \Log::info('Account archived successfully:', ['employeeNum' => $employeeNum]);
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Account archived successfully!'
                    ]);
                }
                return redirect()->route('admin.dashboard', ['active_tab' => 'account-management'])
                    ->with('success', 'Account archived successfully!')
                    ->withFragment('account-management');
            } else {
                \Log::error('Archive query returned 0 rows affected:', ['employeeNum' => $employeeNum]);
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'No account was deleted. User may not exist.'
                    ], 404);
                }
                return redirect()->route('admin.dashboard', ['active_tab' => 'account-management'])
                    ->with('error', 'No account was deleted. User may not exist.')
                    ->withFragment('account-management');
            }
            
        } catch (\Exception $e) {
            \Log::error('Failed to archive account:', [
                'employeeNum' => $employeeNum,
                'error' => $e->getMessage()
            ]);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to archive account: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->route('admin.dashboard')
                ->with('error', 'Failed to archive account: ' . $e->getMessage())
                ->with('active_tab', 'account-management');
        }
    }

    // 🆕 CHECK UNRESOLVED TICKETS - Check if user has unresolved tickets before archiving
    public function checkUnresolvedTickets($employeeNum)
    {
        try {
            $unresolvedTickets = DB::table('hr_inbox')
                ->where('from_user', $employeeNum)
                ->whereIn('status', ['Open', 'Replied', 'Waiting for HR'])
                ->select('ticket_no', 'status', 'created_at')
                ->orderBy('created_at', 'desc')
                ->get();

            $hasUnresolved = $unresolvedTickets->count() > 0;

            return response()->json([
                'hasUnresolved' => $hasUnresolved,
                'unresolvedCount' => $unresolvedTickets->count(),
                'tickets' => $unresolvedTickets
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to check unresolved tickets:', [
                'employeeNum' => $employeeNum,
                'error' => $e->getMessage()
            ]);
            return response()->json(['error' => 'Failed to check tickets'], 500);
        }
    }

    // 🆕 GET ARCHIVED ACCOUNTS (for modal)
    public function getArchivedAccounts(Request $request)
    {
        try {
            $archivedUsers = DB::table('users')
                ->select('employeeNum', 'email', 'firstName', 'lastName', 'role', 'status', 'last_seen_at')
                ->where('is_archived', true)
                ->orderBy('employeeNum', 'asc')
                ->get();

            return response()->json([
                'success' => true,
                'users' => $archivedUsers,
            ]);
        } catch (\Throwable $e) {
            \Log::error('Failed to fetch archived accounts:', [
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch archived accounts: ' . $e->getMessage(),
            ], 500);
        }
    }

    // 🆕 RESTORE (UNARCHIVE) ACCOUNT
    public function restoreAccount(Request $request, $employeeNum)
    {
        \Log::info('Restoring archived account:', ['employeeNum' => $employeeNum]);

        try {
            $user = DB::table('users')->where('employeeNum', $employeeNum)->first();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not found.',
                ], 404);
            }

            if (empty($user->is_archived)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Account is not archived.',
                ], 422);
            }

            // Restore account and set to Active so it can log in again.
            $updated = DB::table('users')
                ->where('employeeNum', $employeeNum)
                ->update([
                    'is_archived' => false,
                    'status' => 'Active',
                ]);

            if (!$updated) {
                return response()->json([
                    'success' => false,
                    'message' => 'No changes were made.',
                ], 500);
            }

            return response()->json([
                'success' => true,
                'message' => 'Account restored successfully!',
            ]);
        } catch (\Throwable $e) {
            \Log::error('Failed to restore account:', [
                'employeeNum' => $employeeNum,
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to restore account: ' . $e->getMessage(),
            ], 500);
        }
    }

    // 🆕 GET ACCOUNT DATA for editing - with better error handling
    public function getAccount($employeeNum)
    {
        \Log::info('Fetching account data for:', ['employeeNum' => $employeeNum]);
        
        try {
            $user = DB::table('users')
                ->where('employeeNum', $employeeNum)
                ->where('is_archived', false) // Exclude archived accounts
                ->select('employeeNum', 'email', 'firstName', 'lastName', 'middleName', 'role', 'sex', 'age', 'dob', 'profile_picture', 'about', 'status', 'last_seen_at')
                ->first();
            
            if (!$user) {
                \Log::warning('User not found:', ['employeeNum' => $employeeNum]);
                return response()->json(['error' => 'User not found'], 404);
            }

            \Log::info('User found:', ['employeeNum' => $employeeNum]);
            // Ensure dob is always present, even if null
            if (!property_exists($user, 'dob')) {
                $user->dob = null;
            }
            $user->dob = $user->dob ?? null;
            
            // 🆕 Add online status
            $user->is_online = TrackLastSeen::isUserOnline($employeeNum);
            
            return response()->json($user);
            
        } catch (\Exception $e) {
            \Log::error('Error fetching user:', [
                'employeeNum' => $employeeNum,
                'error' => $e->getMessage()
            ]);
            return response()->json(['error' => 'Server error'], 500);
        }
    }

    // 🆕 RESET PASSWORD
    public function resetPassword(Request $request, $employeeNum)
    {
        \Log::info('Resetting password for:', ['employeeNum' => $employeeNum]);
        
        // Check if the account being reset is an admin (and not the current user)
        $targetUser = DB::table('users')->where('employeeNum', $employeeNum)->first();
        if ($targetUser && $targetUser->role === 'Admin' && $targetUser->employeeNum != Auth::user()->employeeNum) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'You cannot reset passwords for other admin accounts.'
                ], 422);
            }
            return redirect()->route('admin.dashboard')
                ->with('error', 'You cannot reset passwords for other admin accounts.')
                ->with('active_tab', 'account-management');
        }
        
        $validator = Validator::make($request->all(), [
            'password' => 'required|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            \Log::warning('Password validation failed:', ['errors' => $validator->errors()]);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first()
                ], 422);
            }
            return redirect()->route('admin.dashboard')
                ->withErrors($validator)
                ->with('active_tab', 'account-management');
        }

        try {
            $updated = DB::table('users')->where('employeeNum', $employeeNum)->update([
                'password' => Hash::make($request->password)
            ]);

            if ($updated) {
                \Log::info('Password reset successfully:', ['employeeNum' => $employeeNum]);
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Password reset successfully!'
                    ]);
                }
                return redirect()->route('admin.dashboard')
                    ->with('success', 'Password reset successfully!')
                    ->with('active_tab', 'account-management');
            } else {
                \Log::warning('No rows updated for password reset:', ['employeeNum' => $employeeNum]);
                if ($request->ajax() || $request->wantsJson()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'User not found or no changes made.'
                    ], 404);
                }
                return redirect()->route('admin.dashboard')
                    ->with('error', 'User not found or no changes made.')
                    ->with('active_tab', 'account-management');
            }
            
        } catch (\Exception $e) {
            \Log::error('Failed to reset password:', [
                'employeeNum' => $employeeNum,
                'error' => $e->getMessage()
            ]);
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to reset password: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->route('admin.dashboard')
                ->with('error', 'Failed to reset password: ' . $e->getMessage())
                ->with('active_tab', 'account-management');
        }
    }

    // 🆕 EXPORT CSV FUNCTIONALITY
    public function exportAccounts()
    {
        $users = DB::table('users')
            ->select('employeeNum', 'email', 'firstName', 'lastName', 'middleName', 'role', 'sex', 'age', 'dob', 'status')
            ->where('is_archived', false) // Exclude archived accounts
            ->orderBy('employeeNum', 'asc')
            ->get();

        $fileName = 'accounts_' . date('Y-m-d_H-i-s') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
        ];

        $callback = function() use ($users) {
            $file = fopen('php://output', 'w');
            
            // Add CSV headers (Template for import)
            fputcsv($file, [
                'Employee Number',
                'Email',
                'First Name', 
                'Last Name',
                'Middle Name',
                'Role',
                'Gender',
                'Date of Birth (YYYY-MM-DD)',
                'Status'
            ]);

            // Add data rows
            foreach ($users as $user) {
                fputcsv($file, [
                    $user->employeeNum,
                    $user->email,
                    $user->firstName,
                    $user->lastName,
                    $user->middleName ?? '',
                    $user->role,
                    $user->sex,
                    $user->dob ?? '',
                    $user->status
                ]);
            }

            fclose($file);
        };

        return Response::stream($callback, 200, $headers);
    }

    // 🆕 IMPORT CSV FUNCTIONALITY
    public function importAccounts(Request $request)
    {
        $request->validate([
            'csv_file' => 'required|file|mimes:csv,txt|max:2048'
        ]);

        try {
            $file = $request->file('csv_file');
            $csv = array_map('str_getcsv', file($file->getRealPath()));
            
            // Get headers (first row)
            $headers = array_shift($csv);
            
            // Normalize headers (remove BOM, trim, lowercase)
            $headers = array_map(function($header) {
                return strtolower(trim(str_replace("\xEF\xBB\xBF", '', $header)));
            }, $headers);
            
            $imported = 0;
            $failed = 0;
            $errors = [];
            
            foreach ($csv as $index => $row) {
                $rowNumber = $index + 2; // +2 because we removed header and array is 0-indexed
                
                // Skip empty rows
                if (empty(array_filter($row))) {
                    continue;
                }
                
                try {
                    // Map CSV columns to data array
                    $data = array_combine($headers, $row);
                    
                    // Validate required fields
                    $employeeNum = trim($data['employee number'] ?? '');
                    $email = trim($data['email'] ?? '');
                    $firstName = trim($data['first name'] ?? '');
                    $lastName = trim($data['last name'] ?? '');
                    $role = trim($data['role'] ?? 'Employee');
                    $sex = trim($data['gender'] ?? 'Male');
                    $dob = trim($data['date of birth (yyyy-mm-dd)'] ?? $data['date of birth'] ?? '');
                    $status = trim($data['status'] ?? 'Active');
                    $middleName = trim($data['middle name'] ?? '');
                    
                    // Validate required fields
                    if (empty($employeeNum) || empty($email) || empty($firstName) || empty($lastName)) {
                        $failed++;
                        $errors[] = "Row {$rowNumber}: Missing required fields (Employee Number, Email, First Name, or Last Name)";
                        continue;
                    }
                    
                    // Check if employee number already exists
                    $exists = DB::table('users')->where('employeeNum', $employeeNum)->exists();
                    if ($exists) {
                        $failed++;
                        $errors[] = "Row {$rowNumber}: Employee Number {$employeeNum} already exists";
                        continue;
                    }
                    
                    // Check if email already exists
                    $emailExists = DB::table('users')->where('email', $email)->exists();
                    if ($emailExists) {
                        $failed++;
                        $errors[] = "Row {$rowNumber}: Email {$email} already exists";
                        continue;
                    }
                    
                    // Validate and calculate age from DOB
                    $age = null;
                    if (!empty($dob)) {
                        try {
                            $birthDate = \Carbon\Carbon::parse($dob);
                            $age = $birthDate->diffInYears(now());
                            
                            // Validate age range (18-65)
                            if ($age < 18 || $age > 65) {
                                $failed++;
                                $errors[] = "Row {$rowNumber}: Invalid age ({$age}). Must be between 18 and 65.";
                                continue;
                            }
                        } catch (\Exception $e) {
                            $failed++;
                            $errors[] = "Row {$rowNumber}: Invalid date format for DOB. Use YYYY-MM-DD.";
                            continue;
                        }
                    } else {
                        // If no DOB provided, default age to 25
                        $age = 25;
                        $dob = now()->subYears(25)->format('Y-m-d');
                    }
                    

                    // Validate role - fail if Admin
                    if ($role === 'Admin') {
                        $failed++;
                        $errors[] = "Row {$rowNumber}: Admin role is not allowed. Only Employee or HR roles can be imported.";
                        continue;
                    }
                    if (!in_array($role, ['Employee', 'HR'])) {
                        $role = 'Employee';
                    }
                    
                    // Validate sex
                    if (!in_array($sex, ['Male', 'Female'])) {
                        $sex = 'Male';
                    }
                    
                    // Validate status
                    if (!in_array($status, ['Active', 'Deactivated'])) {
                        $status = 'Active';
                    }
                    
                    // Generate default password: LastName + BirthYear (e.g., Smith1990)
                    $birthYear = \Carbon\Carbon::parse($dob)->format('Y');
                    $defaultPassword = str_replace(' ', '', $lastName) . $birthYear;
                    
                    // Insert user (without created_at/updated_at as they don't exist in the table)
                    DB::table('users')->insert([
                        'employeeNum' => $employeeNum,
                        'email' => $email,
                        'password' => Hash::make($defaultPassword),
                        'firstName' => $firstName,
                        'lastName' => $lastName,
                        'middleName' => $middleName,
                        'role' => $role,
                        'sex' => $sex,
                        'age' => $age,
                        'dob' => $dob,
                        'status' => $status,
                        'profile_picture' => DB::raw("'default.png'"), // Store as string in BLOB
                        'name' => $firstName . ' ' . $lastName, // Combine names for the name field
                        'birth_date' => $dob // Some records use birth_date instead of dob
                    ]);
                    
                    $imported++;
                    
                } catch (\Exception $e) {
                    $failed++;
                    $errors[] = "Row {$rowNumber}: {$e->getMessage()}";
                    \Log::error("CSV Import Error Row {$rowNumber}: " . $e->getMessage());
                }
            }
            
            $message = "Import completed! {$imported} accounts imported successfully.";
            if ($failed > 0) {
                $message .= " {$failed} rows failed.";
            }
            
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => $message,
                    'imported' => $imported,
                    'failed' => $failed,
                    'errors' => $errors
                ]);
            }
            
            $response = redirect()->route('admin.dashboard')
                ->with('success', $message)
                ->with('active_tab', 'account-management');
            
            if (!empty($errors)) {
                $response->with('import_errors', $errors);
            }
            
            return $response;
            
        } catch (\Exception $e) {
            \Log::error('CSV Import Failed: ' . $e->getMessage());
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to import CSV: ' . $e->getMessage()
                ], 500);
            }
            return redirect()->route('admin.dashboard')
                ->with('error', 'Failed to import CSV: ' . $e->getMessage())
                ->with('active_tab', 'account-management');
        }
    }

    public function getTickets()
    {
        try {
            $tickets = DB::table('hr_inbox')
                ->select('*')
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'tickets' => $tickets,
                'total' => $tickets->count(),
                'unresolved' => $tickets->whereIn('status', ['Open', 'Replied', 'Waiting for HR'])->count(),
                'resolved' => $tickets->where('status', 'Resolved')->count()
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch tickets: ' . $e->getMessage()
            ], 500);
        }
    }

    public function getTicketDetails($ticketId)
    {
        try {
            \Log::info('Fetching ticket details', ['ticketId' => $ticketId]);
            
            // Clean the ticket ID
            $ticketId = trim($ticketId);
            
            $ticket = DB::table('hr_inbox')
                ->where('ticket_no', $ticketId)
                ->orWhere('id', $ticketId)
                ->first();

            \Log::info('Ticket query result', ['found' => !is_null($ticket), 'ticketId' => $ticketId]);

            if (!$ticket) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ticket not found with ID: ' . $ticketId
                ], 404);
            }

            // Ensure all fields are properly set with defaults
            $ticketData = [
                'ticket_no' => $ticket->ticket_no ?? $ticketId,
                'from_user' => $ticket->from_user ?? 'Unknown',
                'message' => $ticket->message ?? 'No message',
                'priority' => $ticket->priority ?? 'medium',
                'status' => $ticket->status ?? 'Open',
                'category' => $ticket->category ?? 'General',
                'intent' => $ticket->intent ?? 'N/A',
                'confidence' => $ticket->confidence ?? 0.0,
                'created_at' => $ticket->created_at ?? now(),
                'updated_at' => $ticket->updated_at ?? now(),
                'resolved_by' => $ticket->resolved_by ?? null,
                'assigned_to' => $ticket->assigned_to ?? null,
            ];

            return response()->json([
                'success' => true,
                'ticket' => $ticketData
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to fetch ticket details', [
                'ticketId' => $ticketId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch ticket details: ' . $e->getMessage()
            ], 500);
        }
    }

    public function getFilteredKPIs(Request $request)
    {
        try {
            $range = $request->input('range', 'overall');
            $topic = $request->input('topic', null); // Add topic filter parameter
            $startDate = null;
            $endDate = null;

            // Calculate date range based on selection
            $today = now();
            
            switch($range) {
                case 'daily':
                    $startDate = $today->copy()->startOfDay();
                    $endDate = $today->copy()->endOfDay();
                    break;
                    
                case 'weekly':
                    $startDate = $today->copy()->startOfWeek();
                    $endDate = $today->copy()->endOfWeek();
                    break;
                    
                case 'monthly':
                    $startDate = $today->copy()->startOfMonth();
                    $endDate = $today->copy()->endOfMonth();
                    break;
                    
                case 'annually':
                    $startDate = $today->copy()->startOfYear();
                    $endDate = $today->copy()->endOfYear();
                    break;
                    
                case 'overall':
                default:
                    // No date filtering for overall
                    break;
            }

            // Build queries with optional date filtering
            $queriesQuery = DB::table('queries');
            $ticketsQuery = DB::table('hr_inbox');
            $feedbackQuery = DB::table('feedback');
            $flaggedQuery = DB::table('flaggedresponse');

            if ($startDate && $endDate) {
                $queriesQuery->whereBetween('questionTime', [$startDate, $endDate]);
                $ticketsQuery->whereBetween('created_at', [$startDate, $endDate]);
                $feedbackQuery->whereBetween('timeStamp', [$startDate, $endDate]);
                $flaggedQuery->whereBetween('timeStamp', [$startDate, $endDate]);
            }

            // Get all queries and tickets first, then filter using exact matching
            $allQueries = (clone $queriesQuery)->get();
            $allTickets = (clone $ticketsQuery)->get();
            
            // Apply topic filter if specified - use keyword matching for queries, category matching for tickets
            if ($topic && $topic !== 'all') {
                $topicMap = $this->getTopicMap();
                
                // Find the exact topic name from topicMap (case-insensitive match)
                $normalizedTopic = null;
                foreach ($topicMap as $topicName => $keywords) {
                    if (strtolower(trim($topicName)) === strtolower(trim($topic))) {
                        $normalizedTopic = $topicName;
                        break;
                    }
                }
                
                // If topic not found in map, use the original (for custom categories)
                if ($normalizedTopic === null) {
                    $normalizedTopic = trim($topic);
                }
                
                // Filter queries by keyword matching (same logic as calculateMostAskedTopics)
                // Only include bot-handled queries to match the topic counting
                $allQueries = $allQueries->filter(function($query) use ($normalizedTopic, $topicMap) {
                    // Only count bot-handled queries
                    if (($query->handledBy ?? '') !== 'Bot') {
                        return false;
                    }
                    
                    $question = strtolower($query->question ?? '');
                    
                    // Determine which topic this query belongs to
                    $matchedTopic = 'General'; // Default
                    foreach ($topicMap as $topicName => $keywords) {
                        foreach ($keywords as $keyword) {
                            if (stripos($question, $keyword) !== false) {
                                $matchedTopic = $topicName;
                                break 2;
                            }
                        }
                    }
                    
                    return $matchedTopic === $normalizedTopic;
                });
                
                // Filter tickets by category match (case-insensitive)
                $allTickets = $allTickets->filter(function($ticket) use ($normalizedTopic) {
                    $category = trim($ticket->category ?? '');
                    return strtolower($category) === strtolower($normalizedTopic);
                });
            }

            // Calculate KPIs from filtered collections
            // Count only bot-handled queries (whether topic was filtered or not)
            $botResolvedQueries = $allQueries->where('handledBy', 'Bot')->count();
            
            $escalatedQueries = $allTickets->count();
            $pendingQueries = $allTickets->whereIn('status', ['Open', 'Replied', 'Waiting for HR'])->count();
            $ticketResolvedQueries = $allTickets->where('status', 'Resolved')->count();
            
            // Resolved = Bot-resolved queries + Resolved tickets
            $resolvedQueries = $botResolvedQueries + $ticketResolvedQueries;
            
            // Total Interactions = Bot-resolved + All escalated queries (tickets)
            $totalInteractions = $botResolvedQueries + $escalatedQueries;

            \Log::info('Filtered KPIs Debug', [
                'range' => $range,
                'topic' => $topic,
                'botResolvedQueries' => $botResolvedQueries,
                'escalatedQueries' => $escalatedQueries,
                'totalInteractions' => $totalInteractions,
                'resolvedQueries' => $resolvedQueries,
                'pendingQueries' => $pendingQueries
            ]);

            // Feedback KPIs
            $feedbacks = $feedbackQuery->get();
            $feedbackCount = $feedbacks->count();
            $feedbackAvg = $feedbackCount > 0 ? round($feedbacks->avg('rating'), 2) : null;

            // Flagged responses count
            $flaggedCount = $flaggedQuery->count();
            
            // Calculate Most Asked Topics with date filter (but not topic filter to show all topics)
            $topicsQueriesQuery = DB::table('queries');
            $topicsTicketsQuery = DB::table('hr_inbox');
            if ($startDate && $endDate) {
                $topicsQueriesQuery->whereBetween('questionTime', [$startDate, $endDate]);
                $topicsTicketsQuery->whereBetween('created_at', [$startDate, $endDate]);
            }
            $mostAskedTopics = $this->calculateMostAskedTopics($topicsQueriesQuery, $topicsTicketsQuery);

            return response()->json([
                'success' => true,
                'data' => [
                    'totalInteractions' => $totalInteractions,
                    'escalatedQueries' => $escalatedQueries,
                    'pendingQueries' => $pendingQueries,
                    'resolvedQueries' => $resolvedQueries,
                    'resolutionRate' => $totalInteractions > 0 ? round(($resolvedQueries / $totalInteractions) * 100, 1) : 0,
                    'feedbackAvg' => $feedbackAvg,
                    'feedbackCount' => $feedbackCount,
                    'flaggedCount' => $flaggedCount,
                    'mostAskedTopics' => $mostAskedTopics
                ]
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to fetch filtered KPIs', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch filtered KPIs: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Helper method to calculate most asked topics from queries and tickets
     * Displays top 5 topics including custom categories created by HR when resolving tickets
     * Note: Only counts bot-handled queries to avoid double counting with tickets
     */
    private function calculateMostAskedTopics($queriesQuery, $ticketsQuery = null)
    {
        // Get topic map for normalization
        $topicMap = $this->getTopicMap();
        $topicNamesLower = array_map('strtolower', array_keys($topicMap));
        
        // Count from tickets table (based on category field including custom categories from HR)
        if ($ticketsQuery === null) {
            $ticketsQuery = DB::table('hr_inbox');
        }
        
        $ticketCounts = $ticketsQuery
            ->select('category')
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->get()
            ->map(function($ticket) use ($topicMap) {
                $category = trim($ticket->category);
                // Try to find matching topic name (case-insensitive)
                foreach ($topicMap as $topicName => $keywords) {
                    if (strtolower($category) === strtolower($topicName)) {
                        return $topicName; // Return the canonical topic name
                    }
                }
                // If no match found, return as-is (custom category)
                return $category;
            })
            ->countBy();

        // Count from queries table - only BOT-HANDLED queries to match KPI calculation
        // This avoids double counting with tickets (escalated queries become tickets)
        $queries = $queriesQuery
            ->select('question')
            ->where('handledBy', 'Bot')
            ->get();
        
        $queryCounts = collect();
        foreach ($queries as $query) {
            $question = strtolower($query->question ?? '');
            $matchedTopic = 'General'; // Default topic
            
            // Try to match query to a topic based on keywords
            foreach ($topicMap as $topic => $keywords) {
                foreach ($keywords as $keyword) {
                    if (stripos($question, $keyword) !== false) {
                        $matchedTopic = $topic;
                        break 2; // Break out of both loops
                    }
                }
            }
            
            $queryCounts[$matchedTopic] = ($queryCounts->get($matchedTopic, 0) + 1);
        }

        // Combine counts from both tickets and queries
        $combinedCounts = collect();
        
        // Add ticket counts
        foreach ($ticketCounts as $category => $count) {
            $combinedCounts[$category] = ($combinedCounts->get($category, 0) + $count);
        }
        
        // Add query counts (bot-handled only)
        foreach ($queryCounts as $topic => $count) {
            $combinedCounts[$topic] = ($combinedCounts->get($topic, 0) + $count);
        }

        // Return top 5 categories sorted by count
        return $combinedCounts
            ->sortDesc()
            ->take(5)
            ->map(function($count, $topic) {
                return ['topic' => $topic, 'count' => $count];
            })
            ->values();
    }

    /**
     * Get topic map with keywords
     */
    private function getTopicMap()
    {
        return [
            'Conditions on employment' => ['employment', 'hiring', 'contract', 'resignation', 'termination', 'probation', 'regularization', 'job', 'position', 'tenure', 'appointment'],
            'Compensation and benefits' => ['compensation', '13th month', 'bonus', 'payroll', 'salary', 'pay', 'wage'],
            'Benefits' => ['benefit', 'insurance', 'health', 'dental', 'hmo', 'allowance', 'leave', 'vacation', 'sick leave', 'vl', 'sl', 'philhealth', 'sss', 'pag-ibig'],
            'Employee Development' => ['training', 'seminar', 'workshop', 'development', 'course', 'learning', 'skills', 'education', 'scholarship', 'study'],
            'Ranking and Promotion' => ['promotion', 'ranking', 'career', 'advancement', 'raise', 'upgrade', 'level', 'step', 'increment', 'reclassification'],
            'General' => ['policy', 'procedure', 'guideline', 'rule', 'regulation', 'request', 'form', 'document', 'certificate', 'clearance', 'inquiry', 'question', 'information']
        ];
    }

    /**
     * Get keywords for a specific topic
     */
    private function getTopicKeywords($topic)
    {
        $topicMap = $this->getTopicMap();
        return $topicMap[$topic] ?? [];
    }

    // Add these methods after the existing methods in your AdminController

/**
 * 🆕 DIALOGFLOW INTENTS MANAGEMENT
 */

// Get all Dialogflow intents
public function getDialogflowIntents()
{
    try {
        $dialogflowService = new \App\Services\DialogflowService();
        $intents = $dialogflowService->listIntents();
        
        // Calculate statistics
        $totalTrainingPhrases = 0;
        foreach ($intents as $intent) {
            $totalTrainingPhrases += $intent['training_phrases_count'] ?? 0;
        }
        
        $stats = [
            'total_intents' => count($intents),
            'total_training_phrases' => $totalTrainingPhrases,
            'last_updated' => now()->format('Y-m-d H:i:s'),
            'total_questions' => \App\Models\GuidedQuestion::count()
        ];
        
        return response()->json([
            'success' => true,
            'intents' => $intents,
            'stats' => $stats
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Failed to get Dialogflow intents: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to fetch intents from Dialogflow: ' . $e->getMessage()
        ], 500);
    }
}

// app/Http/Controllers/AdminController.php
public function getActiveDialogflowIntents()
{
    try {
        // If you have a DialogflowIntent model
        if (class_exists('App\Models\DialogflowIntent')) {
            $intents = \App\Models\DialogflowIntent::where('status', 'active')->get()->toArray();
            
            return response()->json([
                'success' => true,
                'data' => $intents,
                'intents' => $intents, // Some code expects this key too
                'message' => 'Intents loaded successfully'
            ]);
        }
        
        // If no model exists yet, return mock data for now
        return response()->json([
            'success' => true,
            'data' => [
                [
                    'id' => 1,
                    'intent_name' => 'leave.policy.inquiry',
                    'display_name' => 'Leave Policy Inquiry',
                    'training_phrases' => ['How do I apply for leave?', 'What are leave policies?'],
                    'responses' => ['You can apply through HR portal.'],
                    'priority' => 'normal',
                    'status' => 'active',
                    'created_at' => now()->toDateTimeString()
                ],
                [
                    'id' => 2,
                    'intent_name' => 'payroll.inquiry',
                    'display_name' => 'Payroll Inquiry',
                    'training_phrases' => ['When is payday?', 'How to view payslip?'],
                    'responses' => ['Payday is every 15th and 30th.'],
                    'priority' => 'normal',
                    'status' => 'active',
                    'created_at' => now()->toDateTimeString()
                ]
            ],
            'intents' => [
                [
                    'id' => 1,
                    'intent_name' => 'leave.policy.inquiry',
                    'display_name' => 'Leave Policy Inquiry',
                    'training_phrases' => ['How do I apply for leave?', 'What are leave policies?'],
                    'responses' => ['You can apply through HR portal.'],
                    'priority' => 'normal',
                    'status' => 'active',
                    'created_at' => now()->toDateTimeString()
                ]
            ],
            'message' => 'Mock intents loaded (Database not configured)'
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Error loading intents: ' . $e->getMessage());
        
        return response()->json([
            'success' => false,
            'message' => 'Failed to load intents: ' . $e->getMessage(),
            'error' => $e->getMessage()
        ], 500);
    }
}

// Create a new intent
public function createDialogflowIntent(Request $request)
{
    try {
        $result = $this->validateAndCreateDialogflowIntent($request->all());

        if (!($result['success'] ?? false)) {
            $status = ($result['http_status'] ?? 500);
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Failed to create intent',
                'errors' => $result['errors'] ?? null,
            ], $status);
        }

        return response()->json([
            'success' => true,
            'message' => 'Intent created successfully!',
            'intent' => $result['intent'] ?? null,
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Failed to create Dialogflow intent: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to create intent: ' . $e->getMessage()
        ], 500);
    }
}

private function validateAndCreateDialogflowIntent(array $data): array
{
    $validator = Validator::make($data, [
        'intent_name' => 'required|string|max:255',
        'display_name' => 'required|string|max:255',
        'training_phrases' => 'required|array',
        'training_phrases.*' => 'string',
        'responses' => 'required|array',
        'responses.*' => 'string',
        'priority' => 'nullable|string|max:50',
        'description' => 'nullable|string'
    ]);

    if ($validator->fails()) {
        return [
            'success' => false,
            'http_status' => 422,
            'message' => 'Validation failed',
            'errors' => $validator->errors(),
        ];
    }

    // The Admin dashboard UI creates intents via the Render Dialogflow backend.
    // Prefer the same backend here so bulk CSV import behaves consistently.
    $renderBase = rtrim((string) env('RENDER_SERVER_URL', ''), '/');
    if ($renderBase !== '') {
        try {
            $payload = [
                // Keep parity with the admin UI create payload.
                'json_data' => [
                    'display_name' => (string) $data['display_name'],
                    'training_phrases' => array_values($data['training_phrases'] ?? []),
                    'messages' => [
                        [
                            'text' => [
                                'text' => array_values($data['responses'] ?? []),
                            ],
                        ],
                    ],
                ],
            ];

            $resp = \Illuminate\Support\Facades\Http::timeout(30)
                ->acceptJson()
                ->asJson()
                ->post($renderBase . '/dialogflow/intents', $payload);

            $json = $resp->json();

            if ($resp->successful() && is_array($json) && ($json['success'] ?? false)) {
                return [
                    'success' => true,
                    'intent' => $json['intent'] ?? null,
                ];
            }

            $message = (is_array($json) && isset($json['message']))
                ? (string) $json['message']
                : ('Render Dialogflow backend error (HTTP ' . $resp->status() . ')');

            return [
                'success' => false,
                'http_status' => $resp->status() ?: 500,
                'message' => 'Failed to create intent: ' . $message,
            ];
        } catch (\Throwable $e) {
            // Fall back to local SDK below.
            \Log::warning('Render Dialogflow backend create failed; falling back to local SDK', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    $dialogflowService = new \App\Services\DialogflowService();
    $result = $dialogflowService->createIntent($data);

    if (!($result['success'] ?? false)) {
        return [
            'success' => false,
            'http_status' => 500,
            'message' => 'Failed to create intent: ' . ($result['error'] ?? 'Unknown error'),
        ];
    }

    return [
        'success' => true,
        'intent' => $result['intent'] ?? null,
    ];
}

private function parseCsvListField($value): array
{
    $raw = trim((string) $value);
    if ($raw === '') return [];

    // Accept JSON array strings.
    if (str_starts_with($raw, '[')) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return array_values(array_filter(array_map(function ($item) {
                $s = trim((string) $item);
                return $s !== '' ? $s : null;
            }, $decoded)));
        }
    }

    // Default: pipe-separated values.
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    $raw = str_replace("\n", '|', $raw);

    $parts = preg_split('/\s*\|\s*/', $raw);
    if (!is_array($parts)) return [];

    $out = [];
    foreach ($parts as $p) {
        $p = trim((string) $p);
        if ($p === '') continue;
        $out[] = $p;
    }
    return $out;
}

private function normalizeCsvHeader(string $header): string
{
    $h = strtolower(trim($header));
    $h = preg_replace('/\s+/', ' ', $h);
    $h = str_replace(['-', ' '], '_', $h);
    $h = preg_replace('/[^a-z0-9_]/', '', $h);
    return $h;
}

private function mapCsvHeaderToIntentField(string $header): ?string
{
    $h = $this->normalizeCsvHeader($header);

    return match ($h) {
        'intent', 'intent_name', 'intentname' => 'intent_name',
        'display', 'display_name', 'displayname' => 'display_name',
        'training', 'training_phrases', 'trainingphrases', 'training_phrase', 'trainingphrase' => 'training_phrases',
        'response', 'responses', 'response_messages', 'responsemessage', 'responsemessages' => 'responses',
        'priority' => 'priority',
        'description' => 'description',
        default => null,
    };
}

public function downloadDialogflowIntentsCsvTemplate()
{
    $headers = ['intent_name', 'display_name', 'training_phrases', 'responses', 'priority', 'description'];

    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, $headers);
    fputcsv($fh, [
        'leave.policy.inquiry',
        'Leave Policy Inquiry',
        'How do I apply for leave?|What are the leave policies?',
        'You can apply through the HR portal.|Please check the leave policy handbook.',
        'normal',
        'Sample intent imported via CSV',
    ]);
    rewind($fh);
    $csv = stream_get_contents($fh);
    fclose($fh);

    $filename = 'dialogflow_intents_template.csv';

    return response($csv, 200, [
        'Content-Type' => 'text/csv; charset=UTF-8',
        'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
    ]);
}

public function importDialogflowIntentsCsv(\Illuminate\Http\Request $request)
{
    $validator = Validator::make($request->all(), [
        'csv_file' => 'required|file|max:2048|mimes:csv,txt',
    ]);

    if ($validator->fails()) {
        return response()->json([
            'success' => false,
            'message' => 'Validation failed',
            'errors' => $validator->errors(),
        ], 422);
    }

    try {
        $file = $request->file('csv_file');
        $path = $file ? $file->getRealPath() : null;
        if (!$path || !is_readable($path)) {
            return response()->json([
                'success' => false,
                'message' => 'Uploaded file is not readable.',
            ], 422);
        }

        $fh = fopen($path, 'r');
        if (!$fh) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to open uploaded CSV.',
            ], 500);
        }

        $rawHeaders = fgetcsv($fh);
        if (!$rawHeaders || !is_array($rawHeaders)) {
            fclose($fh);
            return response()->json([
                'success' => false,
                'message' => 'CSV appears to be empty or missing a header row.',
            ], 422);
        }

        // Strip UTF-8 BOM if present.
        if (isset($rawHeaders[0])) {
            $rawHeaders[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $rawHeaders[0]);
        }

        $headerMap = []; // index => canonical key
        foreach ($rawHeaders as $idx => $header) {
            $key = $this->mapCsvHeaderToIntentField((string) $header);
            if ($key) $headerMap[(int) $idx] = $key;
        }

        $required = ['intent_name', 'display_name', 'training_phrases', 'responses'];
        $present = array_values(array_unique(array_values($headerMap)));
        $missing = array_values(array_diff($required, $present));
        if (!empty($missing)) {
            fclose($fh);
            return response()->json([
                'success' => false,
                'message' => 'CSV is missing required columns: ' . implode(', ', $missing),
                'missing_columns' => $missing,
            ], 422);
        }

        $totalRows = 0;
        $created = 0;
        $failed = 0;
        $rowErrors = [];

        $rowNumber = 1;
        while (($row = fgetcsv($fh)) !== false) {
            $rowNumber++;

            // Skip completely empty lines.
            $nonEmpty = false;
            foreach ($row as $cell) {
                if (trim((string) $cell) !== '') {
                    $nonEmpty = true;
                    break;
                }
            }
            if (!$nonEmpty) continue;

            $totalRows++;

            $data = [];
            foreach ($headerMap as $idx => $key) {
                $data[$key] = $row[$idx] ?? '';
            }

            $payload = [
                'intent_name' => trim((string) ($data['intent_name'] ?? '')),
                'display_name' => trim((string) ($data['display_name'] ?? '')),
                'training_phrases' => $this->parseCsvListField($data['training_phrases'] ?? ''),
                'responses' => $this->parseCsvListField($data['responses'] ?? ''),
                'priority' => isset($data['priority']) ? trim((string) $data['priority']) : null,
                'description' => isset($data['description']) ? trim((string) $data['description']) : null,
            ];

            $result = $this->validateAndCreateDialogflowIntent($payload);
            if ($result['success'] ?? false) {
                $created++;
                continue;
            }

            $failed++;
            $message = $result['message'] ?? 'Failed to import row';
            $errors = $result['errors'] ?? null;

            $rowErrors[] = [
                'row' => $rowNumber,
                'intent_name' => $payload['intent_name'] ?? null,
                'display_name' => $payload['display_name'] ?? null,
                'message' => $message,
                'errors' => $errors,
            ];
        }

        fclose($fh);

        return response()->json([
            'success' => true,
            'message' => 'CSV import completed',
            'total_rows' => $totalRows,
            'created' => $created,
            'failed' => $failed,
            'errors' => $rowErrors,
        ]);
    } catch (\Throwable $e) {
        \Log::error('Failed to import Dialogflow intents CSV: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to import CSV: ' . $e->getMessage(),
        ], 500);
    }
}

// Update an intent
public function updateDialogflowIntent(Request $request, $intentName)
{
    try {
        $validator = Validator::make($request->all(), [
            'display_name' => 'sometimes|string|max:255',
            'training_phrases' => 'sometimes|array',
            'training_phrases.*' => 'string',
            'responses' => 'sometimes|array',
            'responses.*' => 'string',
            'priority' => 'nullable|string|max:50',
            'description' => 'nullable|string'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $dialogflowService = new \App\Services\DialogflowService();
        $result = $dialogflowService->updateIntent($intentName, $request->all());
        
        if ($result['success']) {
            return response()->json([
                'success' => true,
                'message' => 'Intent updated successfully!',
                'intent' => $result['intent']
            ]);
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update intent: ' . ($result['error'] ?? 'Unknown error')
            ], 500);
        }
        
    } catch (\Exception $e) {
        \Log::error('Failed to update Dialogflow intent: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to update intent: ' . $e->getMessage()
        ], 500);
    }
}

// Delete an intent
public function deleteDialogflowIntent($intentName)
{
    try {
        $dialogflowService = new \App\Services\DialogflowService();
        $result = $dialogflowService->deleteIntent($intentName);
        
        if ($result['success']) {
            return response()->json([
                'success' => true,
                'message' => 'Intent deleted successfully!'
            ]);
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete intent: ' . ($result['error'] ?? 'Unknown error')
            ], 500);
        }
        
    } catch (\Exception $e) {
        \Log::error('Failed to delete Dialogflow intent: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to delete intent: ' . $e->getMessage()
        ], 500);
    }
}

// Sync with Dialogflow (refresh intents)
public function syncWithDialogflow()
{
    try {
        $dialogflowService = new \App\Services\DialogflowService();
        $intents = $dialogflowService->listIntents();
        
        // In a real application, you might want to cache or store metadata locally
        // For now, we'll just return the refreshed list
        
        return response()->json([
            'success' => true,
            'message' => 'Successfully synchronized with Dialogflow!',
            'intents_count' => count($intents)
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Failed to sync with Dialogflow: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to sync with Dialogflow: ' . $e->getMessage()
        ], 500);
    }
}

/**
 * 🆕 GUIDED QUESTIONS MANAGEMENT
 */

// Get all guided questions
public function getGuidedQuestions()
{
    try {
        $questions = \App\Models\GuidedQuestion::orderBy('display_order')
            ->orderBy('id')
            ->get();
        
        return response()->json([
            'success' => true,
            'questions' => $questions
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Failed to get guided questions: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to fetch guided questions'
        ], 500);
    }
}

// Create a new guided question
public function createGuidedQuestion(Request $request)
{
    try {
        $validator = Validator::make($request->all(), [
            'question_text' => 'required|string|max:1000',
            'linked_intent' => 'nullable|string|max:255',
            'display_order' => 'nullable|integer|min:1',
            'response_type' => 'required|in:text,buttons,cards,quick_replies',
            'custom_response' => 'nullable|json',
            'category' => 'nullable|string|max:100',
            'status' => 'required|in:active,archived'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $question = \App\Models\GuidedQuestion::create([
            'question_text' => $request->question_text,
            'linked_intent' => $request->linked_intent,
            'display_order' => $request->display_order ?? 1,
            'response_type' => $request->response_type,
            'custom_response' => $request->custom_response ? json_decode($request->custom_response, true) : null,
            'category' => $request->category,
            'status' => $request->status
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Guided question created successfully!',
            'question' => $question
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Failed to create guided question: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to create guided question: ' . $e->getMessage()
        ], 500);
    }
}

// Update a guided question
public function updateGuidedQuestion(Request $request, $id)
{
    try {
        $question = \App\Models\GuidedQuestion::find($id);
        
        if (!$question) {
            return response()->json([
                'success' => false,
                'message' => 'Guided question not found'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'question_text' => 'sometimes|string|max:1000',
            'linked_intent' => 'nullable|string|max:255',
            'display_order' => 'nullable|integer|min:1',
            'response_type' => 'sometimes|in:text,buttons,cards,quick_replies',
            'custom_response' => 'nullable|json',
            'category' => 'nullable|string|max:100',
            'status' => 'sometimes|in:active,archived'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        $updateData = [];
        if ($request->has('question_text')) {
            $updateData['question_text'] = $request->question_text;
        }
        if ($request->has('linked_intent')) {
            $updateData['linked_intent'] = $request->linked_intent;
        }
        if ($request->has('display_order')) {
            $updateData['display_order'] = $request->display_order;
        }
        if ($request->has('response_type')) {
            $updateData['response_type'] = $request->response_type;
        }
        if ($request->has('custom_response')) {
            $updateData['custom_response'] = $request->custom_response ? json_decode($request->custom_response, true) : null;
        }
        if ($request->has('category')) {
            $updateData['category'] = $request->category;
        }
        if ($request->has('status')) {
            $updateData['status'] = $request->status;
        }

        $question->update($updateData);

        return response()->json([
            'success' => true,
            'message' => 'Guided question updated successfully!',
            'question' => $question->fresh()
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Failed to update guided question: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to update guided question: ' . $e->getMessage()
        ], 500);
    }
}

// Delete a guided question
public function deleteGuidedQuestion($id)
{
    try {
        $question = \App\Models\GuidedQuestion::find($id);
        
        if (!$question) {
            return response()->json([
                'success' => false,
                'message' => 'Guided question not found'
            ], 404);
        }

        $question->delete();

        return response()->json([
            'success' => true,
            'message' => 'Guided question deleted successfully!'
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Failed to delete guided question: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Failed to delete guided question: ' . $e->getMessage()
        ], 500);
    }
}
}
