#!/bin/bash

# JeepNi Production Startup Script
# Comprehensive setup and launch for the JeepNi transport coordination system

set -e  # Exit on error

echo "🚐 JeepNi Transport Coordination System"
echo "======================================"
echo ""

# Color codes for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m' # No Color

# Function to print colored output
print_status() {
    echo -e "${GREEN}[INFO]${NC} $1"
}

print_warning() {
    echo -e "${YELLOW}[WARN]${NC} $1"
}

print_error() {
    echo -e "${RED}[ERROR]${NC} $1"
}

print_header() {
    echo -e "${BLUE}$1${NC}"
}

# Check if we're in the right directory
if [ ! -f "index.html" ] || [ ! -d "backend" ]; then
    print_error "Please run this script from the JeepNi project root directory"
    exit 1
fi

print_header "🔧 System Requirements Check"

# Check PHP version
if command -v php >/dev/null 2>&1; then
    PHP_VERSION=$(php -r "echo PHP_VERSION;")
    print_status "PHP version: $PHP_VERSION"
    
    # Check if version is 7.4 or higher
    if php -r "exit(version_compare(PHP_VERSION, '7.4.0', '<') ? 1 : 0);"; then
        print_error "PHP 7.4+ required. Current: $PHP_VERSION"
        exit 1
    fi
else
    print_error "PHP is not installed or not in PATH"
    exit 1
fi

# Check Python for ML predictions (optional)
if command -v python3 >/dev/null 2>&1; then
    PYTHON_VERSION=$(python3 --version | cut -d' ' -f2)
    print_status "Python version: $PYTHON_VERSION"
else
    print_warning "Python3 not found. ML predictions will use PHP fallback."
fi

print_header "📋 Environment Configuration"

# Check for .env file
if [ ! -f ".env" ]; then
    if [ -f "env/.env.example" ]; then
        print_warning "No .env file found. Creating from template..."
        cp env/.env.example .env
        print_warning "Please edit .env file with your actual configuration values"
        print_warning "Key values to configure:"
        echo "  - Database credentials"
        echo "  - Firebase configuration" 
        echo "  - SMS API keys"
        echo "  - JWT secrets"
        echo ""
        read -p "Continue anyway? (y/N): " -r
        if [[ ! $REPLY =~ ^[Yy]$ ]]; then
            print_status "Edit .env file and run the script again"
            exit 0
        fi
    else
        print_error ".env file not found and no template available"
        exit 1
    fi
else
    print_status ".env file found"
fi

# Create necessary directories
print_header "📁 Directory Setup"

REQUIRED_DIRS=("data" "logs" "data/rate_limit" "backend/cache")

for dir in "${REQUIRED_DIRS[@]}"; do
    if [ ! -d "$dir" ]; then
        mkdir -p "$dir"
        print_status "Created directory: $dir"
    else
        print_status "Directory exists: $dir"
    fi
done

# Set proper permissions
chmod 755 data logs backend/cache 2>/dev/null || true
chmod 644 data/*.json 2>/dev/null || true

print_header "🗄️  Database Setup"

# Check if we're using PostgreSQL (Replit default)
if [ -n "${DATABASE_URL:-}" ]; then
    print_status "PostgreSQL detected (DATABASE_URL found)"
    
    # Test database connection
    if php -r "
        try {
            \$pdo = new PDO(\$_SERVER['DATABASE_URL']);
            echo 'Database connection successful';
        } catch (Exception \$e) {
            echo 'Database connection failed: ' . \$e->getMessage();
            exit(1);
        }
    " 2>/dev/null; then
        print_status "Database connection verified"
    else
        print_warning "Database connection test failed (this may be normal)"
    fi
else
    print_warning "DATABASE_URL not set. Using JSON file storage."
fi

# Initialize sample data if needed
if [ ! -f "data/users.json" ] || [ ! -s "data/users.json" ]; then
    print_status "Initializing sample user data..."
    cat > data/users.json << 'EOF'
{
    "users": [
        {
            "userId": "admin001",
            "email": "admin@test.com",
            "password": "$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi",
            "fullName": "System Administrator",
            "role": "admin",
            "phoneNumber": "09123456789",
            "isActive": true,
            "createdAt": "2025-08-12T00:00:00Z"
        },
        {
            "userId": "driver001", 
            "email": "theworkingdriver@test.com",
            "password": "$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi",
            "fullName": "Jose Rivera",
            "role": "driver",
            "phoneNumber": "09800000001",
            "driverCode": "TON001",
            "route": "tondaligan",
            "isActive": true,
            "createdAt": "2025-08-12T00:00:00Z"
        },
        {
            "userId": "passenger001",
            "email": "passenger@test.com", 
            "password": "$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi",
            "fullName": "Maria Santos",
            "role": "passenger",
            "phoneNumber": "09123456780",
            "isActive": true,
            "createdAt": "2025-08-12T00:00:00Z"
        }
    ]
}
EOF
    print_status "Sample users created (password: test123)"
fi

# Initialize other JSON files if needed
for file in trips.json trip_logs.json schedule-assignments.json; do
    if [ ! -f "data/$file" ]; then
        echo '{"data": []}' > "data/$file"
        print_status "Initialized data/$file"
    fi
done

print_header "🔐 Security Setup"

# Generate JWT secret if not exists
if ! grep -q "JWT_SECRET=" .env 2>/dev/null || grep -q "JWT_SECRET=$" .env 2>/dev/null; then
    JWT_SECRET=$(openssl rand -hex 32 2>/dev/null || head -c 32 /dev/urandom | base64)
    if grep -q "JWT_SECRET=" .env; then
        sed -i "s/JWT_SECRET=.*/JWT_SECRET=$JWT_SECRET/" .env
    else
        echo "JWT_SECRET=$JWT_SECRET" >> .env
    fi
    print_status "Generated JWT secret"
fi

# Generate session secret if not exists
if ! grep -q "SESSION_SECRET=" .env 2>/dev/null || grep -q "SESSION_SECRET=$" .env 2>/dev/null; then
    SESSION_SECRET=$(openssl rand -hex 24 2>/dev/null || head -c 24 /dev/urandom | base64)
    if grep -q "SESSION_SECRET=" .env; then
        sed -i "s/SESSION_SECRET=.*/SESSION_SECRET=$SESSION_SECRET/" .env
    else
        echo "SESSION_SECRET=$SESSION_SECRET" >> .env
    fi
    print_status "Generated session secret"
fi

print_header "🔄 Background Services"

# Start sync worker if needed (optional)
if [ -f "backend/sync-worker.php" ]; then
    print_status "Sync worker available (will run with server)"
fi

print_header "🚀 Starting JeepNi Server"

# Detect port
PORT=${PORT:-5000}

# Check if port is already in use
if lsof -Pi :$PORT -sTCP:LISTEN -t >/dev/null 2>&1; then
    print_warning "Port $PORT is already in use. Trying to stop existing service..."
    # Kill existing PHP server on this port
    pkill -f "php.*-S.*:$PORT" 2>/dev/null || true
    sleep 2
fi

print_status "Starting PHP development server on port $PORT..."
print_status "Access the application at: http://localhost:$PORT"
print_status ""
print_status "Test Credentials:"
echo "  Admin:     admin@test.com / test123"
echo "  Driver:    theworkingdriver@test.com / test123" 
echo "  Passenger: passenger@test.com / test123"
print_status ""
print_status "Press Ctrl+C to stop the server"
print_status ""

# Create a simple health check endpoint
cat > health-check.php << 'EOF'
<?php
header('Content-Type: application/json');

$health = [
    'status' => 'healthy',
    'timestamp' => date('c'),
    'version' => '1.0.0',
    'services' => []
];

// Check database
try {
    if (!empty($_SERVER['DATABASE_URL'])) {
        $pdo = new PDO($_SERVER['DATABASE_URL']);
        $health['services']['database'] = 'connected';
    } else {
        $health['services']['database'] = 'json_fallback';
    }
} catch (Exception $e) {
    $health['services']['database'] = 'error';
    $health['status'] = 'degraded';
}

// Check data files
$dataFiles = ['users.json', 'trips.json', 'trip_logs.json'];
$fileStatus = [];
foreach ($dataFiles as $file) {
    $fileStatus[$file] = file_exists("data/$file") ? 'exists' : 'missing';
}
$health['services']['data_files'] = $fileStatus;

echo json_encode($health, JSON_PRETTY_PRINT);
?>
EOF

# Start the server
if command -v php >/dev/null 2>&1; then
    # Trap Ctrl+C to cleanup
    trap 'echo -e "\n\n${GREEN}[INFO]${NC} JeepNi server stopped. Cleaning up..."; rm -f health-check.php; exit 0' INT
    
    # Start PHP built-in server
    php -S 0.0.0.0:$PORT -t . &
    SERVER_PID=$!
    
    # Wait a moment for server to start
    sleep 3
    
    # Test if server is running
    if curl -sf http://localhost:$PORT/health-check.php >/dev/null 2>&1; then
        print_status "✅ Server is running and healthy!"
        print_status "🌐 Health check: http://localhost:$PORT/health-check.php"
    else
        print_warning "Server started but health check failed"
    fi
    
    # Wait for server process
    wait $SERVER_PID
else
    print_error "Cannot start server: PHP not found"
    exit 1
fi