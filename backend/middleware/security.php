<?php
/**
 * JeepNi Security Middleware
 * Input validation, rate limiting, and security utilities
 */

class SecurityMiddleware {
    private static $rateLimitData = [];
    private static $maxRequests = 100; // per minute
    private static $timeWindow = 60; // seconds
    
    /**
     * Validate and sanitize input data
     */
    public static function validateInput($data, $rules) {
        $errors = [];
        $sanitized = [];
        
        foreach ($rules as $field => $rule) {
            $value = $data[$field] ?? null;
            
            // Required field check
            if (isset($rule['required']) && $rule['required'] && empty($value)) {
                $errors[$field] = "Field '{$field}' is required";
                continue;
            }
            
            // Skip validation if field is not required and empty
            if (empty($value) && (!isset($rule['required']) || !$rule['required'])) {
                $sanitized[$field] = null;
                continue;
            }
            
            // Type validation and sanitization
            switch ($rule['type']) {
                case 'email':
                    if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                        $errors[$field] = "Invalid email format";
                    } else {
                        $sanitized[$field] = filter_var($value, FILTER_SANITIZE_EMAIL);
                    }
                    break;
                    
                case 'phone':
                    $cleaned = preg_replace('/[^0-9+]/', '', $value);
                    if (strlen($cleaned) < 10 || strlen($cleaned) > 15) {
                        $errors[$field] = "Invalid phone number format";
                    } else {
                        $sanitized[$field] = $cleaned;
                    }
                    break;
                    
                case 'string':
                    $cleaned = htmlspecialchars(strip_tags($value), ENT_QUOTES, 'UTF-8');
                    if (isset($rule['min_length']) && strlen($cleaned) < $rule['min_length']) {
                        $errors[$field] = "Minimum length is {$rule['min_length']} characters";
                    } elseif (isset($rule['max_length']) && strlen($cleaned) > $rule['max_length']) {
                        $errors[$field] = "Maximum length is {$rule['max_length']} characters";
                    } else {
                        $sanitized[$field] = $cleaned;
                    }
                    break;
                    
                case 'int':
                    if (!is_numeric($value)) {
                        $errors[$field] = "Must be a number";
                    } else {
                        $intVal = (int) $value;
                        if (isset($rule['min']) && $intVal < $rule['min']) {
                            $errors[$field] = "Minimum value is {$rule['min']}";
                        } elseif (isset($rule['max']) && $intVal > $rule['max']) {
                            $errors[$field] = "Maximum value is {$rule['max']}";
                        } else {
                            $sanitized[$field] = $intVal;
                        }
                    }
                    break;
                    
                case 'float':
                    if (!is_numeric($value)) {
                        $errors[$field] = "Must be a number";
                    } else {
                        $sanitized[$field] = (float) $value;
                    }
                    break;
                    
                case 'date':
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                        $errors[$field] = "Date must be in YYYY-MM-DD format";
                    } else {
                        $sanitized[$field] = $value;
                    }
                    break;
                    
                case 'time':
                    if (!preg_match('/^([01]?[0-9]|2[0-3]):[0-5][0-9]$/', $value)) {
                        $errors[$field] = "Time must be in HH:MM format";
                    } else {
                        $sanitized[$field] = $value;
                    }
                    break;
                    
                case 'enum':
                    if (!isset($rule['values']) || !in_array($value, $rule['values'])) {
                        $errors[$field] = "Invalid value. Allowed: " . implode(', ', $rule['values']);
                    } else {
                        $sanitized[$field] = $value;
                    }
                    break;
                    
                default:
                    $sanitized[$field] = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            }
        }
        
        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'data' => $sanitized
        ];
    }
    
    /**
     * Hash password securely
     */
    public static function hashPassword($password) {
        return password_hash($password, PASSWORD_DEFAULT);
    }
    
    /**
     * Verify password hash
     */
    public static function verifyPassword($password, $hash) {
        return password_verify($password, $hash);
    }
    
    /**
     * Basic rate limiting
     */
    public static function checkRateLimit($clientId = null) {
        if (!$clientId) {
            $clientId = self::getClientIdentifier();
        }
        
        $now = time();
        
        // Clean old entries
        self::$rateLimitData = array_filter(self::$rateLimitData, function($entry) use ($now) {
            return ($now - $entry['timestamp']) < self::$timeWindow;
        });
        
        // Count requests for this client
        $clientRequests = array_filter(self::$rateLimitData, function($entry) use ($clientId) {
            return $entry['client_id'] === $clientId;
        });
        
        if (count($clientRequests) >= self::$maxRequests) {
            return [
                'allowed' => false,
                'message' => 'Rate limit exceeded. Try again later.',
                'retry_after' => self::$timeWindow
            ];
        }
        
        // Record this request
        self::$rateLimitData[] = [
            'client_id' => $clientId,
            'timestamp' => $now
        ];
        
        return [
            'allowed' => true,
            'remaining' => self::$maxRequests - count($clientRequests) - 1
        ];
    }
    
    /**
     * Get client identifier for rate limiting
     */
    private static function getClientIdentifier() {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        return md5($ip . $userAgent);
    }
    
    /**
     * Validate user role and permissions
     */
    public static function validateRole($userRole, $allowedRoles) {
        if (!is_array($allowedRoles)) {
            $allowedRoles = [$allowedRoles];
        }
        
        return in_array($userRole, $allowedRoles);
    }
    
    /**
     * Generate secure random token
     */
    public static function generateToken($length = 32) {
        return bin2hex(random_bytes($length));
    }
    
    /**
     * Validate CSRF token
     */
    public static function validateCSRFToken($token, $expectedToken) {
        return hash_equals($expectedToken, $token);
    }
    
    /**
     * Check if request contains potentially malicious content
     */
    public static function scanForMaliciousContent($data) {
        $maliciousPatterns = [
            // SQL injection patterns
            '/(\bunion\b.*\bselect\b|\bselect\b.*\bunion\b)/i',
            '/\b(select|insert|update|delete|drop|create|alter)\b.*\b(from|into|table|database)\b/i',
            
            // XSS patterns
            '/<script[^>]*>.*?<\/script>/is',
            '/<iframe[^>]*>.*?<\/iframe>/is',
            '/javascript:|vbscript:|onload=|onerror=/i',
            
            // Path traversal
            '/\.\.[\/\\]/',
            
            // Command injection
            '/[;&|`]/',
        ];
        
        $suspicious = [];
        
        if (is_array($data)) {
            array_walk_recursive($data, function($value, $key) use ($maliciousPatterns, &$suspicious) {
                if (is_string($value)) {
                    foreach ($maliciousPatterns as $pattern) {
                        if (preg_match($pattern, $value)) {
                            $suspicious[] = "Suspicious content in field '{$key}': " . substr($value, 0, 100);
                            break;
                        }
                    }
                }
            });
        } elseif (is_string($data)) {
            foreach ($maliciousPatterns as $pattern) {
                if (preg_match($pattern, $data)) {
                    $suspicious[] = "Suspicious content detected: " . substr($data, 0, 100);
                    break;
                }
            }
        }
        
        return [
            'clean' => empty($suspicious),
            'issues' => $suspicious
        ];
    }
    
    /**
     * Standardized error response format
     */
    public static function errorResponse($message, $code = 400, $details = null) {
        http_response_code($code);
        
        $response = [
            'ok' => false,
            'code' => $code,
            'message' => $message
        ];
        
        if ($details) {
            $response['details'] = $details;
        }
        
        header('Content-Type: application/json');
        echo json_encode($response);
        exit;
    }
    
    /**
     * Standardized success response format
     */
    public static function successResponse($data = null, $message = 'Success') {
        $response = [
            'ok' => true,
            'message' => $message
        ];
        
        if ($data) {
            $response['data'] = $data;
        }
        
        header('Content-Type: application/json');
        echo json_encode($response);
        exit;
    }
}

// Rate limiting setup for file-based storage (simple implementation)
class FileRateLimit {
    private static $storageDir = __DIR__ . '/../../data/rate_limit/';
    
    public static function check($clientId, $maxRequests = 100, $timeWindow = 60) {
        if (!is_dir(self::$storageDir)) {
            mkdir(self::$storageDir, 0755, true);
        }
        
        $filename = self::$storageDir . md5($clientId) . '.json';
        $now = time();
        
        // Load existing data
        $data = [];
        if (file_exists($filename)) {
            $content = file_get_contents($filename);
            $data = json_decode($content, true) ?: [];
        }
        
        // Clean old entries
        $data = array_filter($data, function($timestamp) use ($now, $timeWindow) {
            return ($now - $timestamp) < $timeWindow;
        });
        
        // Check limit
        if (count($data) >= $maxRequests) {
            return false;
        }
        
        // Add current request
        $data[] = $now;
        
        // Save back to file
        file_put_contents($filename, json_encode($data));
        
        return true;
    }
    
    public static function cleanup() {
        if (!is_dir(self::$storageDir)) {
            return;
        }
        
        $files = glob(self::$storageDir . '*.json');
        $now = time();
        
        foreach ($files as $file) {
            if (($now - filemtime($file)) > 3600) { // 1 hour old
                unlink($file);
            }
        }
    }
}

?>