<?php
session_start();
if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'worker') {
    header("Location: login.php");
    exit();
}

// Database connection
$mysqli = new mysqli("localhost", "root", "", "ffms_db");
if ($mysqli->connect_error) die("DB Connection failed: " . $mysqli->connect_error);

$pond_id = $_GET['pond_id'] ?? die("❌ No pond selected.");

// ---------------------------
// Fetch Pond Info
// ---------------------------
$stmt = $mysqli->prepare("SELECT * FROM ponds WHERE id=?");
$stmt->bind_param("i", $pond_id);
$stmt->execute();
$pond = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$pond) die("❌ Pond not found.");

$maxCapacity = intval($pond['max_capacity']); // Use DB max capacity

// ---------------------------
// Fetch Stockings
// ---------------------------
$stockings = [];
$stmt = $mysqli->prepare("SELECT * FROM stocking_logs WHERE pond_id=? AND action_type='grow_out'");
$stmt->bind_param("i", $pond_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) $stockings[] = $row;
$stmt->close();

$currentStockQty = array_sum(array_column($stockings, 'effective_quantity'));
$remainingCapacity = max(0, $maxCapacity - $currentStockQty);

// ---------------------------
// Fetch Harvest Logs
// ---------------------------
$harvests = [];
$stmt = $mysqli->prepare("SELECT * FROM harvest_logs WHERE pond_id=?");
$stmt->bind_param("i", $pond_id);
$stmt->execute();
$res = $stmt->get_result();
while ($row = $res->fetch_assoc()) $harvests[] = $row;
$stmt->close();

// ---------------------------
// Handle Stocking
// ---------------------------
$stockMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_POST['action'] === 'add_stock') {
    $quantity = intval($_POST['quantity']);
    $action_date = $_POST['action_date'];
    $user_id = $_SESSION['user_id'];

    // 20% mortality buffer
    $effectiveQty = intval($quantity * 0.80);

    if ($effectiveQty > $remainingCapacity) {
        $stockMsg = "❌ Not allowed. Effective stocking ($effectiveQty) exceeds remaining capacity ($remainingCapacity)";
    } else {
        $stmt = $mysqli->prepare("
            INSERT INTO stocking_logs 
            (pond_id, user_id, species, quantity, effective_quantity, action_type, action_date) 
            VALUES (?, ?, 'fingerlings', ?, ?, 'grow_out', ?)
        ");
        $stmt->bind_param("iiiis", $pond_id, $user_id, $quantity, $effectiveQty, $action_date);
        $stmt->execute();
        $stmt->close();

        header("Location: ?pond_id=$pond_id");
        exit();
    }
}

// ---------------------------
// Handle Harvest
// ---------------------------
$harvestMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $_POST['action'] === 'harvest') {
    $stocking_id = intval($_POST['stocking_id']);
    $fish_qty = intval($_POST['fish_qty']);
    $size_inch = floatval($_POST['size_inch']);
    $price_per_unit = floatval($_POST['price_per_unit']);
    $buyer_name = $_POST['buyer_name'] ?? '';
    $user_id = $_SESSION['user_id'];

    $stmt = $mysqli->prepare("SELECT quantity, effective_quantity FROM stocking_logs WHERE id=?");
    $stmt->bind_param("i", $stocking_id);
    $stmt->execute();
    $stock = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$stock || $fish_qty > $stock['quantity']) {
        $harvestMsg = "❌ Quantity exceeds available stock.";
    } else {
        $total_amount = $fish_qty * $price_per_unit;

        // Insert harvest
        $stmt = $mysqli->prepare("
            INSERT INTO harvest_logs 
            (pond_id, user_id, species, fish_qty, size_inch, price_per_unit, total_amount, buyer_name, created_at)
            VALUES (?, ?, 'fingerlings', ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->bind_param("iiiddds", $pond_id, $user_id, $fish_qty, $size_inch, $price_per_unit, $total_amount, $buyer_name);
        $stmt->execute();
        $stmt->close();

        // Update stocking
        $stmt = $mysqli->prepare("
            UPDATE stocking_logs 
            SET quantity = quantity - ?, effective_quantity = effective_quantity - ?
            WHERE id=?
        ");
        $effectiveOut = intval($fish_qty * 0.80);
        $stmt->bind_param("iii", $fish_qty, $effectiveOut, $stocking_id);
        $stmt->execute();
        $stmt->close();

        header("Location: ?pond_id=$pond_id");
        exit();
    }
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Grow-Out Pond <?= htmlspecialchars($pond['name']) ?></title>
<style>
body { font-family: Arial; padding: 20px; background: #f4f4f4; }
table { border-collapse: collapse; width: 100%; background: #fff; margin-top: 10px; }
th, td { border: 1px solid #333; padding: 8px; text-align: left; }
th { background: #555; color: #fff; }
button { padding: 6px 12px; cursor: pointer; border: none; border-radius: 4px; }
.add-btn { background: #4CAF50; color: white; margin-top: 10px; }
.modal { display: none; position: fixed; top: 0; left: 0; 
        width: 100%; height: 100%; background: rgba(0,0,0,0.5);
        justify-content: center; align-items: center; }
.modal-content { background: #fff; padding: 20px; border-radius: 5px; width: 320px; }
label { margin-top: 10px; display: block; }
input { width: 100%; padding: 6px; margin-top: 5px; }
.message { margin-top: 10px; padding: 10px; border-radius: 5px; }
.success { background: #c8e6c9; color: #256029; }
.error { background: #ffcdd2; color: #c62828; }
.harvest-btn { background: #3c8dbc; color: white; }
</style>
</head>
<body>

<h2>Grow-Out Pond <?= htmlspecialchars($pond['name']) ?></h2>
<p>Max capacity: <?= number_format($maxCapacity) ?> pcs</p>
<p>Current stock (effective): <?= number_format($currentStockQty) ?> | Remaining capacity: <?= number_format($remainingCapacity) ?></p>

<h3>Stocking (Fingerlings only)</h3>
<?php if ($stockMsg) echo "<div class='message " . (strpos($stockMsg, "✔")!==false?"success":"error") . "'>$stockMsg</div>"; ?>
<table>
<tr><th>ID</th><th>Quantity</th><th>Effective Qty</th><th>Date</th><th>Actions</th></tr>
<?php foreach ($stockings as $s): ?>
<tr data-id="<?= $s['id'] ?>">
<td><?= $s['id'] ?></td>
<td><?= $s['quantity'] ?></td>
<td><?= $s['effective_quantity'] ?></td>
<td><?= $s['action_date'] ?></td>
<td><button class="harvest-btn" onclick="openHarvestModal(<?= $s['id'] ?>, <?= $s['quantity'] ?>)">Harvest</button></td>
</tr>
<?php endforeach; ?>
</table>

<button class="add-btn" onclick="document.getElementById('addModal').style.display='flex'">➕ Add Stock</button>

<h3>Harvest Logs</h3>
<?php if ($harvestMsg) echo "<div class='message error'>$harvestMsg</div>"; ?>
<table>
<tr><th>ID</th><th>Qty</th><th>Size</th><th>Unit Price</th><th>Total</th><th>Buyer</th><th>Date</th></tr>
<?php foreach ($harvests as $h): ?>
<tr>
<td><?= $h['id'] ?></td>
<td><?= $h['fish_qty'] ?></td>
<td><?= $h['size_inch'] ?></td>
<td><?= $h['price_per_unit'] ?></td>
<td><?= $h['total_amount'] ?></td>
<td><?= htmlspecialchars($h['buyer_name']) ?></td>
<td><?= $h['created_at'] ?></td>
</tr>
<?php endforeach; ?>
</table>

<!-- Add Stock Modal -->
<div class="modal" id="addModal">
<div class="modal-content">
<h3>Add Fingerlings Stock</h3>
<form method="POST">
<input type="hidden" name="action" value="add_stock">
<label>Quantity (Remaining: <?= $remainingCapacity ?>):</label>
<input type="number" name="quantity" min="1" max="<?= $remainingCapacity ?>" required>
<label>Date:</label>
<input type="date" name="action_date" required>
<button type="submit">Save</button>
<button type="button" onclick="document.getElementById('addModal').style.display='none'">Cancel</button>
</form>
</div>
</div>

<!-- Harvest Modal -->
<div class="modal" id="harvestModal">
<div class="modal-content">
<h3>Harvest</h3>
<form method="POST">
<input type="hidden" name="action" value="harvest">
<input type="hidden" name="stocking_id" id="harvestStockId">
<label>Quantity:</label>
<input type="number" name="fish_qty" id="harvestQty" min="1" required>
<label>Size (inch):</label>
<input type="number" name="size_inch" step="0.1" required>
<label>Price per Unit:</label>
<input type="number" name="price_per_unit" step="0.01" required>
<label>Buyer Name:</label>
<input type="text" name="buyer_name">
<button type="submit">Save</button>
<button type="button" onclick="document.getElementById('harvestModal').style.display='none'">Cancel</button>
</form>
</div>
</div>

<script>
function openHarvestModal(id, qty) {
    document.getElementById('harvestStockId').value = id;
    document.getElementById('harvestQty').max = qty;
    document.getElementById('harvestModal').style.display = 'flex';
}
</script>

</body>
</html>
