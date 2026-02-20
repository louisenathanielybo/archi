<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\GuidedQuestion;
use Illuminate\Support\Facades\Log;
use App\Services\DialogflowService;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Auth;

class GuidedQuestionController extends Controller
{
    /**
     * Load Level 1 questions (main categories)
     */
    public function index()
    {
        try {
            $questions = GuidedQuestion::where('LEVEL', 1)
                ->get(['gq_id', 'question_text', 'answer_text', 'LEVEL']);
                
            if ($questions->isEmpty()) {
                return response()->json([
                    'type' => 'empty',
                    'data' => [],
                    'message' => 'Ask me anything!'
                ]);
            }
            
            return response()->json([
                'type' => 'level1',
                'data' => $questions,
                'message' => 'Hello! Choose a topic:'
            ]);
            
        } catch (\Exception $e) {
            Log::error('Error loading guided questions: ' . $e->getMessage());
            
            return response()->json([
                'type' => 'error',
                'message' => 'Unable to load questions. Please try again.'
            ], 500);
        }
    }

    /**
     * Load questions by parent ID (next levels)
     */
    public function show($id)
    {
        try {
            $currentQuestion = GuidedQuestion::find($id);
            
            if (!$currentQuestion) {
                return response()->json([
                    'type' => 'final',
                    'data' => [[
                        'answer' => "Topic not found. Please try another selection."
                    ]]
                ]);
            }

            $children = GuidedQuestion::where('parent_id', $id)
                ->get(['gq_id', 'question_text', 'answer_text', 'LEVEL']);

            // 🔥 FIX: If no children (final question), ALWAYS send to Dialogflow
            if ($children->isEmpty()) {
                Log::info('🎯 Final question detected, sending to Dialogflow: ' . $currentQuestion->question_text);
                return $this->sendToDialogflow($currentQuestion);
            }

            // If there are children, show next level questions
            $nextLevel = $currentQuestion->LEVEL + 1;
            $message = $this->getLevelMessage($nextLevel);
            
            return response()->json([
                'type' => 'level' . $nextLevel,
                'data' => $children,
                'message' => $message,
                'current_level' => $currentQuestion->LEVEL
            ]);
            
        } catch (\Exception $e) {
            Log::error('Error loading guided question details: ' . $e->getMessage());
            
            return response()->json([
                'type' => 'error',
                'message' => 'Error loading question details. Please try again.'
            ], 500);
        }
    }

    /**
     * 🔥 FIXED: Send question to Dialogflow as text prompt
     */
    /**
 * 🔥 FIXED: Send question to Dialogflow via Render proxy
 */
private function sendToDialogflow($question)
{
    try {
        $questionText = $question->question_text;
        $employeeNum = Auth::check() ? Auth::user()->employeeNum : 0;
        
        Log::info('📤 Sending guided question to Dialogflow via Render proxy', [
            'question' => $questionText,
            'level' => $question->LEVEL
        ]);

        // Initialize session
        $sessionId = session()->getId() ?? Str::random(10);
        
        // Always use Render proxy for consistency
        $confidence = 0.0;
        $fulfillmentText = '';
        $intentName = 'unknown';
        
        try {
            Log::info('Using Render proxy for guided question');
            $renderService = new \App\Services\DialogflowRenderService();
            $result = $renderService->detectIntent($questionText, $sessionId);
            
            $confidence = $result['intentDetectionConfidence'] ?? 0.0;
            $fulfillmentText = $result['fulfillmentText'] ?? '';
            $intentName = $result['intent']['displayName'] ?? 'unknown';
            
            Log::info('✅ Dialogflow response via Render', [
                'confidence' => $confidence,
                'intent' => $intentName,
                'has_response' => !empty($fulfillmentText)
            ]);
        } catch (\Exception $renderError) {
            Log::warning('Render proxy failed for guided question: ' . $renderError->getMessage());
            
            // Fallback to direct Dialogflow ONLY if absolutely necessary
            $fulfillmentText = "I apologize, but I'm having trouble accessing that information right now. Please try again or contact HR directly.";
            $intentName = 'Error Fallback';
        }

        // Save to query log
        $this->saveGuidedQuery($questionText, $fulfillmentText, $confidence, $employeeNum);

        // Save to conversation history
        $this->saveToConversationHistory($questionText, $fulfillmentText, $sessionId);

        // Return response
        return response()->json([
            'type' => 'final',
            'data' => [['answer' => $fulfillmentText]],
            'level' => $question->LEVEL,
            'confidence' => $confidence,
            'intent' => $intentName,
            'handled_by' => 'Render Proxy'  // 🆕 Add this to identify source
        ]);

    } catch (\Exception $e) {
        Log::error('❌ Failed to get Dialogflow response for guided question', [
            'error' => $e->getMessage(),
            'question' => $question->question_text
        ]);

        // Fallback response
        return response()->json([
            'type' => 'final',
            'data' => [[
                'answer' => "I'm having trouble accessing that information right now. Would you like me to create a support ticket so our HR team can help you with '{$question->question_text}'?"
            ]],
            'level' => $question->LEVEL,
            'handled_by' => 'Error Fallback'
        ]);
    }
}

    /**
     * Save to conversation history
     */
    private function saveToConversationHistory($questionText, $fulfillmentText, $sessionId)
    {
        try {
            $conversation = null;
            if (class_exists('\App\Models\Conversation')) {
                $conversation = \App\Models\Conversation::where('session_id', $sessionId)
                    ->orderBy('created_at', 'desc')
                    ->first();
                $userId = Auth::id();

                if ($conversation && empty($conversation->user_id) && $userId) {
                    $conversation->user_id = $userId;
                    $conversation->save();
                }

                if (!$conversation) {
                    $conversation = \App\Models\Conversation::create([
                        'user_id' => $userId,
                        'session_id' => $sessionId,
                        'first_message' => $questionText,
                        'title' => null,
                    ]);
                } else {
                    if (empty($conversation->first_message)) {
                        $conversation->first_message = $questionText;
                        if (empty($conversation->title)) {
                            $conversation->title = now()->toDateString() . ' - ' . Str::limit($questionText, 80);
                        }
                        $conversation->save();
                    }
                }

                // Save messages
                if (class_exists('\App\Models\ChatMessage')) {
                    \App\Models\ChatMessage::create([
                        'ticket_no' => null,
                        'sender' => 'employee',
                        'message' => $questionText,
                        'conversation_id' => $conversation->id,
                    ]);

                    \App\Models\ChatMessage::create([
                        'ticket_no' => null,
                        'sender' => 'bot',
                        'message' => $fulfillmentText,
                        'conversation_id' => $conversation->id,
                    ]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to persist guided conversation messages: ' . $e->getMessage());
        }
    }

    /**
     * Save guided query to database
     */
    private function saveGuidedQuery($question, $response, $confidence, $employeeNum)
    {
        try {
            if (class_exists('App\Models\Query')) {
                \App\Models\Query::create([
                    'queryID' => Str::uuid(),
                    'employeeNum' => $employeeNum,
                    'question' => $question,
                    'response' => $response,
                    'confidenceScore' => $confidence,
                    'queryType' => 'Guided',
                    'questionTime' => now(),
                    'responseTime' => now(),
                    'isEscalated' => false,
                    'handledBy' => 'Bot',
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to save guided query: ' . $e->getMessage());
        }
    }

    /**
     * Get appropriate message for each level
     */
    private function getLevelMessage($level)
    {
        $messages = [
            1 => 'Hello! Choose a topic:',
            2 => 'Please choose a question:',
            3 => 'Select specific question:'
        ];

        return $messages[$level] ?? 'Please choose one:';
    }
}