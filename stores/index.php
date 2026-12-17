<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/auth.php';
require_login();
require_module_access($conn, 'central_stores', 'view');

if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf_token'];
$message = '';
$error = '';
$uid = (int)($_SESSION['user_id'] ?? 0);
$canCreate = can_module_action($conn, 'central_stores', 'create');
$canEdit = can_module_action($conn, 'central_stores', 'edit');
$canApprove = can_module_action($conn, 'central_stores', 'approve');

function stores_balance(mysqli $conn, int $itemId, int $locationId): float {
    $sql = "SELECT COALESCE(SUM(CASE WHEN movement_type IN ('Opening','Receipt','Transfer In','Return','Adjustment In') THEN quantity ELSE -quantity END),0) balance FROM stores_movements WHERE item_id=? AND location_id=?";
    $s = $conn->prepare($sql);
    $s->bind_param('ii', $itemId, $locationId);
    $s->execute();
    $v = (float)($s->get_result()->fetch_assoc()['balance'] ?? 0);
    $s->close();
    return $v;
}
function stores_batch_balances(mysqli $conn, int $itemId, int $locationId): array {
    $sql = "SELECT MAX(batch_number) AS batch_number, MAX(expiry_date) AS expiry_date,
                   COALESCE(SUM(CASE WHEN movement_type IN ('Opening','Receipt','Transfer In','Return','Adjustment In') THEN quantity ELSE -quantity END),0) AS balance
            FROM stores_movements WHERE item_id=? AND location_id=?
            GROUP BY COALESCE(batch_number,''), COALESCE(expiry_date,'1000-01-01')
            HAVING balance > 0
            ORDER BY (MAX(expiry_date) IS NULL) ASC, MAX(expiry_date) ASC, MAX(batch_number) ASC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('ii', $itemId, $locationId);
    $stmt->execute();
    $result = $stmt->get_result();
    $lots = [];
    while ($row = $result->fetch_assoc()) $lots[] = $row;
    $stmt->close();
    return $lots;
}
function stores_lot_balance(mysqli $conn, int $itemId, int $locationId, ?string $batch, ?string $expiry): float {
    $sql = "SELECT COALESCE(SUM(CASE WHEN movement_type IN ('Opening','Receipt','Transfer In','Return','Adjustment In') THEN quantity ELSE -quantity END),0) AS balance
            FROM stores_movements WHERE item_id=? AND location_id=? AND COALESCE(batch_number,'') = COALESCE(?, '') AND expiry_date <=> ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('iiss', $itemId, $locationId, $batch, $expiry);
    $stmt->execute();
    $balance = (float)($stmt->get_result()->fetch_assoc()['balance'] ?? 0);
    $stmt->close();
    return $balance;
}
function stores_known_lot(mysqli $conn, int $itemId, ?string $batch, ?string $expiry): bool {
    if ($batch === null && $expiry === null) return false;
    $sql = "SELECT COUNT(*) AS lot_count FROM (
                SELECT COALESCE(batch_number,'') AS batch_key, COALESCE(expiry_date,'') AS expiry_key
                FROM stores_movements WHERE item_id=?
                GROUP BY COALESCE(batch_number,''), COALESCE(expiry_date,'')
            ) lots WHERE batch_key=COALESCE(?, '') AND expiry_key=COALESCE(?, '')";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('iss', $itemId, $batch, $expiry);
    $stmt->execute();
    $found = (int)($stmt->get_result()->fetch_assoc()['lot_count'] ?? 0) > 0;
    $stmt->close();
    return $found;
}
function stores_lot_expiry_count(mysqli $conn, int $itemId, string $batch): int {
    $stmt = $conn->prepare("SELECT COUNT(DISTINCT COALESCE(expiry_date,'')) AS expiry_count FROM stores_movements WHERE item_id=? AND batch_number=?");
    $stmt->bind_param('is', $itemId, $batch);
    $stmt->execute();
    $count = (int)($stmt->get_result()->fetch_assoc()['expiry_count'] ?? 0);
    $stmt->close();
    return $count;
}
function stores_batch_has_expiry(mysqli $conn, int $itemId, string $batch): bool {
    $stmt = $conn->prepare("SELECT 1 FROM stores_movements WHERE item_id=? AND batch_number=? AND expiry_date IS NOT NULL LIMIT 1");
    $stmt->bind_param('is', $itemId, $batch);
    $stmt->execute();
    $found = (bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $found;
}
function stores_has_tracked_lots(mysqli $conn, int $itemId): bool {
    $stmt = $conn->prepare("SELECT 1 FROM stores_movements WHERE item_id=? AND ((batch_number IS NOT NULL AND batch_number<>'') OR expiry_date IS NOT NULL) LIMIT 1");
    $stmt->bind_param('i', $itemId);
    $stmt->execute();
    $found = (bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $found;
}
function stores_lot_balance_rows(mysqli $conn, int $itemId, int $locationId): array {
    $sql = "SELECT MAX(batch_number) AS batch_number, MAX(expiry_date) AS expiry_date,
                   COALESCE(SUM(CASE WHEN movement_type IN ('Opening','Receipt','Transfer In','Return','Adjustment In') THEN quantity ELSE -quantity END),0) AS balance
            FROM stores_movements WHERE item_id=? AND location_id=?
            GROUP BY COALESCE(batch_number,''), COALESCE(expiry_date,'1000-01-01')
            ORDER BY (MAX(expiry_date) IS NULL) ASC, MAX(expiry_date) ASC, MAX(batch_number) ASC";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('ii', $itemId, $locationId);
    $stmt->execute();
    $result = $stmt->get_result();
    $lots = [];
    while ($row = $result->fetch_assoc()) {
        $row['batch_number'] = ($row['batch_number'] ?? '') === '' ? null : $row['batch_number'];
        $row['expiry_date'] = ($row['expiry_date'] ?? '') === '' ? null : $row['expiry_date'];
        $lots[] = $row;
    }
    $stmt->close();
    return $lots;
}
function stores_audit(string $action, string $details): void {
    if (function_exists('audit')) audit($action, $details);
}
function stores_valid_date(string $value): bool {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf_token'] ?? ''))) {
        $error = 'Security token expired. Refresh and try again.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'add_item') {
                require_module_access($conn, 'central_stores', 'create');
                $code = strtoupper(trim((string)($_POST['item_code'] ?? '')));
                $name = trim((string)($_POST['item_name'] ?? ''));
                $category = trim((string)($_POST['category'] ?? ''));
                $unit = trim((string)($_POST['unit'] ?? 'Each'));
                $reorder = filter_var($_POST['reorder_level'] ?? 0, FILTER_VALIDATE_FLOAT);
                if ($code === '' || $name === '' || $unit === '' || $reorder === false || $reorder < 0) throw new RuntimeException('Enter a code, name, unit and valid non-negative reorder level.');
                $s = $conn->prepare("INSERT INTO stores_items (item_code,item_name,category,unit,reorder_level,created_by) VALUES (?,?,?,?,?,?)");
                $s->bind_param('ssssdi', $code, $name, $category, $unit, $reorder, $uid);
                if (!$s->execute()) throw new RuntimeException('Item code may already exist.');
                $id = $s->insert_id; $s->close();
                stores_audit('central_stores_item_created', "item_id=$id;code=$code");
                $message = 'Stock item created.';
            } elseif ($action === 'receive') {
                require_module_access($conn, 'central_stores', 'create');
                $itemId = (int)($_POST['item_id'] ?? 0);
                $locationId = (int)($_POST['location_id'] ?? 0);
                $qty = filter_var($_POST['quantity'] ?? 0, FILTER_VALIDATE_FLOAT);
                $batchRaw = trim((string)($_POST['batch_number'] ?? ''));
                $batch = $batchRaw === '' ? null : $batchRaw;
                $expiry = trim((string)($_POST['expiry_date'] ?? ''));
                $notes = trim((string)($_POST['notes'] ?? ''));
                if ($itemId <= 0 || $locationId <= 0 || $qty === false || $qty <= 0) throw new RuntimeException('Select an item and location and enter a quantity greater than zero.');
                $expiryValue = $expiry === '' ? null : $expiry;
                if ($expiryValue !== null && !stores_valid_date($expiryValue)) throw new RuntimeException('Enter a valid batch expiry date.');
                $conn->begin_transaction();
                $itemCheck = $conn->prepare("SELECT id FROM stores_items WHERE id=? AND active=1 FOR UPDATE");
                $itemCheck->bind_param('i', $itemId); $itemCheck->execute(); $validItem = $itemCheck->get_result()->fetch_assoc(); $itemCheck->close();
                if (!$validItem) throw new RuntimeException('Select an active stock item before receiving stock.');
                $locationCheck = $conn->prepare("SELECT id FROM stores_locations WHERE id=? AND active=1 FOR UPDATE");
                $locationCheck->bind_param('i', $locationId); $locationCheck->execute(); $validLocation = $locationCheck->get_result()->fetch_assoc(); $locationCheck->close();
                if (!$validLocation) throw new RuntimeException('Select an active stock location before receiving stock.');
                $s = $conn->prepare("INSERT INTO stores_movements (item_id,location_id,movement_type,quantity,reference_type,batch_number,expiry_date,notes,created_by) VALUES (?,?,'Receipt',?,'Manual Receipt',?,?,?,?)");
                $s->bind_param('iidsssi', $itemId, $locationId, $qty, $batch, $expiryValue, $notes, $uid);
                if (!$s->execute()) throw new RuntimeException('Unable to record receipt.');
                $movementId = $s->insert_id; $s->close(); $conn->commit();
                stores_audit('central_stores_receipt', "movement_id=$movementId;item_id=$itemId;qty=$qty;location_id=$locationId");
                $message = 'Receipt recorded in the stock ledger.';
            } elseif ($action === 'create_requisition') {
                require_module_access($conn, 'central_stores', 'create');
                $department = trim((string)($_POST['department'] ?? ''));
                $dest = (int)($_POST['destination_location_id'] ?? 0);
                $itemIds = $_POST['req_item_id'] ?? [];
                $quantities = $_POST['req_quantity'] ?? [];
                $notes = trim((string)($_POST['request_notes'] ?? ''));
                if (!is_array($itemIds) || !is_array($quantities) || count($itemIds) < 1 || count($itemIds) !== count($quantities)) {
                    throw new RuntimeException('Add at least one item with a matching quantity.');
                }
                $lines = [];
                $seenItems = [];
                foreach ($itemIds as $index => $postedItemId) {
                    $postedQty = trim((string)($quantities[$index] ?? ''));
                    if (trim((string)$postedItemId) === '' && $postedQty === '') continue;
                    $lineItemId = filter_var($postedItemId, FILTER_VALIDATE_INT);
                    $lineQty = filter_var($postedQty, FILTER_VALIDATE_FLOAT);
                    if ($lineItemId === false || $lineItemId <= 0 || $lineQty === false || $lineQty <= 0) {
                        throw new RuntimeException('Every requisition line must have a valid item and quantity greater than zero.');
                    }
                    if (isset($seenItems[$lineItemId])) {
                        throw new RuntimeException('Select each item only once per requisition; combine quantities on the same line.');
                    }
                    $seenItems[$lineItemId] = true;
                    $lines[] = [(int)$lineItemId, (float)$lineQty];
                }
                if (!$lines) throw new RuntimeException('Add at least one requested item and quantity.');
                if ($department === '' || $dest <= 0) throw new RuntimeException('Complete the requesting department and destination.');
                $conn->begin_transaction();
                $destinationCheck = $conn->prepare("SELECT id FROM stores_locations WHERE id=? AND active=1 FOR UPDATE");
                $destinationCheck->bind_param('i', $dest); $destinationCheck->execute(); $validDestination = $destinationCheck->get_result()->fetch_assoc(); $destinationCheck->close();
                if (!$validDestination) throw new RuntimeException('Select an active destination location for the requisition.');
                $number = 'REQ-' . date('Ymd-His') . '-' . random_int(100,999);
                $s = $conn->prepare("INSERT INTO stores_requisitions (requisition_number,requesting_department,destination_location_id,requested_by,status,request_notes,submitted_at) VALUES (?,?,?,?,'Submitted',?,NOW())");
                $s->bind_param('ssiis', $number, $department, $dest, $uid, $notes);
                if (!$s->execute()) throw new RuntimeException('Unable to create requisition.');
                $reqId = $s->insert_id; $s->close();
                $itemCheck = $conn->prepare("SELECT id FROM stores_items WHERE id=? AND active=1");
                $i = $conn->prepare("INSERT INTO stores_requisition_items (requisition_id,item_id,quantity_requested) VALUES (?,?,?)");
                foreach ($lines as [$lineItemId, $lineQty]) {
                    $itemCheck->bind_param('i', $lineItemId);
                    $itemCheck->execute();
                    if (!$itemCheck->get_result()->fetch_assoc()) throw new RuntimeException('A selected stock item is no longer active.');
                    $i->bind_param('iid', $reqId, $lineItemId, $lineQty);
                    if (!$i->execute()) throw new RuntimeException('Unable to add a requested item.');
                }
                $itemCheck->close();
                $i->close();
                $conn->commit();
                stores_audit('central_stores_requisition_submitted', "requisition_id=$reqId;number=$number");
                $message = "Requisition $number submitted for approval.";
            } elseif ($action === 'approve_requisition') {
                require_module_access($conn, 'central_stores', 'approve');
                $reqId = (int)($_POST['requisition_id'] ?? 0);
                $decision = (string)($_POST['decision'] ?? 'Approved');
                $notes = trim((string)($_POST['approval_notes'] ?? ''));
                if ($reqId <= 0 || !in_array($decision, ['Approved','Rejected'], true)) throw new RuntimeException('Invalid requisition decision.');
                $s = $conn->prepare("UPDATE stores_requisitions SET status=?,approved_by=?,approved_at=NOW(),approval_notes=? WHERE id=? AND status='Submitted'");
                $s->bind_param('sisi', $decision, $uid, $notes, $reqId);
                $s->execute(); $changed = $s->affected_rows; $s->close();
                if ($changed !== 1) throw new RuntimeException('Only submitted requisitions can be approved or rejected.');
                stores_audit('central_stores_requisition_decision', "requisition_id=$reqId;status=$decision");
                $message = "Requisition $decision.";
            } elseif ($action === 'issue_requisition') {
                require_module_access($conn, 'central_stores', 'approve');
                $reqId = (int)($_POST['requisition_id'] ?? 0);
                if ($reqId <= 0) throw new RuntimeException('Invalid requisition.');
                $conn->begin_transaction();
                $q = $conn->prepare("SELECT * FROM stores_requisitions WHERE id=? FOR UPDATE");
                $q->bind_param('i', $reqId); $q->execute(); $req = $q->get_result()->fetch_assoc(); $q->close();
                if (!$req || !in_array($req['status'], ['Approved','Partially Issued'], true)) throw new RuntimeException('Only approved requisitions can be issued.');
                $items = $conn->prepare("SELECT * FROM stores_requisition_items WHERE requisition_id=? FOR UPDATE");
                $items->bind_param('i', $reqId); $items->execute(); $rs = $items->get_result(); $lineItems = [];
                while ($row = $rs->fetch_assoc()) $lineItems[] = $row;
                $items->close();
                if (!$lineItems) throw new RuntimeException('Requisition has no line items.');
                // Acquire item locks in a stable order before location locks to reduce deadlock risk.
                usort($lineItems, static fn($a, $b) => (int)$a['item_id'] <=> (int)$b['item_id']);
                foreach ($lineItems as $lockLine) {
                    $lockItemId = (int)$lockLine['item_id'];
                    $lockItem = $conn->prepare("SELECT id FROM stores_items WHERE id=? AND active=1 FOR UPDATE");
                    $lockItem->bind_param('i', $lockItemId); $lockItem->execute(); $lockItemRow = $lockItem->get_result()->fetch_assoc(); $lockItem->close();
                    if (!$lockItemRow) throw new RuntimeException('A requested stock item is no longer active.');
                }
                $main = $conn->query("SELECT id FROM stores_locations WHERE location_code='MAIN' AND active=1 LIMIT 1")->fetch_assoc();
                if (!$main) throw new RuntimeException('Main store location is missing.');
                $mainId = (int)$main['id'];
                $destinationId = (int)$req['destination_location_id'];
                $issueLocationIds = array_values(array_unique([$mainId, $destinationId]));
                sort($issueLocationIds, SORT_NUMERIC);
                $activeIssueLocations = [];
                foreach ($issueLocationIds as $lockLocationId) {
                    $locationCheck = $conn->prepare("SELECT id FROM stores_locations WHERE id=? AND active=1 FOR UPDATE");
                    $locationCheck->bind_param('i', $lockLocationId); $locationCheck->execute(); $locationRow = $locationCheck->get_result()->fetch_assoc(); $locationCheck->close();
                    if ($locationRow) $activeIssueLocations[(int)$locationRow['id']] = true;
                }
                if (!isset($activeIssueLocations[$mainId])) throw new RuntimeException('Main store location is inactive or missing.');
                if (!isset($activeIssueLocations[$destinationId])) throw new RuntimeException('The requisition destination is inactive or missing. Reactivate it or cancel the requisition before issuing stock.');
                foreach ($lineItems as $line) {
                    $remaining = (float)$line['quantity_requested'] - (float)$line['quantity_issued'];
                    if ($remaining <= 0) continue;
                    $itemId = (int)$line['item_id'];
                    // Lock the item master row so concurrent issues of the same item serialize before reading lot balances.
                    $itemLock = $conn->prepare("SELECT id FROM stores_items WHERE id=? AND active=1 FOR UPDATE");
                    $itemLock->bind_param('i', $itemId); $itemLock->execute(); $activeItem = $itemLock->get_result()->fetch_assoc(); $itemLock->close();
                    if (!$activeItem) throw new RuntimeException('A requested stock item is no longer active.');
                    $lots = stores_batch_balances($conn, $itemId, $mainId);
                    $eligible = [];
                    $available = 0.0;
                    $today = date('Y-m-d');
                    foreach ($lots as $lot) {
                        $expiryDate = (string)($lot['expiry_date'] ?? '');
                        if ($expiryDate !== '' && $expiryDate < $today) continue; // Never issue expired, tracked lots.
                        $lotBalance = (float)$lot['balance'];
                        if ($lotBalance <= 0) continue;
                        $eligible[] = $lot;
                        $available += $lotBalance;
                    }
                    if ($available + 0.0005 < $remaining) throw new RuntimeException('Insufficient non-expired stock for item ID ' . $itemId . '. Available: ' . $available . ', requested: ' . $remaining . '. Expired lots are excluded.');
                    $toAllocate = $remaining;
                    foreach ($eligible as $lot) {
                        if ($toAllocate <= 0.0005) break;
                        $issueQty = min($toAllocate, (float)$lot['balance']);
                        $batch = $lot['batch_number'] !== null && $lot['batch_number'] !== '' ? $lot['batch_number'] : null;
                        $expiry = $lot['expiry_date'] !== null && $lot['expiry_date'] !== '' ? $lot['expiry_date'] : null;
                        $m = $conn->prepare("INSERT INTO stores_movements (item_id,location_id,movement_type,quantity,reference_type,reference_id,batch_number,expiry_date,notes,created_by) VALUES (?,?,'Issue',?,'Requisition',?,?,?,?,?)");
                        $m->bind_param('iidisssi', $itemId, $mainId, $issueQty, $reqId, $batch, $expiry, $req['requisition_number'], $uid);
                        if (!$m->execute()) throw new RuntimeException('Unable to record lot-specific stock issue.');
                        $m->close();
                        $d = $conn->prepare("INSERT INTO stores_movements (item_id,location_id,movement_type,quantity,reference_type,reference_id,batch_number,expiry_date,notes,created_by) VALUES (?,?,'Transfer In',?,'Requisition',?,?,?,?,?)");
                        $d->bind_param('iidisssi', $itemId, $req['destination_location_id'], $issueQty, $reqId, $batch, $expiry, $req['requisition_number'], $uid);
                        if (!$d->execute()) throw new RuntimeException('Unable to record destination lot balance.');
                        $d->close();
                        $toAllocate -= $issueQty;
                    }
                    if ($toAllocate > 0.0005) throw new RuntimeException('Lot allocation did not cover the requested quantity; no changes were committed.');
                    $u = $conn->prepare("UPDATE stores_requisition_items SET quantity_issued=quantity_issued+? WHERE id=? AND requisition_id=?");
                    if (!$u) throw new RuntimeException('Unable to prepare the requisition issue quantity update.');
                    $lineId = (int)$line['id'];
                    $u->bind_param('dii', $remaining, $lineId, $reqId);
                    if (!$u->execute() || $u->affected_rows !== 1) {
                        $u->close();
                        throw new RuntimeException('Unable to update the issued quantity for a requisition line; no stock changes were committed.');
                    }
                    $u->close();
                }
                $u = $conn->prepare("UPDATE stores_requisitions SET status='Issued',issued_by=?,issued_at=NOW() WHERE id=? AND status IN ('Approved','Partially Issued')");
                if (!$u) throw new RuntimeException('Unable to prepare the requisition status update.');
                $u->bind_param('ii', $uid, $reqId);
                if (!$u->execute() || $u->affected_rows !== 1) {
                    $u->close();
                    throw new RuntimeException('Unable to finalize the requisition status; no stock changes were committed.');
                }
                $u->close();
                $conn->commit();
                stores_audit('central_stores_requisition_issued', "requisition_id=$reqId");
                $message = 'Requisition issued and stock ledger updated.';
            } elseif ($action === 'create_stock_count') {
                require_module_access($conn, 'central_stores', 'create');
                $locationId = (int)($_POST['count_location_id'] ?? 0);
                $notes = trim((string)($_POST['count_notes'] ?? ''));
                if ($locationId <= 0) throw new RuntimeException('Select a location for the stock count.');
                $loc = $conn->prepare("SELECT id FROM stores_locations WHERE id=? AND active=1");
                $loc->bind_param('i', $locationId); $loc->execute(); $validLocation = $loc->get_result()->fetch_assoc(); $loc->close();
                if (!$validLocation) throw new RuntimeException('Selected stock location is not active.');
                $conn->begin_transaction();
                $number = 'SC-' . date('Ymd-His') . '-' . random_int(100,999);
                $h = $conn->prepare("INSERT INTO stores_stock_counts (count_number,location_id,status,notes,created_by) VALUES (?,?,'Counting',?,?)");
                $h->bind_param('sisi', $number, $locationId, $notes, $uid);
                if (!$h->execute()) throw new RuntimeException('Unable to create stock count session.');
                $countId = (int)$h->insert_id; $h->close();
                $stockItems = $conn->query("SELECT id FROM stores_items WHERE active=1 ORDER BY id");
                $line = $conn->prepare("INSERT INTO stores_stock_count_lines (count_id,item_id,batch_number,expiry_date,lot_key,expected_quantity) VALUES (?,?,?,?,?,?)");
                while ($stockItems && ($stockItem = $stockItems->fetch_assoc())) {
                    $stockItemId = (int)$stockItem['id'];
                    $lots = stores_lot_balance_rows($conn, $stockItemId, $locationId);
                    $hasUntrackedLot = false;
                    foreach ($lots as $existingLot) {
                        if (($existingLot['batch_number'] ?? null) === null && ($existingLot['expiry_date'] ?? null) === null) {
                            $hasUntrackedLot = true;
                            break;
                        }
                    }
                    // Keep an explicit zero-balance untracked line so physical stock with missing lot labels can be recorded as a variance.
                    if (!$hasUntrackedLot) $lots[] = ['batch_number'=>null,'expiry_date'=>null,'balance'=>0.0];
                    if (!$lots) $lots = [['batch_number'=>null,'expiry_date'=>null,'balance'=>0.0]];
                    foreach ($lots as $lot) {
                        $batch = $lot['batch_number'];
                        $expiry = $lot['expiry_date'];
                        $lotKey = hash('sha256', (string)($batch ?? '') . "\0" . (string)($expiry ?? ''));
                        $expected = (float)$lot['balance'];
                        $line->bind_param('iisssd', $countId, $stockItemId, $batch, $expiry, $lotKey, $expected);
                        if (!$line->execute()) throw new RuntimeException('Unable to snapshot stock count lot balances.');
                    }
                }
                $line->close();
                $conn->commit();
                stores_audit('central_stores_count_created', "count_id=$countId;number=$number;location_id=$locationId");
                $message = "Stock count $number opened. Enter physical quantities and submit it for approval.";
            } elseif ($action === 'submit_stock_count') {
                require_module_access($conn, 'central_stores', 'edit');
                $countId = (int)($_POST['count_id'] ?? 0);
                $counted = $_POST['counted_quantity'] ?? [];
                if ($countId <= 0 || !is_array($counted) || !$counted) throw new RuntimeException('Enter physical quantities for the stock count.');
                $conn->begin_transaction();
                $head = $conn->prepare("SELECT id,status FROM stores_stock_counts WHERE id=? FOR UPDATE");
                $head->bind_param('i', $countId); $head->execute(); $countHead = $head->get_result()->fetch_assoc(); $head->close();
                if (!$countHead || $countHead['status'] !== 'Counting') throw new RuntimeException('Only an open stock count can be submitted.');
                $line = $conn->prepare("SELECT id,expected_quantity FROM stores_stock_count_lines WHERE id=? AND count_id=? FOR UPDATE");
                $update = $conn->prepare("UPDATE stores_stock_count_lines SET counted_quantity=?,variance_quantity=? WHERE id=? AND count_id=?");
                $processed = 0;
                foreach ($counted as $lineIdRaw => $quantityRaw) {
                    if (trim((string)$quantityRaw) === '') continue;
                    $lineId = filter_var($lineIdRaw, FILTER_VALIDATE_INT);
                    $quantity = filter_var($quantityRaw, FILTER_VALIDATE_FLOAT);
                    if ($lineId === false || $lineId <= 0 || $quantity === false || $quantity < 0) throw new RuntimeException('Physical quantities must be valid non-negative numbers.');
                    $line->bind_param('ii', $lineId, $countId); $line->execute(); $lineRow = $line->get_result()->fetch_assoc();
                    if (!$lineRow) throw new RuntimeException('A stock count line does not belong to this count.');
                    $expected = (float)$lineRow['expected_quantity']; $variance = (float)$quantity - $expected;
                    $update->bind_param('ddii', $quantity, $variance, $lineId, $countId);
                    if (!$update->execute()) throw new RuntimeException('Unable to save a counted quantity.');
                    $processed++;
                }
                $line->close(); $update->close();
                $missing = $conn->prepare("SELECT COUNT(*) missing FROM stores_stock_count_lines WHERE count_id=? AND counted_quantity IS NULL");
                $missing->bind_param('i', $countId); $missing->execute(); $missingCount = (int)$missing->get_result()->fetch_assoc()['missing']; $missing->close();
                if ($missingCount > 0 || $processed === 0) throw new RuntimeException('Count every listed item, including zero-stock items, before submitting.');
                $submit = $conn->prepare("UPDATE stores_stock_counts SET status='Submitted',submitted_by=?,submitted_at=NOW() WHERE id=? AND status='Counting'");
                $submit->bind_param('ii', $uid, $countId);
                if (!$submit->execute() || $submit->affected_rows !== 1) throw new RuntimeException('Unable to submit stock count.');
                $submit->close(); $conn->commit();
                stores_audit('central_stores_count_submitted', "count_id=$countId;lines=$processed");
                $message = 'Stock count submitted for independent approval.';
            } elseif ($action === 'decide_stock_count') {
                require_module_access($conn, 'central_stores', 'approve');
                $countId = (int)($_POST['count_id'] ?? 0);
                $decision = (string)($_POST['decision'] ?? '');
                $notes = trim((string)($_POST['decision_notes'] ?? ''));
                if ($countId <= 0 || !in_array($decision, ['Approved','Rejected'], true)) throw new RuntimeException('Choose a valid stock count decision.');
                $conn->begin_transaction();
                $head = $conn->prepare("SELECT * FROM stores_stock_counts WHERE id=? FOR UPDATE");
                $head->bind_param('i', $countId); $head->execute(); $countHead = $head->get_result()->fetch_assoc(); $head->close();
                if (!$countHead || $countHead['status'] !== 'Submitted') throw new RuntimeException('Only submitted stock counts can be approved or rejected.');
                if ($decision === 'Approved' && (int)$countHead['created_by'] === $uid) throw new RuntimeException('A stock count must be approved by a different user from the person who opened it.');
                if ($decision === 'Approved') {
                    $lines = $conn->prepare("SELECT l.*,i.item_name FROM stores_stock_count_lines l JOIN stores_items i ON i.id=l.item_id WHERE l.count_id=? ORDER BY l.id FOR UPDATE");
                    $lines->bind_param('i', $countId); $lines->execute(); $lineRows = $lines->get_result();
                    $movement = $conn->prepare("INSERT INTO stores_movements (item_id,location_id,movement_type,quantity,reference_type,reference_id,batch_number,expiry_date,notes,created_by) VALUES (?,?,?,?, 'Stock Count',?,?,?,?,?)");
                    while ($line = $lineRows->fetch_assoc()) {
                        if ($line['counted_quantity'] === null || $line['variance_quantity'] === null) throw new RuntimeException('Stock count is incomplete.');
                        $variance = (float)$line['variance_quantity'];
                        $itemId = (int)$line['item_id']; $locationId = (int)$countHead['location_id'];
                        $batch = $line['batch_number'] !== null && $line['batch_number'] !== '' ? $line['batch_number'] : null;
                        $expiry = $line['expiry_date'] !== null && $line['expiry_date'] !== '' ? $line['expiry_date'] : null;
                        $itemLock = $conn->prepare("SELECT id FROM stores_items WHERE id=? FOR UPDATE");
                        $itemLock->bind_param('i', $itemId); $itemLock->execute(); $lockedItem = $itemLock->get_result()->fetch_assoc(); $itemLock->close();
                        if (!$lockedItem) throw new RuntimeException('A stock item in this count no longer exists.');
                        $currentBalance = stores_lot_balance($conn, $itemId, $locationId, $batch, $expiry);
                        if (abs($currentBalance - (float)$line['expected_quantity']) >= 0.0005) {
                            throw new RuntimeException('Stock changed after the count was opened for item ' . $line['item_name'] . ' (batch ' . ($batch ?? 'untracked') . '). Reject this count and recount before posting variances.');
                        }
                        if (abs($variance) < 0.0005) continue;
                        $movementType = $variance > 0 ? 'Adjustment In' : 'Adjustment Out';
                        $quantity = abs($variance);
                        $movementNotes = 'Approved lot-level physical count ' . $countHead['count_number'] . ($notes !== '' ? ' — ' . $notes : '');
                        $movement->bind_param('iisdisssi', $itemId, $locationId, $movementType, $quantity, $countId, $batch, $expiry, $movementNotes, $uid);
                        if (!$movement->execute()) throw new RuntimeException('Unable to post lot-specific stock count variance.');
                    }
                    $movement->close(); $lines->close();
                }
                $decisionUpdate = $conn->prepare("UPDATE stores_stock_counts SET status=?,approved_by=?,approved_at=NOW(),notes=CONCAT(COALESCE(notes,''),?) WHERE id=? AND status='Submitted'");
                $noteSuffix = $notes !== '' ? "\nDecision: " . $notes : '';
                $decisionUpdate->bind_param('sisi', $decision, $uid, $noteSuffix, $countId);
                if (!$decisionUpdate->execute() || $decisionUpdate->affected_rows !== 1) throw new RuntimeException('Unable to save stock count decision.');
                $decisionUpdate->close(); $conn->commit();
                stores_audit('central_stores_count_decision', "count_id=$countId;status=$decision");
                $message = "Stock count $decision.";
            } elseif ($action === 'transfer_stock' || $action === 'return_stock' || $action === 'adjust_stock') {
                require_module_access($conn, 'central_stores', $action === 'adjust_stock' ? 'approve' : 'create');
                $itemId = (int)($_POST['movement_item_id'] ?? 0);
                $fromId = (int)($_POST['from_location_id'] ?? 0);
                $toId = (int)($_POST['to_location_id'] ?? 0);
                $qty = filter_var($_POST['movement_quantity'] ?? 0, FILTER_VALIDATE_FLOAT);
                $notes = trim((string)($_POST['movement_notes'] ?? ''));
                $movementBatch = trim((string)($_POST['movement_batch_number'] ?? ''));
                $movementExpiry = trim((string)($_POST['movement_expiry_date'] ?? ''));
                if ($movementExpiry !== '' && !stores_valid_date($movementExpiry)) throw new RuntimeException('Enter a valid batch expiry date.');
                $batchValue = $movementBatch === '' ? null : $movementBatch;
                $expiryValue = $movementExpiry === '' ? null : $movementExpiry;
                $explicitlyUntracked = (string)($_POST['movement_untracked'] ?? '') === '1';
                if ($explicitlyUntracked) { $batchValue = null; $expiryValue = null; }
                if ($itemId <= 0 || $fromId <= 0 || $qty === false || $qty <= 0) throw new RuntimeException('Select an item, source location and positive quantity.');
                if ($batchValue === null && $expiryValue !== null && !stores_known_lot($conn, $itemId, null, $expiryValue)) throw new RuntimeException('That expiry is not recorded for this item. Select a known lot or explicitly mark the movement as untracked.');
                if ($batchValue !== null && $expiryValue === null && (stores_lot_expiry_count($conn, $itemId, $batchValue) > 1 || stores_batch_has_expiry($conn, $itemId, $batchValue))) throw new RuntimeException('This batch has a recorded expiry date or multiple expiry variants. Select the exact expiry date to avoid combining different lots.');
                if ($action === 'transfer_stock' && ($toId <= 0 || $toId === $fromId)) throw new RuntimeException('Choose a different destination location.');
                if ($action === 'adjust_stock' && !in_array((string)($_POST['adjustment_direction'] ?? ''), ['in','out'], true)) throw new RuntimeException('Choose adjustment in or out.');
                $conn->begin_transaction();
                $itemCheck = $conn->prepare("SELECT id FROM stores_items WHERE id=? AND active=1 FOR UPDATE");
                $itemCheck->bind_param('i', $itemId); $itemCheck->execute(); $validItem = $itemCheck->get_result()->fetch_assoc(); $itemCheck->close();
                if (!$validItem) throw new RuntimeException('Stock item is not active.');
                $locationIds = [$fromId];
                if ($action === 'transfer_stock') $locationIds[] = $toId;
                $locationIds = array_values(array_unique($locationIds));
                sort($locationIds, SORT_NUMERIC);
                $activeLocationIds = [];
                foreach ($locationIds as $lockLocationId) {
                    $locationCheck = $conn->prepare("SELECT id FROM stores_locations WHERE id=? AND active=1 FOR UPDATE");
                    $locationCheck->bind_param('i', $lockLocationId); $locationCheck->execute(); $locationRow = $locationCheck->get_result()->fetch_assoc(); $locationCheck->close();
                    if ($locationRow) $activeLocationIds[(int)$locationRow['id']] = true;
                }
                if (!isset($activeLocationIds[$fromId])) throw new RuntimeException('Select an active source/return location.');
                if ($action === 'transfer_stock' && !isset($activeLocationIds[$toId])) throw new RuntimeException('Select an active destination location.');
                $sourceBalance = stores_balance($conn, $itemId, $fromId);
                if ($action !== 'return_stock' && $action !== 'adjust_stock' && $sourceBalance < $qty) throw new RuntimeException('Insufficient source stock. Available: ' . $sourceBalance);
                if ($action === 'adjust_stock' && ($_POST['adjustment_direction'] ?? '') === 'out' && $sourceBalance < $qty) throw new RuntimeException('Adjustment would create negative stock.');
                $sourceMovement = 0;
                if ($action === 'transfer_stock') {
                    $lots = stores_batch_balances($conn, $itemId, $fromId);
                    $eligible = []; $available = 0.0; $today = date('Y-m-d');
                    foreach ($lots as $lot) {
                        $expiryDate = (string)($lot['expiry_date'] ?? '');
                        if ($expiryDate !== '' && $expiryDate < $today) continue;
                        $lotBalance = (float)$lot['balance'];
                        if ($lotBalance <= 0) continue;
                        $eligible[] = $lot; $available += $lotBalance;
                    }
                    if ($available + 0.0005 < $qty) throw new RuntimeException('Insufficient non-expired stock at the source location. Available: ' . $available);
                    $toMove = (float)$qty;
                    foreach ($eligible as $lot) {
                        if ($toMove <= 0.0005) break;
                        $moveQty = min($toMove, (float)$lot['balance']);
                        $lotBatch = $lot['batch_number'] !== null && $lot['batch_number'] !== '' ? $lot['batch_number'] : null;
                        $lotExpiry = $lot['expiry_date'] !== null && $lot['expiry_date'] !== '' ? $lot['expiry_date'] : null;
                        $out = $conn->prepare("INSERT INTO stores_movements (item_id,location_id,movement_type,quantity,reference_type,batch_number,expiry_date,notes,created_by) VALUES (?,?,'Transfer Out',?,'Transfer',?,?,?,?)");
                        $out->bind_param('iidsssi', $itemId, $fromId, $moveQty, $lotBatch, $lotExpiry, $notes, $uid);
                        if (!$out->execute()) throw new RuntimeException('Unable to record lot-specific transfer out.');
                        $sourceMovement = (int)$out->insert_id; $out->close();
                        $dest = $conn->prepare("INSERT INTO stores_movements (item_id,location_id,movement_type,quantity,reference_type,reference_id,batch_number,expiry_date,notes,created_by) VALUES (?,?,'Transfer In',?,'Transfer',?,?,?,?,?)");
                        $dest->bind_param('iidisssi', $itemId, $toId, $moveQty, $sourceMovement, $lotBatch, $lotExpiry, $notes, $uid);
                        if (!$dest->execute()) throw new RuntimeException('Unable to record destination lot transfer.');
                        $dest->close(); $toMove -= $moveQty;
                    }
                    if ($toMove > 0.0005) throw new RuntimeException('Lot allocation did not cover the transfer quantity.');
                } elseif ($action === 'return_stock') {
                    if (!$explicitlyUntracked) {
                        if ($batchValue === null && $expiryValue === null && stores_has_tracked_lots($conn, $itemId)) {
                            throw new RuntimeException('This item has batch-tracked history. Select the returned batch/expiry, or explicitly mark this as untracked legacy stock.');
                        }
                        if (($batchValue !== null || $expiryValue !== null) && !stores_known_lot($conn, $itemId, $batchValue, $expiryValue)) {
                            throw new RuntimeException('The return must reference a batch/expiry already recorded for this item, or be explicitly marked as untracked.');
                        }
                    }
                    $insert = $conn->prepare("INSERT INTO stores_movements (item_id,location_id,movement_type,quantity,reference_type,batch_number,expiry_date,notes,created_by) VALUES (?,?,'Return',?,'Department Return',?,?,?,?)");
                    $insert->bind_param('iidsssi', $itemId, $fromId, $qty, $batchValue, $expiryValue, $notes, $uid);
                    if (!$insert->execute()) throw new RuntimeException('Unable to record stock return.');
                    $sourceMovement = (int)$insert->insert_id; $insert->close();
                } else {
                    $outType = (($_POST['adjustment_direction'] ?? '') === 'in' ? 'Adjustment In' : 'Adjustment Out');
                    if ($outType === 'Adjustment Out') {
                        if (!$explicitlyUntracked && $batchValue === null && $expiryValue === null && stores_has_tracked_lots($conn, $itemId)) {
                            throw new RuntimeException('This item has batch-tracked history. Select the exact batch/expiry, or explicitly mark the adjustment as untracked legacy stock.');
                        }
                        if ($batchValue !== null || $expiryValue !== null) {
                            if (!stores_known_lot($conn, $itemId, $batchValue, $expiryValue)) throw new RuntimeException('The selected batch/expiry is not recorded for this item.');
                            $lotBalance = 0.0; $matchingLots = 0;
                            foreach (stores_batch_balances($conn, $itemId, $fromId) as $lot) {
                                $sameBatch = (string)($lot['batch_number'] ?? '') === (string)($batchValue ?? '');
                                $sameExpiry = (string)($lot['expiry_date'] ?? '') === (string)($expiryValue ?? '');
                                if ($sameBatch && $sameExpiry) { $lotBalance += (float)$lot['balance']; $matchingLots++; }
                            }
                            if ($matchingLots !== 1 || $lotBalance + 0.0005 < $qty) throw new RuntimeException('The exact selected lot does not have enough recorded stock at this location.');
                        } else {
                            $lotBalance = stores_lot_balance($conn, $itemId, $fromId, null, null);
                            if ($lotBalance + 0.0005 < $qty) throw new RuntimeException('The untracked stock balance is insufficient for this adjustment.');
                        }
                    }
                    $insert = $conn->prepare("INSERT INTO stores_movements (item_id,location_id,movement_type,quantity,reference_type,batch_number,expiry_date,notes,created_by) VALUES (?,?,?,?,?,?,?, ?,?)");
                    $ref = 'Stock Adjustment';
                    $insert->bind_param('iisdssssi', $itemId, $fromId, $outType, $qty, $ref, $batchValue, $expiryValue, $notes, $uid);
                    if (!$insert->execute()) throw new RuntimeException('Unable to record stock adjustment.');
                    $sourceMovement = (int)$insert->insert_id; $insert->close();
                }
                $conn->commit();
                stores_audit('central_stores_' . $action, "item_id=$itemId;qty=$qty;from=$fromId;to=$toId;movement_id=$sourceMovement");
                $message = $action === 'transfer_stock' ? 'Stock transfer recorded.' : ($action === 'return_stock' ? 'Department return recorded.' : 'Stock adjustment recorded.');
            } else {
                throw new RuntimeException('Unsupported action.');
            }
        } catch (Throwable $e) {
            if ($conn->errno || $conn->connect_errno === 0) { try { $conn->rollback(); } catch (Throwable $ignored) {} }
            error_log('Central stores workflow: ' . $e->getMessage());
            $error = $e instanceof RuntimeException ? $e->getMessage() : 'The action could not be completed. Check the input and try again.';
        }
    }
}


/*
 * A read-only cross-system catalogue lets Central Stores staff see stock that
 * already exists in the Pharmacy and Laboratory ledgers. It deliberately does
 * not merge those balances into the Central Stores movement ledger.
 */
$inventorySourceFilter = trim((string)($_GET['source'] ?? ''));
if (!in_array($inventorySourceFilter, ['Central Stores', 'Pharmacy', 'Laboratory'], true)) $inventorySourceFilter = '';
$systemInventoryRows = [];
$inventorySourceCounts = ['Central Stores'=>0, 'Pharmacy'=>0, 'Laboratory'=>0];
$hasPharmacyStock = false;
$hasLabInventory = false;
$tablesCheck = $conn->query("SHOW TABLES LIKE 'pharmacy_stock'");
$hasPharmacyStock = $tablesCheck && $tablesCheck->num_rows > 0;
$tablesCheck = $conn->query("SHOW TABLES LIKE 'lab_inventory'");
$hasLabInventory = $tablesCheck && $tablesCheck->num_rows > 0;
$systemInventorySql = "
    SELECT 'Central Stores' AS source, i.item_code AS code, i.item_name AS item_name,
           COALESCE(i.category,'General') AS category, i.unit AS unit,
           NULL AS supplier, NULL AS buying_price, NULL AS selling_price,
           COALESCE(SUM(CASE WHEN m.movement_type IN ('Opening','Receipt','Transfer In','Return','Adjustment In') THEN m.quantity ELSE -m.quantity END),0) AS quantity,
           i.reorder_level AS reorder_level,
           GROUP_CONCAT(DISTINCT NULLIF(m.batch_number,'') ORDER BY m.batch_number SEPARATOR ', ') AS batches,
           MAX(m.expiry_date) AS expiry_date, i.active AS active
    FROM stores_items i
    LEFT JOIN stores_locations main_location ON main_location.location_code='MAIN'
    LEFT JOIN stores_movements m ON m.item_id=i.id AND m.location_id=main_location.id
    WHERE i.active=1 GROUP BY i.id
";
$systemInventoryParts = [$systemInventorySql];
if ($hasPharmacyStock) {
    $systemInventoryParts[] = "SELECT 'Pharmacy' AS source, CONCAT('PH-',p.id) AS code, p.drug_name AS item_name,
        'Medicine' AS category, p.unit AS unit, p.supplier AS supplier, p.buying_price AS buying_price,
        p.selling_price AS selling_price, p.quantity AS quantity, 15 AS reorder_level,
        p.batch_no AS batches, p.expiry_date AS expiry_date, 1 AS active FROM pharmacy_stock p";
}
if ($hasLabInventory) {
    $systemInventoryParts[] = "SELECT 'Laboratory' AS source, CONCAT('LAB-',l.id) AS code, l.item_name AS item_name,
        COALESCE(l.category,'Laboratory Consumable') AS category, l.unit AS unit,
        NULL AS supplier, NULL AS buying_price, NULL AS selling_price, l.quantity AS quantity,
        l.reorder_level AS reorder_level, l.batch_no AS batches, l.expiry_date AS expiry_date, 1 AS active
        FROM lab_inventory l WHERE l.status='active'";
}
$systemInventoryError = false;
$systemInventoryResult = $conn->query(implode(" UNION ALL ", $systemInventoryParts) . " ORDER BY item_name, source");
if ($systemInventoryResult) {
    while ($inventoryRow = $systemInventoryResult->fetch_assoc()) {
        $inventoryRow['quantity'] = (float)$inventoryRow['quantity'];
        $inventoryRow['expiry_date'] = $inventoryRow['expiry_date'] ?? '';
        $inventoryRow['batches'] = $inventoryRow['batches'] ?? '';
        $inventoryRow['supplier'] = $inventoryRow['supplier'] ?? '';
        $inventoryRow['buying_price'] = $inventoryRow['buying_price'] !== null ? (float)$inventoryRow['buying_price'] : null;
        $inventoryRow['selling_price'] = $inventoryRow['selling_price'] !== null ? (float)$inventoryRow['selling_price'] : null;
        $inventoryRow['reorder_level'] = (float)($inventoryRow['reorder_level'] ?? 0);
        $systemInventoryRows[] = $inventoryRow;
        if (isset($inventorySourceCounts[$inventoryRow['source']])) $inventorySourceCounts[$inventoryRow['source']]++;
    }
} else {
    $systemInventoryError = true;
    error_log('HMS Central Stores inventory catalogue query failed: ' . $conn->error);
}

if (isset($_GET['export_inventory']) && $_GET['export_inventory'] === 'csv' && !$systemInventoryError) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="HMS_Consolidated_Stock_' . date('Y-m-d') . '.csv"');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Item Code','Item / Medicine','Source','Category','Unit','Supplier','Quantity On Hand','Buying Price','Selling Price','Stock Value','Batch / Lot','Expiry Date','Stock Status']);
    foreach ($systemInventoryRows as $row) {
        $quantity = (float)$row['quantity'];
        $sellingPrice = $row['selling_price'];
        $stockValue = $sellingPrice !== null ? $quantity * (float)$sellingPrice : '';
        $reorder = (float)$row['reorder_level'];
        $status = $quantity <= 0 ? 'Out of stock' : ($reorder > 0 && $quantity <= $reorder ? 'Low stock' : 'In stock');
        fputcsv($output, [$row['code'],$row['item_name'],$row['source'],$row['category'],$row['unit'],$row['supplier'],$quantity,$row['buying_price'] ?? '',$sellingPrice ?? '',$stockValue,$row['batches'],$row['expiry_date'],$status]);
    }
    fclose($output);
    exit;
}

/*
 * Exact-name matches across separate ledgers are review candidates only.
 * They are never merged or treated as confirmed duplicate stock records.
 */
$reconciliationGroups = [];
foreach ($systemInventoryRows as $inventoryRow) {
    $normalizedName = strtolower(trim(preg_replace('/\\s+/', ' ', (string)$inventoryRow['item_name'])));
    if ($normalizedName === '') continue;
    if (!isset($reconciliationGroups[$normalizedName])) {
        $reconciliationGroups[$normalizedName] = [
            'name' => (string)$inventoryRow['item_name'],
            'sources' => [],
            'units' => [],
            'rows' => 0,
        ];
    }
    $source = (string)$inventoryRow['source'];
    $reconciliationGroups[$normalizedName]['sources'][$source] = true;
    $unit = strtolower(trim((string)$inventoryRow['unit']));
    if ($unit !== '') $reconciliationGroups[$normalizedName]['units'][$unit] = (string)$inventoryRow['unit'];
    $reconciliationGroups[$normalizedName]['rows']++;
}
$reconciliationCandidates = [];
foreach ($reconciliationGroups as $group) {
    if (count($group['sources']) < 2) continue;
    $group['source_names'] = array_keys($group['sources']);
    $group['unit_mismatch'] = count($group['units']) > 1;
    $reconciliationCandidates[] = $group;
}
usort($reconciliationCandidates, static function ($a, $b) {
    if ($a['unit_mismatch'] !== $b['unit_mismatch']) return $a['unit_mismatch'] ? -1 : 1;
    return strcasecmp($a['name'], $b['name']);
});

$items = $conn->query("SELECT i.*,COALESCE(SUM(CASE WHEN m.location_id=(SELECT id FROM stores_locations WHERE location_code='MAIN' LIMIT 1) AND m.movement_type IN ('Opening','Receipt','Transfer In','Return','Adjustment In') THEN m.quantity WHEN m.location_id=(SELECT id FROM stores_locations WHERE location_code='MAIN' LIMIT 1) THEN -m.quantity ELSE 0 END),0) AS main_balance FROM stores_items i LEFT JOIN stores_movements m ON m.item_id=i.id WHERE i.active=1 GROUP BY i.id ORDER BY i.item_name");
$valuationSql = "
    SELECT lots.*, cost.avg_unit_cost,
           CASE WHEN cost.avg_unit_cost IS NULL THEN NULL ELSE ROUND(lots.current_balance * cost.avg_unit_cost, 2) END AS estimated_value
    FROM (
        SELECT m.item_id,m.location_id,MAX(m.batch_number) AS batch_number,MAX(m.expiry_date) AS expiry_date,
               i.item_code,i.item_name,l.location_name,
               COALESCE(SUM(CASE WHEN m.movement_type IN ('Opening','Receipt','Transfer In','Return','Adjustment In') THEN m.quantity ELSE -m.quantity END),0) AS current_balance
        FROM stores_movements m
        JOIN stores_items i ON i.id=m.item_id
        JOIN stores_locations l ON l.id=m.location_id
        GROUP BY m.item_id,m.location_id,COALESCE(m.batch_number,''),COALESCE(m.expiry_date,'1000-01-01'),i.item_code,i.item_name,l.location_name
        HAVING current_balance > 0.0005
    ) lots
    LEFT JOIN (
        SELECT item_id,COALESCE(batch_number,'') AS batch_key,COALESCE(expiry_date,'1000-01-01') AS expiry_key,
               SUM(quantity * unit_cost) / NULLIF(SUM(quantity),0) AS avg_unit_cost
        FROM stores_movements
        WHERE movement_type='Receipt' AND unit_cost IS NOT NULL AND unit_cost >= 0
        GROUP BY item_id,COALESCE(batch_number,''),COALESCE(expiry_date,'1000-01-01')
    ) cost ON cost.item_id=lots.item_id
          AND cost.batch_key=COALESCE(lots.batch_number,'')
          AND cost.expiry_key=COALESCE(lots.expiry_date,'1000-01-01')
    ORDER BY lots.item_name,lots.location_name,lots.expiry_date
";
$valuationResult = $conn->query($valuationSql);
$valuationRows=[];$valuationTotal=0.0;$uncostedQuantity=0.0;
if ($valuationResult) {
    while ($valuationRow=$valuationResult->fetch_assoc()) {
        if ($valuationRow['avg_unit_cost'] === null) $uncostedQuantity += (float)$valuationRow['current_balance'];
        else $valuationTotal += (float)$valuationRow['estimated_value'];
        $valuationRows[]=$valuationRow;
    }
}
$expiryLots = $conn->query("SELECT m.item_id,m.location_id,MAX(m.batch_number) AS batch_number,MAX(m.expiry_date) AS expiry_date,i.item_code,i.item_name,l.location_name,MAX(m.created_at) AS last_activity,COALESCE(SUM(CASE WHEN m.movement_type IN ('Opening','Receipt','Transfer In','Return','Adjustment In') THEN m.quantity ELSE -m.quantity END),0) AS current_balance FROM stores_movements m JOIN stores_items i ON i.id=m.item_id JOIN stores_locations l ON l.id=m.location_id WHERE (m.batch_number IS NOT NULL AND m.batch_number<>'') OR m.expiry_date IS NOT NULL GROUP BY m.item_id,m.location_id,COALESCE(m.batch_number,''),COALESCE(m.expiry_date,'1000-01-01'),i.item_code,i.item_name,l.location_name ORDER BY (MAX(m.expiry_date) IS NULL),MAX(m.expiry_date),i.item_name");
$expiryRows=[]; if($expiryLots) while($row=$expiryLots->fetch_assoc()) $expiryRows[]=$row;
$lotExceptionQuery = "SELECT m.item_id,m.location_id,MAX(m.batch_number) AS batch_number,MAX(m.expiry_date) AS expiry_date,
    i.item_code,i.item_name,l.location_name,MAX(m.created_at) AS last_activity,
    COALESCE(SUM(CASE WHEN m.movement_type IN ('Opening','Receipt','Transfer In','Return','Adjustment In') THEN m.quantity ELSE -m.quantity END),0) AS current_balance
    FROM stores_movements m JOIN stores_items i ON i.id=m.item_id JOIN stores_locations l ON l.id=m.location_id
    GROUP BY m.item_id,m.location_id,COALESCE(m.batch_number,''),COALESCE(m.expiry_date,'1000-01-01'),i.item_code,i.item_name,l.location_name
    HAVING current_balance < -0.0005
       OR ((MAX(m.batch_number) IS NULL OR MAX(m.batch_number)='') AND MAX(m.expiry_date) IS NULL AND current_balance > 0.0005)
       OR (MAX(m.expiry_date) IS NOT NULL AND MAX(m.expiry_date) < CURDATE() AND current_balance > 0.0005)
    ORDER BY CASE WHEN current_balance < -0.0005 THEN 0 WHEN MAX(m.expiry_date) < CURDATE() THEN 1 ELSE 2 END, i.item_name, l.location_name";
$lotExceptionResult = $conn->query($lotExceptionQuery);
$lotExceptionRows=[]; if($lotExceptionResult) while($row=$lotExceptionResult->fetch_assoc()) $lotExceptionRows[]=$row;
$locations = $conn->query("SELECT id,location_code,location_name,location_type FROM stores_locations WHERE active=1 ORDER BY location_name");
$reqs = $conn->query("SELECT r.*,l.location_name FROM stores_requisitions r LEFT JOIN stores_locations l ON l.id=r.destination_location_id ORDER BY r.created_at DESC LIMIT 100");
$countsRes = $conn->query("SELECT c.*,l.location_name FROM stores_stock_counts c JOIN stores_locations l ON l.id=c.location_id ORDER BY c.created_at DESC LIMIT 50");
$countRows = []; if ($countsRes) while ($row=$countsRes->fetch_assoc()) $countRows[]=$row;
$activeCount = null; foreach ($countRows as $countRow) if ($countRow['status']==='Counting') { $activeCount=$countRow; break; }
$activeCountLines = [];
if ($activeCount) {
    $lineRes = $conn->prepare("SELECT l.id,l.item_id,l.expected_quantity,l.counted_quantity,l.batch_number,l.expiry_date,i.item_code,i.item_name,i.unit FROM stores_stock_count_lines l JOIN stores_items i ON i.id=l.item_id WHERE l.count_id=? ORDER BY i.item_name,l.expiry_date,l.batch_number");
    $activeCountId=(int)$activeCount['id']; $lineRes->bind_param('i',$activeCountId); $lineRes->execute(); $lineResult=$lineRes->get_result();
    while($row=$lineResult->fetch_assoc()) $activeCountLines[]=$row;
    $lineRes->close();
}
$pendingCountLines = [];
foreach ($countRows as $countRow) {
    if ($countRow['status'] !== 'Submitted') continue;
    $pendingId=(int)$countRow['id'];
    $pendingStmt=$conn->prepare("SELECT l.expected_quantity,l.counted_quantity,l.variance_quantity,l.batch_number,l.expiry_date,i.item_code,i.item_name,i.unit FROM stores_stock_count_lines l JOIN stores_items i ON i.id=l.item_id WHERE l.count_id=? ORDER BY i.item_name,l.expiry_date,l.batch_number");
    $pendingStmt->bind_param('i',$pendingId); $pendingStmt->execute(); $res=$pendingStmt->get_result(); $detail=[];
    while($line=$res->fetch_assoc()) $detail[]=$line;
    $pendingStmt->close(); $countRow['lines']=$detail; $pendingCountLines[]=$countRow;
}
$lowStock = 0; $itemRows = [];
if ($items) while ($row=$items->fetch_assoc()) { if ((float)$row['main_balance'] <= (float)$row['reorder_level']) $lowStock++; $itemRows[]=$row; }
$locationRows=[]; if ($locations) while($row=$locations->fetch_assoc()) $locationRows[]=$row;
$reqRows=[]; if($reqs) while($row=$reqs->fetch_assoc()) $reqRows[]=$row;
$mainLocation = null; foreach($locationRows as $loc) if($loc['location_code']==='MAIN') $mainLocation=$loc;
?>
<?php include __DIR__.'/../includes/header.php'; ?>
<style>
@import url('https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css');
body{background:#f3f6fb;color:#243247;font-family:Inter,Segoe UI,Arial,sans-serif}
.stores-wrap{margin:0 auto;padding:0;max-width:1800px;width:100%}
.hero{background:linear-gradient(120deg,#063b73,#087bb8);color:white;border-radius:18px;padding:25px 28px;margin-bottom:22px;box-shadow:0 12px 28px #0a46751c}
.hero small{letter-spacing:1.5px;text-transform:uppercase;color:#b9e5ff;font-weight:800}
.metric{background:#fff;border:1px solid #e5ebf3;border-radius:14px;padding:17px;box-shadow:0 4px 16px #102c4c08}
.metric strong{font-size:25px;display:block}
.panel{background:#fff;border:1px solid #e5ebf3;border-radius:14px;margin-bottom:18px;overflow:hidden}
.panel-head{padding:15px 18px;border-bottom:1px solid #edf0f5;font-weight:800}
.panel-body{padding:18px}
.form-label{font-size:11px;text-transform:uppercase;letter-spacing:.5px;font-weight:800;color:#66758b}
.table th{font-size:10px;text-transform:uppercase;letter-spacing:.6px;color:#68768a;background:#f8fafc}
.table td,.table th{vertical-align:middle}
.pill{border-radius:20px;padding:5px 9px;background:#eaf4ff;color:#075b9d;font-size:11px;font-weight:800}
@media(max-width:900px){.stores-wrap{padding:0}}

/* Central Stores visual refinement — presentation only; all workflows and data remain unchanged. */
.stores-wrap{max-width:1800px;padding:4px 0 42px;color:#243247}
.stores-wrap .hero{position:relative;isolation:isolate;overflow:hidden;display:flex;flex-direction:column;justify-content:center;min-height:190px;padding:30px 34px;border:1px solid rgba(255,255,255,.16);border-radius:20px;background:linear-gradient(118deg,#092f68 0%,#075ca7 54%,#087f91 100%);box-shadow:0 14px 32px rgba(9,55,105,.16);margin:0 0 24px}
.stores-wrap .hero:after{content:"";position:absolute;z-index:-1;width:300px;height:300px;right:5%;top:-175px;border:1px solid rgba(255,255,255,.14);border-radius:50%;box-shadow:0 0 0 34px rgba(255,255,255,.035),0 0 0 72px rgba(255,255,255,.025)}
.stores-wrap .hero small{font-size:11px;letter-spacing:2px;color:#bceaff}
.stores-wrap .hero h1{font-size:clamp(27px,2.2vw,36px);letter-spacing:-.7px;color:#fff}
.stores-wrap .hero p{max-width:680px;color:rgba(255,255,255,.82);font-size:14px;line-height:1.65}
.stores-wrap .panel,.stores-wrap .metric{border:1px solid #e5ebf3;border-radius:15px;background:#fff;box-shadow:0 5px 18px rgba(31,55,85,.055)}
.stores-wrap .panel{margin-bottom:20px}
.stores-wrap .panel-head{display:flex;align-items:center;gap:10px;min-height:54px;padding:14px 19px;background:linear-gradient(180deg,#fff,#fbfcfe);border-bottom:1px solid #edf1f6;color:#183b63;font-size:14px;font-weight:800}
.stores-wrap .panel-body{padding:19px}
.stores-wrap .metric{height:100%;padding:19px 21px;position:relative;overflow:hidden}
.stores-wrap .metric:after{content:"";position:absolute;right:-22px;top:-28px;width:92px;height:92px;border-radius:50%;background:#eff6ff}
.stores-wrap .metric .small{position:relative;z-index:1;font-size:11px!important;text-transform:uppercase;letter-spacing:.65px;font-weight:800;color:#708198!important}
.stores-wrap .metric strong{position:relative;z-index:1;margin-top:7px;font-size:30px;line-height:1.2;color:#123e6b;font-weight:800}
.stores-wrap .form-label{margin-bottom:6px;font-size:10px;letter-spacing:.75px;color:#64748b}
.stores-wrap .form-control,.stores-wrap .form-select{min-height:40px;border:1px solid #dce4ee;border-radius:9px;background-color:#fff;color:#26384d;font-size:13px;box-shadow:none}
.stores-wrap .form-control:focus,.stores-wrap .form-select:focus{border-color:#4b91d1;box-shadow:0 0 0 3px rgba(39,121,196,.12)}
.stores-wrap .btn{border-radius:8px;font-weight:700}
.stores-wrap .btn-sm{padding:7px 11px;font-size:12px}
.stores-wrap .pill{display:inline-flex;align-items:center;gap:5px;border-radius:999px;padding:6px 10px;background:#edf5ff;color:#175b99;font-size:10px;font-weight:800;white-space:nowrap}
.stores-wrap .table-responsive{border:1px solid #e9eef5;border-radius:11px}
.stores-wrap .table{margin:0;font-size:12px;color:#34465b}
.stores-wrap .table thead th{position:sticky;top:0;z-index:1;padding:12px 11px;background:#f3f7fc;color:#60738b;border-bottom:1px solid #e2e9f2;font-size:9px;letter-spacing:.7px;white-space:nowrap}
.stores-wrap .table tbody td{padding:11px;border-bottom:1px solid #edf1f5;line-height:1.5}
.stores-wrap .table tbody tr:last-child td{border-bottom:0}
.stores-wrap .table tbody tr:hover{background:#f8fbff}
.stores-wrap .table td strong{color:#243f5e}
.stores-wrap #systemInventoryTable{min-width:1180px}
.stores-wrap #systemInventoryTable td:nth-child(2) .pill{background:#eef4ff;color:#245a9b}
.stores-wrap #systemInventoryTable tr[data-source="Central Stores"] td:nth-child(2) .pill{background:#e8f2ff;color:#1559a6}
.stores-wrap #systemInventoryTable tr[data-source="Pharmacy"] td:nth-child(2) .pill{background:#e8f8f1;color:#14734b}
.stores-wrap #systemInventoryTable tr[data-source="Laboratory"] td:nth-child(2) .pill{background:#fff4e5;color:#9a5b08}
.stores-wrap .alert{border:0;border-radius:10px;padding:13px 16px;font-size:13px}
.stores-wrap .text-secondary{color:#748398!important}
.stores-wrap form .btn{min-height:36px}
@media(min-width:1500px){.stores-wrap .panel-body{padding:22px}.stores-wrap .table{font-size:13px}.stores-wrap .table tbody td{padding:13px}.stores-wrap .hero{min-height:205px;padding:36px 40px}}
@media(max-width:900px){.stores-wrap{padding-bottom:28px}.stores-wrap .hero{min-height:0;padding:24px 22px;border-radius:15px}.stores-wrap .panel-body{padding:14px}.stores-wrap .panel-head{padding:13px 14px}.stores-wrap .metric{padding:15px}.stores-wrap .metric strong{font-size:26px}}
@media(max-width:575px){.stores-wrap .hero h1{font-size:25px}.stores-wrap .hero p{font-size:13px}.stores-wrap .panel-head{align-items:flex-start}.stores-wrap .panel-body{padding:11px}.stores-wrap .metric{min-height:88px}}

</style>
<?php include __DIR__.'/../includes/sidebar.php'; ?>
<div class="stores-wrap"><section class="hero"><small>Inventory control</small><h1 class="h3 fw-bold mt-2 mb-2">Central Stores</h1><p class="mb-0">A single stock ledger for receipts, departmental requisitions and controlled issues.</p></section>
<?php if($message!==''):?><div class="alert alert-success"><?=htmlspecialchars($message)?></div><?php endif;?><?php if($error!==''):?><div class="alert alert-danger"><?=htmlspecialchars($error)?></div><?php endif;?>
<div class="panel" id="central-stock-catalogue"><div class="panel-head d-flex justify-content-between align-items-center flex-wrap gap-2"><span>Consolidated Hospital Stock Catalogue</span><div class="d-flex gap-2 align-items-center"><span class="pill"><?=count($systemInventoryRows)?> item records</span><a class="btn btn-sm btn-outline-primary" href="?export_inventory=csv"><i class="fas fa-file-export me-1"></i> Export CSV</a></div></div><div class="panel-body">
<p class="small text-secondary mb-3">Central Stores, Pharmacy and Laboratory stock are searchable in one place. Pharmacy supplier and price fields are included where recorded. Each quantity remains tied to its source ledger; balances are not combined or changed by this catalogue.</p>
<div class="row g-2 mb-3">
<div class="col-md-4"><input class="form-control" id="systemInventorySearch" type="search" placeholder="Search item, code, supplier, category or batch" aria-label="Search hospital inventory"></div>
<div class="col-md-3"><select class="form-select" id="systemInventorySource" aria-label="Filter inventory source"><option value="" <?= $inventorySourceFilter === '' ? 'selected' : '' ?>>All inventory sources</option><option <?= $inventorySourceFilter === 'Central Stores' ? 'selected' : '' ?>>Central Stores</option><option <?= $inventorySourceFilter === 'Pharmacy' ? 'selected' : '' ?>>Pharmacy</option><option <?= $inventorySourceFilter === 'Laboratory' ? 'selected' : '' ?>>Laboratory</option></select></div>
<div class="col-md-5 d-flex flex-wrap gap-2 align-items-center"><span class="pill">Central Stores: <?=$inventorySourceCounts['Central Stores']?></span><span class="pill">Pharmacy: <?=$inventorySourceCounts['Pharmacy']?></span><span class="pill">Laboratory: <?=$inventorySourceCounts['Laboratory']?></span></div>
</div>
<div class="table-responsive"><table class="table table-sm" id="systemInventoryTable"><thead><tr><th>Item / Medicine</th><th>Source</th><th>Category</th><th>Unit</th><th>Supplier</th><th>On Hand</th><th>Buying Price</th><th>Selling Price</th><th>Stock Value</th><th>Batch / Lot</th><th>Expiry</th><th>Stock Status</th></tr></thead><tbody>
<?php foreach($systemInventoryRows as $inventoryRow): $qty=(float)$inventoryRow['quantity']; $reorder=(float)$inventoryRow['reorder_level']; $expiryText=$inventoryRow['expiry_date']; $expiryStatus='—'; if($expiryText!==''){ $expiryTimestamp=strtotime($expiryText); if($expiryTimestamp!==false){ $daysToExpiry=(int)floor(($expiryTimestamp-strtotime(date('Y-m-d')))/86400); $expiryStatus=$daysToExpiry<0?'Expired':($daysToExpiry<=30?'Expires soon':'In date'); } } $stockStatus=$qty<=0?'Out of stock':($reorder>0 && $qty<=$reorder?'Low stock':'In stock'); ?><tr data-source="<?=htmlspecialchars($inventoryRow['source'])?>" data-search="<?=htmlspecialchars(strtolower($inventoryRow['item_name'].' '.$inventoryRow['code'].' '.$inventoryRow['supplier'].' '.$inventoryRow['category'].' '.$inventoryRow['batches'].' '.$stockStatus.' '.$expiryStatus))?>"><td><strong><?=htmlspecialchars($inventoryRow['item_name'])?></strong><br><small class="text-secondary"><?=htmlspecialchars($inventoryRow['code'])?></small></td><td><span class="pill"><?=htmlspecialchars($inventoryRow['source'])?></span></td><td><?=htmlspecialchars($inventoryRow['category'])?></td><td><?=htmlspecialchars($inventoryRow['unit'])?></td><td><?=htmlspecialchars($inventoryRow['supplier']!==''?$inventoryRow['supplier']:'—')?></td><td class="<?=($qty<=0?'text-danger fw-bold':($stockStatus==='Low stock'?'text-warning fw-bold':''))?>"><?=number_format($qty,3)?></td><td><?= $inventoryRow['buying_price'] !== null ? number_format((float)$inventoryRow['buying_price'],2) : '—' ?></td><td><?= $inventoryRow['selling_price'] !== null ? number_format((float)$inventoryRow['selling_price'],2) : '—' ?></td><td><?= $inventoryRow['selling_price'] !== null ? number_format($qty*(float)$inventoryRow['selling_price'],2) : '—' ?></td><td><?=htmlspecialchars($inventoryRow['batches']!==''?$inventoryRow['batches']:'—')?></td><td><?=htmlspecialchars($expiryText!==''?$expiryText:'—')?><br><small class="<?=($expiryStatus==='Expired'?'text-danger':($expiryStatus==='Expires soon'?'text-warning':''))?>"><?=htmlspecialchars($expiryStatus)?></small></td><td><span class="pill <?=($stockStatus==='Out of stock'?'text-danger':($stockStatus==='Low stock'?'text-warning':''))?>"><?=htmlspecialchars($stockStatus)?></span></td></tr><?php endforeach;?>
<?php if(!$systemInventoryRows):?><tr><td colspan="12" class="text-center text-secondary py-3">No inventory records were found in the available stock tables.</td></tr><?php endif;?>
<tr id="systemInventoryNoMatches" hidden><td colspan="12" class="text-center text-secondary py-3">No items match your search.</td></tr>
</tbody></table></div></div></div>
<script>
(function(){
 const search=document.getElementById('systemInventorySearch');
 const source=document.getElementById('systemInventorySource');
 const table=document.getElementById('systemInventoryTable');
 const empty=document.getElementById('systemInventoryNoMatches');
 if(!search||!source||!table||!empty)return;
 function filterRows(){
  const term=search.value.trim().toLowerCase();
  let visible=0;
  table.querySelectorAll('tbody tr[data-source]').forEach(function(row){
   const matchText=(row.getAttribute('data-search')||'').includes(term);
   const matchSource=!source.value||row.getAttribute('data-source')===source.value;
   row.hidden=!(matchText&&matchSource);
   if(!row.hidden)visible++;
  });
  empty.hidden=visible!==0;
 }
 search.addEventListener('input',filterRows);
 source.addEventListener('change',filterRows);
 filterRows();
})();
</script>
<?php if($systemInventoryError): ?><div class="alert alert-danger" role="alert">The consolidated inventory catalogue could not be loaded. Please check the application error log; no inventory changes were made.</div><?php endif; ?>
<div class="panel mb-4"><div class="panel-head d-flex justify-content-between align-items-center flex-wrap gap-2"><span>Cross-Ledger Reconciliation Preview</span><span class="pill"><?=count($reconciliationCandidates)?> review candidates</span></div><div class="panel-body">
<p class="small text-secondary mb-3">Exact item-name matches found in more than one inventory source are listed for staff review. A match is not proof of a duplicate: different batches and departmental stock can be legitimate. Nothing is merged or adjusted here.</p>
<?php if(!$reconciliationCandidates): ?><div class="text-secondary small">No exact-name cross-ledger candidates were found in the available inventory records.</div><?php else: ?>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Item name</th><th>Sources</th><th>Unit review</th><th>Records</th><th>Review status</th></tr></thead><tbody>
<?php foreach($reconciliationCandidates as $candidate): ?><tr><td><strong><?=htmlspecialchars($candidate['name'])?></strong></td><td><?=htmlspecialchars(implode(', ', $candidate['source_names']))?></td><td><?php if($candidate['unit_mismatch']): ?><span class="text-danger fw-bold">Possible unit mismatch</span><br><small><?=htmlspecialchars(implode(' / ', array_values($candidate['units'])))?></small><?php else: ?><span class="text-secondary">Unit names match</span><?php endif; ?></td><td><?= (int)$candidate['rows'] ?></td><td><span class="pill">Manual review required</span></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></div></div>
<div class="row g-3 mb-4"><div class="col-md-4"><div class="metric"><span class="text-secondary small">Active stock items</span><strong><?=count($itemRows)?></strong></div></div><div class="col-md-4"><div class="metric"><span class="text-secondary small">Items at/below reorder level</span><strong><?= $lowStock ?></strong></div></div><div class="col-md-4"><div class="metric"><span class="text-secondary small">Open requisitions</span><strong><?=count(array_filter($reqRows,fn($r)=>in_array($r['status'],['Submitted','Approved','Partially Issued'],true)))?></strong></div></div></div>
<div class="row g-3"><div class="col-xl-6">
<div class="panel"><div class="panel-head">Stock Item Register</div><div class="panel-body"><?php if($canCreate):?><form method="post" class="row g-2 mb-3"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf)?>"><input type="hidden" name="action" value="add_item"><div class="col-md-4"><label class="form-label">Item Code</label><input class="form-control" name="item_code" required maxlength="60"></div><div class="col-md-8"><label class="form-label">Item Name</label><input class="form-control" name="item_name" required maxlength="180"></div><div class="col-md-4"><label class="form-label">Category</label><input class="form-control" name="category"></div><div class="col-md-4"><label class="form-label">Unit</label><input class="form-control" name="unit" value="Each" required></div><div class="col-md-4"><label class="form-label">Reorder Level</label><input class="form-control" type="number" min="0" step=".001" name="reorder_level" value="0"></div><div class="col-12"><button class="btn btn-primary btn-sm"><i class="fa fa-plus me-1"></i>Add Item</button></div></form><?php endif;?><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Item</th><th>Unit</th><th>Main Store</th><th>Reorder</th></tr></thead><tbody><?php foreach($itemRows as $it):?><tr><td><strong><?=htmlspecialchars($it['item_name'])?></strong><br><small class="text-secondary"><?=htmlspecialchars($it['item_code'])?><?= $it['category']?' · '.htmlspecialchars($it['category']):'' ?></small></td><td><?=htmlspecialchars($it['unit'])?></td><td><?=number_format((float)$it['main_balance'],3)?></td><td><?=number_format((float)$it['reorder_level'],3)?></td></tr><?php endforeach;?><?php if(!$itemRows):?><tr><td colspan="4" class="text-center text-secondary py-3">No stock items registered yet.</td></tr><?php endif;?></tbody></table></div></div></div>
<div class="panel"><div class="panel-head">Record Stock Receipt</div><div class="panel-body"><?php if($canCreate):?><form method="post" class="row g-2"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf)?>"><input type="hidden" name="action" value="receive"><div class="col-md-6"><label class="form-label">Item</label><select class="form-select" name="item_id" required><option value="">Select item</option><?php foreach($itemRows as $it):?><option value="<?=$it['id']?>"><?=htmlspecialchars($it['item_code'].' — '.$it['item_name'])?></option><?php endforeach;?></select></div><div class="col-md-6"><label class="form-label">Location</label><select class="form-select" name="location_id" required><?php foreach($locationRows as $loc):?><option value="<?=$loc['id']?>"><?=htmlspecialchars($loc['location_name'])?></option><?php endforeach;?></select></div><div class="col-md-4"><label class="form-label">Quantity</label><input class="form-control" type="number" min=".001" step=".001" name="quantity" required></div><div class="col-md-4"><label class="form-label">Batch / Lot</label><input class="form-control" name="batch_number"></div><div class="col-md-4"><label class="form-label">Expiry</label><input class="form-control" type="date" name="expiry_date"></div><div class="col-12"><label class="form-label">Notes / GRN Reference</label><input class="form-control" name="notes"></div><div class="col-12"><button class="btn btn-primary btn-sm">Record Receipt</button></div></form><?php else:?><p class="text-secondary mb-0">You do not have permission to receive stock.</p><?php endif;?></div></div>
</div><div class="col-xl-6">
<div class="panel"><div class="panel-head">Stock Movement Controls</div><div class="panel-body">
<?php if($canCreate || $canApprove):?>
<form method="post" class="row g-2">
<input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf)?>">
<div class="col-md-6"><label class="form-label">Movement</label><select class="form-select" name="action" required><option value="transfer_stock">Transfer between locations</option><option value="return_stock">Department return to stock</option><?php if($canApprove):?><option value="adjust_stock">Approved stock adjustment</option><?php endif;?></select></div>
<div class="col-md-6"><label class="form-label">Item</label><select class="form-select" name="movement_item_id" required><option value="">Select item</option><?php foreach($itemRows as $it):?><option value="<?=$it['id']?>"><?=htmlspecialchars($it['item_code'].' — '.$it['item_name'])?></option><?php endforeach;?></select></div>
<div class="col-md-6"><label class="form-label">Source / Return Location</label><select class="form-select" name="from_location_id" required><?php foreach($locationRows as $loc):?><option value="<?=$loc['id']?>"><?=htmlspecialchars($loc['location_name'])?></option><?php endforeach;?></select></div>
<div class="col-md-6"><label class="form-label">Destination (transfers only)</label><select class="form-select" name="to_location_id"><option value="">Select destination</option><?php foreach($locationRows as $loc):?><option value="<?=$loc['id']?>"><?=htmlspecialchars($loc['location_name'])?></option><?php endforeach;?></select></div>
<div class="col-md-4"><label class="form-label">Quantity</label><input class="form-control" type="number" min=".001" step=".001" name="movement_quantity" required></div>
<div class="col-md-4"><label class="form-label">Adjustment direction</label><select class="form-select" name="adjustment_direction"><option value="in">Increase</option><option value="out">Decrease</option></select></div>
<div class="col-md-4"><label class="form-label">Batch / Lot</label><input class="form-control" name="movement_batch_number" maxlength="100"></div>
<div class="col-md-4"><label class="form-label">Expiry</label><input class="form-control" type="date" name="movement_expiry_date"></div>
<div class="col-md-4 d-flex align-items-end"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="movement_untracked" name="movement_untracked" value="1"><label class="form-check-label small" for="movement_untracked">Untracked / legacy stock</label></div></div>
<div class="col-12"><label class="form-label">Reason / Reference</label><input class="form-control" name="movement_notes" maxlength="500" required></div>
<div class="col-12"><button class="btn btn-primary btn-sm">Record Movement</button></div>
</form>
<?php else:?><p class="text-secondary mb-0">You do not have permission to record stock movements.</p><?php endif;?>
</div></div>
<div class="panel"><div class="panel-head">Department Requisition</div><div class="panel-body"><?php if($canCreate):?><form method="post" class="row g-2"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf)?>"><input type="hidden" name="action" value="create_requisition"><div class="col-md-6"><label class="form-label">Requesting Department</label><input class="form-control" name="department" required placeholder="e.g. Ward A"></div><div class="col-md-6"><label class="form-label">Destination</label><select class="form-select" name="destination_location_id" required><?php foreach($locationRows as $loc):?><option value="<?=$loc['id']?>"><?=htmlspecialchars($loc['location_name'])?></option><?php endforeach;?></select></div><div class="col-12"><label class="form-label">Requested Items</label><div class="row g-2"><?php for($line=0;$line<4;$line++):?><div class="col-md-8"><select class="form-select" name="req_item_id[]" <?=$line===0?'required':''?>><option value=""><?=$line===0?'Select item (required)':'Add another item (optional)'?></option><?php foreach($itemRows as $it):?><option value="<?=$it['id']?>"><?=htmlspecialchars($it['item_code'].' — '.$it['item_name'])?></option><?php endforeach;?></select></div><div class="col-md-4"><input class="form-control" type="number" min=".001" step=".001" name="req_quantity[]" placeholder="Quantity <?=$line+1?>" <?=$line===0?'required':''?>></div><?php endfor;?></div><small class="text-secondary">Add up to four different items in one requisition. Leave unused lines blank.</small></div><div class="col-12"><label class="form-label">Reason / Notes</label><input class="form-control" name="request_notes"></div><div class="col-12"><button class="btn btn-primary btn-sm">Submit Requisition</button></div></form><?php endif;?></div></div>
<div class="panel"><div class="panel-head">Physical Stock Counts & Variance Approval</div><div class="panel-body">
<?php if($canCreate && !$activeCount):?><form method="post" class="row g-2 mb-3"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf)?>"><input type="hidden" name="action" value="create_stock_count"><div class="col-md-5"><label class="form-label">Location to Count</label><select class="form-select" name="count_location_id" required><option value="">Select location</option><?php foreach($locationRows as $loc):?><option value="<?=$loc['id']?>"><?=htmlspecialchars($loc['location_name'])?></option><?php endforeach;?></select></div><div class="col-md-5"><label class="form-label">Count Notes</label><input class="form-control" name="count_notes" maxlength="500" placeholder="Count team / reason"></div><div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary btn-sm">Start Count</button></div></form><?php elseif($activeCount):?><div class="alert alert-info">Open count <strong><?=htmlspecialchars($activeCount['count_number'])?></strong> at <?=htmlspecialchars($activeCount['location_name'])?>. Enter actual physical quantities for every listed batch/expiry group, including untracked and zero-stock lots.</div><?php endif;?>
<?php if($activeCount && $canEdit):?><form method="post"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf)?>"><input type="hidden" name="action" value="submit_stock_count"><input type="hidden" name="count_id" value="<?=$activeCount['id']?>"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Item</th><th>Batch / Expiry</th><th>System Qty</th><th>Physical Qty</th></tr></thead><tbody><?php foreach($activeCountLines as $line):?><tr><td><?=htmlspecialchars($line['item_code'].' — '.$line['item_name'])?> <small class="text-secondary">(<?=htmlspecialchars($line['unit'])?>)</small></td><td><?=htmlspecialchars($line['batch_number']?:'Untracked')?> / <?=htmlspecialchars($line['expiry_date']?:'No expiry')?></td><td><?=number_format((float)$line['expected_quantity'],3)?></td><td><input class="form-control form-control-sm" type="number" min="0" step=".001" name="counted_quantity[<?=$line['id']?>]" value="<?=htmlspecialchars((string)($line['counted_quantity']??''))?>" required></td></tr><?php endforeach;?></tbody></table></div><button class="btn btn-primary btn-sm" onclick="return confirm('Submit this completed count for approval? You cannot edit it after submission.')">Submit Count for Approval</button></form><?php elseif($activeCount):?><p class="text-secondary">You do not have edit permission to enter physical counts.</p><?php endif;?>
<?php if($canApprove && $pendingCountLines):?><h6 class="fw-bold mt-4">Counts Awaiting Approval</h6><?php foreach($pendingCountLines as $pending):?><div class="border rounded p-3 mb-3"><div class="d-flex justify-content-between flex-wrap gap-2"><strong><?=htmlspecialchars($pending['count_number'])?> · <?=htmlspecialchars($pending['location_name'])?></strong><span class="pill">Submitted</span></div><div class="table-responsive mt-2"><table class="table table-sm"><thead><tr><th>Item</th><th>Batch / Expiry</th><th>System</th><th>Counted</th><th>Variance</th></tr></thead><tbody><?php foreach($pending['lines'] as $line):$variance=(float)$line['variance_quantity'];?><tr><td><?=htmlspecialchars($line['item_code'].' — '.$line['item_name'])?></td><td><?=htmlspecialchars($line['batch_number']?:'Untracked')?> / <?=htmlspecialchars($line['expiry_date']?:'No expiry')?></td><td><?=number_format((float)$line['expected_quantity'],3)?></td><td><?=number_format((float)$line['counted_quantity'],3)?></td><td class="<?=$variance<0?'text-danger':($variance>0?'text-success':'')?>"><?=number_format($variance,3)?></td></tr><?php endforeach;?></tbody></table></div><form method="post" class="d-flex gap-2 flex-wrap"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf)?>"><input type="hidden" name="action" value="decide_stock_count"><input type="hidden" name="count_id" value="<?=$pending['id']?>"><input class="form-control form-control-sm" name="decision_notes" maxlength="500" placeholder="Approval / rejection reason"><button class="btn btn-success btn-sm" name="decision" value="Approved" onclick="return confirm('Approve variances and post stock adjustments to the ledger?')">Approve & Post Variances</button><button class="btn btn-outline-danger btn-sm" name="decision" value="Rejected" onclick="return confirm('Reject this count without changing stock balances?')">Reject</button></form></div><?php endforeach;?><?php endif;?>
<div class="table-responsive mt-3"><table class="table table-sm"><thead><tr><th>Count</th><th>Location</th><th>Status</th><th>Created</th></tr></thead><tbody><?php foreach($countRows as $cr):?><tr><td><?=htmlspecialchars($cr['count_number'])?></td><td><?=htmlspecialchars($cr['location_name'])?></td><td><span class="pill"><?=htmlspecialchars($cr['status'])?></span></td><td><?=htmlspecialchars($cr['created_at'])?></td></tr><?php endforeach;?><?php if(!$countRows):?><tr><td colspan="4" class="text-center text-secondary">No physical counts have been started.</td></tr><?php endif;?></tbody></table></div></div></div>
<div class="panel"><div class="panel-head">Lot Reconciliation Queue <span class="pill ms-2"><?=count($lotExceptionRows)?> exception(s)</span></div><div class="panel-body">
<p class="small text-secondary">Review untracked on-hand stock, positive balances past expiry, and negative lot balances. Untracked rows may reflect legacy stock movements; reconcile them against physical counts and source documents before relying on lot-level availability.</p>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Issue</th><th>Item</th><th>Location</th><th>Batch / Expiry</th><th>On Hand</th><th>Last Activity</th></tr></thead><tbody>
<?php foreach($lotExceptionRows as $lotIssue):
$issueBatch=(string)($lotIssue['batch_number']??'');$issueExpiry=(string)($lotIssue['expiry_date']??'');$issueBalance=(float)$lotIssue['current_balance'];
$issueLabel=$issueBalance < -0.0005?'Negative lot balance':(($issueExpiry!=='' && $issueExpiry<date('Y-m-d') && $issueBalance>0)?'Expired stock on hand':(($issueBatch==='' && $issueExpiry==='')?'Untracked stock on hand':'Reconciliation required'));
$issueClass=$issueBalance < -0.0005?'text-danger fw-bold':(($issueLabel==='Expired stock on hand')?'text-warning fw-bold':'text-secondary fw-bold');
?>
<tr><td class="<?=$issueClass?>"><?=htmlspecialchars($issueLabel)?></td><td><strong><?=htmlspecialchars($lotIssue['item_name'])?></strong><br><small class="text-secondary"><?=htmlspecialchars($lotIssue['item_code'])?></small></td><td><?=htmlspecialchars($lotIssue['location_name'])?></td><td><?=htmlspecialchars($issueBatch!==''?$issueBatch:'Untracked')?> / <?=htmlspecialchars($issueExpiry!==''?$issueExpiry:'No expiry')?></td><td class="<?=$issueBalance<0?'text-danger fw-bold':''?>"><?=number_format($issueBalance,3)?></td><td><?=htmlspecialchars($lotIssue['last_activity'])?></td></tr>
<?php endforeach;?><?php if(!$lotExceptionRows):?><tr><td colspan="6" class="text-center text-success py-3">No lot-level reconciliation exceptions detected in recorded movements.</td></tr><?php endif;?>
</tbody></table></div></div></div>
<div class="panel"><div class="panel-head">Batch & Expiry Register</div><div class="panel-body">
<p class="small text-secondary">This register calculates current batch/expiry balance from signed stock movements. Historical movements recorded without lot details remain in the separate untracked balance and should be reconciled during physical counts.</p>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Item</th><th>Location</th><th>Batch / Lot</th><th>Expiry</th><th>Expiry Status</th><th>On Hand</th><th>Last Activity</th></tr></thead><tbody>
<?php foreach($expiryRows as $lot):$expiryText=(string)($lot['expiry_date']??'');$expiryTs=$expiryText!==''?strtotime($expiryText):false;$daysLeft=$expiryTs!==false?(int)floor(($expiryTs-strtotime(date('Y-m-d')))/86400):null;$expiryStatus=$daysLeft===null?'No expiry recorded':($daysLeft<0?'Expired':($daysLeft<=30?'Expires within 30 days':($daysLeft<=90?'Expires within 90 days':'In date')));$statusClass=$daysLeft!==null&&$daysLeft<0?'text-danger fw-bold':($daysLeft!==null&&$daysLeft<=30?'text-warning fw-bold':'text-success');?> 
<tr><td><strong><?=htmlspecialchars($lot['item_name'])?></strong><br><small class="text-secondary"><?=htmlspecialchars($lot['item_code'])?></small></td><td><?=htmlspecialchars($lot['location_name'])?></td><td><?=htmlspecialchars($lot['batch_number']?:'—')?></td><td><?=htmlspecialchars($expiryText?:'—')?></td><td class="<?=$statusClass?>"><?=htmlspecialchars($expiryStatus)?></td><td><?=number_format((float)$lot['current_balance'],3)?></td><td><?=htmlspecialchars($lot['last_activity'])?></td></tr>
<?php endforeach;?><?php if(!$expiryRows):?><tr><td colspan="7" class="text-center text-secondary">No batch or expiry information recorded yet.</td></tr><?php endif;?>
</tbody></table></div></div></div>
<div class="panel"><div class="panel-head">Central Stores Valuation (weighted-average receipt cost)</div><div class="panel-body">
<div class="row mb-3">
<div class="col-md-6"><div class="alert alert-info mb-2"><strong>Costed on-hand value:</strong> KES <?=number_format($valuationTotal,2)?> <small class="d-block">Estimated from recorded GRN receipt costs and current lot balances.</small></div></div>
<div class="col-md-6"><div class="alert <?= $uncostedQuantity>0.0005?'alert-warning':'alert-success' ?> mb-2"><strong>Positive stock without a recorded receipt cost:</strong> <?=number_format($uncostedQuantity,3)?> units <small class="d-block">Reconcile legacy/manual receipts before treating the valuation as complete.</small></div></div>
</div>
<div class="table-responsive"><table class="table table-sm table-hover"><thead><tr><th>Item</th><th>Location</th><th>Batch</th><th>Expiry</th><th class="text-right">On hand</th><th class="text-right">Avg. unit cost</th><th class="text-right">Estimated value</th><th>Cost status</th></tr></thead><tbody>
<?php foreach($valuationRows as $vr): ?><tr><td><?=htmlspecialchars($vr['item_code'].' — '.$vr['item_name'])?></td><td><?=htmlspecialchars($vr['location_name'])?></td><td><?=htmlspecialchars($vr['batch_number']??'Untracked')?></td><td><?=htmlspecialchars($vr['expiry_date']??'—')?></td><td class="text-right"><?=number_format((float)$vr['current_balance'],3)?></td><td class="text-right"><?=$vr['avg_unit_cost']===null?'—':'KES '.number_format((float)$vr['avg_unit_cost'],2)?></td><td class="text-right"><?=$vr['estimated_value']===null?'—':'KES '.number_format((float)$vr['estimated_value'],2)?></td><td><?=$vr['avg_unit_cost']===null?'<span class="pill">Cost missing</span>':'<span class="pill">Estimated</span>'?></td></tr><?php endforeach; ?>
<?php if(!$valuationRows): ?><tr><td colspan="8" class="text-center text-muted">No positive Central Stores balances to value.</td></tr><?php endif; ?>
</tbody></table></div><small class="text-muted">This report uses weighted-average cost from purchase-order GRN receipts for the same item/batch/expiry. It deliberately does not invent costs for opening balances, manual receipts or historical lots without cost evidence. Reconcile these exceptions and verify accounting totals before relying on it as a financial stock valuation.</small>
</div></div>
<div class="panel"><div class="panel-head">Recent Stock Ledger</div><div class="panel-body"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Date</th><th>Item</th><th>Location</th><th>Movement</th><th>Qty</th><th>Reference / Notes</th><th>Recorded By</th></tr></thead><tbody>
<?php $ledger=$conn->query("SELECT m.*,i.item_code,i.item_name,l.location_name,u.full_name FROM stores_movements m JOIN stores_items i ON i.id=m.item_id JOIN stores_locations l ON l.id=m.location_id LEFT JOIN users u ON u.id=m.created_by ORDER BY m.created_at DESC,m.id DESC LIMIT 100"); if($ledger): while($mv=$ledger->fetch_assoc()):?>
<tr><td><?=htmlspecialchars($mv['created_at'])?></td><td><?=htmlspecialchars($mv['item_code'].' — '.$mv['item_name'])?></td><td><?=htmlspecialchars($mv['location_name'])?></td><td><span class="pill"><?=htmlspecialchars($mv['movement_type'])?></span></td><td><?=number_format((float)$mv['quantity'],3)?></td><td><?=htmlspecialchars(trim(($mv['reference_type']??'').' '.($mv['reference_id']??'').' '.($mv['notes']??'')))?></td><td><?=htmlspecialchars($mv['full_name']??'System')?></td></tr>
<?php endwhile; endif;?>
</tbody></table></div></div></div>
<div class="panel"><div class="panel-head">Requisition Queue</div><div class="panel-body"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Requisition</th><th>Department / Destination</th><th>Status</th><th>Action</th></tr></thead><tbody><?php foreach($reqRows as $rq):?><tr><td><strong><?=htmlspecialchars($rq['requisition_number'])?></strong><br><small><?=htmlspecialchars($rq['created_at'])?></small></td><td><?=htmlspecialchars($rq['requesting_department'])?><br><small class="text-secondary"><?=htmlspecialchars($rq['location_name']??'—')?></small></td><td><span class="pill"><?=htmlspecialchars($rq['status'])?></span></td><td><?php if($canApprove && $rq['status']==='Submitted'):?><form method="post" class="d-flex gap-1 mb-1"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf)?>"><input type="hidden" name="action" value="approve_requisition"><input type="hidden" name="requisition_id" value="<?=$rq['id']?>"><button class="btn btn-success btn-sm" name="decision" value="Approved">Approve</button><button class="btn btn-outline-danger btn-sm" name="decision" value="Rejected">Reject</button></form><?php endif;?><?php if($canApprove && in_array($rq['status'],['Approved','Partially Issued'],true)):?><form method="post"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf)?>"><input type="hidden" name="action" value="issue_requisition"><input type="hidden" name="requisition_id" value="<?=$rq['id']?>"><button class="btn btn-primary btn-sm">Issue Stock</button></form><?php endif;?></td></tr><?php endforeach;?><?php if(!$reqRows):?><tr><td colspan="4" class="text-center text-secondary py-3">No requisitions yet.</td></tr><?php endif;?></tbody></table></div></div></div>
</div></div></div>
<?php include __DIR__.'/../includes/footer.php'; ?>
