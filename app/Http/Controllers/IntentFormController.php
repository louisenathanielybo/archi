<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class IntentFormController extends Controller
{
    // Your Render Dialogflow API URL
    private $renderApiUrl = 'https://aihra-hj7d.onrender.com/api/intents/create';
    
    /**
     * Show the intent creation form
     */
    public function showForm()
    {
        return view('intents.create');
    }
    
    /**
     * Handle form submission and forward to Render API
     */
    public function store(Request $request)
    {
        // Validate form data
        $validated = $request->validate([
            'intent_name' => 'required|string|max:255',
            'display_name' => 'required|string|max:255',
            'training_phrases' => 'required|string',
            'responses' => 'required|string',
            'description' => 'nullable|string',
            'priority' => 'nullable|string|in:normal,high,urgent',
            'status' => 'nullable|string|in:active,inactive'
        ]);
        
        // Prepare data for Render API
        $data = [
            'intent_name' => $validated['intent_name'],
            'display_name' => $validated['display_name'],
            'training_phrases' => array_filter(
                array_map('trim', explode("\n", $validated['training_phrases']))
            ),
            'responses' => array_filter(
                array_map('trim', explode("\n", $validated['responses']))
            ),
            'description' => $validated['description'] ?? null,
            'priority' => $validated['priority'] ?? 'normal',
            'status' => $validated['status'] ?? 'active'
        ];
        
        try {
            // Send to Render Dialogflow API
            $response = Http::timeout(30)->post($this->renderApiUrl, $data);
            
            if ($response->successful()) {
                $result = $response->json();
                
                // Return success response
                return response()->json([
                    'success' => true,
                    'message' => '✅ Intent created successfully in Dialogflow!',
                    'intent_id' => $result['data']['intent_id'] ?? null,
                    'display_name' => $validated['display_name']
                ]);
            }
            
            // Handle API error
            $errorData = $response->json();
            return response()->json([
                'success' => false,
                'message' => 'Dialogflow API Error: ' . ($errorData['message'] ?? 'Unknown error')
            ], 400);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Connection error: ' . $e->getMessage()
            ], 500);
        }
    }
}