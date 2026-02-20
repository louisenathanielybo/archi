<?php

namespace App\Support;

class UrgencyClassifier
{
    /**
     * Client-side config to keep the dashboard JS and backend ticket priority aligned.
     *
     * NOTE: These terms are matched against a normalized, lowercased string where
     * punctuation is removed (similar to normalizeQuestionText() in the Blade JS).
     */
    public static function clientConfig(): array
    {
        return [
            // Safety-sensitive: self-harm / suicide
            'selfHarmKeywords' => [
                'suicid',
                'suicide',
                'kill myself',
                'end my life',
                'self harm',
                'self-harm',
                'hurt myself',
                'harm myself',
                'want to die',
            ],

            // Workplace harassment / discrimination
            'harassmentKeywords' => [
                'sexual harassment',
                'sexually harassed',
                'sexual harass',
                'harass',
                'harassed',
                'harrased',
                'harassment',
                'harrasment',
                'harasment',
                'harrassment',
                'molest',
                'molested',
                'grop',
            ],
            'discriminationKeywords' => [
                'discriminat',
                'discrimination',
                'discriminated',
                'discriminate',
                'discrimnation',
                'unfair treatment at work',
                'unfair treatment',
            ],

            // Retaliation / threats / violence
            'retaliationKeywords' => [
                'retaliation',
                'retaliate',
                'reprisal',
            ],
            'threatKeywords' => [
                'threat',
                'threaten',
                'threatened',
                'i feel threatened',
                'someone is threatening',
                'hurt me',
                'kill me',
            ],
            'violenceKeywords' => [
                'assault',
                'rape',
                'raped',
                'abuse at work',
                'abuse',
                'abusive',
                'violence',
            ],

            // Workplace safety
            'safetyKeywords' => [
                'safety issue',
                'safety issue at work',
                'unsafe',
                'unsafe working conditions',
                'working conditions unsafe',
            ],

            // General emergency terms (not necessarily workplace-safety specific).
            // Kept separate so we can exclude phrases like "emergency leave".
            'emergencyKeywords' => [
                'emergency',
                'emergenncy',
                'emergncy',
                'emergancy',
                'urgent help',
                'need immediate attention',
                'critical',
                'crisis',
                'life-threatening',
            ],

            // Employment action / termination
            'terminationKeywords' => [
                'terminated',
                'i was terminated',
                'wrongful termination',
                'i was fired',
                'fired unfairly',
                'unfairly fired',
                'illegal dismissal',
                'unjust dismissal',
                'forced to resign',
            ],

            // Legal / DOLE
            'legalKeywords' => [
                'legal issue',
                'this is a legal issue',
                'labor case',
                'labour case',
                'dole complaint',
                'nlrc',
                'department of labor',
                'department of labour',
            ],

            // Complaint gating: we DO NOT treat all complaints as urgent.
            // Only escalate if the complaint is paired with workplace/legal/rights/safety/harassment themes.
            'complaintKeywords' => [
                'complain',
                'complaint',
                'grievance',
                'file a complaint',
                'file complaint',
                'file a grievance',
                'file grievance',
                'raise a complaint',
                'submit a complaint',
                // Reporting a coworker/colleague usually indicates a grievance/complaint.
                // Keep these specific to avoid colliding with unrelated "report" policies.
                'report my colleague',
                'report a colleague',
                'report colleague',
                'report my coworker',
                'report a coworker',
                'report coworker',
            ],
        ];
    }

    public static function normalize(string $text): string
    {
        $s = mb_strtolower(trim($text));
        $s = str_replace(["\u{2019}", "'"], "'", $s);
        $s = preg_replace('/[^a-z0-9]+/u', ' ', $s);
        $s = trim(preg_replace('/\s+/u', ' ', $s));
        return $s;
    }

    /**
     * Returns ['isUrgent' => bool, 'kind' => string]
     */
    public static function classify(string $text): array
    {
        $norm = self::normalize($text);
        if ($norm === '') return ['isUrgent' => false, 'kind' => ''];

        // "Emergency leave" is a policy/benefit question, not an escalation-trigger.
        // Let Dialogflow handle it via the emergency-leave intent.
        if (str_contains($norm, 'emergency leave')) {
            return ['isUrgent' => false, 'kind' => ''];
        }

        $cfg = self::clientConfig();

        $containsAny = static function (string $haystack, array $needles): bool {
            foreach ($needles as $n) {
                $n = self::normalize((string) $n);
                if ($n !== '' && str_contains($haystack, $n)) return true;
            }
            return false;
        };

        if ($containsAny($norm, $cfg['selfHarmKeywords'])) return ['isUrgent' => true, 'kind' => 'self-harm'];

        $harassment = $containsAny($norm, $cfg['harassmentKeywords']);
        $discrimination = $containsAny($norm, $cfg['discriminationKeywords']);
        $retaliation = $containsAny($norm, $cfg['retaliationKeywords']);
        $threat = $containsAny($norm, $cfg['threatKeywords']);
        $violence = $containsAny($norm, $cfg['violenceKeywords']);
        $safety = $containsAny($norm, $cfg['safetyKeywords']);
        $termination = $containsAny($norm, $cfg['terminationKeywords']);
        $legal = $containsAny($norm, $cfg['legalKeywords']);

        $emergency = $containsAny($norm, $cfg['emergencyKeywords'] ?? []);

        // If the user is clearly asking about leave, do not treat "emergency" as urgent.
        if ($emergency && str_contains($norm, 'leave')) {
            $emergency = false;
        }

        // Complaint gating to prevent false positives (e.g., "complain about canteen food").
        $mentionsComplaint = $containsAny($norm, $cfg['complaintKeywords']);
        if ($mentionsComplaint) {
            if ($legal || $harassment || $discrimination || $retaliation || $threat || $violence || $safety || $termination) {
                return ['isUrgent' => true, 'kind' => 'complaint'];
            }
            return ['isUrgent' => false, 'kind' => ''];
        }

        if ($legal) return ['isUrgent' => true, 'kind' => 'legal'];
        if ($termination) return ['isUrgent' => true, 'kind' => 'termination'];
        if ($harassment) return ['isUrgent' => true, 'kind' => 'harassment'];
        if ($discrimination) return ['isUrgent' => true, 'kind' => 'discrimination'];
        if ($retaliation) return ['isUrgent' => true, 'kind' => 'retaliation'];
        if ($threat) return ['isUrgent' => true, 'kind' => 'threat'];
        if ($violence) return ['isUrgent' => true, 'kind' => 'violence'];
        if ($safety) return ['isUrgent' => true, 'kind' => 'safety'];
        if ($emergency) return ['isUrgent' => true, 'kind' => 'safety'];

        return ['isUrgent' => false, 'kind' => ''];
    }

    public static function isUrgent(string $text): bool
    {
        return (bool) (self::classify($text)['isUrgent'] ?? false);
    }
}
