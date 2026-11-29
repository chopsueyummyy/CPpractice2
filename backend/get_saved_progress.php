<?php
error_reporting(0);
ini_set('display_errors', 0);
header("Content-Type: application/json");
require_once 'cors.php';
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit(); }

require_once 'db_connect.php';

$assessmentId = isset($_GET['assessmentId']) ? (int)$_GET['assessmentId'] : 0;
if ($assessmentId <= 0) {
    $data = json_decode(file_get_contents("php://input"), true);
    $assessmentId = (int)($data['assessmentId'] ?? 0);
}

if ($assessmentId <= 0) {
    echo json_encode(["status" => "error", "message" => "Missing assessmentId"]);
    exit();
}

// Ensure columns exist
@$conn->query("ALTER TABLE live_sessions ADD COLUMN SavedProgress LONGTEXT NULL");

$stmt = $conn->prepare("SELECT CurrentQuestion, TotalQuestions, Duration, SavedProgress FROM live_sessions WHERE AssessmentID = ? LIMIT 1");
if (!$stmt) {
    echo json_encode(["status" => "error", "message" => "Query prepare failed"]);
    exit();
}

$stmt->bind_param("i", $assessmentId);
$stmt->execute();
$res = $stmt->get_result();

if ($row = $res->fetch_assoc()) {
    $progressData = null;
    if (!empty($row['SavedProgress'])) {
        $progressData = json_decode($row['SavedProgress'], true);
    }

    echo json_encode([
        "status"          => "success",
        "assessmentId"    => $assessmentId,
        "currentQuestion" => (int)$row['CurrentQuestion'],
        "totalQuestions"  => (int)$row['TotalQuestions'],
        "duration"        => (int)$row['Duration'],
        "savedProgress"   => $progressData
    ]);
} else {
    echo json_encode([
        "status"  => "not_found",
        "message" => "No active session found for assessmentId $assessmentId"
    ]);
}

$stmt->close();
$conn->close();
?>