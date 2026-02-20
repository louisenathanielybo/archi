<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DialogflowIntentController extends Controller
{
    private $renderApiUrl = 'https://aihra-hj7d.onrender.com';
    
    /**
     * Save intent (create or update)
     */
    public function saveIntent(Request $request)
    {
        try {
            // Validate the request
            $validated = $request->validate([
                'intent_name' => 'required|string|max:255',
                'display_name' => 'required|string|max:255',
                'description' => 'nullable|string',
                'training_phrases' => 'required|string',
                'responses' => 'required|string',
                'parameters' => 'nullable|json',
                'intent_id' => 'nullable|string', // For updates
            ]);
            
            // Prepare data for Render API
            $data = [
                'intent_name' => $validated['intent_name'],
                'display_name' => $validated['display_name'],
                'description' => $validated['description'] ?? '',
                'training_phrases' => array_filter(
                    array_map('trim', explode("\n", $validated['training_phrases']))
                ),
                'responses' => array_filter(
                    array_map('trim', explode("\n", $validated['responses']))
                ),
                'parameters' => $validated['parameters'] ? json_decode($validated['parameters'], true) : [],
            ];
            
            // If intent_id exists, it's an update
            if (!empty($validated['intent_id'])) {
                $data['intent_id'] = $validated['intent_id'];
                $endpoint = '/dialogflow/intent/update';
            } else {
                $endpoint = '/dialogflow/intent/create';
            }
            
            // Call Render API
            $response = Http::post($this->renderApiUrl . $endpoint, $data);
            
            if ($response->successful()) {
                return response()->json([
                    'success' => true,
                    'message' => $response->json()['message'] ?? 'Intent saved successfully!',
                    'data' => $response->json()
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to save intent: ' . ($response->json()['error'] ?? $response->status()),
                    'error' => $response->json()
                ], $response->status());
            }
            
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            Log::error('Save intent error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Server error: ' . $e->getMessage()
            ], 500);
        }
    }
    
    /**
     * Delete intent
     */
    public function deleteIntent($intentId)
    {
        try {
            // Call Render API to delete intent
            $response = Http::delete($this->renderApiUrl . '/dialogflow/intent/delete', [
                'intent_id' => $intentId
            ]);
            
            if ($response->successful()) {
                return response()->json([
                    'success' => true,
                    'message' => $response->json()['message'] ?? 'Intent deleted successfully!'
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to delete intent: ' . ($response->json()['error'] ?? $response->status())
                ], $response->status());
            }
            
        } catch (\Exception $e) {
            Log::error('Delete intent error: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Server error: ' . $e->getMessage()
            ], 500);
        }
    }
}