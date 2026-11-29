<?php
error_reporting(0);
ini_set('display_errors', 0);
set_time_limit(300);
header("Content-Type: application/json");
require_once 'cors.php';

$key = $_GET['key'] ?? '';
if ($key !== 'coursealign_refresh_2026') {
    http_response_code(403);
    echo json_encode(["status" => "error", "message" => "Unauthorized"]);
    exit();
}

require_once 'db_connect.php';

$res = $conn->query("
    SELECT ar.ResultID, ar.AssessmentID,
           ar.R_Percentage, ar.I_Percentage, ar.A_Percentage,
           ar.S_Percentage, ar.E_Percentage, ar.C_Percentage,
           COALESCE(pi.Strand, 'STEM') as Strand
    FROM assessment_results ar
    LEFT JOIN assessments a ON a.AssessmentID = ar.AssessmentID
    LEFT JOIN personal_information pi ON pi.PI_ID = a.PI_ID
");

if (!$res) {
    echo json_encode(["status" => "error", "message" => "Database query failed: " . $conn->error]);
    exit();
}

$predictScript = __DIR__ . '/predict_shap.py';
$scale = function($pct) { return round(((float)$pct / 100.0) * 7.0, 3); };

$total = $res->num_rows;
$updated = 0;

while ($row = $res->fetch_assoc()) {
    $payload = json_encode([
        'SHS_Strand' => $row['Strand'],
        'Realistic_Score' => $scale($row['R_Percentage']),
        'Investigative_Score' => $scale($row['I_Percentage']),
        'Artistic_Score' => $scale($row['A_Percentage']),
        'Social_Score' => $scale($row['S_Percentage']),
        'Enterprising_Score' => $scale($row['E_Percentage']),
        'Conventional_Score' => $scale($row['C_Percentage'])
    ]);

    $descriptors = [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]];
    $proc = proc_open("python3 " . escapeshellarg($predictScript), $descriptors, $pipes);

    if (is_resource($proc)) {
        fwrite($pipes[0], $payload);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);

        $ml = json_decode($out, true);
        if (isset($ml['status']) && $ml['status'] === 'success' && isset($ml['recommendations'])) {
            $recsJson = json_encode($ml['recommendations']);
            $stmt = $conn->prepare("UPDATE assessment_results SET ClusterRecommendations = ? WHERE ResultID = ?");
            if ($stmt) {
                $stmt->bind_param("si", $recsJson, $row['ResultID']);
                if ($stmt->execute()) {
                    $updated++;
                }
                $stmt->close();
            }
        }
    }
}

$conn->close();
echo json_encode([
    "status" => "success",
    "total" => $total,
    "updated" => $updated
]);
?>