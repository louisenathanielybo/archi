<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DialogflowRenderService
{
    protected string $renderUrl;
    
    public function __construct()
    {
        // Your existing Render URL for fetching intents
        $this->renderUrl = env('RENDER_SERVER_URL', 'https://aihra-hj7d.onrender.com');
    }
    
    /**
     * Send message to Dialogflow via your Render server
     */
    public function detectIntent(string $queryText, string $sessionId): array
    {
        try {
            Log::info('🔗 Sending to Render chat endpoint', [
                'url' => $this->renderUrl,
                'query' => substr($queryText, 0, 100),
                'session_id' => $sessionId
            ]);
            
            $response = Http::timeout(30)
                ->retry(2, 100)
                ->post($this->renderUrl . '/chat', [
                    'message' => $queryText,
                    'sessionId' => $sessionId
                ]);
            
            if ($response->successful()) {
                $data = $response->json();
                
                Log::info('✅ Render chat response', [
                    'confidence' => $data['intentDetectionConfidence'] ?? 0,
                    'intent' => $data['intent']['displayName'] ?? 'unknown'
                ]);
                
                return $data;
            }
            
            Log::warning('Render chat returned error', [
                'status' => $response->status(),
                'response' => $response->body()
            ]);
            
            // Fallback
            return $this->createFallbackResponse($queryText);
            
        } catch (\Exception $e) {
            Log::error('Render chat connection failed', [
                'error' => $e->getMessage(),
                'query' => substr($queryText, 0, 100)
            ]);
            
            return $this->createFallbackResponse($queryText);
        }
    }
    
    /**
     * Test connection to your Render chat endpoint
     */
    public function testConnection(): array
    {
        try {
            $response = Http::timeout(10)->get($this->renderUrl . '/chat-test');
            
            return [
                'success' => $response->successful(),
                'status' => $response->status(),
                'data' => $response->json(),
                'render_url' => $this->renderUrl
            ];
            
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Create fallback response
     */
    private function createFallbackResponse(string $queryText): array
    {
        $queryLower = strtolower($queryText);
        
        if (strpos($queryLower, 'working hours') !== false) {
            $fulfillmentText = "Our working hours are 8:00 AM to 5:00 PM, Monday to Friday.";
            $intentName = 'working.hours.inquiry';
            $confidence = 0.9;
        } elseif (strpos($queryLower, 'leave') !== false) {
            $fulfillmentText = "We offer 20 days annual leave and 15 days sick leave.";
            $intentName = 'leave.inquiry';
            $confidence = 0.8;
        } elseif (strpos($queryLower, 'salary') !== false) {
            $fulfillmentText = "Payday is on the 30th of each month.";
            $intentName = 'payroll.inquiry';
            $confidence = 0.8;
        } else {
            $fulfillmentText = "Thanks for your question! Could you provide more details?";
            $intentName = 'Default Fallback Intent';
            $confidence = 0.5;
        }
        
        return [
            'fulfillmentText' => $fulfillmentText,
            'intentDetectionConfidence' => $confidence,
            'intent' => ['displayName' => $intentName],
            'fallback' => true
        ];
    }
}