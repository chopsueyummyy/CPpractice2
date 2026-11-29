<?php
error_reporting(0);
ini_set('display_errors', 0);
header("Content-Type: application/json");
require_once 'cors.php';
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit(); }

require_once 'db_connect.php';

$studentId = $_GET['studentId'] ?? '';
if (empty($studentId)) {
    echo json_encode(["status" => "error", "message" => "Missing studentId"]);
    exit();
}

// Ensure SavedProgress column exists
@$conn->query("ALTER TABLE live_sessions ADD COLUMN SavedProgress LONGTEXT NULL");

$stmt = $conn->prepare("
    SELECT 
        a.AssessmentID, 
        a.Status,
        COALESCE(ls.CurrentQuestion, 1) as CurrentQuestion,
        COALESCE(ls.TotalQuestions, 77) as TotalQuestions,
        ls.SavedProgress,
        (SELECT COUNT(DISTINCT QuestionID) FROM assessment_answers WHERE AssessmentID = a.AssessmentID) as AnsweredCount
    FROM assessments a
    LEFT JOIN live_sessions ls ON ls.AssessmentID = a.AssessmentID
    WHERE a.StudentID = ?
    ORDER BY a.StartedAt DESC
    LIMIT 1
");
$stmt->bind_param("s", $studentId);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();

if (!$row) {
    echo json_encode(["status" => "success", "assessmentStatus" => null, "assessmentId" => null]);
} else {
    $rawStatus = $row['Status'];
    $status = $rawStatus;
    if ($status === 'declined') {
        $status = 'rejected';
    } elseif ($status === 'pending_psychometrician' || $status === 'pending_counselor') {
        $status = 'pending_review';
    }

    $currentQ = (int)($row['CurrentQuestion'] ?? 1);
    if ($currentQ <= 0) $currentQ = 1;
    $total = (int)($row['TotalQuestions'] ?? 77);
    if ($total <= 0) $total = 77;
    $progressPercent = min(100, (int)round(($currentQ / $total) * 100));

    echo json_encode([
        "status"            => "success",
        "assessmentStatus"  => $status,
        "rawStatus"         => $rawStatus,
        "assessmentId"      => (int)$row['AssessmentID'],
        "currentQuestion"   => $currentQ,
        "answeredQuestions" => max(0, $currentQ - 1),
        "totalQuestions"    => $total,
        "progressPercent"   => $progressPercent
    ]);
}
$conn->close();
?>
