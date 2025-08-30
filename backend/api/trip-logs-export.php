<?php
/**
 * Author: Rica Cute
 * Purpose: API endpoint
 */
/**
 * JeepNi Trip Logs Export API
 * CSV export with comprehensive trip data including all required columns
 */

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/../config/database.php';

class TripLogsExporter {
    private $db;
    
    public function __construct() {
        $this->db = getDB();
    }
    
    public function exportTripsCSV($filters = []) {
        // Build query with filters
        $query = "
            SELECT 
                t.id as trip_id,
                t.driver_id,
                u.full_name as driver_name,
                t.route,
                t.start_time,
                t.end_time,
                t.start_location,
                t.end_location,
                t.passengers_count,
                t.fare_collected,
                t.distance_km,
                t.status,
                t.notes,
                t.created_at,
                DATE(t.start_time) as trip_date,
                TIME(t.start_time) as departure_time,
                TIME(t.end_time) as arrival_time,
                TIMESTAMPDIFF(MINUTE, t.start_time, t.end_time) as duration_minutes
            FROM trips t
            LEFT JOIN users u ON t.driver_id = u.user_id
            WHERE 1=1
        ";
        
        $params = [];
        
        // Add date filter
        if (!empty($filters['start_date'])) {
            $query .= " AND DATE(t.start_time) >= :start_date";
            $params[':start_date'] = $filters['start_date'];
        }
        
        if (!empty($filters['end_date'])) {
            $query .= " AND DATE(t.start_time) <= :end_date";
            $params[':end_date'] = $filters['end_date'];
        }
        
        // Add route filter
        if (!empty($filters['route']) && $filters['route'] !== 'All Routes') {
            $query .= " AND t.route = :route";
            $params[':route'] = $filters['route'];
        }
        
        // Add driver filter
        if (!empty($filters['driver_id'])) {
            $query .= " AND t.driver_id = :driver_id";
            $params[':driver_id'] = $filters['driver_id'];
        }
        
        // Add status filter
        if (!empty($filters['status'])) {
            $query .= " AND t.status = :status";
            $params[':status'] = $filters['status'];
        }
        
        $query .= " ORDER BY t.start_time DESC";
        
        $stmt = $this->db->prepare($query);
        $stmt->execute($params);
        $trips = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        return $trips;
    }
    
    public function generateCSVOutput($trips, $format = 'download') {
        $filename = 'jeepni_trip_logs_' . date('Y-m-d_H-i-s') . '.csv';
        
        if ($format === 'download') {
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
            header('Expires: 0');
            
            $output = fopen('php://output', 'w');
        } else {
            $output = fopen('php://temp', 'w+');
        }
        
        // CSV Headers
        $headers = [
            'Trip ID',
            'Driver ID', 
            'Driver Name',
            'Route',
            'Trip Date',
            'Start Time',
            'End Time',
            'Departure Time',
            'Arrival Time',
            'Duration (Minutes)',
            'Start Location',
            'End Location',
            'Passengers Count',
            'Fare Collected (PHP)',
            'Distance (KM)',
            'Status',
            'Notes',
            'Created At'
        ];
        
        fputcsv($output, $headers);
        
        // Data rows
        foreach ($trips as $trip) {
            $row = [
                $trip['trip_id'],
                $trip['driver_id'],
                $trip['driver_name'] ?? 'Unknown',
                ucfirst($trip['route']),
                $trip['trip_date'],
                $trip['start_time'],
                $trip['end_time'] ?? 'Ongoing',
                $trip['departure_time'],
                $trip['arrival_time'] ?? '--',
                $trip['duration_minutes'] ?? '--',
                $trip['start_location'],
                $trip['end_location'] ?? 'Not completed',
                $trip['passengers_count'] ?? 0,
                number_format($trip['fare_collected'] ?? 0, 2),
                number_format($trip['distance_km'] ?? 0, 2),
                ucfirst($trip['status']),
                $trip['notes'] ?? '',
                $trip['created_at']
            ];
            
            fputcsv($output, $row);
        }
        
        if ($format === 'download') {
            fclose($output);
            exit;
        } else {
            rewind($output);
            $csv_content = stream_get_contents($output);
            fclose($output);
            return $csv_content;
        }
    }
    
    public function getTripStats($filters = []) {
        $trips = $this->exportTripsCSV($filters);
        
        $stats = [
            'total_trips' => count($trips),
            'completed_trips' => 0,
            'active_trips' => 0,
            'total_passengers' => 0,
            'total_fare' => 0,
            'total_distance' => 0,
            'routes_covered' => [],
            'drivers_active' => [],
            'avg_trip_duration' => 0,
            'peak_hours' => []
        ];
        
        $durations = [];
        $hourly_trips = array_fill(0, 24, 0);
        
        foreach ($trips as $trip) {
            // Status counts
            if ($trip['status'] === 'completed') {
                $stats['completed_trips']++;
            } elseif ($trip['status'] === 'active') {
                $stats['active_trips']++;
            }
            
            // Totals
            $stats['total_passengers'] += $trip['passengers_count'] ?? 0;
            $stats['total_fare'] += $trip['fare_collected'] ?? 0;
            $stats['total_distance'] += $trip['distance_km'] ?? 0;
            
            // Routes and drivers
            if (!empty($trip['route']) && !in_array($trip['route'], $stats['routes_covered'])) {
                $stats['routes_covered'][] = $trip['route'];
            }
            
            if (!empty($trip['driver_id']) && !in_array($trip['driver_id'], $stats['drivers_active'])) {
                $stats['drivers_active'][] = $trip['driver_id'];
            }
            
            // Duration tracking
            if (!empty($trip['duration_minutes'])) {
                $durations[] = $trip['duration_minutes'];
            }
            
            // Peak hours analysis
            if (!empty($trip['departure_time'])) {
                $hour = (int) date('H', strtotime($trip['departure_time']));
                $hourly_trips[$hour]++;
            }
        }
        
        // Calculate averages
        if (!empty($durations)) {
            $stats['avg_trip_duration'] = round(array_sum($durations) / count($durations), 1);
        }
        
        // Find peak hours (top 3)
        arsort($hourly_trips);
        $peak_hours = array_slice(array_keys($hourly_trips), 0, 3, true);
        foreach ($peak_hours as $hour) {
            $stats['peak_hours'][] = [
                'hour' => sprintf('%02d:00', $hour),
                'trips' => $hourly_trips[$hour]
            ];
        }
        
        return $stats;
    }
}

try {
    $exporter = new TripLogsExporter();
    $action = $_GET['action'] ?? 'export';
    
    // Get filters from query parameters
    $filters = [
        'start_date' => $_GET['start_date'] ?? '',
        'end_date' => $_GET['end_date'] ?? '',
        'route' => $_GET['route'] ?? '',
        'driver_id' => $_GET['driver_id'] ?? '',
        'status' => $_GET['status'] ?? ''
    ];
    
    // Remove empty filters
    $filters = array_filter($filters);
    
    switch ($action) {
        case 'export':
            $trips = $exporter->exportTripsCSV($filters);
            $exporter->generateCSVOutput($trips, 'download');
            break;
            
        case 'preview':
            $trips = $exporter->exportTripsCSV($filters);
            $csv_content = $exporter->generateCSVOutput($trips, 'preview');
            
            echo json_encode([
                'success' => true,
                'csv_preview' => $csv_content,
                'total_records' => count($trips),
                'filename' => 'jeepni_trip_logs_' . date('Y-m-d_H-i-s') . '.csv'
            ]);
            break;
            
        case 'stats':
            $stats = $exporter->getTripStats($filters);
            
            echo json_encode([
                'success' => true,
                'statistics' => $stats
            ]);
            break;
            
        default:
            throw new Exception('Invalid action');
    }
    
} catch (Exception $e) {
    if ($_GET['action'] === 'export') {
        // For CSV download, show plain error
        header('Content-Type: text/plain');
        echo "Error: " . $e->getMessage();
    } else {
        // For API calls, return JSON error
        header('Content-Type: application/json');
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => $e->getMessage()
        ]);
    }
}

?>