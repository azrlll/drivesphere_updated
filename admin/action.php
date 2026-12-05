<?php
// One protected endpoint for admin button actions (approve, reject, dispatch, vehicle status/delete, ...).
// Every request must come from a logged-in ADMIN and carry a valid CSRF token.
require_once __DIR__ . '/../includes/functions.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect('admin/rentals.php');
}
require_admin();
csrf_check('admin/rentals.php');
$pdo = getDBConnection();
$op  = $_POST['op'] ?? '';
$id  = (int)($_POST['id'] ?? 0);
$back = $_POST['back'] ?? 'admin/rentals.php';
if (strpos($back, 'admin/') !== 0 || strpos($back, '..') !== false) { $back = 'admin/rentals.php'; }   // only allow admin pages

function get_res($pdo, $id) {
    $st = $pdo->prepare("SELECT r.*, v.brand, v.make, v.model, v.odometer FROM reservations r JOIN vehicles v ON r.vehicle_id = v.id WHERE r.id = ?");
    $st->execute([$id]);
    return $st->fetch();
}

switch ($op) {
    case 'approve':
        $r = get_res($pdo, $id);
        if (!$r || $r['status'] !== 'pending') { flash_set('error', 'Only pending requests can be approved.'); break; }
        if (!vehicle_is_available($pdo, $r['vehicle_id'], $r['pickup_date'], $r['return_date'], $r['id'])) {
            flash_set('error', 'Cannot approve: the vehicle is not available for those dates (maintenance or overlapping booking).'); break;
        }
        if (!empty($r['user_id'])) {
            $bVerif = evaluate_customer_verification($pdo, (int)$r['user_id'], $r['service_type'] ?? 'self_drive', $r['driving_location'] ?? 'city', true);
            if (!$bVerif['eligible']) {
                flash_set('error', 'Cannot approve booking: ' . $bVerif['summary_message']); break;
            }
        }
        $nowPht = date('Y-m-d H:i:s');
        $isDigitalPay = in_array($r['payment_method'] ?? '', ['GCash', 'Maya', 'Bank Transfer'], true);
        if ($isDigitalPay) {
            $pdo->prepare("UPDATE reservations SET status='reserved', payment_status='verified', approved_at=? WHERE id=?")->execute([$nowPht, $id]);
        } else {
            $pdo->prepare("UPDATE reservations SET status='reserved', approved_at=? WHERE id=?")->execute([$nowPht, $id]);
        }
        $pdo->prepare("UPDATE notifications SET is_read=1 WHERE audience='admin' AND is_read=0 AND (message LIKE ? OR title LIKE ?)")->execute(['%' . $r['reference_code'] . '%', '%' . $r['reference_code'] . '%']);
        $contract = ensure_rental_contract_for_confirmed_booking($pdo, $id);
        $contractSuffix = $contract ? (' Rental Contract ' . $contract['contract_number'] . ' has been issued.') : '';
        $vehName = trim(($r['brand'] ?: $r['make']) . ' ' . $r['model']);
        if ($r['user_id']) add_notification($pdo, $r['user_id'], 'customer', 'booking', 'Booking Confirmed — ' . $vehName,
            'Your rental ' . $r['reference_code'] . ' has been approved by DriveSphere Fleet Command.' . $contractSuffix . ($isDigitalPay ? ' Your ' . $r['payment_method'] . ' payment has been verified.' : ''), 'customer/contract.php?ref=' . $r['reference_code']);
        flash_set('success', 'Request ' . $r['reference_code'] . ' approved and reserved.' . $contractSuffix . ($isDigitalPay ? ' (payment auto-verified).' : ''));
        break;

    case 'reject':
        $r = get_res($pdo, $id);
        $reason = trim($_POST['reason'] ?? '');
        if (!$r || $r['status'] !== 'pending') { flash_set('error', 'Only pending requests can be rejected.'); break; }
        $finalReason = $reason !== '' ? $reason : 'Vehicle unavailable at the selected location.';
        $pdo->prepare("UPDATE reservations SET status='rejected', payment_status='cancelled', rejection_reason=? WHERE id=?")->execute([$finalReason, $id]);
        $pdo->prepare("UPDATE notifications SET is_read=1 WHERE audience='admin' AND is_read=0 AND (message LIKE ? OR title LIKE ?)")->execute(['%' . $r['reference_code'] . '%', '%' . $r['reference_code'] . '%']);
        $vehName = trim(($r['brand'] ?: $r['make']) . ' ' . $r['model']);
        if ($r['user_id']) add_notification($pdo, $r['user_id'], 'customer', 'booking', 'Reservation Declined — ' . $vehName,
            'Your reservation for ' . $vehName . ' (' . $r['reference_code'] . ') has been declined. Reason: ' . $finalReason, 'customer/receipt.php?ref=' . $r['reference_code']);
        flash_set('success', 'Request ' . $r['reference_code'] . ' rejected.');
        break;

    case 'dispatch':   // reserved -> en route (vehicle leaves the hub)
        $r = get_res($pdo, $id);
        if (!$r || $r['status'] !== 'reserved') { flash_set('error', 'Only reserved rentals can be dispatched.'); break; }
        $pdo->prepare("UPDATE reservations SET status='en_route', payment_status='verified', odometer_out=? WHERE id=?")->execute([$r['odometer'], $id]);
        $pdo->prepare("UPDATE vehicles SET status='rented' WHERE id=?")->execute([$r['vehicle_id']]);
        if ($r['user_id']) add_notification($pdo, $r['user_id'], 'customer', 'booking', 'Vehicle dispatched', 'Your ' . $r['make'] . ' ' . $r['model'] . ' is ready and on the road. Safe travels!', 'customer/receipt.php?ref=' . $r['reference_code']);
        flash_set('success', 'Vehicle dispatched. Rental is now En Route.');
        break;

    case 'send_receipt':   // "Send To User"
        $r = get_res($pdo, $id);
        if ($r && $r['user_id']) {
            add_notification($pdo, $r['user_id'], 'customer', 'payment', 'Receipt available — ' . $r['reference_code'], 'Your official DriveSphere receipt is ready to view.', 'customer/receipt.php?ref=' . $r['reference_code']);
            flash_set('success', 'Receipt sent to the customer.');
        }
        break;

    case 'update_toll_policy':
        $r = get_res($pdo, $id);
        $newToll = trim((string)($_POST['toll_responsibility'] ?? ''));
        $noteIn  = trim((string)($_POST['toll_note'] ?? ''));
        if (!$r) {
            flash_set('error', 'Booking not found.');
            break;
        }
        if (in_array($r['status'], ['completed', 'cancelled', 'rejected'], true)) {
            flash_set('error', 'Toll responsibility cannot be changed on a completed, cancelled, or rejected booking.');
            break;
        }
        if (!is_valid_toll_responsibility($newToll)) {
            flash_set('error', 'Please select a valid toll fee arrangement.');
            break;
        }
        $oldToll = $r['toll_responsibility'] ?? 'renter_pays';
        $oldMeta = get_toll_policy_meta($oldToll);
        $newMeta = get_toll_policy_meta($newToll);
        $admName = admin_user_name();
        $tsPht   = date('M j, Y · g:i A') . ' PHT';

        if ($oldToll === $newToll && $noteIn === '') {
            flash_set('info', 'Toll fee arrangement is already set to "' . $newMeta['label'] . '".');
            break;
        }

        $entry = '[' . $tsPht . '] ' . $admName . ': ';
        if ($oldToll !== $newToll) {
            $entry .= 'Updated toll arrangement from "' . $oldMeta['label'] . '" to "' . $newMeta['label'] . '".';
        } else {
            $entry .= 'Confirmed toll arrangement "' . $newMeta['label'] . '".';
        }
        if ($noteIn !== '') {
            $entry .= ' Note: ' . $noteIn;
        }

        $existingNotes = trim((string)($r['toll_notes'] ?? ''));
        $updatedNotes = $existingNotes !== '' ? ($existingNotes . "\n" . $entry) : $entry;

        $pdo->prepare("UPDATE reservations SET toll_responsibility = ?, toll_notes = ? WHERE id = ?")
            ->execute([$newToll, $updatedNotes, $id]);

        if (!empty($r['user_id'])) {
            add_notification(
                $pdo,
                $r['user_id'],
                'customer',
                'booking',
                'Toll Fee Arrangement Updated — ' . $r['reference_code'],
                'Agreed toll fee arrangement for ' . $r['reference_code'] . ' is now: ' . $newMeta['label'] . ($noteIn !== '' ? (' (' . $noteIn . ')') : '.'),
                'customer/receipt.php?ref=' . $r['reference_code']
            );
        }
        flash_set('success', 'Booking toll fee arrangement updated and logged in the agreement record.');
        break;

    case 'acknowledge_contract':
        $r = get_res($pdo, $id);
        if (!$r || !is_confirmed_booking_status($r['status'] ?? '')) {
            flash_set('error', 'Contracts are only issued and acknowledged for confirmed bookings.');
            break;
        }
        $contract = ensure_rental_contract_for_confirmed_booking($pdo, $id);
        if (!$contract) {
            flash_set('error', 'Unable to load rental contract for this booking.');
            break;
        }
        $repName = trim((string)($_POST['company_rep_name'] ?? '')) ?: admin_user_name();
        $repTitle = trim((string)($_POST['company_rep_title'] ?? '')) ?: 'Authorized Fleet Representative';
        if (empty($_POST['confirm_ack'])) {
            flash_set('error', 'Please confirm the acknowledgment checkbox before recording company representative acknowledgment.');
            break;
        }
        $nowPht = date('Y-m-d H:i:s');
        $pdo->prepare("UPDATE rental_contracts SET company_rep_user_id = ?, company_rep_name = ?, company_rep_title = ?, company_acknowledged_at = ? WHERE id = ?")
            ->execute([admin_user_id(), $repName, $repTitle, $nowPht, (int)$contract['id']]);
        if (!empty($r['user_id'])) {
            add_notification(
                $pdo,
                $r['user_id'],
                'customer',
                'booking',
                'Rental Contract Acknowledged — ' . $contract['contract_number'],
                'DriveSphere representative ' . $repName . ' has acknowledged Rental Contract ' . $contract['contract_number'] . ' for booking ' . $r['reference_code'] . '.',
                'customer/contract.php?ref=' . $r['reference_code']
            );
        }
        flash_set('success', 'Company representative acknowledgment recorded on contract ' . $contract['contract_number'] . '.');
        break;

    case 'toggle_post':
        $st = $pdo->prepare("SELECT is_posted, make, model FROM vehicles WHERE id=?");
        $st->execute([$id]);
        $veh = $st->fetch();
        if ($veh) {
            $newVal = $veh['is_posted'] ? 0 : 1;
            $pdo->prepare("UPDATE vehicles SET is_posted=? WHERE id=?")->execute([$newVal, $id]);
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                $postedCount = (int)$pdo->query("SELECT COUNT(*) FROM vehicles WHERE is_posted=1")->fetchColumn();
                $notPostedCount = (int)$pdo->query("SELECT COUNT(*) FROM vehicles WHERE is_posted=0")->fetchColumn();
                header('Content-Type: application/json');
                echo json_encode([
                    'ok' => true, 
                    'is_posted' => $newVal,
                    'posted_count' => $postedCount,
                    'not_posted_count' => $notPostedCount,
                    'label' => $newVal ? 'Posted' : 'Not Posted',
                    'btn_text' => $newVal ? 'Unpost' : 'Post Now',
                    'message' => 'Vehicle ' . ($newVal ? 'published to live catalog.' : 'unposted from catalog.')
                ]);
                exit;
            }
            flash_set('success', 'Vehicle ' . ($newVal ? 'published to live catalog.' : 'unposted from catalog.'));
        }
        break;

    case 'vehicle_status':
        $status = $_POST['status'] ?? '';
        $isAjax = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        if (in_array($status, ['available', 'maintenance'], true)) {
            $busy = $pdo->prepare("SELECT COUNT(*) FROM reservations WHERE vehicle_id=? AND status='en_route'");
            $busy->execute([$id]);
            if ($busy->fetchColumn() > 0) {
                if ($isAjax) {
                    header('Content-Type: application/json');
                    echo json_encode(['ok' => false, 'error' => 'This vehicle is currently rented out (En Route).']);
                    exit;
                }
                flash_set('error', 'This vehicle is currently rented out (En Route).');
                break;
            }
            $condStatus = $status === 'maintenance' ? 'Under Maintenance' : 'Good Condition';
            $condType   = $status === 'maintenance' ? 'info' : 'good';
            try {
                $pdo->prepare("UPDATE vehicles SET status=?, condition_status=?, condition_type=? WHERE id=?")
                    ->execute([$status, $condStatus, $condType, $id]);
            } catch (PDOException $ex) {
                $pdo->prepare("UPDATE vehicles SET status=? WHERE id=?")->execute([$status, $id]);
            }
            if ($isAjax) {
                $maintCount = (int)$pdo->query("SELECT COUNT(*) FROM vehicles WHERE status='maintenance'")->fetchColumn();
                header('Content-Type: application/json');
                echo json_encode([
                    'ok' => true,
                    'status' => $status,
                    'condition_status' => $condStatus,
                    'condition_type' => $condType,
                    'maint_count' => $maintCount,
                    'message' => $status === 'maintenance'
                        ? 'Vehicle placed under maintenance.'
                        : 'Maintenance ended; vehicle is now available.'
                ]);
                exit;
            }
            flash_set('success', 'Vehicle marked as ' . $status . '.');
        } elseif ($isAjax) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Invalid vehicle status.']);
            exit;
        }
        break;

    case 'vehicle_delete':
        $n = $pdo->prepare("SELECT COUNT(*) FROM reservations WHERE vehicle_id=?");
        $n->execute([$id]);
        if ($n->fetchColumn() > 0) { flash_set('error', 'This vehicle has rental records and cannot be deleted. Mark it as Maintenance instead.'); break; }
        $pdo->prepare("DELETE FROM vehicles WHERE id=?")->execute([$id]);
        flash_set('success', 'Vehicle deleted.');
        break;

    case 'mark_read':
        $pdo->exec("UPDATE notifications SET is_read=1 WHERE audience='admin'");
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
            header('Content-Type: application/json');
            echo json_encode(['ok' => true]);
            exit;
        }
        flash_set('success', 'All notifications marked as read.');
        break;

    case 'notif_toggle':
        $nid = (int)($_POST['id'] ?? 0);
        $st = $pdo->prepare("SELECT is_read FROM notifications WHERE id=? AND audience='admin'");
        $st->execute([$nid]);
        $curr = $st->fetchColumn();
        if ($curr !== false) {
            $newVal = $curr ? 0 : 1;
            $pdo->prepare("UPDATE notifications SET is_read=? WHERE id=? AND audience='admin'")->execute([$newVal, $nid]);
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json');
                echo json_encode(['ok' => true, 'id' => $nid, 'is_read' => $newVal]);
                exit;
            }
            flash_set('success', $newVal ? 'Notification marked as read.' : 'Notification marked as unread.');
        }
        break;

    case 'notif_dismiss':
        $nid = (int)($_POST['id'] ?? 0);
        if ($nid > 0) {
            $pdo->prepare("UPDATE notifications SET is_read=1 WHERE id=? AND audience='admin'")->execute([$nid]);
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
                header('Content-Type: application/json');
                echo json_encode(['ok' => true, 'id' => $nid]);
                exit;
            }
            flash_set('success', 'Notification dismissed.');
        }
        break;

    default:
        flash_set('error', 'Unknown action.');
}
redirect($back);
