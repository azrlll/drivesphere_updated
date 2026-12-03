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

    $schemaVersion = 3;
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

        if (PHP_SAPI !== 'cli') {
            $_SESSION['ds_schema_version'] = $schemaVersion;
        }
    } catch (Throwable $e) {
        error_log('DriveSphere Auto-Schema Sync Warning: ' . $e->getMessage());
    }
}
