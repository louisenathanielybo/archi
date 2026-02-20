<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\HrInbox;
use App\Models\ChatMessage;
use App\Models\Conversation;
use App\Models\HrReply;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use App\Support\UrgencyClassifier;
use App\Support\EscalationRateLimiter;
use Carbon\Carbon;
use App\Models\User;
use App\Notifications\TicketEscalatedNotification;
use App\Notifications\EmployeeRepliedToTicketNotification;
use App\Support\HrRoundRobinAssigner;

class EmployeeController extends Controller
{
    private function stripGuidedNavPrefix(string $message): string
    {
        $prefix = '__GUIDED__:';
        $m = trim($message);
        if (stripos($m, $prefix) === 0) {
            $m = trim(substr($m, strlen($prefix)));
        }
        return $m;
    }
    public function index()
    {
        // Delete expired announcements
        DB::table('announcements')
            ->where('expiry_date', '<', now()->toDateString())
            ->whereNotNull('expiry_date')
            ->delete();

        $announcements = DB::table('announcements')
            ->where('isActive', 1)
            ->where(function($query) {
                $query->whereNull('expiry_date')
                      ->orWhere('expiry_date', '>=', now()->toDateString());
            })
            ->orderBy('id', 'desc')
            ->get();

        $urgencyConfig = UrgencyClassifier::clientConfig();

        $aihraScopeConfig = [
            'out_of_scope_confidence_threshold' => (float) config('aihra.out_of_scope_confidence_threshold', 0.55),
            'fallback_intent_name_contains' => (array) config('aihra.fallback_intent_name_contains', ['fallback']),
            'out_of_scope_rules' => (array) config('aihra.out_of_scope_rules', []),
            'generic_out_of_scope_message' => (string) config('aihra.generic_out_of_scope_message', "I can't help with that request right now — it's outside my current scope. Please choose a topic below, or contact HR for assistance."),
        ];

        return view('employee.empl_dashboard', compact('announcements', 'urgencyConfig', 'aihraScopeConfig'));
    }

    /**
     * Create an HR escalation ticket from the employee chat UI.
     */
    public function escalateToHr(Request $request)
    {
        $request->validate([
            'message' => ['required', 'string'],
            'sessionId' => ['nullable', 'string'],
            'conversationId' => ['nullable', 'integer'],
        ]);

        try {
            $employeeNum = Auth::user()->employeeNum;
            $queryText = trim((string) $request->input('message'));

            // Remove common escalation command prefixes so the stored ticket is readable.
            $queryText = preg_replace('/^\s*ESCALATE\s+TO\s+HR\s*:\s*/i', '', $queryText);

            $conversationId = (int) $request->input('conversationId', 0);
            $linkedConversationId = null;
            if ($conversationId > 0) {
                $conversation = Conversation::where('id', $conversationId)
                    ->where('user_id', Auth::id())
                    ->first();
                if ($conversation) {
                    $linkedConversationId = (int) $conversation->id;
                }
            }

            // Ticket message should be a clean, human-readable question.
            // Do NOT embed "Recent conversation context" inside the message.
            $ticketMessage = $queryText;

            // If user typed only an escalation command (e.g., "escalate"), replace it with the
            // most recent non-escalation employee message from the linked conversation.
            if ($linkedConversationId && preg_match('/^\s*(escalat(e|ion)|escalate\s+this|send\s+to\s+hr)\b/i', $ticketMessage)) {
                $recentEmployee = ChatMessage::where('conversation_id', $linkedConversationId)
                    ->where('sender', 'employee')
                    ->orderBy('created_at', 'desc')
                    ->limit(20)
                    ->get();

                foreach ($recentEmployee as $m) {
                    $candidate = trim((string) $m->message);
                    if ($candidate === '') continue;
                    if (preg_match('/^\s*(escalat(e|ion)|escalate\s+this|send\s+to\s+hr)\b/i', $candidate)) {
                        continue;
                    }
                    $ticketMessage = $candidate;
                    break;
                }
            }

            $ticketNo = 'TKT-' . strtoupper(Str::random(8)) . '-' . time();

            // Policy: a conversation can only be escalated once.
            if ($linkedConversationId) {
                $existing = HrInbox::where('conversation_id', $linkedConversationId)->first();
                if ($existing) {
                    return response()->json([
                        'success' => false,
                        'ticket_no' => $existing->ticket_no,
                        'message' => 'This conversation has already been escalated to HR (Ticket ' . $existing->ticket_no . ').',
                    ], 409);
                }
            }

            // Rate limit: max 3 escalations per 24 hours per user (urgent/high-priority bypass).
            $isUrgent = UrgencyClassifier::isUrgent((string) $ticketMessage);
            $limitState = EscalationRateLimiter::check($employeeNum ?: 'GUEST', $isUrgent);
            if (!$limitState['allowed']) {
                return response()->json([
                    'success' => false,
                    'status' => 'rate_limited',
                    'message' => 'You have reached the maximum of 3 escalations within a 24-hour period. Please wait before escalating again, unless this is an urgent or high-priority concern.',
                    'limit' => $limitState['limit'],
                    'remaining' => $limitState['remaining'],
                    'reset_at' => $limitState['reset_at'],
                ], 429);
            }

            $activeHR = DB::table('users')
                ->where('role', 'HR')
                ->where('status', 'Active')
                ->where('is_archived', 0)
                ->pluck('employeeNum')
                ->toArray();

            $assignedTo = HrRoundRobinAssigner::pickNext($activeHR);

            // 🔥 FIX: Determine priority based on message content (especially for harassment, discrimination, etc.)
            $priority = $this->determinePriority($ticketMessage);
            $category = $this->determineCategory($ticketMessage);
            
            // Calculate deadlines based on priority
            $deadlines = $this->calculateDeadlines($priority);

            HrInbox::create([
                'ticket_no' => $ticketNo,
                'from_user' => $employeeNum ?: 'GUEST',
                'conversation_id' => $linkedConversationId,
                'message' => $ticketMessage,
                'status' => 'Open',
                'priority' => strtolower($priority), // Ensure lowercase for database enum
                'category' => $category,
                'intent' => 'Escalated: User requested',
                'confidence' => 0.0,
                'assigned_to' => $assignedTo,
                'response_deadline' => $deadlines['response_deadline'],
                'resolution_deadline' => $deadlines['resolution_deadline'],
            ]);

            // Notify assigned HR (if available)
            try {
                if (!empty($assignedTo)) {
                    $hrUser = User::where('employeeNum', $assignedTo)->first();
                    if ($hrUser) {
                        $employeeName = Auth::user()->name ?? trim((Auth::user()->firstName ?? '') . ' ' . (Auth::user()->lastName ?? ''));
                        $hrUser->notify(new TicketEscalatedNotification($ticketNo, $employeeName ?: 'Employee', strtolower((string) $priority)));
                    }
                }
            } catch (\Throwable $e) {
                \Log::warning('Failed to send escalation notification: ' . $e->getMessage());
            }

            return response()->json([
                'success' => true,
                'ticket_no' => $ticketNo,
                'message' => 'Your query has been escalated to HR.',
            ]);
        } catch (\Throwable $e) {
            \Log::error('Escalate-to-HR endpoint failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to create ticket. Please try again.',
            ], 500);
        }
    }

    /**
     * 🆕 Get latest ticket for employee
     */
    /**
 * 🆕 Get latest ticket for employee - UPDATED to check HR replies
 */
public function getLatestTicket()
{
    try {
        $employeeNum = Auth::user()->employeeNum;
        
        $latestTicket = HrInbox::where('from_user', $employeeNum)
            ->orderBy('created_at', 'desc')
            ->first();
            
        if (!$latestTicket) {
            return response()->json([
                'ticket_no' => null,
                'has_new_reply' => false
            ]);
        }
        
        // 🆕 CHECK FOR HR REPLIES in hr_replies table
        $latestHRReply = HrReply::where('ticket_no', $latestTicket->ticket_no)
            ->orderBy('replied_at', 'desc')
            ->first();
            
        // Check if there are new HR replies (replied after ticket was last updated)
        $hasNewReply = $latestHRReply && $latestHRReply->replied_at > $latestTicket->updated_at;
        
        return response()->json([
            'ticket_no' => $latestTicket->ticket_no,
            'has_new_reply' => $hasNewReply,
            'status' => $latestTicket->status
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Get latest ticket error: ' . $e->getMessage());
        return response()->json(['error' => 'Failed to get latest ticket'], 500);
    }
}

    /**
     * 🆕 Get messages for a ticket
     */
    /**
 * 🆕 Get messages for a ticket - UPDATED to include HR replies
 */
public function getMessages($ticket_no)
{
    try {
        $employeeNum = Auth::user()->employeeNum;
        
        // Verify the ticket belongs to this employee
        $ticket = HrInbox::where('ticket_no', $ticket_no)
            ->where('from_user', $employeeNum)
            ->first();
            
        if (!$ticket) {
            return response()->json([], 403);
        }
        
        $messages = collect();
        
        // 1) If this ticket is linked to a conversation, return the transcript in chat format
        // (employee + AI), so it matches the chat UI.
        $hasTranscript = false;
        if (!empty($ticket->conversation_id)) {
            $conversation = Conversation::where('id', $ticket->conversation_id)
                ->where('user_id', Auth::id())
                ->first();

            if ($conversation) {
                $transcript = ChatMessage::where('conversation_id', $conversation->id)
                    ->orderBy('created_at', 'asc')
                    ->get();

                foreach ($transcript as $m) {
                    $sender = $m->sender === 'employee' ? 'employee' : 'bot';
                    $messages->push([
                        'sender' => $sender,
                        'message' => $m->message,
                        'created_at' => $m->created_at,
                    ]);
                }

                $hasTranscript = $transcript->isNotEmpty();
            }
        }

        // 2) Fallback: original ticket message only (legacy tickets).
        if (!$hasTranscript) {
            $messages->push([
                'sender' => 'employee',
                'message' => $ticket->message,
                'created_at' => $ticket->created_at,
            ]);
        }
        
        // 3) Add HR replies from hr_replies table
        $hrReplies = HrReply::where('ticket_no', $ticket_no)
            ->orderBy('replied_at', 'asc')
            ->get();
            
        foreach ($hrReplies as $reply) {
            // Determine whether this reply was from the employee or HR based on replied_by
            $sender = ($reply->replied_by == $ticket->from_user) ? 'employee' : 'hr';
            $text = $reply->hr_message;
            // Strip any stored "Employee Follow-up" prefix that may be present from older data
            if (preg_match('/Employee\s*-?\s*Follow-?up/i', $text)) {
                $text = preg_replace('/^.*?Employee\s*-?\s*Follow-?up:?\s*/i', '', $text);
            }

            $messages->push([
                'sender' => $sender,
                'message' => $text,
                'created_at' => $reply->replied_at,
            ]);
        }
        
        // 4) Sort all messages by date
        return response()->json($messages->sortBy('created_at')->values());
        
    } catch (\Exception $e) {
        \Log::error('Get messages error: ' . $e->getMessage());
        return response()->json([], 500);
    }
}

    /**
 * 🆕 Get all tickets for employee
 */
/**
 * 🆕 Get all tickets for employee
 */
public function getTickets()
{
    try {
        $employeeNum = Auth::user()->employeeNum;
        
        $tickets = HrInbox::where('from_user', $employeeNum)
            ->orderBy('created_at', 'desc')
            ->get(['ticket_no', 'message', 'status', 'created_at']);
            
        return response()->json($tickets);
        
    } catch (\Exception $e) {
        \Log::error('Get tickets error: ' . $e->getMessage());
        return response()->json([], 500);
    }
}

    /**
     * Get chat conversations for the authenticated employee
     */
    public function getConversations()
    {
        try {
            $userId = Auth::id();
            $employeeNum = Auth::user()->employeeNum;

            $conversations = Conversation::where('user_id', $userId)
                ->orderBy('created_at', 'desc')
                ->get(['id', 'title', 'first_message', 'created_at', 'session_id']);

            $escalatedByConversationId = HrInbox::where('from_user', $employeeNum)
                ->whereNotNull('conversation_id')
                ->whereIn('conversation_id', $conversations->pluck('id'))
                ->get(['conversation_id', 'ticket_no', 'status'])
                ->keyBy('conversation_id');

            $conversations = $conversations->map(function($conversation) use ($escalatedByConversationId) {
                    // Get the latest message for preview
                    $latestMessage = ChatMessage::where('conversation_id', $conversation->id)
                        ->where('sender', 'employee')
                        ->orderBy('created_at', 'desc')
                        ->first();
                    
                    $conversation->latest_message = $latestMessage
                        ? $this->stripGuidedNavPrefix((string) $latestMessage->message)
                        : $this->stripGuidedNavPrefix((string) $conversation->first_message);

                    $escalatedRow = $escalatedByConversationId->get($conversation->id);
                    $conversation->is_escalated = (bool) $escalatedRow;
                    $conversation->escalation_ticket_no = $escalatedRow ? $escalatedRow->ticket_no : null;
                    $conversation->escalation_ticket_status = $escalatedRow ? $escalatedRow->status : null;

                    return $conversation;
                });

            return response()->json($conversations);
        } catch (\Exception $e) {
            \Log::error('Get conversations error: ' . $e->getMessage());
            return response()->json([], 500);
        }
    }

    /**
     * Get messages for a specific conversation
     */
    public function getConversationMessages($id)
    {
        try {
            $userId = Auth::id();

            $conversation = Conversation::where('id', $id)->where('user_id', $userId)->first();
            if (!$conversation) {
                return response()->json([], 403);
            }

            $messages = ChatMessage::where('conversation_id', $conversation->id)
                ->orderBy('created_at', 'asc')
                ->get(['sender', 'message', 'created_at']);

            // Add query field for bot messages (use previous employee message as query)
            $lastEmployeeMessage = null;
            $messagesWithQuery = $messages->map(function($message) use (&$lastEmployeeMessage) {
                $messageArray = $message->toArray();
                
                if ($message->sender === 'employee') {
                    $lastEmployeeMessage = $message->message;
                    $messageArray['query'] = null;
                } elseif ($message->sender === 'bot') {
                    $messageArray['query'] = $lastEmployeeMessage;
                } else {
                    $messageArray['query'] = null;
                }
                
                return $messageArray;
            });

            return response()->json($messagesWithQuery);
        } catch (\Exception $e) {
            \Log::error('Get conversation messages error: ' . $e->getMessage());
            return response()->json([], 500);
        }
    }

    /**
     * Persist a user+bot message pair into chat history for a conversation.
     */
    public function appendConversationMessages(Request $request, $id)
    {
        $request->validate([
            'employee_message' => ['nullable', 'string'],
            'bot_message' => ['nullable', 'string'],
        ]);

        try {
            $userId = Auth::id();
            $conversation = Conversation::where('id', $id)->where('user_id', $userId)->first();
            if (!$conversation) {
                return response()->json(['success' => false, 'message' => 'Not found or access denied'], 403);
            }

            $employeeMessage = trim((string) $request->input('employee_message', ''));
            $employeeForTitle = $this->stripGuidedNavPrefix($employeeMessage);
            $botMessage = $request->input('bot_message');
            $botMessage = is_string($botMessage) ? trim($botMessage) : null;

            if ($employeeMessage === '' && ($botMessage === null || $botMessage === '')) {
                return response()->json([
                    'success' => false,
                    'message' => 'At least one of employee_message or bot_message is required.',
                ], 422);
            }

            DB::beginTransaction();

            if ($employeeMessage !== '') {
                // Update conversation metadata on first employee message
                if (empty($conversation->first_message)) {
                    $conversation->first_message = $employeeForTitle;
                }
                if (empty($conversation->title)) {
                    $conversation->title = mb_strlen($employeeForTitle) > 60
                        ? (mb_substr($employeeForTitle, 0, 60) . '...')
                        : $employeeForTitle;
                }
                $conversation->save();

                ChatMessage::create([
                    'sender' => 'employee',
                    'message' => $employeeMessage,
                    'conversation_id' => $conversation->id,
                ]);
            } else {
                // Keep the conversation fresh even if we only append a bot message.
                $conversation->touch();
            }

            if (is_string($botMessage) && $botMessage !== '') {
                ChatMessage::create([
                    'sender' => 'bot',
                    'message' => $botMessage,
                    'conversation_id' => $conversation->id,
                ]);
            }

            DB::commit();

            return response()->json(['success' => true]);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('Append conversation messages error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to save messages'], 500);
        }
    }

/**
 * 🆕 Get ticket status
 */
public function getTicketStatus($ticket_no)
{
    try {
        $employeeNum = Auth::user()->employeeNum;
        $tz = config('app.timezone', 'Asia/Manila');
        
        $ticket = HrInbox::where('ticket_no', $ticket_no)
            ->where('from_user', $employeeNum)
            ->first([
                'ticket_no',
                'status',
                'priority',
                'created_at',
                'response_deadline',
                'resolution_deadline',
                'responded_at',
                'resolved_at',
                'is_expired',
            ]);
            
        if (!$ticket) {
            return response()->json(['status' => 'Not Found'], 404);
        }

        // Return ISO timestamps for safe client-side countdown parsing.
        return response()->json([
            'ticket_no' => $ticket->ticket_no,
            'status' => $ticket->status,
            'priority' => $ticket->priority,
            'created_at' => $ticket->created_at ? $ticket->created_at->timezone($tz)->toIso8601String() : null,
            'response_deadline' => $ticket->response_deadline ? $ticket->response_deadline->timezone($tz)->toIso8601String() : null,
            'resolution_deadline' => $ticket->resolution_deadline ? $ticket->resolution_deadline->timezone($tz)->toIso8601String() : null,
            'responded_at' => $ticket->responded_at ? $ticket->responded_at->timezone($tz)->toIso8601String() : null,
            'resolved_at' => $ticket->resolved_at ? $ticket->resolved_at->timezone($tz)->toIso8601String() : null,
            'is_expired' => (bool) $ticket->is_expired,
        ]);
        
    } catch (\Exception $e) {
        \Log::error('Get ticket status error: ' . $e->getMessage());
        return response()->json(['status' => 'Error'], 500);
    }
}

public function replyToTicket(Request $request)
{
    $request->validate([
        'ticket_no' => 'required|string|exists:hr_inbox,ticket_no',
        'message' => 'required|string',
    ]);

    try {
        $employeeNum = Auth::user()->employeeNum;
        
        // Verify the ticket belongs to this employee
        $ticket = HrInbox::where('ticket_no', $request->ticket_no)
            ->where('from_user', $employeeNum)
            ->first();
            
        if (!$ticket) {
            return response()->json([
                'success' => false,
                'message' => 'Ticket not found or access denied'
            ], 403);
        }

        // 🆕 Check if ticket is resolved - prevent replies to resolved tickets
        if ($ticket->status === 'Resolved') {
            return response()->json([
                'success' => false,
                'message' => 'Cannot reply to a resolved ticket. This ticket has already been closed.'
            ], 403);
        }

        // Save employee's additional message to hr_replies. Store the raw message and
        // use replied_by to identify the sender when rendering messages.
        \App\Models\HrReply::create([
            'ticket_no'  => $request->ticket_no,
            'hr_message' => $request->message,
            'replied_by' => $employeeNum,
            'replied_at' => now(),
        ]);

        // Update ticket status to indicate new activity
        HrInbox::where('ticket_no', $request->ticket_no)
            ->update([
                'status' => 'Waiting for HR',
                'updated_at' => now()
            ]);

        // Notify assigned HR that the employee replied
        try {
            $assignedTo = $ticket->assigned_to ?? null;
            if (!empty($assignedTo)) {
                $hrUser = User::where('employeeNum', $assignedTo)->first();
                if ($hrUser) {
                    $employeeName = Auth::user()->name ?? trim((Auth::user()->firstName ?? '') . ' ' . (Auth::user()->lastName ?? ''));
                    $hrUser->notify(new EmployeeRepliedToTicketNotification(
                        $request->ticket_no,
                        $employeeName ?: 'Employee',
                        $ticket->priority ?? null
                    ));
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('Failed to send employee-replied notification: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Reply sent successfully! HR has been notified.'
        ]);

    } catch (\Exception $e) {
        \Log::error('Employee ticket reply error: ' . $e->getMessage());
        
        return response()->json([
            'success' => false,
            'message' => 'Failed to send reply: ' . $e->getMessage()
        ], 500);
    }

    }

    /**
     * Start a new conversation for the authenticated user (creates a new session_id)
     */
    public function startConversation(Request $request)
    {
        try {
            $userId = (string) Auth::id();

            // Limit: 3 new chats per day per user.
            // This is tracked via a dedicated creation log so deleting conversations can't bypass the limit.
            $dailyLimit = 3;
            $createdToday = DB::table('conversation_creations')
                ->where('user_id', $userId)
                ->whereDate('created_at', now()->toDateString())
                ->count();
            if ($createdToday >= $dailyLimit) {
                return response()->json([
                    'success' => false,
                    'code' => 'daily_chat_limit',
                    'message' => 'You have reached the daily limit of new chats. Please continue in an existing chat and try again tomorrow.',
                    'limit' => $dailyLimit,
                    'created_today' => $createdToday,
                ], 429);
            }

            $sessionId = Str::random(40) . '-' . time();

            $conversation = null;
            DB::transaction(function () use ($userId, $sessionId, &$conversation) {
                $conversation = Conversation::create([
                    'user_id' => $userId,
                    'session_id' => $sessionId,
                    'first_message' => null,
                    'title' => null,
                ]);

                DB::table('conversation_creations')->insert([
                    'user_id' => $userId,
                    'conversation_id' => $conversation ? $conversation->id : null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });

            return response()->json([
                'success' => true,
                'id' => $conversation->id,
                'session_id' => $sessionId
            ]);

        } catch (\Exception $e) {
            \Log::error('Start conversation error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to start conversation'], 500);
        }
    }

    /**
     * Delete a conversation and its messages (only for the owning user)
     */
    public function deleteConversation($id)
    {
        try {
            $userId = Auth::id();

            $conversation = Conversation::where('id', $id)->where('user_id', $userId)->first();
            if (!$conversation) {
                return response()->json(['success' => false, 'message' => 'Not found or access denied'], 403);
            }

            // Delete related chat messages
            ChatMessage::where('conversation_id', $conversation->id)->delete();

            // Delete the conversation
            $conversation->delete();

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            \Log::error('Delete conversation error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Failed to delete conversation'], 500);
        }
    }

    /**
     * Determine ticket priority based on content
     */
    private function determinePriority($queryText)
    {
        if (UrgencyClassifier::isUrgent((string) $queryText)) return 'Urgent';
        return 'Low';
    }

    private function determineCategory($queryText)
    {
        if (stripos(strtolower($queryText), 'harassment') !== false) return 'Conditions on Employment';
        return 'General';
    }

    private function calculateDeadlines($priority)
    {
        $now = now();
        switch (strtolower($priority)) {
            case 'urgent': return ['response_deadline' => $now->copy()->addMinutes(30), 'resolution_deadline' => $now->copy()->addHours(4)];
            default: return ['response_deadline' => $now->copy()->addHours(24), 'resolution_deadline' => $now->copy()->addDays(5)];
        }
    }
}
