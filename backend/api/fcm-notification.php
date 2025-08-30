<?php
/**
 * Author: Rica Cute
 * Purpose: API endpoint
 */
/**
 * Author: Rica Cute
 * Purpose: Firebase Cloud Messaging API for push notifications to drivers and passengers
 */
/**
 * JeepNi FCM Notification API
 * Firebase Cloud Messaging implementation
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/../firebase-helper.php';

function sendFCMNotification($title, $message, $targetUserId = null, $data = []) {
    try {
        // Initialize Firebase Admin SDK
        $firebaseHelper = new FirebaseHelper();
        
        // Get user's FCM token(s)
        $tokens = [];
        if ($targetUserId) {
            $userTokens = getUserFCMTokens($targetUserId);
            $tokens = array_merge($tokens, $userTokens);
        } else {
            // Broadcast to all users (admin only)
            $tokens = getAllUserFCMTokens();
        }
        
        if (empty($tokens)) {
            throw new Exception('No FCM tokens found for target users');
        }
        
        // Prepare FCM message
        $fcmData = array_merge($data, [
            'timestamp' => time(),
            'source' => 'jeepni-system'
        ]);
        
        $message = [
            'notification' => [
                'title' => $title,
                'body' => $message,
                'icon' => '/assets/images/jeepni-icon.png'
            ],
            'data' => array_map('strval', $fcmData), // FCM requires string values
            'android' => [
                'priority' => 'high',
                'notification' => [
                    'channel_id' => 'jeepni_notifications',
                    'sound' => 'default',
                    'click_action' => 'FLUTTER_NOTIFICATION_CLICK'
                ]
            ],
            'apns' => [
                'payload' => [
                    'aps' => [
                        'alert' => [
                            'title' => $title,
                            'body' => $message
                        ],
                        'sound' => 'default',
                        'badge' => 1
                    ]
                ]
            ],
            'webpush' => [
                'headers' => [
                    'Urgency' => 'high'
                ],
                'notification' => [
                    'title' => $title,
                    'body' => $message,
                    'icon' => '/assets/images/jeepni-icon.png',
                    'badge' => '/assets/images/jeepni-badge.png',
                    'requireInteraction' => false
                ]
            ]
        ];
        
        // Send to Firebase
        $results = [];
        foreach ($tokens as $token) {
            $messageWithToken = array_merge($message, ['token' => $token]);
            // Send FCM with method fallback
            if (method_exists($firebaseHelper, 'sendFCMMessage')) {
                $result = $firebaseHelper->sendFCMMessage($messageWithToken);
            } else {
                $result = ['success' => false, 'message' => 'FCM service not available'];
            $results[] = $result;
        }
        
        // Log successful sends
        $successCount = count(array_filter($results, function($r) { return $r['success']; }));
        $totalCount = count($tokens);
        error_log("FCM: Sent {$successCount}/{$totalCount} notifications successfully");
        
        return [
            'success' => true,
            'sent_count' => $successCount,
            'total_tokens' => count($tokens),
            'results' => $results
        ];
        
    } catch (Exception $e) {
        error_log("FCM Error: " . $e->getMessage());
        return [
            'success' => false,
            'error' => $e->getMessage()
        ];
    }
}

function getUserFCMTokens($userId) {
    $tokens = [];
    
    try {
        // Load from local storage
        $usersFile = __DIR__ . '/../../data/users.json';
        if (file_exists($usersFile)) {
            $users = json_decode(file_get_contents($usersFile), true);
            foreach ($users as $user) {
                if ($user['userId'] === $userId && !empty($user['fcmToken'])) {
                    $tokens[] = $user['fcmToken'];
                }
            }
        }
        
        // TODO: Also check Firebase for tokens
        
    } catch (Exception $e) {
        error_log("Error getting user FCM tokens: " . $e->getMessage());
    }
    
    return array_unique($tokens);
}

function getAllUserFCMTokens() {
    $tokens = [];
    
    try {
        // Load from local storage
        $usersFile = __DIR__ . '/../../data/users.json';
        if (file_exists($usersFile)) {
            $users = json_decode(file_get_contents($usersFile), true);
            foreach ($users as $user) {
                if (!empty($user['fcmToken'])) {
                    $tokens[] = $user['fcmToken'];
                }
            }
        }
        
    } catch (Exception $e) {
        error_log("Error getting all FCM tokens: " . $e->getMessage());
    }
    
    return array_unique($tokens);
}

function updateUserFCMToken($userId, $token) {
    try {
        // Update local storage
        $usersFile = __DIR__ . '/../../data/users.json';
        if (file_exists($usersFile)) {
            $users = json_decode(file_get_contents($usersFile), true);
            
            for ($i = 0; $i < count($users); $i++) {
                if ($users[$i]['userId'] === $userId) {
                    $users[$i]['fcmToken'] = $token;
                    $users[$i]['fcmUpdated'] = date('Y-m-d H:i:s');
                    break;
                }
            }
            
            file_put_contents($usersFile, json_encode($users, JSON_PRETTY_PRINT));
        }
        
        // TODO: Also update Firebase
        
        return ['success' => true];
        
    } catch (Exception $e) {
        error_log("Error updating FCM token: " . $e->getMessage());
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

// Handle direct API calls
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        $action = $input['action'] ?? 'send';
        
        switch ($action) {
            case 'send':
                $title = $input['title'] ?? '';
                $message = $input['message'] ?? '';
                $targetUserId = $input['target_user_id'] ?? null;
                $data = $input['data'] ?? [];
                
                if (empty($title) || empty($message)) {
                    throw new Exception('Title and message are required');
                }
                
                $result = sendFCMNotification($title, $message, $targetUserId, $data);
                echo json_encode($result);
                break;
                
            case 'update_token':
                $userId = $input['user_id'] ?? '';
                $token = $input['fcm_token'] ?? '';
                
                if (empty($userId) || empty($token)) {
                    throw new Exception('User ID and FCM token are required');
                }
                
                $result = updateUserFCMToken($userId, $token);
                echo json_encode($result);
                break;
                
            default:
                throw new Exception('Unknown action');
        }
        
    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => $e->getMessage()
        ]);
    }
}

?>