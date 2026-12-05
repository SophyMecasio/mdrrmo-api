<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-4sdj.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, ['success' => false, 'message' => 'Use POST to submit an emergency report.']);
}

try {
    // public/api/incidents/create.php -> repository/src/database.php
    $databaseFile = dirname(__DIR__, 3) . '/src/database.php';
    if (!is_file($databaseFile)) {
        throw new RuntimeException('Database connection helper was not found.');
    }
    require_once $databaseFile;

    $data = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($data)) {
        respond(400, ['success' => false, 'message' => 'Invalid JSON request body.']);
    }

    $emergencyType = trim((string)($data['emergency_type'] ?? ''));
    $barangay = trim((string)($data['barangay'] ?? ''));
    $description = trim((string)($data['description'] ?? ''));
    $personsRaw = $data['persons_affected'] ?? null;
    $latitudeRaw = $data['latitude'] ?? null;
    $longitudeRaw = $data['longitude'] ?? null;
    $accuracyRaw = $data['gps_accuracy'] ?? null;
    $photoPath = trim((string)($data['photo_path'] ?? ''));

    $allowedTypes = ['Flood','Fire','Landslide','Road Accident','Medical Emergency','Storm/Typhoon','Earthquake','Other'];
    $allowedBarangays = ['Anahawan','Banday','Biasong','Bogo','Cabascan','Camansi','Cambite','Canlupao','Carnaga','Cawayan','Higosoan','Hinagtikan','Hinapo','Hugpa','Iniguihan Poblacion','Looc','Luan','Maanyag','Mag-Ata','Mapgap','Maslog','Ponong','Rizal','San Agustin','San Antonio','San Isidro','San Miguel','San Roque','Tinago'];
    if (!in_array($barangay, $allowedBarangays, true)) {
        respond(422, ['success' => false, 'message' => 'Please select a valid Tomas Oppus barangay.']);
    }
    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, ['success' => false, 'message' => 'Please select a valid emergency type.']);
    }
    if ($description === '' || strlen($description) > 5000) {
        respond(422, ['success' => false, 'message' => 'Please provide an emergency description (maximum 5000 characters).']);
    }
    if ($personsRaw === null || filter_var($personsRaw, FILTER_VALIDATE_INT) === false || (int)$personsRaw < 0) {
        respond(422, ['success' => false, 'message' => 'Enter a valid number of persons affected.']);
    }
    $latitude = ($latitudeRaw === null || $latitudeRaw === '') ? null : (is_numeric($latitudeRaw) ? (float)$latitudeRaw : NAN);
    $longitude = ($longitudeRaw === null || $longitudeRaw === '') ? null : (is_numeric($longitudeRaw) ? (float)$longitudeRaw : NAN);
    $personsAffected = (int)$personsRaw;
    if (($latitude === null) !== ($longitude === null)) {
        respond(422, ['success' => false, 'message' => 'GPS latitude and longitude must both be provided.']);
    }
    if ($latitude !== null && (!is_finite($latitude) || !is_finite($longitude) ||
        $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180)) {
        respond(422, ['success' => false, 'message' => 'GPS coordinates are outside the valid range.']);
    }

    $accuracy = null;
    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (!is_numeric($accuracyRaw) || !is_finite((float)$accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, ['success' => false, 'message' => 'GPS accuracy must be a non-negative number.']);
        }
        $accuracy = (float)$accuracyRaw;
    }
    if (strlen($photoPath) > 2048) {
        respond(422, ['success' => false, 'message' => 'Photo path is too long.']);
    }

    $pdo = getDatabaseConnection();

    // Ensure the target table exists even if the Render service does not run SQL migrations.
    $pdo->exec("CREATE TABLE IF NOT EXISTS public.emergency_incidents (
        incident_id BIGSERIAL PRIMARY KEY,
        emergency_type VARCHAR(80) NOT NULL,
        description TEXT NOT NULL,
        persons_affected INTEGER NOT NULL DEFAULT 0,
        latitude DOUBLE PRECISION,
        longitude DOUBLE PRECISION,
        gps_accuracy DOUBLE PRECISION,
        photo_path TEXT,
        status VARCHAR(40) NOT NULL DEFAULT 'reported',
        reported_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("ALTER TABLE public.emergency_incidents ADD COLUMN IF NOT EXISTS barangay VARCHAR(120)");

    $sql = "INSERT INTO public.emergency_incidents
    (emergency_type, barangay, description, persons_affected, latitude, longitude,
     gps_accuracy, photo_path, status, reported_at, updated_at, geom)
    VALUES
    (:emergency_type, :barangay, :description, :persons_affected, :latitude, :longitude,
     :gps_accuracy, :photo_path, 'reported', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP,
     ST_SetSRID(ST_MakePoint(:geom_longitude, :geom_latitude), 4326))
    RETURNING incident_id, reported_at, updated_at";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
    ':emergency_type' => $emergencyType,
    ':barangay' => $barangay,
    ':description' => $description,
    ':persons_affected' => $personsAffected,
    ':latitude' => $latitude,
    ':longitude' => $longitude,
    ':gps_accuracy' => $accuracy,
    ':photo_path' => $photoPath !== '' ? $photoPath : null,
    ':geom_longitude' => $longitude,
    ':geom_latitude' => $latitude
]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$incident) {
        throw new RuntimeException('The database did not return the saved incident.');
    }

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int)$incident['incident_id'],
        'reported_at' => $incident['reported_at'],
        'updated_at' => $incident['updated_at']
    ]);
} catch (Throwable $e) {
    error_log('MDRRMO create incident API error: ' . get_class($e) . ': ' . $e->getMessage());
    respond(500, ['success' => false, 'message' => 'Unable to save the emergency report. Please check the database table and Render logs.']);
}
