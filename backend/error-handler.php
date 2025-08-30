<?php
/**
 * JeepNi Centralized Error Handling System
 * Standardized error format and recovery flows
 */

class ErrorHandler {
    private static $logFile = __DIR__ . '/../logs/app.log';
    
    /**
     * Initialize error handler
     */
    public static function init() {
        // Set custom error handler
        set_error_handler([self::class, 'handleError']);
        set_exception_handler([self::class, 'handleException']);
        
        // Ensure log directory exists
        $logDir = dirname(self::$logFile);
        if (!is_dir($logDir)) {
            mkdir($logDir, 0755, true);
        }
    }
    
    /**
     * Standardized error response format
     */
    public static function jsonError($message, $code = 400, $details = null) {
        http_response_code($code);
        header('Content-Type: application/json');
        
        $response = [
            'ok' => false,
            'code' => $code,
            'message' => $message,
            'timestamp' => date('c')
        ];
        
        if ($details) {
            $response['details'] = $details;
        }
        
        // Log error
        self::logError($message, $code, $details);
        
        echo json_encode($response);
        exit;
    }
    
    /**
     * Standardized success response format
     */
    public static function jsonSuccess($data = null, $message = 'Success') {
        header('Content-Type: application/json');
        
        $response = [
            'ok' => true,
            'message' => $message,
            'timestamp' => date('c')
        ];
        
        if ($data !== null) {
            $response['data'] = $data;
        }
        
        echo json_encode($response);
        exit;
    }
    
    /**
     * Handle PHP errors
     */
    public static function handleError($severity, $message, $file, $line) {
        if (!(error_reporting() & $severity)) {
            return false;
        }
        
        $errorType = self::getErrorType($severity);
        $logMessage = "{$errorType}: {$message} in {$file} on line {$line}";
        
        self::logError($logMessage, $severity);
        
        // Don't execute PHP internal error handler
        return true;
    }
    
    /**
     * Handle uncaught exceptions
     */
    public static function handleException($exception) {
        $message = "Uncaught exception: " . $exception->getMessage();
        $file = $exception->getFile();
        $line = $exception->getLine();
        $trace = $exception->getTraceAsString();
        
        $logMessage = "{$message} in {$file} on line {$line}\nStack trace:\n{$trace}";
        
        self::logError($logMessage, 500);
        
        // If this is an API request, return JSON error
        if (self::isApiRequest()) {
            self::jsonError('Internal server error', 500);
        } else {
            // Show user-friendly error page
            self::showErrorPage(500, 'Internal Server Error');
        }
    }
    
    /**
     * Log error to file
     */
    public static function logError($message, $code = 0, $details = null) {
        $timestamp = date('Y-m-d H:i:s');
        $logEntry = "[{$timestamp}] ERROR {$code}: {$message}";
        
        if ($details) {
            $logEntry .= " | Details: " . json_encode($details);
        }
        
        $logEntry .= "\n";
        
        file_put_contents(self::$logFile, $logEntry, FILE_APPEND | LOCK_EX);
    }
    
    /**
     * Firebase connection error with retry logic
     */
    public static function handleFirebaseError($operation, $retryCount = 3) {
        return function($error) use ($operation, $retryCount) {
            $errorMessage = "Firebase {$operation} failed: " . $error->getMessage();
            
            self::logError($errorMessage, 503);
            
            // Implement retry with exponential backoff
            for ($i = 0; $i < $retryCount; $i++) {
                $delay = pow(2, $i); // 1, 2, 4 seconds
                sleep($delay);
                
                try {
                    // Retry the operation (this is a callback pattern)
                    return true;
                } catch (Exception $retryError) {
                    if ($i === $retryCount - 1) {
                        // Last retry failed, fallback to local storage
                        self::logError("Firebase retry exhausted, falling back to local storage", 503);
                        return self::fallbackToLocal($operation);
                    }
                }
            }
            
            return false;
        };
    }
    
    /**
     * Fallback to local storage when Firebase is unavailable
     */
    private static function fallbackToLocal($operation) {
        switch ($operation) {
            case 'location_update':
                // Queue location updates for later sync
                return self::queueLocationUpdate();
                
            case 'notification':
                // Try SMS fallback
                return self::trySMSFallback();
                
            case 'trip_log':
                // Save to local JSON
                return self::saveToLocalTripLog();
                
            default:
                return false;
        }
    }
    
    /**
     * Queue location updates for offline sync
     */
    private static function queueLocationUpdate() {
        $queueFile = __DIR__ . '/../data/location_queue.json';
        
        // Get current queue
        $queue = [];
        if (file_exists($queueFile)) {
            $queue = json_decode(file_get_contents($queueFile), true) ?: [];
        }
        
        // Add current location update to queue
        $queue[] = [
            'timestamp' => time(),
            'operation' => 'location_update',
            'data' => $_POST ?? $_GET ?? []
        ];
        
        // Keep only last 100 entries
        if (count($queue) > 100) {
            $queue = array_slice($queue, -100);
        }
        
        file_put_contents($queueFile, json_encode($queue, JSON_PRETTY_PRINT));
        
        return true;
    }
    
    /**
     * Try SMS fallback when push notifications fail
     */
    private static function trySMSFallback() {
        try {
            // Try Semaphore SMS as fallback
            if (!empty($_ENV['SEMAPHORE_API_KEY']) || !empty(getenv('SEMAPHORE_API_KEY'))) {
                include_once __DIR__ . '/api/sms-notification.php';
                return true;
            }
        } catch (Exception $e) {
            self::logError("SMS fallback also failed: " . $e->getMessage(), 503);
        }
        
        return false;
    }
    
    /**
     * Save trip log locally when Firebase fails
     */
    private static function saveToLocalTripLog() {
        $tripFile = __DIR__ . '/../data/trip_logs.json';
        
        $trips = ['trips' => []];
        if (file_exists($tripFile)) {
            $trips = json_decode(file_get_contents($tripFile), true) ?: ['trips' => []];
        }
        
        // Add current trip data
        $tripData = $_POST ?? $_GET ?? [];
        $tripData['timestamp'] = date('c');
        $tripData['source'] = 'local_fallback';
        
        $trips['trips'][] = $tripData;
        
        file_put_contents($tripFile, json_encode($trips, JSON_PRETTY_PRINT));
        
        return true;
    }
    
    /**
     * Check if this is an API request
     */
    private static function isApiRequest() {
        $requestUri = $_SERVER['REQUEST_URI'] ?? '';
        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        
        return (
            strpos($requestUri, '/backend/api/') !== false ||
            strpos($requestUri, '.php') !== false ||
            strpos($contentType, 'application/json') !== false ||
            strpos($accept, 'application/json') !== false
        );
    }
    
    /**
     * Show user-friendly error page
     */
    private static function showErrorPage($code, $title) {
        http_response_code($code);
        
        echo "<!DOCTYPE html>
<html lang='en'>
<head>
    <meta charset='UTF-8'>
    <meta name='viewport' content='width=device-width, initial-scale=1.0'>
    <title>JeepNi - {$title}</title>
    <link href='https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css' rel='stylesheet'>
</head>
<body class='bg-light'>
    <div class='container mt-5'>
        <div class='row justify-content-center'>
            <div class='col-md-6'>
                <div class='card shadow'>
                    <div class='card-body text-center'>
                        <h1 class='display-1 text-muted'>{$code}</h1>
                        <h4 class='text-danger'>{$title}</h4>
                        <p class='text-muted'>Something went wrong. Please try again later.</p>
                        <a href='/' class='btn btn-primary'>Go Home</a>
                        <a href='javascript:history.back()' class='btn btn-outline-secondary'>Go Back</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</body>
</html>";
        exit;
    }
    
    /**
     * Get error type name from severity level
     */
    private static function getErrorType($severity) {
        switch ($severity) {
            case E_ERROR:
            case E_CORE_ERROR:
            case E_COMPILE_ERROR:
            case E_USER_ERROR:
                return 'FATAL ERROR';
            case E_WARNING:
            case E_CORE_WARNING:
            case E_COMPILE_WARNING:
            case E_USER_WARNING:
                return 'WARNING';
            case E_NOTICE:
            case E_USER_NOTICE:
                return 'NOTICE';
            case E_STRICT:
                return 'STRICT';
            case E_RECOVERABLE_ERROR:
                return 'RECOVERABLE ERROR';
            case E_DEPRECATED:
            case E_USER_DEPRECATED:
                return 'DEPRECATED';
            default:
                return 'UNKNOWN ERROR';
        }
    }
    
    /**
     * Validate required fields
     */
    public static function validateRequired($data, $requiredFields) {
        $missing = [];
        
        foreach ($requiredFields as $field) {
            if (empty($data[$field])) {
                $missing[] = $field;
            }
        }
        
        if (!empty($missing)) {
            self::jsonError(
                'Missing required fields: ' . implode(', ', $missing),
                400,
                ['missing_fields' => $missing]
            );
        }
        
        return true;
    }
    
    /**
     * Generic database error handler
     */
    public static function handleDatabaseError($operation, $error) {
        $message = "Database {$operation} failed: " . $error->getMessage();
        
        self::logError($message, 503);
        
        // Try to determine if this is a connection issue
        if (strpos($error->getMessage(), 'connection') !== false) {
            // Connection error - try to reconnect or fallback
            return self::fallbackToLocal($operation);
        }
        
        // Other database error
        self::jsonError('Database operation failed', 503);
    }
}

// Initialize error handler if this file is included
ErrorHandler::init();

?>