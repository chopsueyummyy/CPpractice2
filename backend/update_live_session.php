<?php
error_reporting(0);
ini_set('display_errors', 0);
header("Content-Type: application/json");
require_once 'cors.php';
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit(); }

require_once 'db_connect.php';

$data           = json_decode(file_get_contents("php://input"), true);
$assessmentId   = $data['assessmentId']   ?? '';
$currentQuestion = $data['currentQuestion'] ?? 1;
$duration       = $data['duration']       ?? 0;

if (empty($assessmentId)) {
    echo json_encode(["status" => "error", "message" => "Missing assessmentId"]);
    exit();
}

// Ensure LastActiveAt and SavedProgress columns exist
@$conn->query("ALTER TABLE live_sessions ADD COLUMN LastActiveAt TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");
@$conn->query("ALTER TABLE live_sessions ADD COLUMN SavedProgress LONGTEXT NULL");

$savedProgress = null;
if (isset($data['savedProgress'])) {
    $savedProgress = is_string($data['savedProgress']) ? $data['savedProgress'] : json_encode($data['savedProgress']);
}

if ($savedProgress !== null) {
    $stmt = $conn->prepare("
        UPDATE live_sessions 
        SET CurrentQuestion = ?, Duration = ?, TotalQuestions = 77, LastActiveAt = NOW(), IsActive = TRUE, SavedProgress = ?
        WHERE AssessmentID = ?
    ");
    $stmt->bind_param("iisi", $currentQuestion, $duration, $savedProgress, $assessmentId);
} else {
    $stmt = $conn->prepare("
        UPDATE live_sessions 
        SET CurrentQuestion = ?, Duration = ?, TotalQuestions = 77, LastActiveAt = NOW(), IsActive = TRUE
        WHERE AssessmentID = ?
    ");
    $stmt->bind_param("iii", $currentQuestion, $duration, $assessmentId);
}
$stmt->execute();

echo json_encode(["status" => "success"]);
$conn->close();
?>
