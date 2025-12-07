<?php
session_start();

// Only workers can access
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'worker') {
    header("Location: login.php"); exit();
}

$apiBase = "http://127.0.0.1:8000/api";
$token = $_SESSION['token'] ?? '';
$pond_id = intval($_GET['pond_id'] ?? 0);
$user_id = $_SESSION['user_id'] ?? 0;

// ---------- Helpers ----------
function apiGet($url, $token){
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER,true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer $token",
        "Accept: application/json"
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode($res,true);
}

function apiPost($url, $token, $data){
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER,true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        "Authorization: Bearer $token",
        "Content-Type: application/json",
        "Accept: application/json"
    ]);
    curl_setopt($ch, CURLOPT_POST,true);
    curl_setopt($ch, CURLOPT_POSTFIELDS,json_encode($data));
    $res = curl_exec($ch);
    curl_close($ch);
    return json_decode($res,true);
}

// ---------- Fetch fingerlings nets ----------
$netsData = apiGet("$apiBase/nets?pond_id=$pond_id",$token);
$nets = $netsData['data']['data'] ?? [];

// ---------- Fetch grow-out ponds ----------
$growoutData = apiGet("$apiBase/ponds/all",$token);
$growoutPonds = array_filter($growoutData['data'], fn($p)=> strtolower($p['type']) === 'growout');

// ---------- Handle form submissions ----------
$messages = [];

if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['action'])){
    if($_POST['action']==='harvest_net'){
        $data=[
            'net_id'=>intval($_POST['net_id'] ?? 0),
            'pond_id'=>$pond_id,
            'species'=>$_POST['species'] ?? '',
            'fish_qty'=>intval($_POST['fish_qty'] ?? 0),
            'size_inch'=>floatval($_POST['size_inch'] ?? 0),
            'price_per_unit'=>floatval($_POST['price_per_unit'] ?? 0),
            'buyer_name'=>$_POST['buyer_name'] ?? '',
            'type'=>'fingerlings'
        ];
        $res = apiPost("$apiBase/harvest-logs",$token,$data);
        if(isset($res['harvest'])){
            $messages[]=['type'=>'success','text'=>"✅ Harvest request created for {$res['harvest']['fish_qty']} fish! Total: {$res['harvest']['total_amount']}"];
        } else {
            $err = $res['errors'] ?? $res['message'] ?? 'Unknown error';
            if(is_array($err)) $err=json_encode($err);
            $messages[]=['type'=>'error','text'=>$err];
        }
    }

    if($_POST['action']==='transfer_net'){
        $data=[
            'from_pond_id'=>$pond_id,
            'from_net_id'=>intval($_POST['from_net_id'] ?? 0),
            'to_pond_id'=>intval($_POST['to_pond_id'] ?? 0),
            'quantity'=>intval($_POST['quantity'] ?? 0)
        ];
        $res = apiPost("$apiBase/worker/transfers",$token,$data);
        if(isset($res['transfer'])){
            $messages[]=['type'=>'success','text'=>"✅ Transfer request created: {$res['transfer']['quantity']} fish to pond ID {$res['transfer']['to_pond_id']}"];
        } else {
            $err = $res['errors'] ?? $res['message'] ?? 'Unknown error';
            if(is_array($err)) $err=json_encode($err);
            $messages[]=['type'=>'error','text'=>$err];
        }
    }

    // Refresh nets after action
    $netsData = apiGet("$apiBase/nets?pond_id=$pond_id",$token);
    $nets = $netsData['data']['data'] ?? [];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Fingerlings Management - Pond <?= $pond_id ?></title>
<style>
body { font-family: Arial, sans-serif; background:#f0f2f5; padding:30px; color:#333; }
h2 { margin-bottom:20px; }
.messages { margin-bottom:20px; }
.messages .success { background:#d4edda;color:#155724;padding:10px;margin-bottom:5px;border-radius:5px; }
.messages .error { background:#f8d7da;color:#721c24;padding:10px;margin-bottom:5px;border-radius:5px; }
table { width:100%; border-collapse:collapse; background:#fff; border-radius:5px; overflow:hidden; box-shadow:0 2px 5px rgba(0,0,0,0.1);}
th,td { padding:12px; text-align:center; border-bottom:1px solid #ddd; }
th { background:#4CAF50; color:white; }
form input, form select, form button { padding:6px; margin:2px; border-radius:4px; border:1px solid #ccc; }
form button { border:none; background:#4CAF50; color:#fff; cursor:pointer; }
form button:hover { background:#45a049; }
</style>
</head>
<body>

<h2>Fingerlings Management - Pond <?= $pond_id ?></h2>

<div class="messages">
<?php foreach($messages as $m): ?>
    <div class="<?= $m['type'] ?>"><?= htmlspecialchars($m['text']) ?></div>
<?php endforeach; ?>
</div>

<h3>Harvest Nets</h3>
<table>
<tr><th>ID</th><th>Net Identifier</th><th>Quantity</th><th>Harvest</th></tr>
<?php foreach($nets as $net): ?>
<tr>
<td><?= $net['id'] ?></td>
<td><?= htmlspecialchars($net['identifier']) ?></td>
<td><?= $net['quantity'] ?></td>
<td>
<form method="POST">
    <input type="hidden" name="action" value="harvest_net">
    <input type="hidden" name="net_id" value="<?= $net['id'] ?>">
    <input type="text" name="species" value="<?= htmlspecialchars($net['identifier']) ?>" readonly>
    <input type="number" name="fish_qty" placeholder="Qty" min="1" max="<?= $net['quantity'] ?>" required>
    <input type="number" step="0.1" name="size_inch" placeholder="Size (inch)" required>
    <input type="number" step="0.01" name="price_per_unit" placeholder="Price/unit" min="0" required>
    <input type="text" name="buyer_name" placeholder="Buyer (optional)">
    <button type="submit">Request Harvest</button>
</form>
</td>
</tr>
<?php endforeach; ?>
</table>

<h3>Transfer to Grow-Out Ponds</h3>
<table>
<tr><th>Net ID</th><th>Net Identifier</th><th>Quantity</th><th>Transfer</th></tr>
<?php foreach($nets as $net): ?>
<tr>
<td><?= $net['id'] ?></td>
<td><?= htmlspecialchars($net['identifier']) ?></td>
<td><?= $net['quantity'] ?></td>
<td>
<form method="POST">
    <input type="hidden" name="action" value="transfer_net">
    <input type="hidden" name="from_net_id" value="<?= $net['id'] ?>">
    <input type="number" name="quantity" placeholder="Qty" min="1" max="<?= $net['quantity'] ?>" required>
    <select name="to_pond_id" required>
        <option value="">Select Grow-Out Pond</option>
        <?php foreach($growoutPonds as $p): ?>
            <option value="<?= $p['id'] ?>"><?= htmlspecialchars($p['name']) ?> (ID <?= $p['id'] ?>)</option>
        <?php endforeach; ?>
    </select>
    <button type="submit">Request Transfer</button>
</form>
</td>
</tr>
<?php endforeach; ?>
</table>

</body>
</html>
