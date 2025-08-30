<?php
/**
 * Author: Rica Cute
 * Purpose: API endpoint
 */
/**
 * JeepNi MySQL-based Driver Scheduling System
 * Replaces JSON storage with proper MySQL implementation
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

require_once __DIR__ . '/../config/database.php';

class ScheduleManager {
    private $db;
    
    public function __construct() {
        $this->db = getDB();
    }
    
    public function getAllSchedules() {
        $query = "
            SELECT 
                ds.*,
                u.full_name as driver_name,
                u.phone_number as driver_phone,
                u.email as driver_email
            FROM driver_schedules ds
            LEFT JOIN users u ON ds.driver_id = u.user_id
            ORDER BY ds.dispatch_date DESC, ds.dispatch_time ASC
        ";
        
        $result = $this->db->query($query);
        return $result->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function createSchedule($data) {
        $query = "
            INSERT INTO driver_schedules (
                driver_id, driver_code, jeepney_id, jeepney_route,
                jeepney_capacity, dispatch_date, dispatch_time,
                return_time, status, notes, created_at
            ) VALUES (
                :driver_id, :driver_code, :jeepney_id, :jeepney_route,
                :jeepney_capacity, :dispatch_date, :dispatch_time,
                :return_time, :status, :notes, NOW()
            )
        ";
        
        $stmt = $this->db->prepare($query);
        $success = $stmt->execute([
            ':driver_id' => $data['driver_id'],
            ':driver_code' => $data['driver_code'],
            ':jeepney_id' => $data['jeepney_id'],
            ':jeepney_route' => $data['jeepney_route'],
            ':jeepney_capacity' => $data['jeepney_capacity'],
            ':dispatch_date' => $data['dispatch_date'],
            ':dispatch_time' => $data['dispatch_time'],
            ':return_time' => $data['return_time'],
            ':status' => $data['status'] ?? 'scheduled',
            ':notes' => $data['notes'] ?? ''
        ]);
        
        if ($success) {
            return $this->db->lastInsertId();
        }
        
        throw new Exception('Failed to create schedule');
    }
    
    public function updateSchedule($id, $data) {
        $query = "
            UPDATE driver_schedules SET
                driver_id = :driver_id,
                driver_code = :driver_code,
                jeepney_id = :jeepney_id,
                jeepney_route = :jeepney_route,
                jeepney_capacity = :jeepney_capacity,
                dispatch_date = :dispatch_date,
                dispatch_time = :dispatch_time,
                return_time = :return_time,
                status = :status,
                notes = :notes,
                updated_at = NOW()
            WHERE id = :id
        ";
        
        $stmt = $this->db->prepare($query);
        return $stmt->execute([
            ':id' => $id,
            ':driver_id' => $data['driver_id'],
            ':driver_code' => $data['driver_code'],
            ':jeepney_id' => $data['jeepney_id'],
            ':jeepney_route' => $data['jeepney_route'],
            ':jeepney_capacity' => $data['jeepney_capacity'],
            ':dispatch_date' => $data['dispatch_date'],
            ':dispatch_time' => $data['dispatch_time'],
            ':return_time' => $data['return_time'],
            ':status' => $data['status'],
            ':notes' => $data['notes']
        ]);
    }
    
    public function deleteSchedule($id) {
        $query = "DELETE FROM driver_schedules WHERE id = :id";
        $stmt = $this->db->prepare($query);
        return $stmt->execute([':id' => $id]);
    }
    
    public function getSchedulesByDate($date) {
        $query = "
            SELECT 
                ds.*,
                u.full_name as driver_name,
                u.phone_number as driver_phone
            FROM driver_schedules ds
            LEFT JOIN users u ON ds.driver_id = u.user_id
            WHERE ds.dispatch_date = :date
            ORDER BY ds.dispatch_time ASC
        ";
        
        $stmt = $this->db->prepare($query);
        $stmt->execute([':date' => $date]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    public function getDriverSchedules($driverId) {
        $query = "
            SELECT * FROM driver_schedules
            WHERE driver_id = :driver_id
            ORDER BY dispatch_date DESC, dispatch_time ASC
        ";
        
        $stmt = $this->db->prepare($query);
        $stmt->execute([':driver_id' => $driverId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

try {
    $scheduleManager = new ScheduleManager();
    $method = $_SERVER['REQUEST_METHOD'];
    $action = $_GET['action'] ?? '';
    
    switch ($method) {
        case 'GET':
            if ($action === 'by_date') {
                $date = $_GET['date'] ?? date('Y-m-d');
                $schedules = $scheduleManager->getSchedulesByDate($date);
            } elseif ($action === 'by_driver') {
                $driverId = $_GET['driver_id'] ?? '';
                if (empty($driverId)) {
                    throw new Exception('Driver ID required');
                }
                $schedules = $scheduleManager->getDriverSchedules($driverId);
            } else {
                $schedules = $scheduleManager->getAllSchedules();
            }
            
            echo json_encode([
                'success' => true,
                'schedules' => $schedules,
                'total' => count($schedules)
            ]);
            break;
            
        case 'POST':
            $data = json_decode(file_get_contents('php://input'), true);
            
            if (empty($data['driver_id']) || empty($data['jeepney_id'])) {
                throw new Exception('Driver ID and Jeepney ID are required');
            }
            
            $scheduleId = $scheduleManager->createSchedule($data);
            
            echo json_encode([
                'success' => true,
                'schedule_id' => $scheduleId,
                'message' => 'Schedule created successfully'
            ]);
            break;
            
        case 'PUT':
            $data = json_decode(file_get_contents('php://input'), true);
            $id = $_GET['id'] ?? $data['id'] ?? '';
            
            if (empty($id)) {
                throw new Exception('Schedule ID required');
            }
            
            $success = $scheduleManager->updateSchedule($id, $data);
            
            echo json_encode([
                'success' => $success,
                'message' => $success ? 'Schedule updated successfully' : 'Failed to update schedule'
            ]);
            break;
            
        case 'DELETE':
            $id = $_GET['id'] ?? '';
            
            if (empty($id)) {
                throw new Exception('Schedule ID required');
            }
            
            $success = $scheduleManager->deleteSchedule($id);
            
            echo json_encode([
                'success' => $success,
                'message' => $success ? 'Schedule deleted successfully' : 'Failed to delete schedule'
            ]);
            break;
            
        default:
            throw new Exception('Method not allowed');
    }
    
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

?>