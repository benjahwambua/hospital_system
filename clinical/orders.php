<style>
.orders-page{padding:28px 24px 40px;background:#f5f7fb;min-height:calc(100vh - 72px)}
.orders-shell{max-width:1500px;margin:0 auto}
.orders-hero{background:linear-gradient(135deg,#063b73,#075b9d);color:#fff;border-radius:18px;padding:24px 28px;margin-bottom:20px;display:flex;justify-content:space-between;align-items:center;gap:16px;box-shadow:0 4px 18px rgba(31,45,61,.08)}
.orders-hero h1{margin:3px 0 5px;color:#fff;font-size:26px;font-weight:800}.orders-hero p{margin:0;color:rgba(255,255,255,.8);font-size:13px}.orders-kicker{text-transform:uppercase;letter-spacing:1.5px;font-size:10px;font-weight:800;color:#bfe8ff}
.orders-nav{display:flex;gap:8px;flex-wrap:wrap}.orders-nav a{border-radius:8px;font-weight:700}
/* HMS operational page styling */
.main-content{background:#f5f7fb;min-height:calc(100vh - 72px)}
.main-content>.container-fluid{max-width:1500px}
.main-content .card{border:1px solid #e5eaf1;border-radius:14px;box-shadow:0 4px 18px rgba(31,45,61,.05);overflow:hidden}
.main-content .card-header{background:#fff;border-bottom:1px solid #edf0f5;color:#25324a}
.main-content .table thead th{background:#f8fafc;border-top:0;color:#667085;font-size:11px;text-transform:uppercase;letter-spacing:.35px}
.main-content .table td{border-color:#edf0f5;vertical-align:middle}
.main-content .table tbody tr:hover{background:#f8fbff}
.main-content .form-control{border-color:#d7dee8;border-radius:9px}
.main-content .form-control:focus{border-color:#075b9d;box-shadow:0 0 0 3px rgba(7,91,157,.08)}
.main-content .btn{border-radius:8px;font-weight:700}
</style>
<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../helpers/billing.php';
require_once __DIR__ . '/../includes/auth.php';
require_login();
require_module_access($conn, 'clinical', 'create');


if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrfToken = $_SESSION['csrf_token'];
$patientId = (int)($_GET['patient_id'] ?? $_POST['patient_id'] ?? 0);
$visitId = (int)($_GET['visit_id'] ?? $_POST['visit_id'] ?? 0);
$message = '';

if ($patientId <= 0) {
    // Orders & Referrals is an operational page in its own right. Do not send
    // users back to Patient List; let them select the patient here.
    $searchPatient = trim((string)($_GET['search'] ?? ''));
    $patientRows = [];
    if ($searchPatient !== '') {
        $like = '%' . $searchPatient . '%';
        $ps = $conn->prepare("SELECT id, full_name, patient_number, phone FROM patients WHERE full_name LIKE ? OR patient_number LIKE ? OR phone LIKE ? ORDER BY id DESC LIMIT 50");
        $ps->bind_param('sss', $like, $like, $like);
    } else {
        $ps = $conn->prepare("SELECT id, full_name, patient_number, phone FROM patients ORDER BY id DESC LIMIT 50");
    }
    $ps->execute();
    $patientResult = $ps->get_result();
    while ($row = $patientResult->fetch_assoc()) $patientRows[] = $row;
    $ps->close();

    include __DIR__.'/../includes/header.php';
    include __DIR__.'/../includes/sidebar.php';
    ?>
    <div class="orders-page">
        <div class="orders-shell">
            <div class="orders-hero">
                <div>
                    <div class="orders-kicker">Clinical</div>
                    <h1>Orders &amp; Referrals</h1>
                    <p>Select a patient to place Laboratory, Radiology or Pharmacy orders.</p>
                </div>
            </div>
            <div class="card shadow-sm">
                <div class="card-body p-4">
                    <form method="get" class="row align-items-end mb-4">
                        <div class="col-md-9 mb-2 mb-md-0">
                            <label class="font-weight-bold">Find Patient</label>
                            <input type="text" name="search" value="<?=htmlspecialchars($searchPatient)?>" class="form-control" placeholder="Search by patient name, patient number or phone number">
                        </div>
                        <div class="col-md-3">
                            <button class="btn btn-primary btn-block"><i class="fas fa-search"></i> Search Patient</button>
                        </div>
                    </form>
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="mb-0 font-weight-bold">Select Patient</h5>
                        <span class="text-muted small"><?=count($patientRows)?> patient(s) shown</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead><tr><th>Patient</th><th>Patient Number</th><th>Phone</th><th class="text-right">Action</th></tr></thead>
                            <tbody>
                            <?php if ($patientRows): foreach ($patientRows as $row): ?>
                                <tr>
                                    <td><strong><?=htmlspecialchars($row['full_name'])?></strong></td>
                                    <td><?=htmlspecialchars($row['patient_number'])?></td>
                                    <td><?=htmlspecialchars($row['phone'] ?? '')?></td>
                                    <td class="text-right"><a class="btn btn-sm btn-primary" href="orders.php?patient_id=<?=(int)$row['id']?>"><i class="fas fa-arrow-right"></i> Open Orders</a></td>
                                </tr>
                            <?php endforeach; else: ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">No patients found.</td></tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
    include __DIR__.'/../includes/footer.php';
    exit;
}
if ($visitId <= 0) $visitId = get_or_create_current_visit($conn, $patientId);

$p = $conn->prepare("SELECT id, full_name, patient_number FROM patients WHERE id=? LIMIT 1");
$p->bind_param('i',$patientId); $p->execute(); $patient=$p->get_result()->fetch_assoc(); $p->close();
if (!$patient) die('Patient not found.');

$v = $conn->prepare("SELECT * FROM visits WHERE id=? AND patient_id=? LIMIT 1");
if ($v) { $v->bind_param('ii',$visitId,$patientId); $v->execute(); $visit=$v->get_result()->fetch_assoc(); $v->close(); }
if (!$visit) die('Visit not found.');

if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['place_order'])) {
    $invoiceId = null;
    if (($visit['status'] ?? '') === 'Completed') {
        $message = 'This visit is already completed. Start a new visit before placing additional orders.';
    } elseif (!hash_equals($csrfToken, $_POST['csrf_token'] ?? '')) {
        $message = 'Invalid security token.';
    } else {
        $type = strtolower(trim($_POST['order_type'] ?? ''));
        try {
            $conn->begin_transaction();
            if (in_array($type,['lab','radiology'],true)) {
                $serviceId=(int)($_POST['service_id'] ?? 0);
                $s=$conn->prepare("SELECT id,service_name,category FROM services_master WHERE id=? AND active=1 AND category=? LIMIT 1");
                if (!$s) throw new Exception('Unable to load service.');
                $s->bind_param('is',$serviceId,$type); $s->execute(); $service=$s->get_result()->fetch_assoc(); $s->close();
                if (!$service) throw new Exception('Select a valid service.');
                // Prevent duplicate clinical orders and duplicate billing lines within the same visit.
                $dup=$conn->prepare("SELECT id FROM patient_services WHERE patient_id=? AND service_id=? AND visit_id=? AND status <> 'Cancelled' LIMIT 1");
                if (!$dup) throw new Exception('Unable to check for an existing order.');
                $dup->bind_param('iii',$patientId,$serviceId,$visitId);
                $dup->execute();
                $alreadyOrdered=(bool)$dup->get_result()->fetch_assoc();
                $dup->close();
                if ($alreadyOrdered) throw new Exception('This service has already been ordered for the current visit.');

                $resolved=get_service_price_for_patient($conn,$patientId,$serviceId);
                $price=(float)$resolved['price'];
                add_patient_service($conn, $patientId, $serviceId, $visitId, null, null, 1, 0, 'Pending', null);
                if (!empty($resolved['billable'])) {
                    $invoiceId=get_or_create_visit_invoice($conn,$patientId,$visitId);
                    $invoiceItemId=add_invoice_item($conn,$invoiceId,ucfirst($type).': '.$resolved['service_name'],1,$price,$type,$serviceId);
                    post_invoice_journal($conn,$invoiceId,$patientId,$price,ucfirst($type).' order',$invoiceItemId);
                }
                $conn->commit();
                $message=ucfirst($type).' order placed'.(!empty($resolved['billable']) && $invoiceId ? ' and added to Invoice #'.$invoiceId : ' (non-billable service).');
            } elseif ($type==='pharmacy') {
                $medicineId=(int)($_POST['medicine_id'] ?? 0);
                $quantity=max(1,(int)($_POST['quantity'] ?? 1));
                $notes=trim($_POST['order_notes'] ?? '');
                $doseScheduleTimes=[];
                foreach ((array)($_POST['dose_schedule'] ?? []) as $rawDoseTime) {
                    $rawDoseTime=trim((string)$rawDoseTime);
                    if ($rawDoseTime==='') continue;
                    $doseDate=DateTime::createFromFormat('!Y-m-d\\TH:i',$rawDoseTime);
                    $doseErrors=DateTime::getLastErrors();
                    if (!$doseDate || ($doseErrors && ($doseErrors['warning_count']>0 || $doseErrors['error_count']>0)) || $doseDate->format('Y-m-d\\TH:i')!==$rawDoseTime) {
                        throw new Exception('Enter valid date and time values for every scheduled dose.');
                    }
                    $doseScheduleTimes[]=$doseDate->format('Y-m-d H:i:s');
                }
                if (count($doseScheduleTimes)!==count(array_unique($doseScheduleTimes))) {
                    throw new Exception('A scheduled dose time has been entered more than once.');
                }
                $s=$conn->prepare("SELECT id,drug_name,selling_price,quantity FROM pharmacy_stock WHERE id=? LIMIT 1");
                $s->bind_param('i',$medicineId); $s->execute(); $medicine=$s->get_result()->fetch_assoc(); $s->close();
                if (!$medicine) throw new Exception('Select a valid medicine.');
                if ((int)$medicine['quantity'] < $quantity) throw new Exception('Insufficient stock.');
                if (!ensure_prescription_visit_column($conn)) {
                    throw new Exception('Prescription visit linkage is required. Run the clinical care migration before placing pharmacy orders.');
                }
                $queueTable=$conn->query("SHOW TABLES LIKE 'pharmacy_queue'");
                if (!$queueTable || $queueTable->num_rows === 0) {
                    throw new Exception('Pharmacy queue is not available. Run the clinical care migration before placing pharmacy orders.');
                }

                // Prevent duplicate prescriptions for the same medicine in one visit.
                // Pharmacy queue status is used so cancelled orders can be re-prescribed.
                $dupRx=$conn->prepare("SELECT pr.id
                    FROM prescriptions pr
                    LEFT JOIN pharmacy_queue pq ON pq.prescription_id=pr.id
                    WHERE pr.patient_id=? AND pr.medicine_id=? AND pr.visit_id=?
                      AND (pq.id IS NULL OR pq.status <> 'cancelled')
                    LIMIT 1");
                if (!$dupRx) throw new Exception('Unable to check for an existing prescription.');
                $dupRx->bind_param('iii',$patientId,$medicineId,$visitId);
                $dupRx->execute();
                $existingRx=$dupRx->get_result()->fetch_assoc();
                $dupRx->close();
                if ($existingRx) throw new Exception('This medicine has already been prescribed for the current visit.');

                $unit=(float)$medicine['selling_price'];
                if (ensure_prescription_visit_column($conn)) {
                    $rx=$conn->prepare("INSERT INTO prescriptions (patient_id,medicine_id,quantity,unit_price,visit_id,frequency,created_at) VALUES (?,?,?,?,?,?,NOW())");
                    $rx->bind_param('iiidis',$patientId,$medicineId,$quantity,$unit,$visitId,$notes);
                }
                if (!$rx->execute()) throw new Exception($rx->error);
                $prescriptionId=(int)$rx->insert_id; $rx->close();
                if ($doseScheduleTimes) {
                    $scheduleInsert=$conn->prepare("INSERT INTO prescription_dose_schedules (prescription_id,patient_id,scheduled_at,created_by) VALUES (?,?,?,?)");
                    if (!$scheduleInsert) throw new Exception('Dose schedule storage is unavailable. Apply the prescription dose schedule migration before scheduling doses.');
                    $scheduleUserId=(int)($_SESSION['user_id'] ?? 0);
                    foreach ($doseScheduleTimes as $doseTime) {
                        $scheduleInsert->bind_param('iisi',$prescriptionId,$patientId,$doseTime,$scheduleUserId);
                        if (!$scheduleInsert->execute()) {
                            $scheduleError=$scheduleInsert->error;
                            $scheduleInsert->close();
                            throw new Exception('Unable to save the prescribed dose schedule: '.$scheduleError);
                        }
                    }
                    $scheduleInsert->close();
                }
                $q=$conn->query("SHOW TABLES LIKE 'pharmacy_queue'");
                if (!$q || $q->num_rows === 0) {
                    throw new Exception('Pharmacy queue is not available. Run the clinical care migration before placing pharmacy orders.');
                }
                {
                    $has=$conn->query("SHOW COLUMNS FROM pharmacy_queue LIKE 'visit_id'");
                    if ($has && $has->num_rows) {
                        $pq=$conn->prepare("INSERT INTO pharmacy_queue (prescription_id,patient_id,medicine_id,quantity,status,visit_id,created_at) VALUES (?,?,?,?, 'pending',?,NOW())");
                        if (!$pq) throw new Exception('Unable to prepare pharmacy queue entry.');
                        $pq->bind_param('iiiii',$prescriptionId,$patientId,$medicineId,$quantity,$visitId);
                        if (!$pq->execute()) { $err=$pq->error; $pq->close(); throw new Exception('Unable to send prescription to Pharmacy: '.$err); }
                        $pq->close();
                    } else {
                        $pq=$conn->prepare("INSERT INTO pharmacy_queue (prescription_id,patient_id,medicine_id,quantity,status,created_at) VALUES (?,?,?,?, 'pending',NOW())");
                        if (!$pq) throw new Exception('Unable to prepare pharmacy queue entry.');
                        $pq->bind_param('iiii',$prescriptionId,$patientId,$medicineId,$quantity);
                        if (!$pq->execute()) { $err=$pq->error; $pq->close(); throw new Exception('Unable to send prescription to Pharmacy: '.$err); }
                        $pq->close();
                    }
                }
                // Prescription is a financial charge at the time it is ordered.
                // Dispensing fulfills the order and must never create a second charge.
                $invoiceId = get_or_create_visit_invoice($conn, $patientId, $visitId);
                $invoiceItemId = add_invoice_item(
                    $conn,
                    $invoiceId,
                    'Pharmacy: ' . $medicine['drug_name'],
                    $quantity,
                    $unit,
                    'pharmacy',
                    $medicineId
                );
                post_invoice_journal(
                    $conn,
                    $invoiceId,
                    $patientId,
                    $quantity * $unit,
                    'Pharmacy prescription',
                    $invoiceItemId
                );

                // Link the prescription to its invoice when the column exists.
                if (invoice_column_exists($conn, 'id')) {
                    $rxInvoiceColumn = $conn->query("SHOW COLUMNS FROM prescriptions LIKE 'invoice_id'");
                    if ($rxInvoiceColumn && $rxInvoiceColumn->num_rows > 0) {
                        $linkRx = $conn->prepare("UPDATE prescriptions SET invoice_id=? WHERE id=?");
                        if ($linkRx) {
                            $linkRx->bind_param('ii', $invoiceId, $prescriptionId);
                            if (!$linkRx->execute()) {
                                $err = $linkRx->error;
                                $linkRx->close();
                                throw new Exception('Unable to link prescription to its invoice: ' . $err);
                            }
                            $linkRx->close();
                        }
                    }
                }

                $conn->commit();
                $message='Prescription sent to Pharmacy and added to the patient bill. The charge remains on the account until paid or reversed.';
            } else throw new Exception('Select a department.');
        } catch (Throwable $e) {
            $conn->rollback();
            $message = 'Unable to save the request. Please try again.';
            error_log('Clinical order error: '.$e->getMessage());
        }
    }
}

$labs=$conn->query("SELECT id,service_name FROM services_master WHERE active=1 AND category='lab' ORDER BY service_name");
$rads=$conn->query("SELECT id,service_name FROM services_master WHERE active=1 AND category='radiology' ORDER BY service_name");
$meds=$conn->query("SELECT id,drug_name,selling_price,quantity FROM pharmacy_stock WHERE quantity>0 ORDER BY drug_name");
$orders=$conn->prepare("SELECT ps.id,ps.category,ps.price,ps.status,ps.created_at,sm.service_name FROM patient_services ps JOIN services_master sm ON sm.id=ps.service_id WHERE ps.patient_id=? AND ps.visit_id=? AND ps.category IN ('lab','radiology') ORDER BY ps.id DESC");
$orders->bind_param('ii',$patientId,$visitId); $orders->execute(); $orderRows=$orders->get_result();

$rxRows=null;
if (ensure_prescription_visit_column($conn)) {
    $rx=$conn->prepare("SELECT pr.id,pr.quantity,pr.unit_price,pr.created_at,s.drug_name FROM prescriptions pr JOIN pharmacy_stock s ON s.id=pr.medicine_id WHERE pr.patient_id=? AND pr.visit_id=? ORDER BY pr.id DESC");
    $rx->bind_param('ii',$patientId,$visitId); $rx->execute(); $rxRows=$rx->get_result();
}

include __DIR__.'/../includes/header.php'; include __DIR__.'/../includes/sidebar.php';
?>
<div class="main-content"><div class="container-fluid pt-4">
<div class="card shadow-sm mb-4"><div class="card-body">
<h4 class="font-weight-bold">Clinical Orders</h4>
<div class="text-muted mb-3"><?=htmlspecialchars($patient['full_name'])?> · <?=htmlspecialchars($patient['patient_number'])?> · Visit <?=htmlspecialchars($visit['visit_number'])?></div>
<?php if($message): ?><div class="alert alert-info"><?=htmlspecialchars($message)?></div><?php endif; ?>
<form method="post" class="row">
<input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrfToken)?>"><input type="hidden" name="patient_id" value="<?=$patientId?>"><input type="hidden" name="visit_id" value="<?=$visitId?>">
<div class="col-md-3 mb-3"><label>Department</label><select name="order_type" id="orderType" class="form-control" onchange="toggleOrder()" required><option value="">Select...</option><option value="lab">Laboratory</option><option value="radiology">Radiology</option><option value="pharmacy">Pharmacy</option></select></div>
<div class="col-md-5 mb-3" id="serviceBox"><label>Investigation / Service</label><select name="service_id" class="form-control"><option value="">Select...</option>
<?php if($labs): while($x=$labs->fetch_assoc()): ?><option value="<?=$x['id']?>">Lab: <?=htmlspecialchars($x['service_name'])?> — KES <?=number_format((float)get_service_price_for_patient($conn,$patientId,(int)$x['id'])['price'],2)?></option><?php endwhile; endif; ?>
<?php if($rads): while($x=$rads->fetch_assoc()): ?><option value="<?=$x['id']?>">Radiology: <?=htmlspecialchars($x['service_name'])?> — KES <?=number_format((float)get_service_price_for_patient($conn,$patientId,(int)$x['id'])['price'],2)?></option><?php endwhile; endif; ?></select></div>
<div class="col-md-5 mb-3" id="medicineBox" style="display:none"><label>Medicine</label><select name="medicine_id" class="form-control"><option value="">Select...</option><?php if($meds): while($m=$meds->fetch_assoc()): ?><option value="<?=$m['id']?>"><?=htmlspecialchars($m['drug_name'])?> — KES <?=number_format($m['selling_price'],2)?> · Stock <?=$m['quantity']?></option><?php endwhile; endif; ?></select></div>
<div class="col-md-2 mb-3"><label>Qty</label><input type="number" name="quantity" value="1" min="1" class="form-control"></div>
<div class="col-md-10 mb-3"><label>Dosage / Instructions / Notes</label><input type="text" name="order_notes" class="form-control" placeholder="e.g. 1 tablet 3 times daily for 5 days"></div>
<div class="col-12 mb-3" id="doseScheduleBox" style="display:none"><div class="d-flex justify-content-between align-items-center mb-2"><label class="mb-0">Explicit administration times (optional)</label><button type="button" class="btn btn-sm btn-outline-primary" onclick="addDoseTime()">+ Add dose time</button></div><div id="doseScheduleRows"><div class="dose-time-row mb-2"><input type="datetime-local" name="dose_schedule[]" class="form-control" aria-label="Scheduled dose time"></div></div><small class="text-muted">Enter each prescribed administration date and time exactly as authorized by the prescriber. These entries create the Nursing due-dose queue; the system will not infer times from free-text frequency.</small></div>
<div class="col-md-2 mb-3"><button name="place_order" class="btn btn-success btn-block">Place Order</button></div>
</form>
</div></div>
<div class="card shadow-sm"><div class="card-header">Lab & Radiology Orders</div><div class="card-body"><table class="table table-sm"><tr><th>Department</th><th>Service</th><th>Status</th><th>Amount</th><th>Time</th></tr><?php while($o=$orderRows->fetch_assoc()): ?><tr><td><?=htmlspecialchars(ucfirst($o['category']))?></td><td><?=htmlspecialchars($o['service_name'])?></td><td><?=htmlspecialchars($o['status']??'Pending')?></td><td>KES <?=number_format($o['price'],2)?></td><td><?=htmlspecialchars($o['created_at'])?></td></tr><?php endwhile; ?></table></div></div>
<?php if($rxRows): ?><div class="card shadow-sm mt-4"><div class="card-header">Pharmacy Orders</div><div class="card-body"><table class="table table-sm"><tr><th>Medicine</th><th>Qty</th><th>Unit Price</th><th>Status</th><th>Time</th></tr><?php while($r=$rxRows->fetch_assoc()): ?><tr><td><?=htmlspecialchars($r['drug_name'])?></td><td><?=$r['quantity']?></td><td>KES <?=number_format($r['unit_price'],2)?></td><td><span class="badge badge-warning">Pending Pharmacy</span></td><td><?=htmlspecialchars($r['created_at'])?></td></tr><?php endwhile; ?></table></div></div><?php endif; ?>
<a class="btn btn-outline-primary mt-3" href="../patients/patient_dashboard.php?id=<?=$patientId?>&tab=clinical">Back to Clinical Care</a>
</div></div>
<script>
function toggleOrder(){var t=document.getElementById('orderType').value;document.getElementById('serviceBox').style.display=t==='pharmacy'?'none':'block';document.getElementById('medicineBox').style.display=t==='pharmacy'?'block':'none';document.getElementById('doseScheduleBox').style.display=t==='pharmacy'?'block':'none';}
function addDoseTime(){var row=document.createElement('div');row.className='dose-time-row mb-2 d-flex';row.innerHTML='<input type="datetime-local" name="dose_schedule[]" class="form-control" aria-label="Scheduled dose time"><button type="button" class="btn btn-outline-danger ml-2" onclick="this.parentNode.remove()">Remove</button>';document.getElementById('doseScheduleRows').appendChild(row);}
document.addEventListener('DOMContentLoaded',toggleOrder);
</script>
<?php include __DIR__.'/../includes/footer.php'; ?>