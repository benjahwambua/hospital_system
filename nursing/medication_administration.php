<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/session.php';
require_login();
require_once __DIR__ . '/../includes/auth.php';
require_module_access($conn, 'nursing', 'view');
$canCreate = can_module_action($conn, 'nursing', 'create');
if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf_token'];
$admissionId = max(0, (int)($_GET['admission_id'] ?? $_POST['admission_id'] ?? 0));
$scheduledDoseId = max(0, (int)($_GET['scheduled_dose_id'] ?? $_POST['scheduled_dose_id'] ?? 0));
$message = '';
$admission = null;
if ($admissionId > 0) {
  $s = $conn->prepare("SELECT a.id,a.patient_id,a.ward_name,a.bed_number,p.full_name,p.patient_number,p.allergies AS legacy_allergies FROM admissions a JOIN patients p ON p.id=a.patient_id WHERE a.id=? AND a.status='Admitted' LIMIT 1");
  if ($s) { $s->bind_param('i',$admissionId); $s->execute(); $admission=$s->get_result()->fetch_assoc(); $s->close(); }
}
$structuredAllergies=[];
if($admission){
  $a=$conn->prepare("SELECT allergy FROM patient_allergies WHERE patient_id=? AND allergy IS NOT NULL AND TRIM(allergy)<>'' ORDER BY id DESC");
  if($a){$a->bind_param('i',$admission['patient_id']);$a->execute();$ar=$a->get_result();while($allergyRow=$ar->fetch_assoc())$structuredAllergies[]=trim((string)$allergyRow['allergy']);$a->close();}
}
$scheduledDose=null;
if($admission && $scheduledDoseId>0){
  $doseLookup=$conn->prepare("SELECT id,scheduled_at FROM prescription_dose_schedules WHERE id=? AND patient_id=? AND status='Scheduled' LIMIT 1");
  if($doseLookup){$doseLookup->bind_param('ii',$scheduledDoseId,$admission['patient_id']);$doseLookup->execute();$scheduledDose=$doseLookup->get_result()->fetch_assoc();$doseLookup->close();}
}
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['save_mar'])) {
  if (!$canCreate) $message='<div class="alert alert-danger">You do not have permission to record medication administration.</div>';
  elseif (!hash_equals($csrf,(string)($_POST['csrf_token']??''))) $message='<div class="alert alert-danger">Invalid security token.</div>';
  elseif (!$admission) $message='<div class="alert alert-danger">Active inpatient admission not found.</div>';
  else {
    $queueId=(int)($_POST['pharmacy_queue_id']??0);
    $status=(string)($_POST['status']??'');
    $dose=trim((string)($_POST['dose_given']??''));
    $route=trim((string)($_POST['route']??''));
    $notes=trim((string)($_POST['administration_notes']??''));
    $allergyReviewStatus=(string)($_POST['allergy_review_status']??'');
    $scheduledInput=trim((string)($_POST['scheduled_at']??''));
    $scheduledAt=null;
    if($scheduledInput!==''){
      $scheduledDate=DateTime::createFromFormat('!Y-m-d\\TH:i',$scheduledInput);
      $dateErrors=DateTime::getLastErrors();
      if(!$scheduledDate || ($dateErrors && ($dateErrors['warning_count']>0 || $dateErrors['error_count']>0)) || $scheduledDate->format('Y-m-d\\TH:i')!==$scheduledInput){
        $message='<div class="alert alert-danger">Enter a valid scheduled dose date and time.</div>';
      } else {
        $scheduledAt=$scheduledDate->format('Y-m-d H:i:s');
      }
    }
    $allowed=['Given','Omitted','Refused','Held','Not Available'];
    if($message===''){
      if(!in_array($allergyReviewStatus,['Reviewed','Unable to verify'],true)) $message='<div class="alert alert-danger">Record whether the allergy information was reviewed or could not be verified before saving the medication outcome.</div>';
      elseif (!in_array($status,$allowed,true) || ($status==='Given' && ($dose==='' || $route===''))) $message='<div class="alert alert-danger">Choose a valid outcome. Dose and route are required when recording a dose as given.</div>';
    }
    if($message===''){
      $s=$conn->prepare("SELECT q.id,q.patient_id,q.prescription_id,q.medicine_id,q.quantity,s.drug_name,pr.frequency FROM pharmacy_queue q JOIN pharmacy_stock s ON s.id=q.medicine_id JOIN prescriptions pr ON pr.id=q.prescription_id WHERE q.id=? AND q.patient_id=? AND pr.patient_id=q.patient_id AND (pr.medicine_id IS NULL OR pr.medicine_id=q.medicine_id) AND q.status='completed' LIMIT 1");
      if($s){$s->bind_param('ii',$queueId,$admission['patient_id']);$s->execute();$med=$s->get_result()->fetch_assoc();$s->close();} else $med=null;
      if(!$med) $message='<div class="alert alert-danger">Medication must match this patient’s existing prescription and a completed pharmacy dispense.</div>';
      elseif($scheduledDoseId>0){
        $doseCheck=$conn->prepare("SELECT id,scheduled_at FROM prescription_dose_schedules WHERE id=? AND prescription_id=? AND patient_id=? AND status='Scheduled' LIMIT 1");
        if($doseCheck){$doseCheck->bind_param('iii',$scheduledDoseId,$med['prescription_id'],$admission['patient_id']);$doseCheck->execute();$scheduledDose=$doseCheck->get_result()->fetch_assoc();$doseCheck->close();} else $scheduledDose=null;
        if(!$scheduledDose) $message='<div class="alert alert-danger">The selected scheduled dose is no longer available for this patient and prescription.</div>';
        else $scheduledAt=$scheduledDose['scheduled_at'];
      }
      elseif($scheduledAt!==null){
        $dupe=$conn->prepare("SELECT id FROM nursing_medication_administrations WHERE prescription_id=? AND scheduled_at=? LIMIT 1");
        if($dupe){
          $dupe->bind_param('is',$med['prescription_id'],$scheduledAt);
          $dupe->execute();$existing=$dupe->get_result()->fetch_assoc();$dupe->close();
        } else $existing=['id'=>-1];
        if($existing) $message='<div class="alert alert-warning">A medication outcome is already recorded for this prescription at the selected scheduled time. Review the existing record instead of creating a duplicate.</div>';
      }
      if($med && $message===''){
        $uid=(int)($_SESSION['user_id']??0);
        $when=$status==='Given'?date('Y-m-d H:i:s'):null;
        $allergyReviewedAt=date('Y-m-d H:i:s');
        $s=$conn->prepare("INSERT INTO nursing_medication_administrations(admission_id,patient_id,prescription_id,pharmacy_queue_id,medicine_id,scheduled_at,administered_at,status,dose_given,route,administration_notes,allergy_review_status,allergy_reviewed_at,recorded_by,allergy_reviewed_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        if($s){$s->bind_param('iiiiissssssssii',$admissionId,$admission['patient_id'],$med['prescription_id'],$med['id'],$med['medicine_id'],$scheduledAt,$when,$status,$dose,$route,$notes,$allergyReviewStatus,$allergyReviewedAt,$uid,$uid);
          if($s->execute()){if(function_exists('audit'))audit('nursing_medication_administration_recorded',"admission_id={$admissionId},prescription_id=".(int)$med['prescription_id'].",queue_id=".(int)$med['id'].",scheduled_at=".($scheduledAt??'unscheduled').",allergy_review={$allergyReviewStatus},status={$status}");$message='<div class="alert alert-success">Medication administration outcome recorded.</div>';}
          else $message=$s->errno===1062?'<div class="alert alert-warning">This prescription dose slot has already been recorded. Refresh the record list before retrying.</div>':'<div class="alert alert-danger">Unable to save the medication outcome. Please review the record list before retrying.</div>';
          $s->close();
        }
      }
    }
  }
}
include __DIR__ . '/../includes/header.php';
include __DIR__ . '/../includes/sidebar.php';
?>
<div class="container-fluid hms-module-page"><div class="hms-module-shell">
 <section class="hms-module-hero"><div><div class="hms-module-kicker">Nursing · Inpatient Care</div><h1>Medication Administration Record</h1><p>Record administration outcomes against existing prescriptions and completed pharmacy dispenses.</p></div><a class="btn btn-outline-secondary" href="index.php<?= $admissionId ? '?admission_id='.(int)$admissionId : '' ?>">Back to Nursing</a></section>
 <?= $message ?>
 <?php if(!$admission): ?>
 <div class="alert alert-warning">Open this page from an active inpatient nursing record. An active admission is required.</div>
 <?php else: ?>
 <div class="card mb-4"><div class="card-body"><strong><?=htmlspecialchars($admission['full_name'])?></strong> · <?=htmlspecialchars($admission['patient_number'])?><div class="text-muted"><?=htmlspecialchars($admission['ward_name'])?> · Bed <?= (int)$admission['bed_number'] ?> · Admission #<?= (int)$admission['id'] ?></div></div></div>
  <div class="alert <?=($structuredAllergies || trim((string)($admission['legacy_allergies']??''))!=='')?'alert-danger':'alert-warning'?> mb-4"><h5 class="font-weight-bold mb-2"><i class="fas fa-exclamation-triangle mr-2"></i>Medication allergy review</h5>
  <?php if($structuredAllergies): ?><div class="font-weight-bold mb-1">Structured allergy records</div><ul class="mb-2"><?php foreach($structuredAllergies as $allergy): ?><li><?=htmlspecialchars($allergy)?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if(trim((string)($admission['legacy_allergies']??''))!==''): ?><div class="font-weight-bold mb-1">Patient allergy notes</div><div class="mb-2"><?=nl2br(htmlspecialchars((string)$admission['legacy_allergies']))?></div><?php endif; ?>
  <?php if(!$structuredAllergies && trim((string)($admission['legacy_allergies']??''))===''): ?><div>No allergy information is currently recorded. A blank record does not confirm that the patient has no known allergies; verify with the patient or appropriate representative.</div><?php endif; ?>
  <small>Review this information against the current clinical record and local medication-safety policy. This screen does not automatically detect drug interactions or determine whether a medicine is safe.</small></div>
 <?php
 $doseScheduleAvailable=false;
 $doseTableCheck=$conn->query("SHOW TABLES LIKE 'prescription_dose_schedules'");
 $doseScheduleAvailable=$doseTableCheck && $doseTableCheck->num_rows>0;
 if($doseScheduleAvailable):
   $due=$conn->prepare("SELECT ds.id AS schedule_id,ds.scheduled_at,pr.id AS prescription_id,pr.frequency,s.drug_name,q.id AS queue_id
     FROM prescription_dose_schedules ds
     JOIN prescriptions pr ON pr.id=ds.prescription_id AND pr.patient_id=ds.patient_id
     JOIN pharmacy_queue q ON q.prescription_id=pr.id AND q.patient_id=ds.patient_id AND q.medicine_id=pr.medicine_id AND q.status='completed'
     JOIN pharmacy_stock s ON s.id=q.medicine_id
     LEFT JOIN nursing_medication_administrations m ON m.prescription_id=ds.prescription_id AND m.scheduled_at=ds.scheduled_at
     WHERE ds.patient_id=? AND ds.status='Scheduled' AND ds.scheduled_at<=DATE_ADD(NOW(), INTERVAL 24 HOUR) AND m.id IS NULL
     ORDER BY ds.scheduled_at ASC");
   if($due):
     $due->bind_param('i',$admission['patient_id']);$due->execute();$dueRows=$due->get_result();
 ?>
 <div class="card mb-4"><div class="card-header d-flex justify-content-between align-items-center"><strong>Due &amp; Upcoming Medication Doses</strong><small class="text-muted">Prescriber-entered schedule · next 24 hours</small></div><div class="table-responsive"><table class="table mb-0"><thead><tr><th>Medicine</th><th>Prescription</th><th>Scheduled time</th><th>Status</th><th></th></tr></thead><tbody>
 <?php if($dueRows->num_rows): while($doseRow=$dueRows->fetch_assoc()): $doseIsDue=strtotime($doseRow['scheduled_at'])<=time(); ?><tr><td><?=htmlspecialchars($doseRow['drug_name'])?></td><td>#<?=(int)$doseRow['prescription_id']?><br><small><?=htmlspecialchars($doseRow['frequency']??'')?></small></td><td><?=htmlspecialchars(date('d M Y H:i',strtotime($doseRow['scheduled_at'])))?></td><td><span class="badge badge-<?=$doseIsDue?'warning':'info'?>"><?=$doseIsDue?'Due / Overdue':'Upcoming'?></span></td><td><a class="btn btn-sm btn-primary" href="medication_administration.php?admission_id=<?=(int)$admissionId?>&amp;scheduled_dose_id=<?=(int)$doseRow['schedule_id']?>">Record outcome</a></td></tr><?php endwhile; else: ?><tr><td colspan="5" class="text-center text-muted py-3">No unrecorded scheduled doses due or expected in the next 24 hours.</td></tr><?php endif; ?>
 </tbody></table></div></div>
 <?php $due->close(); endif; endif; ?>
 <?php if($canCreate): ?><div class="card mb-4"><div class="card-header"><strong>Record medication outcome</strong></div><div class="card-body"><form method="post"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars($csrf)?>"><input type="hidden" name="admission_id" value="<?=(int)$admissionId?>"><input type="hidden" name="scheduled_dose_id" value="<?=(int)$scheduledDoseId?>">
 <div class="form-group"><label>Completed pharmacy dispense</label><select class="form-control" name="pharmacy_queue_id" required><option value="">Select dispensed medicine</option>
 <?php $s=$conn->prepare("SELECT q.id,q.prescription_id,q.quantity,q.completed_at,s.drug_name,pr.frequency FROM pharmacy_queue q JOIN pharmacy_stock s ON s.id=q.medicine_id JOIN prescriptions pr ON pr.id=q.prescription_id WHERE q.patient_id=? AND q.status='completed' ORDER BY q.completed_at DESC"); if($s){$s->bind_param('i',$admission['patient_id']);$s->execute();$rs=$s->get_result();while($row=$rs->fetch_assoc()): ?><option value="<?=(int)$row['id']?>"><?=htmlspecialchars($row['drug_name'])?> · Rx #<?=(int)$row['prescription_id']?> · Qty <?=(int)$row['quantity']?> · <?=htmlspecialchars($row['completed_at']??'Dispensed')?></option><?php endwhile;$s->close();} ?>
 </select><small class="text-muted">Only completed dispenses linked to this patient’s existing prescription are selectable.</small></div>
 <div class="form-group"><label>Allergy review outcome <span class="text-danger">*</span></label><select class="form-control" name="allergy_review_status" required><option value="">Confirm review status</option><option value="Reviewed">Allergy information reviewed</option><option value="Unable to verify">Unable to verify allergy status</option></select><small class="form-text text-muted">Required for every MAR outcome. The selection and reviewing user/time are recorded; this is not an automated allergy or interaction check.</small></div>
  <div class="form-group"><label>Scheduled dose time</label><?php if($scheduledDoseId>0 && $scheduledDose): ?><input type="text" class="form-control" value="<?=htmlspecialchars(date('d M Y H:i',strtotime($scheduledDose['scheduled_at'])))?>" readonly><small class="form-text text-muted">This time comes from the prescriber's saved dose schedule.</small><?php elseif($scheduledDoseId>0): ?><div class="alert alert-warning">The selected scheduled dose is unavailable. Return to the due-dose queue and refresh.</div><?php else: ?><input type="datetime-local" class="form-control" name="scheduled_at"><small class="form-text text-muted">For legacy prescriptions without an explicit schedule, enter the prescribed dose time only when it has been confirmed. Do not infer times from free-text frequency.</small><?php endif; ?></div>
 <div class="form-row"><div class="form-group col-md-4"><label>Outcome</label><select class="form-control" name="status" required><option value="Given">Given</option><option value="Omitted">Omitted</option><option value="Refused">Refused</option><option value="Held">Held</option><option value="Not Available">Not Available</option></select></div><div class="form-group col-md-4"><label>Dose given</label><input class="form-control" name="dose_given" maxlength="120" placeholder="Dose actually administered"></div><div class="form-group col-md-4"><label>Route</label><input class="form-control" name="route" maxlength="80" placeholder="e.g. oral, IV"></div></div>
 <div class="form-group"><label>Notes / reason if not given</label><textarea class="form-control" name="administration_notes" rows="2"></textarea></div><button class="btn btn-primary" name="save_mar" value="1">Save administration record</button></form></div></div><?php endif; ?>
 <div class="card"><div class="card-header"><strong>Recorded medication outcomes</strong></div><div class="table-responsive"><table class="table mb-0"><thead><tr><th>Medicine / Rx</th><th>Scheduled dose</th><th>Outcome</th><th>Dose / Route</th><th>Allergy review</th><th>Administered / Recorded</th><th>Notes</th></tr></thead><tbody>
 <?php
 $s=$conn->prepare("SELECT m.*,s.drug_name FROM nursing_medication_administrations m JOIN pharmacy_stock s ON s.id=m.medicine_id WHERE m.admission_id=? ORDER BY m.created_at DESC");
 if($s){
   $s->bind_param('i',$admissionId);
   $s->execute();
   $rs=$s->get_result();
   if($rs->num_rows>0){
     while($row=$rs->fetch_assoc()){
       echo '<tr><td>'.htmlspecialchars($row['drug_name']).'<br><small>Prescription #'.(int)$row['prescription_id'].'</small></td><td>'.htmlspecialchars($row['scheduled_at']??'Not scheduled').'</td><td>'.htmlspecialchars($row['status']).'</td><td>'.htmlspecialchars($row['dose_given']??'—').' / '.htmlspecialchars($row['route']??'—').'</td><td>'.htmlspecialchars($row['allergy_review_status']??'Not recorded').'<br><small>'.htmlspecialchars($row['allergy_reviewed_at']??'—').' · User #'.(int)($row['allergy_reviewed_by']??0).'</small></td><td>'.htmlspecialchars($row['administered_at']??$row['created_at']).'</td><td>'.nl2br(htmlspecialchars($row['administration_notes']??'')).'</td></tr>';
     }
   } else {
     echo '<tr><td colspan="7" class="text-center text-muted py-3">No medication administration outcomes recorded.</td></tr>';
   }
   $s->close();
 } ?>
 </tbody></table></div></div>
 <?php endif; ?>
</div></div>
<?php include __DIR__ . '/../includes/footer.php'; ?>
