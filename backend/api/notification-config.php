<?php
/**
 * Author: Rica Cute
 * Purpose: API endpoint
 */
/**
 * JeepNi Notification Configuration API
 * Handles notification provider switching (FCM/Infobip/SMS)
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

class NotificationConfig {
    private $defaultProvider;
    private $providers;
    
    public function __construct() {
        // Get default provider from environment or fallback
        $this->defaultProvider = getenv('NOTIFY_PROVIDER') ?: 'FCM';
        
        $this->providers = [
            'FCM' => [
                'name' => 'Firebase Cloud Messaging',
                'enabled' => !empty(getenv('VITE_FIREBASE_API_KEY')),
                'endpoint' => '/backend/api/fcm-notification.php'
            ],
            'INFOBIP' => [
                'name' => 'Infobip SMS',
                'enabled' => !empty(getenv('INFOBIP_API_KEY')),
                'endpoint' => '/backend/api/infobip-notification.php'
            ],
            'SEMAPHORE' => [
                'name' => 'Semaphore SMS',
                'enabled' => !empty(getenv('SEMAPHORE_API_KEY')),
                'endpoint' => '/backend/api/sms-notification.php'
            ]
        ];
    }
    
    public function getConfiguration() {
        return [
            'default_provider' => $this->defaultProvider,
            'providers' => $this->providers,
            'runtime_override' => true, // Allow per-request provider selection
            'fallback_enabled' => true
        ];
    }
    
    public function sendNotification($title, $message, $provider = null, $targetUser = null, $data = []) {
        $selectedProvider = $provider ?? $this->defaultProvider;
        
        if (!isset($this->providers[$selectedProvider]) || !$this->providers[$selectedProvider]['enabled']) {
            // Fallback to available provider
            $selectedProvider = $this->getAvailableProvider();
            if (!$selectedProvider) {
                throw new Exception('No notification providers available');
            }
        }
        
        $notification = [
            'title' => $title,
            'message' => $message,
            'provider' => $selectedProvider,
            'target_user' => $targetUser,
            'data' => $data,
            'timestamp' => time()
        ];
        
        return $this->executeNotification($notification);
    }
    
    private function getAvailableProvider() {
        foreach ($this->providers as $key => $provider) {
            if ($provider['enabled']) {
                return $key;
            }
        }
        return null;
    }
    
    private function executeNotification($notification) {
        switch ($notification['provider']) {
            case 'FCM':
                return $this->sendFCM($notification);
            case 'INFOBIP':
                return $this->sendInfobip($notification);
            case 'SEMAPHORE':
                return $this->sendSemaphore($notification);
            default:
                throw new Exception('Unknown notification provider');
        }
    }
    
    private function sendFCM($notification) {
        // FCM implementation
        require_once __DIR__ . '/fcm-notification.php';
        return sendFCMNotification(
            $notification['title'],
            $notification['message'],
            $notification['target_user'],
            $notification['data']
        );
    }
    
    private function sendInfobip($notification) {
        // Infobip SMS implementation
        $apiKey = getenv('INFOBIP_API_KEY') ?: '';
        $baseUrl = getenv('INFOBIP_BASE_URL') ?: 'https://api.infobip.com';
        
        if (empty($apiKey)) {
            throw new Exception('Infobip API key not configured');
        }
        
        $payload = [
            'messages' => [
                [
                    'destinations' => [
                        ['to' => $notification['target_user']]
                    ],
                    'from' => 'JeepNi',
                    'text' => $notification['title'] . ': ' . $notification['message']
                ]
            ]
        ];
        
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $baseUrl . '/sms/2/text/advanced',
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Authorization: App ' . $apiKey,
                'Content-Type: application/json',
                'Accept: application/json'
            ],
            CURLOPT_RETURNTRANSFER => true
        ]);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode !== 200) {
            throw new Exception('Infobip SMS failed: ' . $response);
        }
        
        return json_decode($response, true);
    }
    
    private function sendSemaphore($notification) {
        // Semaphore SMS implementation  
        require_once __DIR__ . '/sms-notification.php';
        return sendSemaphoreSMS(
            $notification['target_user'],
            $notification['title'] . ': ' . $notification['message']
        );
    }
}

try {
    $config = new NotificationConfig();
    
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        // Return configuration
        echo json_encode([
            'success' => true,
            'config' => $config->getConfiguration()
        ]);
    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Send notification
        $input = json_decode(file_get_contents('php://input'), true);
        
        $title = $input['title'] ?? '';
        $message = $input['message'] ?? '';
        $provider = $input['provider'] ?? null; // Optional override
        $targetUser = $input['target_user'] ?? null;
        $data = $input['data'] ?? [];
        
        if (empty($title) || empty($message)) {
            throw new Exception('Title and message are required');
        }
        
        $result = $config->sendNotification($title, $message, $provider, $targetUser, $data);
        
        echo json_encode([
            'success' => true,
            'result' => $result,
            'provider_used' => $provider ?? $config->getConfiguration()['default_provider']
        ]);
    }
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

?>