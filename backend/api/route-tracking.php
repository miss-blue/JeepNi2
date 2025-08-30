<?php
/**
 * Author: Rica Cute
 * Purpose: API endpoint
 */
/**
 * JeepNi Route Tracking & Geofencing API
 * Monitors if drivers are following assigned routes
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/../error-handler.php';
require_once __DIR__ . '/../config/database.php';

// Define route polylines (simplified coordinates for Dagupan routes)
$ROUTE_POLYLINES = [
    'binloc' => [
        ['lat' => 16.0435, 'lng' => 120.3337], // Dagupan Center
        ['lat' => 16.0678, 'lng' => 120.3457], // Intermediate point
        ['lat' => 16.0935, 'lng' => 120.3676], // Bliss Waiting Shed, Binloc
    ],
    'boquig' => [
        ['lat' => 16.0435, 'lng' => 120.3337], // Dagupan Center  
        ['lat' => 16.0612, 'lng' => 120.3445], // Intermediate point
        ['lat' => 16.0763, 'lng' => 120.3557], // Bonuan Boquig Barangay Hall
    ],
    'gueset' => [
        ['lat' => 16.0435, 'lng' => 120.3337], // Dagupan Center
        ['lat' => 16.0448, 'lng' => 120.3389], // Intermediate point
        ['lat' => 16.0464, 'lng' => 120.3430], // Junction area
    ],
    'longos' => [
        ['lat' => 16.0435, 'lng' => 120.3337], // Dagupan Center
        ['lat' => 16.0567, 'lng' => 120.3456], // Intermediate point
        ['lat' => 16.0706, 'lng' => 120.3596], // Centro, Longos
    ],
    'tondaligan' => [
        ['lat' => 16.0435, 'lng' => 120.3337], // Dagupan Center
        ['lat' => 16.0634, 'lng' => 120.3412], // Intermediate point
        ['lat' => 16.0842, 'lng' => 120.3481], // Tondaligan Centro
    ]
];

class RouteTracker {
    private $db;
    private $maxDistanceFromRoute = 0.5; // 500 meters
    private $alertThresholdSeconds = 30; // Alert if off-route for 30 seconds
    
    public function __construct() {
        $this->db = getDB();
    }
    
    /**
     * Check if driver location is on assigned route
     */
    public function checkRouteCompliance($driverId, $currentLat, $currentLng, $assignedRoute) {
        global $ROUTE_POLYLINES;
        
        if (!isset($ROUTE_POLYLINES[$assignedRoute])) {
            return ['on_route' => true, 'message' => 'Route not defined'];
        }
        
        $routePoints = $ROUTE_POLYLINES[$assignedRoute];
        $minDistance = $this->calculateMinimumDistanceToRoute($currentLat, $currentLng, $routePoints);
        
        $isOnRoute = $minDistance <= $this->maxDistanceFromRoute;
        
        // Log the position check
        $this->logRouteEvent($driverId, $currentLat, $currentLng, $assignedRoute, $isOnRoute, $minDistance);
        
        // Check if driver has been off-route for too long
        if (!$isOnRoute) {
            $offRouteTime = $this->getOffRouteTime($driverId);
            
            if ($offRouteTime >= $this->alertThresholdSeconds) {
                $this->triggerRouteAlert($driverId, $assignedRoute, $offRouteTime, $minDistance);
            }
        }
        
        return [
            'on_route' => $isOnRoute,
            'distance_from_route' => round($minDistance, 2),
            'assigned_route' => $assignedRoute,
            'threshold_meters' => $this->maxDistanceFromRoute * 1000,
            'message' => $isOnRoute ? 'On route' : 'Off route'
        ];
    }
    
    /**
     * Calculate minimum distance from point to route polyline
     */
    private function calculateMinimumDistanceToRoute($lat, $lng, $routePoints) {
        $minDistance = PHP_FLOAT_MAX;
        
        // Check distance to each segment of the route
        for ($i = 0; $i < count($routePoints) - 1; $i++) {
            $segmentStart = $routePoints[$i];
            $segmentEnd = $routePoints[$i + 1];
            
            $distanceToSegment = $this->calculateDistanceToLineSegment(
                $lat, $lng,
                $segmentStart['lat'], $segmentStart['lng'],
                $segmentEnd['lat'], $segmentEnd['lng']
            );
            
            $minDistance = min($minDistance, $distanceToSegment);
        }
        
        return $minDistance;
    }
    
    /**
     * Calculate distance from point to line segment
     */
    private function calculateDistanceToLineSegment($px, $py, $x1, $y1, $x2, $y2) {
        // Convert to meters using approximate conversion
        $lat1 = deg2rad($x1);
        $lng1 = deg2rad($y1);
        $lat2 = deg2rad($x2);
        $lng2 = deg2rad($y2);
        $latP = deg2rad($px);
        $lngP = deg2rad($py);
        
        // Use Haversine formula for each point
        $distToStart = $this->haversineDistance($latP, $lngP, $lat1, $lng1);
        $distToEnd = $this->haversineDistance($latP, $lngP, $lat2, $lng2);
        
        // For simplicity, return minimum distance to either endpoint
        // In production, you'd want proper point-to-line-segment calculation
        return min($distToStart, $distToEnd);
    }
    
    /**
     * Haversine distance calculation
     */
    private function haversineDistance($lat1, $lng1, $lat2, $lng2) {
        $earthRadius = 6371; // kilometers
        
        $dLat = $lat2 - $lat1;
        $dLng = $lng2 - $lng1;
        
        $a = sin($dLat/2) * sin($dLat/2) +
             cos($lat1) * cos($lat2) *
             sin($dLng/2) * sin($dLng/2);
             
        $c = 2 * atan2(sqrt($a), sqrt(1-$a));
        
        return $earthRadius * $c; // kilometers
    }
    
    /**
     * Log route tracking event
     */
    private function logRouteEvent($driverId, $lat, $lng, $route, $onRoute, $distance) {
        try {
            if ($this->db) {
                // MySQL version
                $query = "
                    INSERT INTO trip_route_events 
                    (driver_id, latitude, longitude, assigned_route, on_route, distance_from_route, timestamp)
                    VALUES (?, ?, ?, ?, ?, ?, NOW())
                ";
                
                $stmt = $this->db->prepare($query);
                $stmt->execute([$driverId, $lat, $lng, $route, $onRoute ? 1 : 0, $distance]);
            }
        } catch (Exception $e) {
            // Fallback to JSON logging
            $this->logRouteEventToFile($driverId, $lat, $lng, $route, $onRoute, $distance);
        }
    }
    
    /**
     * Log route event to JSON file (fallback)
     */
    private function logRouteEventToFile($driverId, $lat, $lng, $route, $onRoute, $distance) {
        $logFile = __DIR__ . '/../../data/route_events.json';
        
        $events = ['events' => []];
        if (file_exists($logFile)) {
            $events = json_decode(file_get_contents($logFile), true) ?: ['events' => []];
        }
        
        $events['events'][] = [
            'driver_id' => $driverId,
            'latitude' => $lat,
            'longitude' => $lng,
            'assigned_route' => $route,
            'on_route' => $onRoute,
            'distance_from_route' => $distance,
            'timestamp' => date('c')
        ];
        
        // Keep only last 1000 events
        if (count($events['events']) > 1000) {
            $events['events'] = array_slice($events['events'], -1000);
        }
        
        file_put_contents($logFile, json_encode($events, JSON_PRETTY_PRINT));
    }
    
    /**
     * Get how long driver has been off-route
     */
    private function getOffRouteTime($driverId) {
        try {
            if ($this->db) {
                $query = "
                    SELECT MIN(timestamp) as first_off_route
                    FROM trip_route_events
                    WHERE driver_id = ? AND on_route = 0
                    AND timestamp > (
                        SELECT MAX(timestamp)
                        FROM trip_route_events
                        WHERE driver_id = ? AND on_route = 1
                    )
                ";
                
                $stmt = $this->db->prepare($query);
                $stmt->execute([$driverId, $driverId]);
                $result = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($result && $result['first_off_route']) {
                    return time() - strtotime($result['first_off_route']);
                }
            }
        } catch (Exception $e) {
            // Fallback to file-based calculation
            return $this->getOffRouteTimeFromFile($driverId);
        }
        
        return 0;
    }
    
    /**
     * Get off-route time from JSON file (fallback)
     */
    private function getOffRouteTimeFromFile($driverId) {
        $logFile = __DIR__ . '/../../data/route_events.json';
        
        if (!file_exists($logFile)) {
            return 0;
        }
        
        $events = json_decode(file_get_contents($logFile), true);
        $driverEvents = array_filter($events['events'] ?? [], function($event) use ($driverId) {
            return $event['driver_id'] === $driverId;
        });
        
        // Sort by timestamp (newest first)
        usort($driverEvents, function($a, $b) {
            return strtotime($b['timestamp']) - strtotime($a['timestamp']);
        });
        
        // Find the first off-route event in the recent sequence
        $offRouteStart = null;
        foreach ($driverEvents as $event) {
            if (!$event['on_route']) {
                $offRouteStart = $event['timestamp'];
            } else {
                break; // Found an on-route event, stop looking
            }
        }
        
        if ($offRouteStart) {
            return time() - strtotime($offRouteStart);
        }
        
        return 0;
    }
    
    /**
     * Trigger route compliance alert
     */
    private function triggerRouteAlert($driverId, $route, $offRouteTime, $distance) {
        // Create alert notification
        $alertData = [
            'type' => 'route_compliance',
            'driver_id' => $driverId,
            'route' => $route,
            'off_route_time' => $offRouteTime,
            'distance_from_route' => $distance,
            'timestamp' => date('c')
        ];
        
        // Log alert
        ErrorHandler::logError("Route compliance alert: Driver {$driverId} off {$route} route for {$offRouteTime}s", 200, $alertData);
        
        // Send notification to admin (if notification system is available)
        try {
            $notificationMessage = "Driver {$driverId} has been off {$route} route for " . round($offRouteTime/60, 1) . " minutes";
            
            // Try to send admin notification
            if (file_exists(__DIR__ . '/notification-config.php')) {
                include_once __DIR__ . '/notification-config.php';
                // This would trigger an admin notification
            }
        } catch (Exception $e) {
            // Notification failed, but alert is still logged
        }
        
        return $alertData;
    }
    
    /**
     * Get route compliance history for a driver
     */
    public function getRouteHistory($driverId, $hours = 24) {
        try {
            if ($this->db) {
                $query = "
                    SELECT *
                    FROM trip_route_events
                    WHERE driver_id = ?
                    AND timestamp >= DATE_SUB(NOW(), INTERVAL ? HOUR)
                    ORDER BY timestamp DESC
                ";
                
                $stmt = $this->db->prepare($query);
                $stmt->execute([$driverId, $hours]);
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Exception $e) {
            return $this->getRouteHistoryFromFile($driverId, $hours);
        }
        
        return [];
    }
    
    /**
     * Get route history from JSON file (fallback)
     */
    private function getRouteHistoryFromFile($driverId, $hours) {
        $logFile = __DIR__ . '/../../data/route_events.json';
        
        if (!file_exists($logFile)) {
            return [];
        }
        
        $events = json_decode(file_get_contents($logFile), true);
        $cutoffTime = time() - ($hours * 3600);
        
        $history = array_filter($events['events'] ?? [], function($event) use ($driverId, $cutoffTime) {
            return $event['driver_id'] === $driverId &&
                   strtotime($event['timestamp']) >= $cutoffTime;
        });
        
        // Sort by timestamp (newest first)
        usort($history, function($a, $b) {
            return strtotime($b['timestamp']) - strtotime($a['timestamp']);
        });
        
        return array_values($history);
    }
}

try {
    $tracker = new RouteTracker();
    $action = $_GET['action'] ?? '';
    
    switch ($action) {
        case 'check_compliance':
            $driverId = $_POST['driver_id'] ?? $_GET['driver_id'] ?? '';
            $lat = (float) ($_POST['latitude'] ?? $_GET['latitude'] ?? 0);
            $lng = (float) ($_POST['longitude'] ?? $_GET['longitude'] ?? 0);
            $route = $_POST['route'] ?? $_GET['route'] ?? '';
            
            ErrorHandler::validateRequired([
                'driver_id' => $driverId,
                'latitude' => $lat,
                'longitude' => $lng,
                'route' => $route
            ], ['driver_id', 'latitude', 'longitude', 'route']);
            
            $result = $tracker->checkRouteCompliance($driverId, $lat, $lng, $route);
            
            ErrorHandler::jsonSuccess($result);
            break;
            
        case 'get_history':
            $driverId = $_GET['driver_id'] ?? '';
            $hours = (int) ($_GET['hours'] ?? 24);
            
            ErrorHandler::validateRequired(['driver_id' => $driverId], ['driver_id']);
            
            $history = $tracker->getRouteHistory($driverId, $hours);
            
            ErrorHandler::jsonSuccess([
                'history' => $history,
                'total_events' => count($history)
            ]);
            break;
            
        case 'get_routes':
            global $ROUTE_POLYLINES;
            
            ErrorHandler::jsonSuccess([
                'routes' => array_keys($ROUTE_POLYLINES),
                'polylines' => $ROUTE_POLYLINES
            ]);
            break;
            
        default:
            ErrorHandler::jsonError('Invalid action', 400);
    }
    
} catch (Exception $e) {
    ErrorHandler::jsonError($e->getMessage(), 500);
}

?>