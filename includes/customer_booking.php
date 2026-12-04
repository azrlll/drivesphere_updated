<?php
// Loads ONE reservation that belongs to the logged-in customer (used by receipt / return / charges pages).
function load_my_booking($pdo, $ref) {
    $uid = customer_user_id();
    if ($uid <= 0) {
        flash_set('error', 'Please log in to view your booking.');
        redirect('login.php');
    }

    $sql = "SELECT r.*, 
                   v.make, v.model, v.brand, v.year, v.category, v.tag_label, v.plate_number, 
                   v.image_path, v.image_url, v.transmission, v.fuel_type, v.seats, v.seating_capacity, 
                   v.passenger_doors, v.fuel_consumption, v.engine_specs, v.exterior_color, v.interior_color, v.daily_rate AS vehicle_daily_rate,
                   u.first_name, u.last_name, u.email as user_email
            FROM reservations r 
            JOIN vehicles v ON r.vehicle_id = v.id 
            LEFT JOIN users u ON r.user_id = u.id
            WHERE ";

    if (!empty($ref)) {
        $st = $pdo->prepare($sql . "r.reference_code = ? AND r.user_id = ? LIMIT 1");
        $st->execute([$ref, $uid]);
        $b = $st->fetch();
        if ($b) return $b;
    }

    // Fallback: pick the latest booking owned by this customer
    $st = $pdo->prepare($sql . "r.user_id = ? ORDER BY r.id DESC LIMIT 1");
    $st->execute([$uid]);
    $b = $st->fetch();
    if ($b) return $b;

    flash_set('error', 'Booking not found in your rental history.');
    redirect('customer/history.php');
}
