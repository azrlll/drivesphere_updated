<?php
/**
 * Safe, idempotent auto-schema synchronization for both local XAMPP (MariaDB)
 * and InfinityFree (MySQL). Runs once per session (and on CLI) using standard
 * SHOW TABLES / SHOW COLUMNS / SHOW INDEX queries so neither MariaDB nor MySQL
 * breaks when code is deployed to InfinityFree for testing.
 */
function ensure_app_schema(PDO $pdo): void {
    static $ranInRequest = false;
    if ($ranInRequest) {
        return;
    }
    $ranInRequest = true;

    $schemaVersion = 15;
    if (PHP_SAPI !== 'cli' && (int)($_SESSION['ds_schema_version'] ?? 0) === $schemaVersion) {
        return;
    }

    try {
        $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
        $hasTable = static fn(string $name): bool => in_array($name, $tables, true);

        $getCols = static function (PDO $pdo, string $table): array {
            return $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
        };

        $addColIfMissing = static function (PDO $pdo, string $table, array &$cols, string $col, string $definition): void {
            if (!in_array($col, $cols, true)) {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$definition}");
                $cols[] = $col;
            }
        };

        // 1. Ensure branches table exists
        if (!$hasTable('branches')) {
            $pdo->exec("
                CREATE TABLE `branches` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `code` VARCHAR(50) NOT NULL UNIQUE,
                  `name` VARCHAR(150) NOT NULL,
                  `address` VARCHAR(255) NOT NULL,
                  `city` VARCHAR(100) NOT NULL,
                  `province` VARCHAR(100) NOT NULL,
                  `latitude` DECIMAL(10,7) DEFAULT NULL,
                  `longitude` DECIMAL(10,7) DEFAULT NULL,
                  `opening_time` TIME NOT NULL DEFAULT '08:00:00',
                  `closing_time` TIME NOT NULL DEFAULT '20:00:00',
                  `operating_hours` VARCHAR(100) NOT NULL DEFAULT '8:00 AM – 8:00 PM',
                  `phone` VARCHAR(50) NOT NULL DEFAULT '(02) 8888-3748',
                  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $tables[] = 'branches';
        }

        // 2. Ensure system_settings table exists
        if (!$hasTable('system_settings')) {
            $pdo->exec("
                CREATE TABLE `system_settings` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `setting_key` VARCHAR(100) NOT NULL UNIQUE,
                  `setting_value` TEXT NOT NULL,
                  `description` VARCHAR(255) DEFAULT NULL,
                  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $tables[] = 'system_settings';
        }

        // Seed default system settings if missing (24-48 hour advance policy)
        $defaults = [
            ['office_hours_start', '08:00', 'Daily office opening time (8:00 AM PHT)'],
            ['office_hours_end', '20:00', 'Daily office closing time (8:00 PM PHT)'],
            ['advance_min_hours', '24', 'Minimum advance booking requirement (24 hours before pickup)'],
            ['advance_max_hours', '48', 'Maximum advance booking window (48 hours before pickup)'],
            ['lead_time_min_hours', '1', 'Minimum lead time restriction (1 hour before pickup)'],
            ['same_day_rental_allowed', '1', 'Allow same-day pickup and return durations if advance policy is satisfied'],
            ['toll_policy_self_drive', 'renter_pays', 'Default toll fee responsibility for Self-Drive rentals'],
            ['toll_policy_with_driver', 'renter_pays', 'Default toll fee responsibility for With-Driver rentals'],
            ['contract_early_return_policy', 'non_refundable', 'Approved company policy for unused rental time on early return (non_refundable, partial_refund, full_refund, case_by_case)'],
            ['contract_early_return_details', 'Unused rental days resulting from an early vehicle return are non-refundable unless a written modification is explicitly approved by DriveSphere Fleet Command. No automatic charges or deductions are applied without an approved company rule and documented agreement.', 'Detailed early-return terms included in generated rental contracts'],
            ['contract_late_return_rules', 'A 30-minute return grace period applies after the scheduled return time. Any anticipated delay must be reported to DriveSphere Fleet Command before the scheduled return deadline. Overtime or additional-day charges apply strictly according to the approved DriveSphere rate schedule and agreed rental rate, and will be documented in the post-rental settlement record.', 'Approved late-return rules included in generated rental contracts'],
            ['verify_require_self_drive', '1', 'Require approved identity and driver documents before Self-Drive bookings'],
            ['verify_require_with_driver', '1', 'Require approved identity verification before With-Driver bookings'],
            ['verify_nbi_policy', 'none', 'NBI Clearance policy: none (optional), out_of_town, self_drive, or all'],
            ['verify_nbi_business_reason', '', 'Approved business reason if NBI Clearance is required for a rental policy'],
            ['verify_doc_retention_days', '90', 'Document retention period in days before eligible deletion/purge'],
            ['same_day_booking_mode', 'enabled', 'Same-day booking mode: enabled, disabled, selected_vehicles, or selected_hours'],
            ['same_day_hours_start', '08:00', 'Same-day pickup window start (PHT) when mode is selected_hours'],
            ['same_day_hours_end', '18:00', 'Same-day pickup window end (PHT) when mode is selected_hours'],
            ['same_day_cutoff_hours', '1', 'Minimum hours before pickup for same-day booking requests (default 1 hour)'],
        ];
        $stSet = $pdo->prepare("INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`, `description`) VALUES (?, ?, ?)");
        foreach ($defaults as $d) {
            $stSet->execute($d);
        }

        // 3. Ensure vehicles columns exist
        if ($hasTable('vehicles')) {
            $vCols = $getCols($pdo, 'vehicles');
            $addColIfMissing($pdo, 'vehicles', $vCols, 'brand', "VARCHAR(50) NOT NULL DEFAULT ''");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'year', "INT(4) NOT NULL DEFAULT 2024");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'category', "VARCHAR(50) NOT NULL DEFAULT 'Sedan'");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'seating_capacity', "INT(11) NOT NULL DEFAULT 5");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'image_path', "VARCHAR(255) NOT NULL DEFAULT ''");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'odometer', "INT NOT NULL DEFAULT 12000");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'is_posted', "TINYINT(1) NOT NULL DEFAULT 1");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'fuel_level', "VARCHAR(30) NOT NULL DEFAULT '90% Full'");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'next_pms', "VARCHAR(50) NOT NULL DEFAULT '30,000 km'");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'condition_status', "VARCHAR(100) NOT NULL DEFAULT 'Good Condition'");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'condition_type', "VARCHAR(30) NOT NULL DEFAULT 'good'");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'tag_class', "VARCHAR(100) DEFAULT NULL");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'specs_text', "VARCHAR(150) DEFAULT NULL");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'fuel_consumption', "VARCHAR(50) DEFAULT '14.5 km/L'");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'engine_specs', "VARCHAR(100) DEFAULT ''");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'exterior_color', "VARCHAR(50) DEFAULT 'Platinum White Pearl'");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'interior_color', "VARCHAR(50) DEFAULT 'Dual-Tone Black & Charcoal'");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'passenger_doors', "INT(11) DEFAULT 4");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'branch_id', "INT DEFAULT 1");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'rate_self_city', "DECIMAL(10,2) DEFAULT NULL");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'rate_self_out_of_town', "DECIMAL(10,2) DEFAULT NULL");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'rate_driver_city', "DECIMAL(10,2) DEFAULT NULL");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'rate_driver_out_of_town', "DECIMAL(10,2) DEFAULT NULL");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'toll_responsibility', "VARCHAR(30) DEFAULT NULL");
            $addColIfMissing($pdo, 'vehicles', $vCols, 'allow_same_day', "TINYINT(1) NOT NULL DEFAULT 1");
        }

        // 4. Ensure reservations columns exist
        if ($hasTable('reservations')) {
            $rCols = $getCols($pdo, 'reservations');
            $addColIfMissing($pdo, 'reservations', $rCols, 'branch_id', "INT DEFAULT 1");
            $addColIfMissing($pdo, 'reservations', $rCols, 'pickup_time', "TIME DEFAULT '09:00:00'");
            $addColIfMissing($pdo, 'reservations', $rCols, 'return_time', "TIME DEFAULT '18:00:00'");
            $addColIfMissing($pdo, 'reservations', $rCols, 'payment_method', "VARCHAR(50) DEFAULT 'Cash on Pickup'");
            $addColIfMissing($pdo, 'reservations', $rCols, 'payment_reference', "VARCHAR(100) DEFAULT NULL");
            $addColIfMissing($pdo, 'reservations', $rCols, 'payment_status', "ENUM('pending','verified','refunded','cancelled') DEFAULT 'pending'");
            $addColIfMissing($pdo, 'reservations', $rCols, 'rejection_reason', "VARCHAR(255) DEFAULT NULL");
            $addColIfMissing($pdo, 'reservations', $rCols, 'customer_return_confirmed_at', "DATETIME DEFAULT NULL");
            $addColIfMissing($pdo, 'reservations', $rCols, 'service_type', "VARCHAR(20) NOT NULL DEFAULT 'self_drive'");
            $addColIfMissing($pdo, 'reservations', $rCols, 'driving_location', "VARCHAR(20) NOT NULL DEFAULT 'city'");
            $addColIfMissing($pdo, 'reservations', $rCols, 'daily_rate', "DECIMAL(10,2) DEFAULT NULL");
            $addColIfMissing($pdo, 'reservations', $rCols, 'driver_fee', "DECIMAL(10,2) NOT NULL DEFAULT 0.00");
            $addColIfMissing($pdo, 'reservations', $rCols, 'toll_responsibility', "VARCHAR(30) NOT NULL DEFAULT 'renter_pays'");
            $addColIfMissing($pdo, 'reservations', $rCols, 'toll_fee_amount', "DECIMAL(10,2) DEFAULT NULL");
            $addColIfMissing($pdo, 'reservations', $rCols, 'toll_notes', "TEXT DEFAULT NULL");
            $addColIfMissing($pdo, 'reservations', $rCols, 'renter_address', "VARCHAR(255) DEFAULT NULL");
            $addColIfMissing($pdo, 'reservations', $rCols, 'is_same_day', "TINYINT(1) NOT NULL DEFAULT 0");
            $addColIfMissing($pdo, 'reservations', $rCols, 'terms_version_id', "INT DEFAULT NULL");
            $addColIfMissing($pdo, 'reservations', $rCols, 'terms_version_code', "VARCHAR(32) DEFAULT NULL");
            $addColIfMissing($pdo, 'reservations', $rCols, 'terms_accepted_at', "DATETIME DEFAULT NULL");
        }

        // 4B. Ensure users.address, terms acceptance & renter verification tracking columns exist
        if ($hasTable('users')) {
            $uCols = $getCols($pdo, 'users');
            $addColIfMissing($pdo, 'users', $uCols, 'address', "VARCHAR(255) DEFAULT NULL");
            $addColIfMissing($pdo, 'users', $uCols, 'terms_version_id', "INT DEFAULT NULL");
            $addColIfMissing($pdo, 'users', $uCols, 'terms_version_code', "VARCHAR(32) DEFAULT NULL");
            $addColIfMissing($pdo, 'users', $uCols, 'terms_accepted_at', "DATETIME DEFAULT NULL");
            $addColIfMissing($pdo, 'users', $uCols, 'verification_status', "ENUM('incomplete','pending','verified','rejected') NOT NULL DEFAULT 'incomplete'");
            $addColIfMissing($pdo, 'users', $uCols, 'verification_intent', "ENUM('self_drive','with_driver') NOT NULL DEFAULT 'self_drive'");
            $addColIfMissing($pdo, 'users', $uCols, 'verification_submitted_at', "DATETIME DEFAULT NULL");
            $addColIfMissing($pdo, 'users', $uCols, 'verification_approved_at', "DATETIME DEFAULT NULL");
            $addColIfMissing($pdo, 'users', $uCols, 'verification_approved_by', "INT DEFAULT NULL");
            $addColIfMissing($pdo, 'users', $uCols, 'verification_approved_by_name', "VARCHAR(120) DEFAULT NULL");
        }

        // 4C. Ensure rental_contracts table exists (immutable historical snapshot per confirmed booking)
        if (!$hasTable('rental_contracts')) {
            $pdo->exec("
                CREATE TABLE `rental_contracts` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `contract_number` VARCHAR(32) NOT NULL UNIQUE,
                  `reservation_id` INT NOT NULL UNIQUE,
                  `user_id` INT DEFAULT NULL,
                  `vehicle_id` INT NOT NULL,
                  `booking_reference` VARCHAR(40) NOT NULL,
                  `renter_full_name` VARCHAR(120) NOT NULL,
                  `renter_phone` VARCHAR(40) NOT NULL DEFAULT '',
                  `renter_email` VARCHAR(120) NOT NULL DEFAULT '',
                  `renter_address` VARCHAR(255) NOT NULL DEFAULT '',
                  `renter_id_details` VARCHAR(120) NOT NULL DEFAULT '',
                  `vehicle_name` VARCHAR(160) NOT NULL,
                  `vehicle_plate` VARCHAR(30) NOT NULL DEFAULT '',
                  `vehicle_identifier` VARCHAR(160) NOT NULL DEFAULT '',
                  `pickup_location` VARCHAR(150) NOT NULL,
                  `return_location` VARCHAR(150) NOT NULL,
                  `pickup_datetime` DATETIME NOT NULL,
                  `return_datetime` DATETIME NOT NULL,
                  `rental_days` INT NOT NULL DEFAULT 1,
                  `service_type` VARCHAR(20) NOT NULL DEFAULT 'self_drive',
                  `driving_location` VARCHAR(20) NOT NULL DEFAULT 'city',
                  `agreed_daily_rate` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                  `base_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                  `driver_fee` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                  `vat_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                  `toll_responsibility` VARCHAR(30) NOT NULL DEFAULT 'renter_pays',
                  `toll_clause_snapshot` TEXT NOT NULL,
                  `security_deposit` DECIMAL(10,2) NOT NULL DEFAULT 5000.00,
                  `other_agreed_charges` TEXT DEFAULT NULL,
                  `total_agreed_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                  `damage_policy_snapshot` TEXT NOT NULL,
                  `early_return_policy_key` VARCHAR(30) NOT NULL DEFAULT 'non_refundable',
                  `early_return_policy_snapshot` TEXT NOT NULL,
                  `late_return_policy_snapshot` TEXT NOT NULL,
                  `company_name_snapshot` VARCHAR(150) NOT NULL DEFAULT 'DriveSphere Mobility',
                  `company_contact_snapshot` VARCHAR(255) NOT NULL DEFAULT '',
                  `renter_acknowledged_at` DATETIME DEFAULT NULL,
                  `renter_acknowledged_name` VARCHAR(120) DEFAULT NULL,
                  `renter_acknowledged_ip` VARCHAR(45) DEFAULT NULL,
                  `company_rep_user_id` INT DEFAULT NULL,
                  `company_rep_name` VARCHAR(120) DEFAULT NULL,
                  `company_rep_title` VARCHAR(100) DEFAULT NULL,
                  `company_acknowledged_at` DATETIME DEFAULT NULL,
                  `terms_version_id` INT DEFAULT NULL,
                  `terms_version_code` VARCHAR(32) DEFAULT NULL,
                  `terms_accepted_at` DATETIME DEFAULT NULL,
                  `generated_at` DATETIME NOT NULL,
                  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                  INDEX `idx_rc_user` (`user_id`),
                  INDEX `idx_rc_booking_ref` (`booking_reference`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $tables[] = 'rental_contracts';
        } else {
            $rcCols = $getCols($pdo, 'rental_contracts');
            $addColIfMissing($pdo, 'rental_contracts', $rcCols, 'terms_version_id', "INT DEFAULT NULL");
            $addColIfMissing($pdo, 'rental_contracts', $rcCols, 'terms_version_code', "VARCHAR(32) DEFAULT NULL");
            $addColIfMissing($pdo, 'rental_contracts', $rcCols, 'terms_accepted_at', "DATETIME DEFAULT NULL");
        }

        // 4D. Ensure vehicle_inspections table exists (before-release and after-return condition records)
        if (!$hasTable('vehicle_inspections')) {
            $pdo->exec("
                CREATE TABLE `vehicle_inspections` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `reservation_id` INT NOT NULL,
                  `vehicle_id` INT NOT NULL,
                  `user_id` INT DEFAULT NULL,
                  `inspection_type` ENUM('pre_release','post_return') NOT NULL,
                  `inspected_by` INT DEFAULT NULL,
                  `inspector_name` VARCHAR(120) NOT NULL DEFAULT '',
                  `inspected_at` DATETIME NOT NULL,
                  `existing_scratches` TEXT DEFAULT NULL,
                  `existing_dents` TEXT DEFAULT NULL,
                  `broken_missing_parts` TEXT DEFAULT NULL,
                  `interior_condition` VARCHAR(120) DEFAULT NULL,
                  `tire_condition` VARCHAR(120) DEFAULT NULL,
                  `other_issues` TEXT DEFAULT NULL,
                  `return_condition` VARCHAR(120) DEFAULT NULL,
                  `new_visible_damage` TEXT DEFAULT NULL,
                  `missing_accessories` TEXT DEFAULT NULL,
                  `fuel_level` VARCHAR(50) NOT NULL DEFAULT '',
                  `odometer_reading` INT NOT NULL DEFAULT 0,
                  `remarks` TEXT DEFAULT NULL,
                  `photos_json` TEXT DEFAULT NULL,
                  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  UNIQUE KEY `uq_res_insp_type` (`reservation_id`, `inspection_type`),
                  INDEX `idx_vi_vehicle` (`vehicle_id`),
                  INDEX `idx_vi_user` (`user_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $tables[] = 'vehicle_inspections';
        }

        // 4E. Ensure damage_reports table exists (documented damage reports separate from automatic billing)
        if (!$hasTable('damage_reports')) {
            $pdo->exec("
                CREATE TABLE `damage_reports` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `report_code` VARCHAR(32) NOT NULL UNIQUE,
                  `reservation_id` INT NOT NULL,
                  `vehicle_id` INT NOT NULL,
                  `user_id` INT DEFAULT NULL,
                  `inspection_id` INT DEFAULT NULL,
                  `title` VARCHAR(160) NOT NULL,
                  `severity` ENUM('Minor','Moderate','Major') NOT NULL DEFAULT 'Minor',
                  `description` TEXT NOT NULL,
                  `photos_json` TEXT DEFAULT NULL,
                  `estimated_repair_cost` DECIMAL(10,2) DEFAULT NULL,
                  `final_approved_cost` DECIMAL(10,2) DEFAULT NULL,
                  `repair_expenses` DECIMAL(10,2) DEFAULT NULL,
                  `responsibility_determination` VARCHAR(50) NOT NULL DEFAULT 'under_review',
                  `status` VARCHAR(30) NOT NULL DEFAULT 'reported',
                  `admin_remarks` TEXT DEFAULT NULL,
                  `reported_by` INT DEFAULT NULL,
                  `reported_by_name` VARCHAR(120) NOT NULL DEFAULT '',
                  `reviewed_by` INT DEFAULT NULL,
                  `reviewed_at` DATETIME DEFAULT NULL,
                  `created_at` DATETIME NOT NULL,
                  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  INDEX `idx_dr_res` (`reservation_id`),
                  INDEX `idx_dr_veh` (`vehicle_id`),
                  INDEX `idx_dr_user` (`user_id`),
                  INDEX `idx_dr_status` (`status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $tables[] = 'damage_reports';
        }

        // 4F. Ensure customer_documents table exists (protected renter verification documents)
        if (!$hasTable('customer_documents')) {
            $pdo->exec("
                CREATE TABLE `customer_documents` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `user_id` INT NOT NULL,
                  `document_type` VARCHAR(40) NOT NULL,
                  `document_subtype` VARCHAR(80) DEFAULT NULL,
                  `document_number` VARCHAR(80) DEFAULT NULL,
                  `stored_filename` VARCHAR(180) NOT NULL,
                  `original_filename` VARCHAR(180) NOT NULL DEFAULT '',
                  `mime_type` VARCHAR(80) NOT NULL,
                  `file_size` INT NOT NULL DEFAULT 0,
                  `expires_at` DATE DEFAULT NULL,
                  `status` ENUM('pending','approved','rejected','expired') NOT NULL DEFAULT 'pending',
                  `rejection_reason` VARCHAR(255) DEFAULT NULL,
                  `reviewed_by` INT DEFAULT NULL,
                  `reviewed_by_name` VARCHAR(120) DEFAULT NULL,
                  `reviewed_at` DATETIME DEFAULT NULL,
                  `retention_delete_after` DATE DEFAULT NULL,
                  `uploaded_at` DATETIME NOT NULL,
                  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                  UNIQUE KEY `uq_user_doctype` (`user_id`, `document_type`),
                  INDEX `idx_cd_status` (`status`),
                  INDEX `idx_cd_user` (`user_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $tables[] = 'customer_documents';
        }

        // 4G. Ensure terms_versions table exists (immutable published Terms & Conditions versions)
        if (!$hasTable('terms_versions')) {
            $pdo->exec("
                CREATE TABLE `terms_versions` (
                  `id` INT AUTO_INCREMENT PRIMARY KEY,
                  `version_code` VARCHAR(32) NOT NULL UNIQUE,
                  `title` VARCHAR(180) NOT NULL DEFAULT 'DriveSphere Vehicle Rental Terms and Conditions',
                  `effective_date` DATE NOT NULL,
                  `summary_of_changes` TEXT DEFAULT NULL,
                  `sections_json` LONGTEXT NOT NULL,
                  `is_active` TINYINT(1) NOT NULL DEFAULT 0,
                  `published_by` INT DEFAULT NULL,
                  `published_by_name` VARCHAR(120) DEFAULT NULL,
                  `published_at` DATETIME NOT NULL,
                  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                  INDEX `idx_tv_active` (`is_active`),
                  INDEX `idx_tv_code` (`version_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            $tables[] = 'terms_versions';
        }

        // 5. Ensure inquiries attachment_path exists
        if ($hasTable('inquiries')) {
            $iCols = $getCols($pdo, 'inquiries');
            $addColIfMissing($pdo, 'inquiries', $iCols, 'attachment_path', "VARCHAR(255) DEFAULT NULL");
        }

        // 6. Ensure notifications.type supports 'inquiry'
        if ($hasTable('notifications')) {
            $nTypeRow = $pdo->query("SHOW COLUMNS FROM `notifications` LIKE 'type'")->fetch(PDO::FETCH_ASSOC);
            if ($nTypeRow && stripos((string)($nTypeRow['Type'] ?? ''), "'inquiry'") === false) {
                $pdo->exec("ALTER TABLE `notifications` MODIFY `type` ENUM('booking','payment','security','fleet','inquiry') NOT NULL DEFAULT 'booking'");
            }
        }

        // 7. Ensure reviews columns exist & drop restrictive uq_review (reviewer_name, review_date)
        if ($hasTable('reviews')) {
            $rvCols = $getCols($pdo, 'reviews');
            $addColIfMissing($pdo, 'reviews', $rvCols, 'vehicle_id', "INT DEFAULT NULL");
            $addColIfMissing($pdo, 'reviews', $rvCols, 'user_id', "INT DEFAULT NULL");
            $addColIfMissing($pdo, 'reviews', $rvCols, 'reservation_id', "INT DEFAULT NULL");

            $idxRows = $pdo->query("SHOW INDEX FROM `reviews` WHERE Key_name = 'uq_review'")->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($idxRows)) {
                $pdo->exec("ALTER TABLE `reviews` DROP INDEX `uq_review`");
            }
        }

        // 8. Auto-repair broken vehicle records (mismatched category_id, broken image_path, unrealistic <₱500 test rates)
        if ($hasTable('vehicles') && $hasTable('categories')) {
            $catMap = [];
            foreach ($pdo->query("SELECT id, LOWER(slug) AS slug FROM `categories`")->fetchAll(PDO::FETCH_ASSOC) as $cr) {
                $catMap[$cr['slug']] = (int)$cr['id'];
            }
            $defaultRates = [
                'sedan'     => 1800,
                'hatchback' => 1500,
                'suv'       => 3800,
                'mpv'       => 2500,
                'van'       => 4500,
                'pickup'    => 3500,
            ];
            $projRoot = dirname(__DIR__);
            $vRows = $pdo->query("SELECT id, brand, make, model, category_id, category, daily_rate, image_path, image_url FROM `vehicles`")->fetchAll(PDO::FETCH_ASSOC);
            $updVeh = $pdo->prepare("UPDATE `vehicles` SET category_id = ?, daily_rate = ?, image_path = ?, image_url = ? WHERE id = ?");

            foreach ($vRows as $vr) {
                $vId = (int)$vr['id'];
                $catSlug = strtolower(trim((string)($vr['category'] ?? '')));
                $newCatId = (int)$vr['category_id'];
                if ($catSlug !== '' && isset($catMap[$catSlug]) && $catMap[$catSlug] !== $newCatId) {
                    $newCatId = $catMap[$catSlug];
                }

                $newRate = (float)$vr['daily_rate'];
                if ($newRate < 500) {
                    $newRate = (float)($defaultRates[$catSlug] ?? 1800);
                }

                $currImg = trim((string)($vr['image_path'] ?: $vr['image_url'] ?? ''));
                $newImg = $currImg;
                $isExternal = ($currImg !== '' && (str_starts_with($currImg, 'http://') || str_starts_with($currImg, 'https://')));
                $localClean = ltrim(str_replace('\\', '/', $currImg), '/');

                if (!$isExternal && ($localClean === '' || !is_file($projRoot . '/' . $localClean))) {
                    $matched = null;
                    if ($localClean !== '') {
                        $bn = basename($localClean);
                        foreach (['assets/images/vehicles/', 'images/vehicles/', 'images/'] as $d) {
                            if (is_file($projRoot . '/' . $d . $bn)) {
                                $matched = $d . $bn;
                                break;
                            }
                        }
                    }
                    if ($matched === null) {
                        $label = trim((($vr['brand'] ?: $vr['make']) ?? '') . ' ' . ($vr['model'] ?? ''));
                        $words = preg_split('/[^a-z0-9]+/i', strtolower($label), -1, PREG_SPLIT_NO_EMPTY);
                        $slugs = [];
                        if (count($words) >= 2) {
                            $slugs[] = implode('-', $words);
                            $slugs[] = $words[0] . '-' . $words[1];
                            if (count($words) >= 3) {
                                $slugs[] = $words[0] . '-' . $words[1] . '-' . $words[2];
                            }
                        }
                        foreach (array_unique($slugs) as $sl) {
                            foreach (['jpg', 'png', 'webp', 'jpeg'] as $ext) {
                                $cand = 'assets/images/vehicles/' . $sl . '.' . $ext;
                                if (is_file($projRoot . '/' . $cand)) {
                                    $matched = $cand;
                                    break 2;
                                }
                            }
                        }
                    }
                    if ($matched !== null) {
                        $newImg = $matched;
                    }
                }

                if ($newCatId !== (int)$vr['category_id'] || abs($newRate - (float)$vr['daily_rate']) > 0.001 || $newImg !== $currImg) {
                    $updVeh->execute([$newCatId, $newRate, $newImg, $newImg, $vId]);
                }
            }
        }

        // 9. Ensure default pre-provisioned Admin account exists (never overwrites existing credentials)
        if ($hasTable('users')) {
            $admExists = $pdo->prepare("SELECT id FROM `users` WHERE email = ? LIMIT 1");
            $admExists->execute(['admin@drivesphere.ph']);
            if (!$admExists->fetch()) {
                $pdo->prepare("INSERT INTO `users` (first_name, last_name, email, phone, password, role) VALUES (?, ?, ?, ?, ?, 'admin')")
                    ->execute(['System', 'Admin', 'admin@drivesphere.ph', '+63 917 888 0000', '$2b$12$i3p0RX.uiFmcDFt.0xxGy.Or1So83VNHhlKdUHE4OR9G5DRdaAzbq']);
            }
        }

        // 10. Sync stale vehicles.status='rented' against real active en_route reservations
        if ($hasTable('vehicles') && $hasTable('reservations')) {
            $pdo->exec("
                UPDATE `vehicles` v
                SET v.status = 'available'
                WHERE v.status = 'rented'
                  AND NOT EXISTS (
                      SELECT 1 FROM `reservations` r
                      WHERE r.vehicle_id = v.id AND r.status = 'en_route'
                  )
            ");
            $pdo->exec("
                UPDATE `vehicles` v
                SET v.status = 'rented'
                WHERE v.status = 'available'
                  AND EXISTS (
                      SELECT 1 FROM `reservations` r
                      WHERE r.vehicle_id = v.id AND r.status = 'en_route'
                  )
            ");
        }

        // 11. Preserve existing vehicle prices into rate_self_city (only when all 4 rate slots are NULL)
        //     and snapshot original agreed daily_rate on existing reservations without inventing prices.
        if ($hasTable('vehicles')) {
            $pdo->exec("
                UPDATE `vehicles`
                SET `rate_self_city` = `daily_rate`
                WHERE `rate_self_city` IS NULL
                  AND `rate_self_out_of_town` IS NULL
                  AND `rate_driver_city` IS NULL
                  AND `rate_driver_out_of_town` IS NULL
                  AND `daily_rate` > 0
            ");
        }
        if ($hasTable('reservations') && $hasTable('vehicles')) {
            $pdo->exec("
                UPDATE `reservations` r
                LEFT JOIN `vehicles` v ON r.vehicle_id = v.id
                SET r.daily_rate = CASE
                    WHEN v.daily_rate IS NOT NULL AND ABS(ROUND(r.total_price / GREATEST(r.days, 1), 2) - v.daily_rate) < 0.05
                        THEN ROUND(r.total_price / GREATEST(r.days, 1), 2)
                    WHEN v.daily_rate IS NOT NULL AND r.base_amount > 0 AND ABS(ROUND(r.base_amount / GREATEST(r.days, 1), 2) - v.daily_rate) < 0.05
                        THEN ROUND(r.base_amount / GREATEST(r.days, 1), 2)
                    ELSE ROUND(r.total_price / GREATEST(r.days, 1), 2)
                END
                WHERE r.daily_rate IS NULL
            ");
        }

        // 12. Ensure composite index on reservations for fast Most Rented Vehicles analytics
        if ($hasTable('reservations')) {
            $resIdx = $pdo->query("SHOW INDEX FROM `reservations` WHERE Key_name = 'idx_res_veh_status_settled'")->fetchAll(PDO::FETCH_ASSOC);
            if (empty($resIdx)) {
                $pdo->exec("ALTER TABLE `reservations` ADD INDEX `idx_res_veh_status_settled` (`vehicle_id`, `status`, `settled_at`, `returned_at`)");
            }
        }

        if (PHP_SAPI !== 'cli') {
            $_SESSION['ds_schema_version'] = $schemaVersion;
        }
    } catch (Throwable $e) {
        error_log('DriveSphere Auto-Schema Sync Warning: ' . $e->getMessage());
    }
}
