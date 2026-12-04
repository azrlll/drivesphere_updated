<?php
// actions/download_contract_pdf.php
// Generates a clean, multi-page official PDF Vehicle Rental Contract from the immutable `rental_contracts` snapshot.
require_once __DIR__ . '/../includes/functions.php';
$pdo = getDBConnection();

$isAdm = is_admin();
$custId = customer_user_id();

if (!$isAdm && $custId <= 0) {
    http_response_code(403);
    flash_set('error', 'Please log in to access your rental contract.');
    redirect('login.php');
}

$ref = trim((string)($_GET['ref'] ?? ''));
$resId = (int)($_GET['id'] ?? 0);

$booking = null;
if ($isAdm) {
    if ($resId > 0) {
        $st = $pdo->prepare("SELECT * FROM reservations WHERE id = ? LIMIT 1");
        $st->execute([$resId]);
        $booking = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif ($ref !== '') {
        $st = $pdo->prepare("SELECT * FROM reservations WHERE reference_code = ? LIMIT 1");
        $st->execute([$ref]);
        $booking = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
} else {
    if ($ref !== '') {
        $st = $pdo->prepare("SELECT * FROM reservations WHERE reference_code = ? AND user_id = ? LIMIT 1");
        $st->execute([$ref, $custId]);
        $booking = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } elseif ($resId > 0) {
        $st = $pdo->prepare("SELECT * FROM reservations WHERE id = ? AND user_id = ? LIMIT 1");
        $st->execute([$resId, $custId]);
        $booking = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

if (!$booking) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Access denied or booking not found.';
    exit;
}

if (!is_confirmed_booking_status($booking['status'] ?? '')) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Rental contracts are only issued for confirmed bookings.';
    exit;
}

$contract = ensure_rental_contract_for_confirmed_booking($pdo, (int)$booking['id']);
if (!$contract) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Rental contract not found.';
    exit;
}

class MultiPageContractPDF {
    private array $pages = [];
    private string $cur = '';
    private float $y = 795;

    public function __construct() {
        $this->newPage();
    }

    public function newPage(): void {
        if ($this->cur !== '') {
            $this->pages[] = $this->cur;
        }
        $this->cur = '';
        $this->y = 795;
    }

    private function esc(string $text): string {
        $map = [
            '₱' => 'PHP ', '•' => '-', '·' => '|', '–' => '-', '—' => '-',
            '“' => '"', '”' => '"', '‘' => "'", '’' => "'", '&bull;' => '-',
            '&times;' => 'x', '&mdash;' => '-', '&ndash;' => '-', '&amp;' => '&',
        ];
        $clean = strtr($text, $map);
        $clean = preg_replace('/[^\x20-\x7E]/', ' ', $clean);
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
    }

    public function ensureSpace(float $needed): void {
        if ($this->y - $needed < 55) {
            $this->newPage();
        }
    }

    public function addText(float $x, float $y, string $text, float $size = 10, string $font = 'F1'): void {
        $esc = $this->esc($text);
        $this->cur .= "BT /$font $size Tf $x $y Td ($esc) Tj ET\n";
    }

    public function addLine(float $x1, float $y1, float $x2, float $y2, float $width = 0.6): void {
        $this->cur .= "$width w $x1 $y1 m $x2 $y2 l S\n";
    }

    public function addSectionTitle(string $title): void {
        $this->ensureSpace(34);
        $this->y -= 6;
        $this->addText(40, $this->y, $title, 11, 'F2');
        $this->y -= 5;
        $this->addLine(40, $this->y, 555, $this->y, 0.8);
        $this->y -= 14;
    }

    public function addKV(string $label, string $value): void {
        $lines = explode("\n", wordwrap($value, 64, "\n", true));
        $this->ensureSpace(14 * count($lines) + 4);
        $this->addText(40, $this->y, $label . ':', 9.5, 'F2');
        foreach ($lines as $i => $ln) {
            $this->addText(195, $this->y - ($i * 13), $ln, 9.5, 'F1');
        }
        $this->y -= (13 * count($lines)) + 3;
    }

    public function addParagraph(string $heading, string $body): void {
        $lines = explode("\n", wordwrap($body, 94, "\n", true));
        $needed = ($heading !== '' ? 14 : 0) + (12 * count($lines)) + 8;
        $this->ensureSpace($needed);
        if ($heading !== '') {
            $this->addText(40, $this->y, $heading, 9.5, 'F2');
            $this->y -= 13;
        }
        foreach ($lines as $ln) {
            $this->addText(46, $this->y, $ln, 8.8, 'F1');
            $this->y -= 12;
        }
        $this->y -= 4;
    }

    public function getY(): float {
        return $this->y;
    }

    public function advance(float $dy): void {
        $this->y -= $dy;
    }

    public function output(): string {
        if ($this->cur !== '') {
            $this->pages[] = $this->cur;
            $this->cur = '';
        }

        $buf = "%PDF-1.4\n";
        $offsets = [];
        $objId = 1;
        $addObj = function (int $id, string $content) use (&$buf, &$offsets): void {
            $offsets[$id] = strlen($buf);
            $buf .= "$id 0 obj\n$content\nendobj\n";
        };

        // Reserve IDs: 1 = Catalog, 2 = Pages, 3/4/5 = Fonts
        $font1 = 3; $font2 = 4; $font3 = 5;
        $nextId = 6;
        $pageObjIds = [];
        $pageSpecs = [];
        $totalPages = count($this->pages);

        foreach ($this->pages as $idx => $stream) {
            $pNum = $idx + 1;
            $stream .= "BT /F3 8 Tf 40 30 Td (Page $pNum of $totalPages - DriveSphere Official Rental Contract) Tj ET\n";
            $contentId = $nextId++;
            $pageId = $nextId++;
            $pageObjIds[] = $pageId;
            $pageSpecs[] = [$contentId, $pageId, $stream];
        }

        $kidsStr = implode(' ', array_map(fn($pid) => "$pid 0 R", $pageObjIds));
        $addObj(1, "<< /Type /Catalog /Pages 2 0 R >>");
        $addObj(2, "<< /Type /Pages /Kids [$kidsStr] /Count $totalPages >>");
        $addObj($font1, "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>");
        $addObj($font2, "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>");
        $addObj($font3, "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique >>");

        foreach ($pageSpecs as [$contentId, $pageId, $stream]) {
            $len = strlen($stream);
            $addObj($contentId, "<< /Length $len >>\nstream\n$stream\nendstream");
            $addObj($pageId, "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents $contentId 0 R /Resources << /Font << /F1 $font1 0 R /F2 $font2 0 R /F3 $font3 0 R >> >> >>");
        }

        ksort($offsets);
        $xrefPos = strlen($buf);
        $maxId = max(array_keys($offsets));
        $buf .= "xref\n0 " . ($maxId + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $maxId; $i++) {
            $buf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $buf .= "trailer\n<< /Size " . ($maxId + 1) . " /Root 1 0 R >>\nstartxref\n$xrefPos\n%%EOF";
        return $buf;
    }
}

$pdf = new MultiPageContractPDF();

// Title Block
$pdf->addText(40, $pdf->getY(), strtoupper($contract['company_name_snapshot']) . " - VEHICLE RENTAL CONTRACT", 14, 'F2');
$pdf->advance(15);
$pdf->addText(40, $pdf->getY(), $contract['company_contact_snapshot'], 8.5, 'F1');
$pdf->advance(14);
$pdf->addText(40, $pdf->getY(), "Contract No.: " . $contract['contract_number'] . "   |   Booking Ref: " . $contract['booking_reference'] . "   |   Issued: " . date('M j, Y g:i A', strtotime($contract['generated_at'])) . " PHT", 9, 'F2');
$pdf->advance(8);
$pdf->addLine(40, $pdf->getY(), 555, $pdf->getY(), 1.4);
$pdf->advance(14);

// 1. Renter Information
$pdf->addSectionTitle("1. RENTER INFORMATION");
$pdf->addKV("Full Name", $contract['renter_full_name']);
$pdf->addKV("Contact Number", $contract['renter_phone'] ?: 'N/A');
$pdf->addKV("Email Address", $contract['renter_email'] ?: 'N/A');
$pdf->addKV("Address", $contract['renter_address'] ?: 'N/A');
$pdf->addKV("Valid ID / License", $contract['renter_id_details'] ?: 'N/A');

// 2. Vehicle Information
$pdf->addSectionTitle("2. VEHICLE INFORMATION");
$pdf->addKV("Vehicle Name / Model", $contract['vehicle_name']);
$pdf->addKV("Plate Number", $contract['vehicle_plate'] ?: 'N/A');
$pdf->addKV("Vehicle Identification", $contract['vehicle_identifier']);
$pdf->addKV("Pick-up Location", $contract['pickup_location']);
$pdf->addKV("Return Location", $contract['return_location']);

// 3. Rental Details & Agreed Charges
$tollMetaPdf = get_toll_policy_meta($contract['toll_responsibility'] ?? 'renter_pays');
$pdf->addSectionTitle("3. RENTAL DETAILS & AGREED CHARGES");
$pdf->addKV("Booking Reference", $contract['booking_reference']);
$pdf->addKV("Pick-up Date & Time", date('F j, Y - g:i A', strtotime($contract['pickup_datetime'])) . ' PHT');
$pdf->addKV("Expected Return", date('F j, Y - g:i A', strtotime($contract['return_datetime'])) . ' PHT');
$pdf->addKV("Rental Duration", ((int)$contract['rental_days']) . ' Day(s)');
$pdf->addKV("Service Option", service_type_label($contract['service_type'] ?? 'self_drive'));
$pdf->addKV("Driving Location", driving_location_label($contract['driving_location'] ?? 'city'));
$pdf->addKV("Agreed Rental Rate", 'PHP ' . number_format((float)$contract['agreed_daily_rate'], 2) . ' / day');
$pdf->addKV("Base Rental (excl. VAT)", 'PHP ' . number_format((float)$contract['base_amount'], 2));
if (($contract['service_type'] ?? 'self_drive') === 'with_driver' || (float)$contract['driver_fee'] > 0) {
    $pdf->addKV("Driver Charges", (float)$contract['driver_fee'] > 0 ? ('PHP ' . number_format((float)$contract['driver_fee'], 2)) : 'Included in With-Driver Rate');
}
$pdf->addKV("Mandatory VAT (12%)", 'PHP ' . number_format((float)$contract['vat_amount'], 2) . ' (Included in Total)');
$pdf->addKV("Toll Fee Responsibility", $tollMetaPdf['label'] . ' (' . $tollMetaPdf['breakdown_val'] . ')');
$pdf->addParagraph("Toll Fee Clause:", $contract['toll_clause_snapshot']);
$pdf->addKV("Security Deposit", 'PHP ' . number_format((float)$contract['security_deposit'], 2) . ' (Refundable Hold)');
if (!empty($contract['other_agreed_charges'])) {
    $pdf->addParagraph("Other Agreed Charges & Notes:", str_replace("\n", "; ", $contract['other_agreed_charges']));
}
$pdf->addKV("TOTAL AGREED AMOUNT", 'PHP ' . number_format((float)$contract['total_agreed_amount'], 2));

if (!empty($booking['toll_notes'])) {
    $pdf->addParagraph("Documented Post-Confirmation Addendum:", str_replace("\n", " | ", trim((string)$booking['toll_notes'])));
}

// 4. Vehicle Damage & Responsibility
$pdf->addSectionTitle("4. VEHICLE DAMAGE & RESPONSIBILITY");
$damageSecs = json_decode((string)($contract['damage_policy_snapshot'] ?? ''), true);
if (!is_array($damageSecs) || empty($damageSecs)) {
    $damageSecs = get_contract_damage_policy_sections();
}
foreach ($damageSecs as $i => $ds) {
    $pdf->addParagraph("4." . ($i + 1) . " " . ($ds['title'] ?? ''), (string)($ds['body'] ?? ''));
}

// 5. Early Return Policy
$earlyOpts = get_early_return_policy_options();
$earlyLbl = $earlyOpts[$contract['early_return_policy_key'] ?? 'non_refundable'] ?? $earlyOpts['non_refundable'];
$pdf->addSectionTitle("5. EARLY RETURN POLICY");
$pdf->addParagraph("Approved Policy: " . $earlyLbl, (string)$contract['early_return_policy_snapshot']);

// 6. Late Return Policy
$pdf->addSectionTitle("6. LATE RETURN POLICY");
$pdf->addParagraph("Approved Late-Return & Overtime Rules", (string)$contract['late_return_policy_snapshot']);

// Governing Terms & Conditions Reference
$pdfTermsCode = trim((string)($contract['terms_version_code'] ?? ($booking['terms_version_code'] ?? '')));
$pdfTermsAt   = $contract['terms_accepted_at'] ?? ($booking['terms_accepted_at'] ?? null);
if ($pdfTermsCode !== '') {
    $pdf->addKV("Accepted Terms Version", $pdfTermsCode . (!empty($pdfTermsAt) ? (' (Accepted ' . date('M j, Y g:i A', strtotime($pdfTermsAt)) . ' PHT)') : ''));
}

// 7. Contract Acknowledgment Record
$pdf->addSectionTitle("7. CONTRACT ACKNOWLEDGMENT RECORD");
$pdf->addParagraph(
    "Acknowledgment Notice:",
    "Digital acknowledgment records that the party reviewed and acknowledged this contract in DriveSphere and is not represented as a legally certified electronic signature where statutory or physical signing requirements apply."
);
$renterAckStr = !empty($contract['renter_acknowledged_at'])
    ? ($contract['renter_acknowledged_name'] . ' on ' . date('M j, Y g:i A', strtotime($contract['renter_acknowledged_at'])) . ' PHT')
    : 'Pending Acknowledgment';
$repAckStr = !empty($contract['company_acknowledged_at'])
    ? ($contract['company_rep_name'] . ' (' . ($contract['company_rep_title'] ?: 'Authorized Representative') . ') on ' . date('M j, Y g:i A', strtotime($contract['company_acknowledged_at'])) . ' PHT')
    : 'Pending Acknowledgment';
$pdf->addKV("Renter Acknowledgment", $renterAckStr);
$pdf->addKV("Company Representative", $repAckStr);

$pdf->ensureSpace(60);
$pdf->advance(24);
$sy = $pdf->getY();
$pdf->addLine(40, $sy, 265, $sy, 0.7);
$pdf->addLine(315, $sy, 555, $sy, 0.7);
$pdf->addText(40, $sy - 12, "Renter Signature Over Printed Name & Date", 8, 'F1');
$pdf->addText(315, $sy - 12, "Authorized Company Representative & Date", 8, 'F1');

$pdfContent = $pdf->output();
$safeName = preg_replace('/[^A-Za-z0-9\-_]/', '', $contract['contract_number']);

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="DriveSphere-Contract-' . $safeName . '.pdf"');
header('Content-Length: ' . strlen($pdfContent));
header('Cache-Control: private, max-age=0, must-revalidate');
header('Pragma: public');

echo $pdfContent;
exit;
