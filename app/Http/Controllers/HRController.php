<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\HrAnnouncement;
use App\Models\HrInbox;
use App\Models\Query;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\File;
use App\Models\HrReply;
use App\Models\ChatMessage;
use Illuminate\Support\Facades\Validator;
use App\Models\User;
use App\Notifications\TicketRepliedNotification;
use App\Notifications\TicketResolvedNotification;

class HRController extends Controller
{
    /**
     * Display the HR dashboard.
     */
    public function index()
    {
        // Delete expired announcements
        DB::table('announcements')
            ->where('expiry_date', '<', now()->toDateString())
            ->whereNotNull('expiry_date')
            ->delete();

        // ✅ Get all HR announcements (excluding expired ones)
        $announcements = DB::table('announcements')
            ->where('isActive', 1)
            ->where(function($query) {
                $query->whereNull('expiry_date')
                      ->orWhere('expiry_date', '>=', now()->toDateString());
            })
            ->orderBy('createdAt', 'desc')
            ->get();

                // ✅ Get all inbox tickets (newest first)
                        // Show only tickets assigned to the current HR (or unassigned). For resolved tickets, only show those resolved by current HR.
        $currentHR = Auth::user()->employeeNum ?? null;
        $inbox = HrInbox::where(function($query) use ($currentHR) {
                $query->where(function($q) use ($currentHR) {
                                                // Non-resolved tickets: only those assigned to this HR (or unassigned)
                                                $q->where('status', '!=', 'Resolved')
                                                  ->where(function($qq) use ($currentHR) {
                                                      $qq->whereNull('assigned_to');
                                                      if (!empty($currentHR)) {
                                                          $qq->orWhere('assigned_to', $currentHR);
                                                      }
                                                  });
                })->orWhere(function($q) use ($currentHR) {
                    // Resolved tickets: only those resolved by current HR
                    $q->where('status', 'Resolved')
                      ->where('resolved_by', $currentHR);
                });
            })
            ->orderBy('created_at', 'desc')
            ->get();

        // ✅ Compute inbox stats from the already loaded collection (avoids extra queries)
        $inboxStats = [
            'total' => $inbox->count(),
            'urgent' => $inbox->where('priority', 'urgent')->count(),
            'high' => $inbox->where('priority', 'high')->count(),
            'medium' => $inbox->where('priority', 'medium')->count(),
            'low' => $inbox->where('priority', 'low')->count(),
            'replied' => $inbox->where('status', 'Replied')->count(),
        ];

        // ✅ Get the currently logged-in user
        $user = Auth::user();

        // ✅ Pass variables to the view
        return view('hr.hr_dashboard', compact('announcements', 'inbox', 'user', 'inboxStats'));
    }

    /**
     * ✅ HR posts a new announcement.
     */
    public function store(Request $request)
    {
        $request->validate([
            'title'   => 'required|string|max:255',
            'content' => 'required|string',
            'image'   => 'nullable|image|mimes:jpg,jpeg,png|max:10240',
        ]);

        $employeeNum = Auth::user()->employeeNum ?? null;

        $data = [
            'employeeNum' => $employeeNum,
            'title'       => $request->title,
            'description' => $request->content,
            'createdAt'   => now(),
            'isActive'    => 1,
        ];

        // ✅ Optional image upload (stored as binary)
        if ($request->hasFile('image')) {
            $image = $request->file('image');
            $data['image'] = file_get_contents($image->getRealPath());
        }

        DB::table('announcements')->insert($data);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => '📢 Announcement posted successfully!'
            ]);
        }

        return back()->with('success', '📢 Announcement posted successfully!');
    }

    /**
     * ✅ Get announcement for editing
     */
    public function getAnnouncement($id)
    {
        try {
            $announcement = DB::table('announcements')
                ->where('id', $id)
                ->where('isActive', 1)
                ->first();

            if ($announcement) {
                try {
                    // Normalize payload for the frontend
                    $payload = [
                        'id' => $announcement->id ?? null,
                        'title' => $announcement->title ?? '',
                        'description' => $announcement->description ?? '',
                        // Ensure date string in Y-m-d for <input type="date">
                        'expiry_date' => !empty($announcement->expiry_date)
                            ? (function($d){
                                try { return \Carbon\Carbon::parse($d)->format('Y-m-d'); } catch (\Throwable $e) { return null; }
                              })($announcement->expiry_date)
                            : null,
                    ];

                    // Convert binary image blob to base64 if present
                    if (!empty($announcement->image)) {
                        try {
                            $binary = is_resource($announcement->image)
                                ? stream_get_contents($announcement->image)
                                : $announcement->image;
                            if ($binary !== null && $binary !== '') {
                                $payload['image'] = base64_encode($binary);
                                try {
                                    $payload['image_mime'] = (new \finfo(FILEINFO_MIME_TYPE))->buffer($binary) ?: 'image/jpeg';
                                } catch (\Throwable $e) {
                                    $payload['image_mime'] = 'image/jpeg';
                                }
                            } else {
                                $payload['image'] = null;
                                $payload['image_mime'] = null;
                            }
                        } catch (\Throwable $e) {
                            $payload['image'] = null;
                            $payload['image_mime'] = null;
                            \Log::warning('Failed to base64-encode announcement image: ' . $e->getMessage());
                        }
                    } else {
                        $payload['image'] = null;
                        $payload['image_mime'] = null;
                    }

                    \Log::info('HR getAnnouncement payload prepared', ['payload' => $payload]);
                    return response()->json([
                        'success' => true,
                        'announcement' => $payload
                    ]);
                } catch (\Throwable $e) {
                    \Log::error('Error preparing announcement payload: ' . $e->getMessage());
                    return response()->json([
                        'success' => false,
                        'message' => 'Error preparing announcement payload'
                    ], 500);
                }
            }
            
            return response()->json([
                'success' => false,
                'message' => 'Announcement not found'
            ], 404);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error loading announcement: ' . $e->getMessage()
            ], 500);
        }
    }

        /**
     * ✅ Update announcement
     */
    public function updateAnnouncement(Request $request, $id)
    {
        try {
            // If only updating visibility (isActive field)
            if ($request->has('isActive') && count($request->all()) === 1) {
                $updated = DB::table('announcements')
                    ->where('id', $id)
                    ->update(['isActive' => $request->isActive ? 1 : 0]);
                
                if ($updated) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Announcement visibility updated successfully'
                    ]);
                } else {
                    return response()->json([
                        'success' => false,
                        'message' => 'Announcement not found'
                    ], 404);
                }
            }
            
            // Validate the request for full update
            $validator = Validator::make($request->all(), [
                'title' => 'required|string|max:255',
                'description' => 'required|string',
                'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:10240',
                'expiry_date' => 'nullable|date|after_or_equal:today'
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $data = [
                'title' => $request->title,
                'description' => $request->description,
            ];
            
            // Add expiry_date if provided
            if ($request->has('expiry_date')) {
                $data['expiry_date'] = $request->expiry_date;
            }
            
            // Handle image update if provided
            if ($request->hasFile('image')) {
                $image = $request->file('image');
                $imageData = file_get_contents($image->getRealPath());
                $data['image'] = $imageData;
            }
            
            $updated = DB::table('announcements')
                ->where('id', $id)
                ->where('isActive', 1)
                ->update($data);
            
            if ($updated) {
                return response()->json([
                    'success' => true,
                    'message' => 'Announcement updated successfully'
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Announcement not found or could not be updated'
                ], 404);
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update announcement: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * ✅ Delete announcement (soft delete by setting isActive to 0)
     */
    public function deleteAnnouncement($id)
    {
        try {
            $deleted = DB::table('announcements')
                ->where('id', $id)
                ->where('isActive', 1)
                ->update(['isActive' => 0]); // Remove updatedAt since the column doesn't exist
            
            if ($deleted) {
                return response()->json([
                    'success' => true,
                    'message' => 'Announcement deleted successfully'
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Announcement not found or already deleted'
                ], 404);
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete announcement: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Show the HR profile edit page.
     */
    public function editProfile()
    {
        $user = Auth::user(); // get the currently logged-in HR user
        return view('hr.hr_profile', compact('user'));
    }

    /**
     * Update the HR profile.
     */
    public function updateProfile(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'profile_picture' => 'nullable|image|mimes:jpg,jpeg,png|max:2048',
            'about'           => 'nullable|string|max:500',
        ]);

        if ($request->hasFile('profile_picture')) {
            $file = $request->file('profile_picture');

            if (!$file->isValid()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Upload failed: invalid file upload (check PHP upload limits).'
                ], 422);
            }

            $uploadsDir = public_path('uploads');
            try {
                if (!File::exists($uploadsDir)) {
                    File::makeDirectory($uploadsDir, 0775, true);
                }
            } catch (\Throwable $e) {
                \Log::error('Failed to create uploads dir: ' . $e->getMessage());
                return response()->json([
                    'success' => false,
                    'message' => 'Upload failed: server cannot create the uploads folder.'
                ], 500);
            }

            if (!is_dir($uploadsDir) || !is_writable($uploadsDir)) {
                \Log::error('Uploads dir not writable', ['dir' => $uploadsDir]);
                return response()->json([
                    'success' => false,
                    'message' => 'Upload failed: uploads folder is not writable on the server.'
                ], 500);
            }

            $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
            $filename = (string) Str::uuid() . '.' . $ext;

            try {
                $file->move($uploadsDir, $filename);
            } catch (\Throwable $e) {
                \Log::error('Profile picture move failed: ' . $e->getMessage());
                return response()->json([
                    'success' => false,
                    'message' => 'Upload failed while saving the file on the server.'
                ], 500);
            }

            $user->profile_picture = $filename;
        }

        $user->about = $request->about;
        $user->save();

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Profile updated successfully!'
            ]);
        }

        return redirect()->route('hr.profile')->with('success', 'Profile updated successfully!');
    }

    /**
     * Return tickets as JSON.
     */
    public function ticketsJson()
    {
        $currentHR = Auth::user()->employeeNum ?? null;
        
        $tickets = HrInbox::where(function($query) use ($currentHR) {
                $query->where(function($q) use ($currentHR) {
                    // Non-resolved tickets: only those assigned to this HR (or unassigned)
                    $q->where('status', '!=', 'Resolved')
                      ->where(function($qq) use ($currentHR) {
                          $qq->whereNull('assigned_to');
                          if (!empty($currentHR)) {
                              $qq->orWhere('assigned_to', $currentHR);
                          }
                      });
                })->orWhere(function($q) use ($currentHR) {
                    // Resolved tickets: only those resolved by current HR
                    $q->where('status', 'Resolved')
                      ->where('resolved_by', $currentHR);
                });
            })
            ->orderBy('created_at', 'desc')
            ->get();
            
        return response()->json($tickets);
    }

    /**
     * Check and mark expired tickets (can be called manually or via scheduled task)
     */
    public function checkExpiredTickets()
    {
        $service = new \App\Services\TicketExpirationService();
        $result = $service->checkExpiredTickets();
        
        return response()->json($result);
    }

    /**
     * Get expiration statistics
     */
    public function getExpirationStats()
    {
        $service = new \App\Services\TicketExpirationService();
        $stats = $service->getExpirationStats();
        
        return response()->json($stats);
    }

    public function getMessages($ticket_no)
    {
        try {
            // Employee's original message from hr_inbox
            $inbox = HrInbox::where('ticket_no', $ticket_no)->first();

            if (!$inbox) {
                return response()->json([], 404);
            }

            $currentHR = Auth::user()->employeeNum ?? null;
            $isOwner = empty($inbox->assigned_to) || (!empty($currentHR) && $inbox->assigned_to === $currentHR);
            $isResolver = !empty($currentHR) && !empty($inbox->resolved_by) && $inbox->resolved_by === $currentHR;
            if (!$isOwner && !$isResolver) {
                return response()->json([
                    'success' => false,
                    'message' => 'You are not assigned to this ticket.'
                ], 403);
            }

            // Get employee's full name
            $employeeName = 'Employee';
            if ($inbox && $inbox->from_user) {
                $employee = DB::table('users')
                    ->where('employeeNum', $inbox->from_user)
                    ->first(['firstName', 'lastName', 'name']);
                if ($employee) {
                    if (!empty($employee->firstName) && !empty($employee->lastName)) {
                        $employeeName = $employee->firstName . ' ' . $employee->lastName;
                    } elseif (!empty($employee->name)) {
                        $employeeName = $employee->name;
                    }
                }
            }

            // HR replies from hr_replies table
            $replies = HrReply::where('ticket_no', $ticket_no)
                ->orderBy('replied_at', 'asc')
                ->get();

            // Combine employee + HR messages
            $messages = collect();

            $hasTranscript = false;
            if ($inbox && !empty($inbox->conversation_id)) {
                try {
                    $transcript = ChatMessage::where('conversation_id', $inbox->conversation_id)
                        ->orderBy('created_at', 'asc')
                        ->get();

                    foreach ($transcript as $m) {
                        $sender = $m->sender === 'employee' ? 'employee' : 'bot';
                        $senderName = $sender === 'employee' ? $employeeName : 'AI';
                        $messages->push([
                            'sender' => $sender,
                            'sender_name' => $senderName,
                            'message' => $m->message,
                            'created_at' => $m->created_at,
                        ]);
                    }

                    $hasTranscript = $transcript->isNotEmpty();
                } catch (\Throwable $e) {
                    \Log::warning('Failed to load transcript for ticket ' . $ticket_no . ': ' . $e->getMessage());
                }
            }

            // Fallback for legacy tickets (no linked conversation)
            if ($inbox && !$hasTranscript) {
                $messages->push([
                    'sender' => 'employee',
                    'sender_name' => $employeeName,
                    'message' => $inbox->message,
                    'created_at' => $inbox->created_at,
                ]);
            }

            foreach ($replies as $reply) {
                // Determine sender: some entries in hr_replies may actually be
                // employee follow-ups (they were saved there by older flows).
                // Use replied_by compared to the original ticket's from_user to
                // infer the correct sender for rendering.
                $sender = 'hr';
                $senderName = 'HR';
                if ($inbox && isset($inbox->from_user) && $reply->replied_by == $inbox->from_user) {
                    $sender = 'employee';
                    $senderName = $employeeName;
                }

                $text = $reply->hr_message;
                // Strip legacy stored prefixes like "Employee Follow-up: ..."
                if (preg_match('/Employee\s*-?\s*Follow-?up/i', $text)) {
                    $text = preg_replace('/^.*?Employee\s*-?\s*Follow-?up:?\s*/i', '', $text);
                }

                $messages->push([
                    'sender' => $sender,
                    'sender_name' => $senderName,
                    'message' => $text,
                    'created_at' => $reply->replied_at,
                ]);
            }

            return response()->json($messages->sortBy('created_at')->values());

        } catch (\Exception $e) {
            \Log::error('Get Messages Error: ' . $e->getMessage());
            return response()->json([], 500);
        }
    }

    /**
     * ✅ HR replies to a ticket - ONLY using hr_replies table
     */
    public function reply(Request $request)
    {
        $request->validate([
            'ticket_no' => 'required|string|exists:hr_inbox,ticket_no',
            'message' => 'required|string',
        ]);

        try {
            // 🆕 Check if ticket is resolved - prevent replies to resolved tickets
            $ticket = HrInbox::where('ticket_no', $request->ticket_no)->first();
            if ($ticket && $ticket->status === 'Resolved') {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot reply to a resolved ticket. This ticket has already been closed.'
                ], 403);
            }

            // Enforce ownership: only the assigned HR can reply (or claim if unassigned)
            $currentHR = Auth::user()->employeeNum ?? null;
            if ($ticket) {
                if (!empty($ticket->assigned_to) && !empty($currentHR) && $ticket->assigned_to !== $currentHR) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You are not assigned to this ticket.'
                    ], 403);
                }

                if (empty($ticket->assigned_to) && !empty($currentHR)) {
                    HrInbox::where('ticket_no', $request->ticket_no)
                        ->whereNull('assigned_to')
                        ->update(['assigned_to' => $currentHR]);
                    $ticket = HrInbox::where('ticket_no', $request->ticket_no)->first();
                }
            }

            // 🆕 FIXED: Only save to hr_replies table
            // Use a reliable identifier for replied_by (employeeNum > email > 'HR')
            $repliedBy = 'HR';
            if (Auth::check()) {
                $user = Auth::user();
                $repliedBy = $user->employeeNum ?? ($user->email ?? 'HR');
            }

            HrReply::create([
                'ticket_no'  => $request->ticket_no,
                'hr_message' => $request->message,
                'replied_by' => $repliedBy,
                'replied_at' => now(),
            ]);

            // 🆕 REMOVED: No chat_messages insertion

            // Update ticket status and set responded_at if first response
            $ticket = HrInbox::where('ticket_no', $request->ticket_no)->first();
            
            $updateData = [
                'status' => 'Replied', 
                'updated_at' => now()
            ];
            
            // Set responded_at timestamp if this is the first response
            if ($ticket && is_null($ticket->responded_at)) {
                $updateData['responded_at'] = now();
            }
            
            HrInbox::where('ticket_no', $request->ticket_no)->update($updateData);

            // Notify employee that HR replied
            try {
                if ($ticket) {
                    $employeeUser = User::where('employeeNum', $ticket->from_user)->first();
                    if ($employeeUser) {
                        $hrName = Auth::user()->name ?? trim((Auth::user()->firstName ?? '') . ' ' . (Auth::user()->lastName ?? ''));
                        $employeeUser->notify(new TicketRepliedNotification(
                            $request->ticket_no,
                            $hrName ?: 'HR',
                            $ticket->priority ?? null
                        ));
                    }
                }
            } catch (\Throwable $e) {
                \Log::warning('Failed to send HR replied notification: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true, 
                'message' => 'Reply sent successfully!'
            ]);

        } catch (\Exception $e) {
            \Log::error('HR Reply Error: ' . $e->getMessage());
            \Log::error('Stack trace: ' . $e->getTraceAsString());
            
            return response()->json([
                'success' => false, 
                'message' => 'Failed to send reply: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * ✅ Resolve/Close a ticket
     */
    public function resolveTicket(Request $request)
    {
        $request->validate([
            'ticket_no' => 'required|string|exists:hr_inbox,ticket_no',
            'category' => 'required|string|max:100',
        ]);

        try {
            $ticket = HrInbox::where('ticket_no', $request->ticket_no)->first();

            // Enforce ownership: only the assigned HR can resolve (or claim if unassigned)
            $currentHR = Auth::user()->employeeNum ?? null;
            if ($ticket) {
                if (!empty($ticket->assigned_to) && !empty($currentHR) && $ticket->assigned_to !== $currentHR) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You are not assigned to this ticket.'
                    ], 403);
                }

                if (empty($ticket->assigned_to) && !empty($currentHR)) {
                    HrInbox::where('ticket_no', $request->ticket_no)
                        ->whereNull('assigned_to')
                        ->update(['assigned_to' => $currentHR]);
                    $ticket = HrInbox::where('ticket_no', $request->ticket_no)->first();
                }
            }

            // Require at least one HR reply before allowing resolve
            $hasRepliedAt = $ticket && !is_null($ticket->responded_at);
            $hasHrReplyRow = HrReply::where('ticket_no', $request->ticket_no)->exists();
            if (!$hasRepliedAt && !$hasHrReplyRow) {
                return response()->json([
                    'success' => false,
                    'message' => 'You must reply to this ticket before resolving it.'
                ], 422);
            }

            $resolvedBy = Auth::user()->employeeNum ?? null;
            HrInbox::where('ticket_no', $request->ticket_no)
                ->update([
                    'status' => 'Resolved',
                    'category' => $request->category,
                    'resolved_at' => now(),
                    'resolved_by' => $resolvedBy,
                    'updated_at' => now()
                ]);

            // Notify employee that HR resolved the ticket
            try {
                if ($ticket) {
                    $employeeUser = User::where('employeeNum', $ticket->from_user)->first();
                    if ($employeeUser) {
                        $hrName = Auth::user()->name ?? trim((Auth::user()->firstName ?? '') . ' ' . (Auth::user()->lastName ?? ''));
                        $employeeUser->notify(new TicketResolvedNotification(
                            $request->ticket_no,
                            $hrName ?: 'HR',
                            $ticket->priority ?? null
                        ));
                    }
                }
            } catch (\Throwable $e) {
                \Log::warning('Failed to send ticket resolved notification: ' . $e->getMessage());
            }

            return response()->json(['success' => true, 'message' => 'Ticket resolved successfully!']);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Failed to resolve ticket'], 500);
        }
    }
}