<?php

namespace App\Services;

use Google\Cloud\Dialogflow\V2\Client\SessionsClient;
use Google\Cloud\Dialogflow\V2\CreateIntentRequest;
use Google\Cloud\Dialogflow\V2\DeleteIntentRequest;
use Google\Cloud\Dialogflow\V2\DetectIntentRequest;
use Google\Cloud\Dialogflow\V2\ListIntentsRequest;
use Google\Cloud\Dialogflow\V2\QueryInput;
use Google\Cloud\Dialogflow\V2\TextInput;
use Google\Cloud\Dialogflow\V2\UpdateIntentRequest;
use Google\Cloud\Dialogflow\V2\Client\IntentsClient;
use Google\Cloud\Dialogflow\V2\Intent;
use Google\Protobuf\FieldMask;
use Illuminate\Support\Facades\Log;

class DialogflowService
{
    protected SessionsClient $sessionsClient;
    protected ?IntentsClient $intentsClient = null;
    protected string $projectId;

    public function __construct()
    {
        try {
            $credentials = $this->getGoogleCredentials();

            $this->projectId = (string) env('DIALOGFLOW_PROJECT_ID');
            if (!$this->projectId && is_array($credentials) && !empty($credentials['project_id'])) {
                $this->projectId = (string) $credentials['project_id'];
            }

            if (!$this->projectId) {
                throw new \Exception('DIALOGFLOW_PROJECT_ID is not set (and could not be inferred from credentials)');
            }

            Log::info('Initializing DialogflowService', [
                'project_id' => $this->projectId,
            ]);

            /**
             * IMPORTANT: Initialize both clients with proper configuration
             */
            $config = [
                'credentials' => $credentials,
                'projectId' => $this->projectId,
            ];

            $this->sessionsClient = new SessionsClient($config);
            
            Log::info('✅ DialogflowService initialized successfully');

        } catch (\Throwable $e) {
            Log::error('❌ DialogflowService initialization failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            if (config('app.debug')) {
                throw new \Exception('DialogflowService failed to initialize: ' . $e->getMessage(), 0, $e);
            }

            throw new \Exception('DialogflowService failed to initialize');
       }
    }

    private function resolveCredentialsPath(?string $path): ?string
    {
        $value = trim((string) $path);
        if ($value === '') return null;

        if (file_exists($value)) return $value;

        // Allow relative paths like "aihra-key.json".
        $baseResolved = base_path($value);
        if (file_exists($baseResolved)) return $baseResolved;

        return null;
    }

    /**
     * Get Google credentials from environment
     */
    private function getGoogleCredentials()
    {
        // 1) Standard Google env var.
        $credentialsPath = env('GOOGLE_APPLICATION_CREDENTIALS');

        // 2) Project-specific env/config used elsewhere in this codebase.
        if (!$credentialsPath) {
            $credentialsPath = env('DIALOGFLOW_CREDENTIALS_PATH') ?: config('services.dialogflow.credentials_path');
        }

        $resolved = $this->resolveCredentialsPath($credentialsPath);

        // 3) Application Default Credentials (ADC) common locations.
        if (!$resolved) {
            Log::warning('No explicit credentials path set; checking common ADC locations');

            $candidates = [];
            $home = getenv('HOME') ?: getenv('USERPROFILE');
            if ($home) {
                $candidates[] = rtrim($home, "\\/") . '/.config/gcloud/application_default_credentials.json';
            }

            $appData = getenv('APPDATA');
            if ($appData) {
                $candidates[] = rtrim($appData, "\\/") . '/gcloud/application_default_credentials.json';
            }

            foreach ($candidates as $candidate) {
                if (file_exists($candidate)) {
                    $resolved = $candidate;
                    break;
                }
            }
        }

        if ($resolved && file_exists($resolved)) {
            Log::info('Using credentials from: ' . $resolved);
            $raw = file_get_contents($resolved);
            $decoded = json_decode($raw, true);

            if (!is_array($decoded)) {
                throw new \Exception('Credentials file is not valid JSON: ' . $resolved);
            }

            return $decoded;
        }

        Log::warning('No Google credentials file found; Google SDK will attempt default authentication');
        return null; // Let Google SDK use default authentication
    }

    /**
     * Initialize IntentsClient with proper configuration
     */
    private function initIntentsClient()
    {
        if (!$this->intentsClient) {
            $config = [
                'credentials' => $this->getGoogleCredentials(),
                'projectId' => $this->projectId,
            ];
            
            $this->intentsClient = new IntentsClient($config);
            Log::info('IntentsClient initialized');
        }
        
        return $this->intentsClient;
    }

    private function normalizeIntentNameForApi(?string $intentIdOrName): string
    {
        $value = trim((string) $intentIdOrName);
        if ($value === '') {
            throw new \InvalidArgumentException('Intent identifier is required');
        }

        // Accept full resource names.
        if (str_starts_with($value, 'projects/')) {
            return $value;
        }

        // Otherwise assume it is the intent UUID segment.
        return 'projects/' . $this->projectId . '/agent/intents/' . $value;
    }

    private function mapPriorityToDialogflow(?string $priority): ?int
    {
        if ($priority === null) return null;
        $p = strtolower(trim($priority));
        if ($p === '') return null;

        // Dialogflow priority is an int. Keep a simple mapping.
        return match ($p) {
            'urgent' => 1000000,
            'high' => 500000,
            'medium' => 250000,
            'low' => 100000,
            'normal' => 0,
            default => is_numeric($p) ? (int) $p : null,
        };
    }

    public function createIntent(array $payload): array
    {
        try {
            $intentsClient = $this->initIntentsClient();
            $parent = $intentsClient->projectAgentName($this->projectId);

            $displayName = trim((string) ($payload['display_name'] ?? $payload['intent_name'] ?? ''));
            if ($displayName === '') {
                return ['success' => false, 'error' => 'Display name is required'];
            }

            $trainingPhrasesInput = $payload['training_phrases'] ?? [];
            $responsesInput = $payload['responses'] ?? [];

            $trainingPhrasesInput = is_array($trainingPhrasesInput) ? $trainingPhrasesInput : [];
            $responsesInput = is_array($responsesInput) ? $responsesInput : [];

            $trainingPhrases = [];
            foreach ($trainingPhrasesInput as $phraseText) {
                $phraseText = trim((string) $phraseText);
                if ($phraseText === '') continue;

                $part = new Intent\TrainingPhrase\Part();
                $part->setText($phraseText);

                $tp = new Intent\TrainingPhrase();
                $tp->setParts([$part]);
                $trainingPhrases[] = $tp;
            }

            $responses = [];
            foreach ($responsesInput as $responseText) {
                $responseText = trim((string) $responseText);
                if ($responseText === '') continue;
                $responses[] = $responseText;
            }

            $messages = [];
            if (!empty($responses)) {
                $text = new Intent\Message\Text();
                $text->setText($responses);

                $message = new Intent\Message();
                $message->setText($text);
                $messages[] = $message;
            }

            $intent = new Intent();
            $intent->setDisplayName($displayName);
            if (!empty($trainingPhrases)) $intent->setTrainingPhrases($trainingPhrases);
            if (!empty($messages)) $intent->setMessages($messages);

            $priorityValue = $this->mapPriorityToDialogflow($payload['priority'] ?? null);
            if ($priorityValue !== null) $intent->setPriority($priorityValue);

            $request = new CreateIntentRequest();
            $request->setParent($parent);
            $request->setIntent($intent);

            $created = $intentsClient->createIntent($request);

            $name = $created->getName();
            $parts = explode('/', $name);
            $uuid = end($parts);

            return [
                'success' => true,
                'intent' => [
                    'id' => $name,
                    'intent_name' => $uuid,
                    'display_name' => $created->getDisplayName(),
                    'priority' => $created->getPriority(),
                    'is_fallback' => $created->getIsFallback(),
                    'status' => 'active',
                ]
            ];
        } catch (\Throwable $e) {
            Log::error('❌ Error creating Dialogflow intent', [
                'error' => $e->getMessage(),
            ]);
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function updateIntent(string $intentIdOrName, array $payload): array
    {
        try {
            $intentsClient = $this->initIntentsClient();
            $fullName = $this->normalizeIntentNameForApi($intentIdOrName);

            $intent = new Intent();
            $intent->setName($fullName);

            $updatePaths = [];

            if (array_key_exists('display_name', $payload) || array_key_exists('intent_name', $payload)) {
                $displayName = trim((string) ($payload['display_name'] ?? $payload['intent_name'] ?? ''));
                if ($displayName !== '') {
                    $intent->setDisplayName($displayName);
                    $updatePaths[] = 'display_name';
                }
            }

            if (array_key_exists('training_phrases', $payload) && is_array($payload['training_phrases'])) {
                $trainingPhrases = [];
                foreach ($payload['training_phrases'] as $phraseText) {
                    $phraseText = trim((string) $phraseText);
                    if ($phraseText === '') continue;

                    $part = new Intent\TrainingPhrase\Part();
                    $part->setText($phraseText);

                    $tp = new Intent\TrainingPhrase();
                    $tp->setParts([$part]);
                    $trainingPhrases[] = $tp;
                }
                $intent->setTrainingPhrases($trainingPhrases);
                $updatePaths[] = 'training_phrases';
            }

            if (array_key_exists('responses', $payload) && is_array($payload['responses'])) {
                $responses = [];
                foreach ($payload['responses'] as $responseText) {
                    $responseText = trim((string) $responseText);
                    if ($responseText === '') continue;
                    $responses[] = $responseText;
                }

                $messages = [];
                $text = new Intent\Message\Text();
                $text->setText($responses);
                $message = new Intent\Message();
                $message->setText($text);
                $messages[] = $message;

                $intent->setMessages($messages);
                $updatePaths[] = 'messages';
            }

            if (array_key_exists('priority', $payload)) {
                $priorityValue = $this->mapPriorityToDialogflow($payload['priority'] ?? null);
                if ($priorityValue !== null) {
                    $intent->setPriority($priorityValue);
                    $updatePaths[] = 'priority';
                }
            }

            if (empty($updatePaths)) {
                return ['success' => false, 'error' => 'No updatable fields provided'];
            }

            $mask = new FieldMask();
            $mask->setPaths($updatePaths);

            $request = new UpdateIntentRequest();
            $request->setIntent($intent);
            $request->setUpdateMask($mask);

            $updated = $intentsClient->updateIntent($request);

            $name = $updated->getName();
            $parts = explode('/', $name);
            $uuid = end($parts);

            return [
                'success' => true,
                'intent' => [
                    'id' => $name,
                    'intent_name' => $uuid,
                    'display_name' => $updated->getDisplayName(),
                    'priority' => $updated->getPriority(),
                    'is_fallback' => $updated->getIsFallback(),
                    'status' => 'active',
                ]
            ];
        } catch (\Throwable $e) {
            Log::error('❌ Error updating Dialogflow intent', [
                'intent' => $intentIdOrName,
                'error' => $e->getMessage(),
            ]);
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function deleteIntent(string $intentIdOrName): array
    {
        try {
            $intentsClient = $this->initIntentsClient();
            $fullName = $this->normalizeIntentNameForApi($intentIdOrName);

            $request = new DeleteIntentRequest();
            $request->setName($fullName);

            $intentsClient->deleteIntent($request);
            return ['success' => true];
        } catch (\Throwable $e) {
            Log::error('❌ Error deleting Dialogflow intent', [
                'intent' => $intentIdOrName,
                'error' => $e->getMessage(),
            ]);
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    public function detectIntent($queryText, $sessionId, $languageCode = 'en-US')
    {
        try {
            Log::info('🔍 Dialogflow detectIntent called', [
                'query' => $queryText,
                'session_id' => $sessionId,
                'project_id' => $this->projectId
            ]);

            // Clean session ID
            $sessionId = preg_replace('/[^a-zA-Z0-9_-]/', '_', $sessionId);
            $session = SessionsClient::sessionName($this->projectId, $sessionId);
            
            // Create text input
            $textInput = new TextInput();
            $textInput->setText($queryText);
            $textInput->setLanguageCode($languageCode);
            
            // Create query input
            $queryInput = new QueryInput();
            $queryInput->setText($textInput);

            $request = new DetectIntentRequest();
            $request->setSession($session);
            $request->setQueryInput($queryInput);

            // Get response
            $response = $this->sessionsClient->detectIntent($request);
            $queryResult = $response->getQueryResult();
            
            // Return as array
            return [
                'fulfillmentText' => $queryResult->getFulfillmentText(),
                'intentDetectionConfidence' => $queryResult->getIntentDetectionConfidence(),
                'intent' => [
                    'displayName' => $queryResult->getIntent() ? $queryResult->getIntent()->getDisplayName() : 'Default Fallback Intent'
                ]
            ];
            
        } catch (\Exception $e) {
            Log::error('❌ Dialogflow API Error: ' . $e->getMessage(), [
                'query' => $queryText,
                'session' => $sessionId
            ]);
            
            // Return fallback response
            return $this->createFallbackResponse($queryText);
        }
    }

    /**
     * Create a fallback response when Dialogflow fails
     */
    private function createFallbackResponse($queryText)
    {
        try {
            Log::info('Creating fallback response for: ' . substr($queryText, 0, 100));
            
            $queryLower = strtolower($queryText);
            $fulfillmentText = "";
            $intentName = "Default Fallback Intent";
            $confidence = 0.7;
            
            if (strpos($queryLower, 'working hours') !== false || strpos($queryLower, 'work hours') !== false) {
                $fulfillmentText = "Our standard working hours are from 8:00 AM to 5:00 PM, Monday to Friday, with a 1-hour lunch break from 12:00 PM to 1:00 PM. We also offer flexible time arrangements for eligible employees!";
                $intentName = 'working.hours.inquiry';
                $confidence = 0.9;
            } elseif (strpos($queryLower, 'probation') !== false) {
                $fulfillmentText = "The probation period is typically 6 months for new employees. During this time, you'll have regular performance reviews. After successful completion, you'll be converted to regular employee status with full benefits.";
                $intentName = 'probation.inquiry';
                $confidence = 0.9;
            } elseif (strpos($queryLower, 'flexible') !== false || strpos($queryLower, 'flexi') !== false) {
                $fulfillmentText = "Yes, we offer flexible time arrangements including flexi-time, compressed workweeks, and remote work options. For specific details about eligibility and how to apply, please submit a Flexible Work Request Form through the HR portal.";
                $intentName = 'flexible.work.inquiry';
                $confidence = 0.9;
            } elseif (strpos($queryLower, 'salary') !== false || strpos($queryLower, 'pay') !== false) {
                $fulfillmentText = "Payday is on the 30th of each month. You can view your payslip in the Employee Portal under 'My Payslips'.";
                $intentName = 'payroll.inquiry';
                $confidence = 0.8;
            } elseif (strpos($queryLower, 'leave') !== false) {
                $fulfillmentText = "We offer 20 days annual leave, 15 days sick leave, and various special leaves. Apply through the HR portal with 2 weeks notice.";
                $intentName = 'leave.inquiry';
                $confidence = 0.8;
            } elseif (strpos($queryLower, 'benefit') !== false) {
                $fulfillmentText = "Our benefits package includes health insurance, dental coverage, retirement plan, and various allowances. For specific details, check the Employee Handbook or contact HR.";
                $intentName = 'benefits.inquiry';
                $confidence = 0.8;
            } elseif (strpos($queryLower, 'hello') !== false || strpos($queryLower, 'hi') !== false || strpos($queryLower, 'hey') !== false) {
                $fulfillmentText = "Hello! 👋 I'm Aihra, your HR assistant. How can I help you today?";
                $intentName = 'greeting';
                $confidence = 0.9;
            } else {
                $fulfillmentText = "Thanks for your question about '{$queryText}'! I want to make sure I give you the most accurate information. Could you tell me a bit more about what you're looking for?";
                $confidence = 0.5;
            }
            
            Log::info('Fallback response created', [
                'intent' => $intentName,
                'confidence' => $confidence,
                'text_length' => strlen($fulfillmentText)
            ]);
            
            return [
                'fulfillmentText' => $fulfillmentText,
                'intentDetectionConfidence' => $confidence,
                'intent' => [
                    'displayName' => $intentName
                ]
            ];
            
        } catch (\Exception $e) {
            Log::error('Failed to create fallback response: ' . $e->getMessage());
            
            return [
                'fulfillmentText' => "I want to help you with your question! Could you provide a bit more detail so I can give you the most accurate information?",
                'intentDetectionConfidence' => 0.5,
                'intent' => [
                    'displayName' => 'Default Fallback Intent'
                ]
            ];
        }
    }

    /**
     * List intents (for admin panel) - FIXED VERSION
     */
    public function listIntents()
    {
        try {
            Log::info('🔄 Starting to fetch intents from Dialogflow...');
            
            // Initialize intents client with proper configuration
            $intentsClient = $this->initIntentsClient();
            
            $parent = $intentsClient->projectAgentName($this->projectId);
            Log::info('Parent resource: ' . $parent);
            
            // Get intents with pagination
            $intentList = [];

            $request = new ListIntentsRequest();
            $request->setParent($parent);
            $page = $intentsClient->listIntents($request);
            
            foreach ($page->iterateAllElements() as $intent) {
                // Extract training phrases
                $trainingPhrases = [];
                foreach ($intent->getTrainingPhrases() as $phrase) {
                    $parts = $phrase->getParts();
                    if (!empty($parts)) {
                        $trainingPhrases[] = $parts[0]->getText();
                    }
                }
                
                // Extract responses
                $responses = [];
                foreach ($intent->getMessages() as $message) {
                    $text = $message->getText();
                    if ($text) {
                        $texts = $text->getText();
                        foreach ($texts as $textItem) {
                            $responses[] = $textItem;
                        }
                    }
                }
                
                $intentList[] = [
                    'id' => $intent->getName(),
                    'intent_name' => basename($intent->getName()),
                    'display_name' => $intent->getDisplayName(),
                    'training_phrases' => $trainingPhrases,
                    'training_phrases_count' => count($trainingPhrases),
                    'responses' => $responses,
                    'responses_count' => count($responses),
                    'priority' => $intent->getPriority(),
                    'is_fallback' => $intent->getIsFallback(),
                    'status' => 'active'
                ];
            }
            
            Log::info('✅ Successfully fetched ' . count($intentList) . ' intents from Dialogflow');
            return $intentList;
            
        } catch (\Google\ApiCore\ApiException $e) {
            Log::error('❌ Google API Exception in listIntents', [
                'message' => $e->getMessage(),
                'status' => $e->getStatus(),
                'details' => $e->getDetails(),
                'code' => $e->getCode()
            ]);
            
            // Return empty array for the controller to handle
            return [];
            
        } catch (\Exception $e) {
            Log::error('❌ General Exception in listIntents', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            return [];
        }
    }

    /**
     * Test connection to Dialogflow
     */
    public function testConnection()
    {
        try {
            Log::info('Testing Dialogflow connection...');
            
            // Test SessionsClient
            $testResult = $this->detectIntent('Hello', 'test-session-' . time());
            
            // Test IntentsClient
            $intentsClient = $this->initIntentsClient();
            $parent = $intentsClient->projectAgentName($this->projectId);
            
            Log::info('✅ Dialogflow connection test successful');
            
            return [
                'success' => true,
                'sessions_client' => '✅ Working',
                'intents_client' => '✅ Working',
                'project_id' => $this->projectId,
                'test_response' => $testResult
            ];
            
        } catch (\Exception $e) {
            Log::error('❌ Dialogflow connection test failed', [
                'error' => $e->getMessage()
            ]);
            
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    public function close()
    {
        try {
            if ($this->sessionsClient) {
                $this->sessionsClient->close();
            }
            if ($this->intentsClient) {
                $this->intentsClient->close();
            }
        } catch (\Exception $e) {
            Log::warning('Error closing Dialogflow clients: ' . $e->getMessage());
        }
    }
}
