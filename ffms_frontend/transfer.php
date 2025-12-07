<?php
session_start();

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'worker') {
    header("Location: login.php");
    exit();
}

$worker_id = $_SESSION['user_id'];
$token     = $_SESSION['token'];
$apiBase   = "http://127.0.0.1:8000/api";

// cURL GET with token
function apiGet($url, $token) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer $token",
        "Accept: application/json"
    ]);
    $response = curl_exec($ch);
    $info = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($info >= 400) return ['error' => "HTTP $info"];
    return json_decode($response, true);
}

// Fetch all ponds (exclude breeder ponds)
$allPondsResp = apiGet("$apiBase/ponds/all", $token);
$allPonds = [];
foreach($allPondsResp['data'] ?? [] as $pond) {
    if(strtolower($pond['type']) !== 'breeders') {
        $allPonds[] = $pond;
    }
}

// Fetch pending transfers
$pendingTransfersResp = apiGet("$apiBase/worker/transfers", $token);
$pendingTransfers = $pendingTransfersResp['data'] ?? [];

// Handle Transfer POST
$success = $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $from_pond_id = $_POST['from_pond_id'];
    $to_net_id    = $_POST['to_net_id'];
    $quantity     = (int)$_POST['quantity'];

    $payload = [
        'from_pond_id' => $from_pond_id,
        'from_net_id'  => null,
        'to_net_id'    => $to_net_id,
        'quantity'     => $quantity
    ];

    $ch = curl_init("$apiBase/worker/transfers");
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer $token",
        "Content-Type: application/json",
        "Accept: application/json"
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    $result = json_decode(curl_exec($ch), true);
    curl_close($ch);

    if (isset($result['transfer']['id'])) {
        $success = "✅ Transfer request created successfully!";
        $pendingTransfersResp = apiGet("$apiBase/worker/transfers", $token);
        $pendingTransfers = $pendingTransfersResp['data'] ?? [];
    } else {
        $error = "❌ Transfer failed: " . json_encode($result);
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Worker Transfer Requests</title>
<style>
body { font-family: Arial, sans-serif; background: #f4f4f4; padding: 20px; }
.container { max-width: 700px; margin: auto; background: #fff; padding: 25px; border-radius: 12px; box-shadow: 0 8px 20px rgba(0,0,0,0.1);}
label { display: block; margin-top: 12px; font-weight: bold; }
input, select, button { width: 100%; padding: 10px; margin-top: 6px; border-radius: 6px; border: 1px solid #ccc; }
button { background-color: #3c8dbc; color: white; border: none; cursor: pointer; margin-top: 15px;}
.success { color: green; }
.error { color: red; }
table { width: 100%; border-collapse: collapse; margin-top: 20px; }
th, td { padding: 10px; border: 1px solid #ddd; text-align: left; }
th { background: #f0f0f0; }
</style>
</head>
<body>

<div class="container">
<h2>Transfer Fingerlings</h2>

<?php if($success) echo "<p class='success'>$success</p>"; ?>
<?php if($error) echo "<p class='error'>$error</p>"; ?>

<form method="POST">
    <label>From Pond:</label>
    <select name="from_pond_id" id="from_pond_id" required>
        <option value="">-- Select Pond --</option>
        <?php foreach($allPonds as $pond): ?>
            <option value="<?= $pond['id'] ?>"><?= htmlspecialchars($pond['name']) ?></option>
        <?php endforeach; ?>
    </select>

    <label>To Net:</label>
    <select name="to_net_id" id="to_net_id" required>
        <option value="">-- Select Net --</option>
    </select>

    <label>Quantity to Transfer:</label>
    <input type="number" name="quantity" min="1" required>

    <button type="submit">Create Transfer</button>
</form>

<h3>Pending Transfer Requests</h3>
<table>
<tr>
    <th>ID</th>
    <th>From Pond</th>
    <th>From Net</th>
    <th>To Net</th>
    <th>Quantity</th>
    <th>Status</th>
</tr>
<?php foreach($pendingTransfers as $t): ?>
<tr>
    <td><?= $t['id'] ?></td>
    <td><?= htmlspecialchars($t['from_pond']['name'] ?? 'N/A') ?></td>
    <td><?= htmlspecialchars($t['from_net']['identifier'] ?? 'N/A') ?></td>
    <td><?= htmlspecialchars($t['to_net']['identifier'] ?? 'N/A') ?></td>
    <td><?= $t['quantity'] ?></td>
    <td><?= $t['status'] ?></td>
</tr>
<?php endforeach; ?>
</table>
</div>

<script>
// Fetch nets when pond changes
document.getElementById('from_pond_id').addEventListener('change', function() {
    const pondId = this.value;
    const token = '<?= $token ?>';
    const netSelect = document.getElementById('to_net_id');
    netSelect.innerHTML = '<option value="">-- Select Net --</option>';

    if(!pondId) return;

    fetch(`<?= $apiBase ?>/nets?pond_id=${pondId}`, {
        headers: {
            "Authorization": "Bearer " + token,
            "Accept": "application/json"
        }
    })
    .then(res => res.json())
    .then(data => {
        const nets = data.data.data ?? [];
        nets.forEach(net => {
            const option = document.createElement('option');
            option.value = net.id;
            option.text = `${net.identifier} (Qty: ${net.quantity})`;
            netSelect.appendChild(option);
        });
    });
});
</script>

</body>
</html>
