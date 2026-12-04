<?php
// actions/download_receipt_pdf.php
// Generates and downloads a clean, official PDF receipt for the customer's reservation.
require_once __DIR__ . '/../includes/functions.php';
$pdo = getDBConnection();
$customerId = customer_user_id();

if ($customerId <= 0 && !is_admin()) {
    require_customer();
}

$ref = trim($_GET['ref'] ?? '');
if ($customerId > 0) {
    $st = $pdo->prepare("SELECT r.*, v.make, v.model, v.brand, v.category, v.plate_number, v.daily_rate AS vehicle_daily_rate, 
                                v.seats, v.seating_capacity, v.passenger_doors, v.fuel_consumption, 
                                v.transmission, v.fuel_type, v.image_path, v.image_url
                         FROM reservations r
                         JOIN vehicles v ON r.vehicle_id = v.id
                         WHERE r.reference_code = ? AND r.user_id = ?");
    $st->execute([$ref, $customerId]);
} else {
    $st = $pdo->prepare("SELECT r.*, v.make, v.model, v.brand, v.category, v.plate_number, v.daily_rate AS vehicle_daily_rate, 
                                v.seats, v.seating_capacity, v.passenger_doors, v.fuel_consumption, 
                                v.transmission, v.fuel_type, v.image_path, v.image_url
                         FROM reservations r
                         JOIN vehicles v ON r.vehicle_id = v.id
                         WHERE r.reference_code = ?");
    $st->execute([$ref]);
}
$b = $st->fetch();

if (!$b) {
    flash_set('error', 'Booking not found.');
    redirect('customer/history.php');
}

class ReceiptPDF {
    private $buffer = '';
    private $offsets = [];
    private $pageContent = '';

    public function __construct() {
        $this->buffer = "%PDF-1.4\n";
    }

    private function newObject($id, $content) {
        $this->offsets[$id] = strlen($this->buffer);
        $this->buffer .= "$id 0 obj\n" . $content . "\nendobj\n";
    }

    public function addText($x, $y, $text, $size = 11, $font = 'F1') {
        $clean = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
        // Replace unicode peso sign with PHP / Ps
        $clean = str_replace(['₱', '•', '–', '—', '&bull;', '&times;'], ['PHP ', '-', '-', '-', '-', 'x'], $clean);
        $this->pageContent .= "BT /$font $size Tf $x $y Td ($clean) Tj ET\n";
    }

    public function addLine($x1, $y1, $x2, $y2, $width = 1) {
        $this->pageContent .= "$width w $x1 $y1 m $x2 $y2 l S\n";
    }

    public function addRect($x, $y, $w, $h, $fill = false) {
        $this->pageContent .= "$x $y $w $h " . ($fill ? "re f\n" : "re S\n");
    }

    public function output() {
        $streamLen = strlen($this->pageContent);
        $this->newObject(4, "<< /Length $streamLen >>\nstream\n" . $this->pageContent . "endstream");
        $this->newObject(1, "<< /Type /Catalog /Pages 2 0 R >>");
        $this->newObject(2, "<< /Type /Pages /Kids [3 0 R] /Count 1 >>");
        $this->newObject(3, "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> /F2 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >> /F3 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique >> >> >> >>");

        $xrefOffset = strlen($this->buffer);
        $this->buffer .= "xref\n0 5\n0000000000 65535 f \n";
        for ($i = 1; $i <= 4; $i++) {
            $this->buffer .= sprintf("%010d 00000 n \n", $this->offsets[$i]);
        }
        $this->buffer .= "trailer\n<< /Size 5 /Root 1 0 R >>\nstartxref\n$xrefOffset\n%%EOF";
        return $this->buffer;
    }
}

$pdf = new ReceiptPDF();

// Header Branding
$pdf->addText(40, 790, "DRIVESPHERE PHILIPPINES", 18, 'F2');
$pdf->addText(40, 775, "Official Customer Vehicle Rental Receipt & Reservation Voucher", 10, 'F1');
$pdf->addLine(40, 765, 555, 765, 1.5);

// Reference & Meta Box
$pdf->addText(40, 745, "RENTAL REFERENCE:", 9, 'F2');
$pdf->addText(170, 745, $b['reference_code'], 10, 'F1');

$pdf->addText(40, 730, "DATE ISSUED:", 9, 'F2');
$pdf->addText(170, 730, date('F j, Y - g:i A', strtotime($b['created_at'])), 10, 'F1');

$pdf->addText(40, 715, "CUSTOMER NAME:", 9, 'F2');
$pdf->addText(170, 715, $b['driver_name'], 10, 'F1');

$pdf->addText(40, 700, "RESERVATION STATUS:", 9, 'F2');
$pdf->addText(170, 700, strtoupper($b['status']), 10, 'F2');

$pdf->addLine(40, 688, 555, 688, 0.5);

// Vehicle Details
$pdf->addText(40, 670, "FLEET VEHICLE SPECIFICATIONS", 12, 'F2');
$pdf->addText(40, 650, "Vehicle Model:", 10, 'F2');
$pdf->addText(170, 650, $b['make'] . ' ' . $b['model'] . " (" . strtoupper($b['category']) . " CLASS)", 10, 'F1');

$doors = (int)($b['passenger_doors'] ?? ($b['category'] === 'Sedan' ? 4 : 5));
$pdf->addText(40, 635, "License Plate:", 10, 'F2');
$pdf->addText(170, 635, ($b['plate_number'] ?: 'Verified Fleet Unit') . " | {$doors} Doors", 10, 'F1');

$seats = (int)($b['seating_capacity'] ?: $b['seats']);
$pdf->addText(40, 620, "Configuration:", 10, 'F2');
$pdf->addText(170, 620, $b['transmission'] . " | " . $seats . " Seats | " . $b['fuel_type'] . " | " . ($b['fuel_consumption'] ?? '15.6 km/L'), 10, 'F1');

$pdf->addLine(40, 608, 555, 608, 0.5);

// Itinerary
$pickupTs = strtotime($b['pickup_date']);
$returnTs = strtotime($b['return_date']);
$deadlineTs = strtotime($b['pickup_date'] . ' + 2 hours');

$pdf->addText(40, 590, "TRIP ITINERARY & HANDOVER SCHEDULE", 12, 'F2');
$pdf->addText(40, 570, "Pick-up Date & Time:", 10, 'F2');
$pdf->addText(170, 570, date('F j, Y (l) - g:i A', $pickupTs), 10, 'F1');

$pdf->addText(40, 555, "Pick-up Hub Location:", 10, 'F2');
$pdf->addText(170, 555, $b['pickup_location'], 10, 'F1');

$pdf->addText(40, 540, "Return Date & Time:", 10, 'F2');
$pdf->addText(170, 540, date('F j, Y (l) - g:i A', $returnTs), 10, 'F1');

$pdf->addText(40, 525, "Return Hub Location:", 10, 'F2');
$pdf->addText(170, 525, $b['return_location'], 10, 'F1');

$ohCfgPdf = get_office_hours_config($pdo);
$pdf->addText(40, 510, "Total Duration:", 10, 'F2');
$pdf->addText(170, 510, ((int)$b['days']) . " Day(s) (Office Operating Hours: " . $ohCfgPdf['label'] . ")", 10, 'F1');

$payMethodPdf = $b['payment_method'] ?: 'Cash on Pickup';
$payStatusPdf = strtoupper($b['payment_status'] ?: 'pending');
$payRefPdf = !empty($b['payment_reference']) ? (' | Ref: ' . $b['payment_reference']) : '';
$pdf->addText(40, 495, "Payment Channel:", 10, 'F2');
$pdf->addText(170, 495, $payMethodPdf . " (" . $payStatusPdf . ")" . $payRefPdf, 10, 'F1');

$pdf->addLine(40, 483, 555, 483, 0.5);

// Fiscal Breakdown
$appliedRatePdf = get_reservation_applied_rate($b);
$svcTypePdf = $b['service_type'] ?? 'self_drive';
$drvLocPdf = $b['driving_location'] ?? 'city';
$driverFeePdf = (float)($b['driver_fee'] ?? 0);
$tollMetaPdf = get_toll_policy_meta($b['toll_responsibility'] ?? 'renter_pays');
$tollAmtPdf = ($b['toll_fee_amount'] !== null && $b['toll_fee_amount'] !== '') ? (float)$b['toll_fee_amount'] : 0.0;

$y = 465;
$pdf->addText(40, $y, "FISCAL BREAKDOWN & CHARGES (PHP)", 12, 'F2');
$y -= 18;

$pdf->addText(40, $y, "Service & Location: " . service_type_label($svcTypePdf) . " | " . driving_location_label($drvLocPdf), 9.5, 'F2');
$y -= 16;

$pdf->addText(40, $y, "Base Rental Charge (" . ((int)$b['days']) . " Days @ PHP " . number_format($appliedRatePdf, 2) . "/day):", 10, 'F1');
$pdf->addText(450, $y, "PHP " . number_format($b['base_amount'], 2), 10, 'F2');
$y -= 15;

if ($svcTypePdf === 'with_driver' || $driverFeePdf > 0) {
    $pdf->addText(40, $y, "Driver Fee:", 10, 'F1');
    $pdf->addText(450, $y, $driverFeePdf > 0 ? ("PHP " . number_format($driverFeePdf, 2)) : "Included", 10, 'F2');
    $y -= 15;
}

$pdf->addText(40, $y, "Mandatory Government VAT (12%):", 10, 'F1');
$pdf->addText(450, $y, "PHP " . number_format($b['vat_amount'], 2), 10, 'F2');
$y -= 15;

$pdf->addText(40, $y, "Toll Fee Responsibility:", 10, 'F1');
$pdf->addText(320, $y, $tollMetaPdf['label'], 9.5, 'F2');
$y -= 15;

if ($tollAmtPdf > 0) {
    $pdf->addText(40, $y, "Confirmed Post-Trip Toll Fees:", 10, 'F1');
    $pdf->addText(450, $y, "PHP " . number_format($tollAmtPdf, 2), 10, 'F2');
    $y -= 15;
}

$dmgPdf = (float)($b['damage_charge'] ?? 0);
if ($dmgPdf > 0) {
    $pdf->addText(40, $y, "Assessed Damage / Repair Charges:", 10, 'F1');
    $pdf->addText(450, $y, "PHP " . number_format($dmgPdf, 2), 10, 'F2');
    $y -= 15;
}

$discPdf = (float)($b['discount'] ?? 0);
if ($discPdf > 0) {
    $pdf->addText(40, $y, "Applied Discount / Rebate:", 10, 'F1');
    $pdf->addText(450, $y, "-PHP " . number_format($discPdf, 2), 10, 'F2');
    $y -= 15;
}

$pdf->addText(40, $y, "Pre-authorized Refundable Security Deposit:", 10, 'F1');
$pdf->addText(450, $y, "PHP " . number_format($b['deposit_amount'], 2), 10, 'F2');
$y -= 12;

$pdf->addLine(40, $y, 555, $y, 1);
$y -= 18;

$displayTotalPdf = ($b['final_total'] !== null && $b['final_total'] !== '')
    ? (float)$b['final_total']
    : max(0, (float)$b['total_price'] + $tollAmtPdf + $dmgPdf - $discPdf);
$totalLblPdf = ($b['status'] === 'completed') ? "FINAL SETTLED AMOUNT:" : "TOTAL PAYABLE NET AMOUNT:";
$pdf->addText(40, $y, $totalLblPdf, 12, 'F2');
$pdf->addText(440, $y, "PHP " . number_format($displayTotalPdf, 2), 13, 'F2');

// Footer notes (dynamically positioned below breakdown so no text overlaps)
$fy = min(360, $y - 26);
$pdf->addLine(40, $fy + 16, 555, $fy + 16, 0.5);
$pdf->addText(40, $fy, "RENTAL CONTRACT & TERMS SUMMARY:", 9, 'F2');
$pdf->addText(40, $fy - 14, "- Toll Fee Agreement: " . $tollMetaPdf['label'] . " (" . $tollMetaPdf['breakdown_val'] . ").", 8.5, 'F2');
$pdf->addText(40, $fy - 27, "- Primary driver/renter must present valid government ID / LTO license at vehicle handover.", 8.5, 'F1');
$pdf->addText(40, $fy - 40, "- Pickup deadline: " . date('F j, Y - g:i A', $deadlineTs) . " (Strict 2-hour grace window).", 8.5, 'F1');
$pdf->addText(40, $fy - 53, "- Refundable security deposit is released within 24 hours of vehicle return check-in inspection.", 8.5, 'F1');
$pdf->addText(40, $fy - 66, "- 24/7 Dedicated Customer Support and Fleet Command Hotline: (02) 8888-DRIVE.", 8.5, 'F1');

$pdf->addText(40, max(60, $fy - 92), "Generated by DriveSphere Fleet System on " . date('Y-m-d H:i:s') . " PHT - Authentic Digital Copy", 8, 'F3');

$output = $pdf->output();

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="DriveSphere_Receipt_' . $b['reference_code'] . '.pdf"');
header('Content-Length: ' . strlen($output));
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');
echo $output;
exit;
