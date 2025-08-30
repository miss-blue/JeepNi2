<?php
/**
 * JeepNi Firebase Sync Worker
 * Handles synchronization between local JSON storage and Firebase
 * Runs queued operations when Firebase connectivity is restored
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/firebase-helper.php';

class FirebaseSyncWorker {
    private $firebaseHelper;
    private $queueFile;
    private $logFile;
    
    public function __construct() {
        $this->firebaseHelper = new FirebaseHelper();
        $this->queueFile = __DIR__ . '/../data/sync-queue.json';
        $this->logFile = __DIR__ . '/../logs/sync-worker.log';
        
        // Ensure directories exist
        if (!is_dir(dirname($this->queueFile))) {
            mkdir(dirname($this->queueFile), 0755, true);
        }
        if (!is_dir(dirname($this->logFile))) {
            mkdir(dirname($this->logFile), 0755, true);
        }
    }
    
    /**
     * Add operation to sync queue
     */
    public function queueOperation($operation, $path, $data, $priority = 'normal') {
        $queue = $this->loadQueue();
        
        $queueItem = [
            'id' => uniqid(),
            'operation' => $operation, // 'set', 'update', 'delete'
            'path' => $path,
            'data' => $data,
            'priority' => $priority, // 'high', 'normal', 'low'
            'attempts' => 0,
            'max_attempts' => 5,
            'created_at' => time(),
            'last_attempt' => null,
            'status' => 'pending' // 'pending', 'processing', 'completed', 'failed'
        ];
        
        // Add to queue with priority ordering
        if ($priority === 'high') {
            array_unshift($queue, $queueItem);
        } else {
            $queue[] = $queueItem;
        }
        
        $this->saveQueue($queue);
        $this->log("Queued {$operation} operation for {$path}");
        
        return $queueItem['id'];
    }
    
    /**
     * Process sync queue
     */
    public function processQueue() {
        $queue = $this->loadQueue();
        $processed = 0;
        $failed = 0;
        
        $this->log("Starting queue processing. Items in queue: " . count($queue));
        
        foreach ($queue as $index => $item) {
            if ($item['status'] === 'completed') {
                continue;
            }
            
            if ($item['attempts'] >= $item['max_attempts']) {
                $this->log("Max attempts reached for operation {$item['id']}. Marking as failed.");
                $queue[$index]['status'] = 'failed';
                $failed++;
                continue;
            }
            
            // Mark as processing
            $queue[$index]['status'] = 'processing';
            $queue[$index]['attempts']++;
            $queue[$index]['last_attempt'] = time();
            
            try {
                $success = $this->executeOperation($item);
                
                if ($success) {
                    $queue[$index]['status'] = 'completed';
                    $this->log("Successfully processed operation {$item['id']}");
                    $processed++;
                } else {
                    $queue[$index]['status'] = 'pending';
                    $this->log("Operation {$item['id']} failed, will retry");
                    $failed++;
                }
                
            } catch (Exception $e) {
                $queue[$index]['status'] = 'pending';
                $this->log("Exception processing operation {$item['id']}: " . $e->getMessage());
                $failed++;
            }
        }
        
        // Clean up completed items older than 24 hours
        $queue = array_filter($queue, function($item) {
            if ($item['status'] === 'completed' && (time() - $item['created_at']) > 86400) {
                return false;
            }
            return true;
        });
        
        $this->saveQueue(array_values($queue));
        $this->log("Queue processing complete. Processed: {$processed}, Failed: {$failed}");
        
        return ['processed' => $processed, 'failed' => $failed, 'remaining' => count($queue)];
    }
    
    /**
     * Execute a single sync operation
     */
    private function executeOperation($item) {
        try {
            switch ($item['operation']) {
                case 'set':
                    return $this->firebaseHelper->writeData($item['path'], $item['data']);
                    
                case 'update':
                    return $this->firebaseHelper->updateData($item['path'], $item['data']);
                    
                case 'delete':
                    return $this->firebaseHelper->deleteData($item['path']);
                    
                default:
                    $this->log("Unknown operation: {$item['operation']}");
                    return false;
            }
        } catch (Exception $e) {
            $this->log("Firebase operation failed: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Load sync queue from file
     */
    private function loadQueue() {
        if (!file_exists($this->queueFile)) {
            return [];
        }
        
        $content = file_get_contents($this->queueFile);
        return json_decode($content, true) ?: [];
    }
    
    /**
     * Save sync queue to file
     */
    private function saveQueue($queue) {
        return file_put_contents($this->queueFile, json_encode($queue, JSON_PRETTY_PRINT)) !== false;
    }
    
    /**
     * Log sync worker activities
     */
    private function log($message) {
        $timestamp = date('Y-m-d H:i:s');
        $logMessage = "[{$timestamp}] {$message}\n";
        file_put_contents($this->logFile, $logMessage, FILE_APPEND | LOCK_EX);
    }
    
    /**
     * Check Firebase connectivity
     */
    public function checkConnectivity() {
        try {
            $testPath = 'system/connectivity-test';
            $testData = ['timestamp' => time(), 'test' => true];
            
            $result = $this->firebaseHelper->writeData($testPath, $testData);
            
            if ($result) {
                // Clean up test data
                $this->firebaseHelper->deleteData($testPath);
                return true;
            }
            
            return false;
        } catch (Exception $e) {
            $this->log("Connectivity check failed: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * Get sync queue status
     */
    public function getQueueStatus() {
        $queue = $this->loadQueue();
        $status = [
            'total' => count($queue),
            'pending' => 0,
            'processing' => 0,
            'completed' => 0,
            'failed' => 0,
            'high_priority' => 0
        ];
        
        foreach ($queue as $item) {
            $status[$item['status']]++;
            if ($item['priority'] === 'high') {
                $status['high_priority']++;
            }
        }
        
        return $status;
    }
    
    /**
     * Run continuous sync worker (for background processing)
     */
    public function runContinuous($intervalSeconds = 30) {
        $this->log("Starting continuous sync worker (interval: {$intervalSeconds}s)");
        
        while (true) {
            if ($this->checkConnectivity()) {
                $result = $this->processQueue();
                
                if ($result['remaining'] > 0) {
                    $this->log("Processed {$result['processed']} items, {$result['remaining']} remaining");
                }
            } else {
                $this->log("Firebase connectivity unavailable, waiting...");
            }
            
            sleep($intervalSeconds);
        }
    }
}

// CLI interface
if (php_sapi_name() === 'cli' && class_exists('FirebaseSyncWorker')) {
    $worker = new FirebaseSyncWorker();
    
    $command = $argv[1] ?? 'process';
    
    switch ($command) {
        case 'process':
            echo "Processing sync queue...\n";
            $result = $worker->processQueue();
            echo "Processed: {$result['processed']}, Failed: {$result['failed']}, Remaining: {$result['remaining']}\n";
            break;
            
        case 'status':
            echo "Sync queue status:\n";
            $status = $worker->getQueueStatus();
            foreach ($status as $key => $value) {
                echo ucfirst(str_replace('_', ' ', $key)) . ": {$value}\n";
            }
            break;
            
        case 'continuous':
            $interval = intval($argv[2] ?? 30);
            echo "Starting continuous sync worker (interval: {$interval}s)\n";
            $worker->runContinuous($interval);
            break;
            
        case 'test':
            echo "Testing Firebase connectivity...\n";
            if ($worker->checkConnectivity()) {
                echo "✅ Firebase connectivity OK\n";
            } else {
                echo "❌ Firebase connectivity failed\n";
            }
            break;
            
        default:
            echo "Usage: php sync-worker.php [process|status|continuous|test]\n";
            echo "  process    - Process pending sync operations\n";
            echo "  status     - Show sync queue status\n";
            echo "  continuous - Run continuous sync worker\n";
            echo "  test       - Test Firebase connectivity\n";
            break;
    }
}

?>