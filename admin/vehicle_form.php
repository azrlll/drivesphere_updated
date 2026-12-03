<?php
$pageTitle = 'Vehicle'; $nav = 'manage';
require_once __DIR__ . '/../includes/admin_header.php';
$id = (int)($_GET['id'] ?? 0);
$back = trim($_POST['back'] ?? $_GET['back'] ?? 'admin/manage.php');
if (!str_starts_with($back, 'admin/') || str_contains($back, '..')) {
    $back = 'admin/manage.php';
}
$backUrlFull = BASE_URL . $back;

$cats = $pdo->query("SELECT id, name, slug FROM categories ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$catsById = [];
$slugToLabel = [
    'suv'       => 'SUV',
    'sedan'     => 'Sedan',
    'van'       => 'Van',
    'hatchback' => 'Hatchback',
    'mpv'       => 'MPV',
    'pickup'    => 'Pickup',
];
foreach ($cats as $cRow) {
    $catsById[(int)$cRow['id']] = $cRow;
}

$v = [
    'category_id'      => 1,
    'branch_id'        => 1,
    'brand'            => '',
    'make'             => '',
    'model'            => '',
    'year'             => (int)date('Y'),
    'category'         => 'SUV',
    'tag_label'        => '',
    'plate_number'     => '',
    'daily_rate'       => '',
    'weekly_rate'      => '',
    'transmission'     => 'Automatic',
    'fuel_type'        => 'Gasoline',
    'seating_capacity' => 5,
    'seats'            => 5,
    'status'           => 'available',
    'image_path'       => '',
    'image_url'        => '',
    'description'      => '',
    'odometer'         => 0
];

if ($id) {
    $st = $pdo->prepare("SELECT * FROM vehicles WHERE id=?");
    $st->execute([$id]);
    $v = $st->fetch();
    if (!$v) { flash_set('error', 'Vehicle not found.'); redirect('admin/manage.php'); }
    if (empty($v['brand'])) $v['brand'] = $v['make'];
    if (empty($v['image_path'])) $v['image_path'] = $v['image_url'];
    if (empty($v['seating_capacity'])) $v['seating_capacity'] = $v['seats'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check('admin/manage.php');
    $brand = trim($_POST['brand'] ?? $_POST['make'] ?? '');
    $make = $brand;
    $model = trim($_POST['model'] ?? '');
    $year = (int)($_POST['year'] ?? date('Y'));
    $categoryId = (int)($_POST['category_id'] ?? 1);
    if (!isset($catsById[$categoryId])) {
        $categoryId = (int)(array_key_first($catsById) ?? 1);
    }
    $catSlug = strtolower($catsById[$categoryId]['slug'] ?? 'sedan');
    $category = $slugToLabel[$catSlug] ?? ucfirst($catSlug);

    $branchId = (int)($_POST['branch_id'] ?? 1);
    $tagLabel = trim($_POST['tag_label'] ?? '');
    $plate = strtoupper(trim($_POST['plate_number'] ?? ''));
    $dailyRate = (float)($_POST['daily_rate'] ?? 0);
    $weeklyRate = ($_POST['weekly_rate'] ?? '') !== '' ? (float)$_POST['weekly_rate'] : null;
    $transmission = trim($_POST['transmission'] ?? 'Automatic');
    $fuelType = trim($_POST['fuel_type'] ?? 'Gasoline');
    $seatingCapacity = (int)($_POST['seating_capacity'] ?? $_POST['seats'] ?? 5);
    $seats = $seatingCapacity;
    $status = in_array($_POST['status'] ?? '', ['available', 'maintenance', 'rented'], true) ? $_POST['status'] : 'available';
    $description = trim($_POST['description'] ?? '');
    $odometer = max(0, (int)($_POST['odometer'] ?? 0));

    $condStatus = $status === 'maintenance' ? 'Under Maintenance' : 'Good Condition';
    $condType   = $status === 'maintenance' ? 'info' : 'good';

    // Preserve current DB photo when editing unless a new image file is uploaded
    $imagePath = $id ? trim((string)($v['image_path'] ?: $v['image_url'] ?? '')) : '';
    $uploadError = '';

    if (!empty($_FILES['vehicle_image']['name'])) {
        $fErr = (int)($_FILES['vehicle_image']['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($fErr !== UPLOAD_ERR_OK) {
            $uploadError = 'Image upload failed (error code ' . $fErr . '). Please choose a valid JPG, PNG, or WebP image under 5 MB.';
        } elseif ((int)($_FILES['vehicle_image']['size'] ?? 0) > 5 * 1024 * 1024) {
            $uploadError = 'Image file is too large. Maximum allowed size is 5 MB.';
        } else {
            $ext = strtolower(pathinfo($_FILES['vehicle_image']['name'], PATHINFO_EXTENSION));
            $imgInfo = @getimagesize($_FILES['vehicle_image']['tmp_name']);
            $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) || !$imgInfo || !in_array($imgInfo['mime'] ?? '', $allowedMimes, true)) {
                $uploadError = 'Invalid image format. Please upload a valid JPG, PNG, or WebP photo.';
            } else {
                $dir1 = __DIR__ . '/../assets/images/vehicles';
                $dir2 = __DIR__ . '/../images/vehicles';
                if (!is_dir($dir1)) { @mkdir($dir1, 0775, true); }
                if (!is_dir($dir2)) { @mkdir($dir2, 0775, true); }

                $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($brand . '-' . $model)), '-') ?: 'vehicle';
                $filename = $slug . '-' . time() . '-' . bin2hex(random_bytes(3)) . '.' . $ext;
                $dest1 = $dir1 . '/' . $filename;
                $dest2 = $dir2 . '/' . $filename;
                if (move_uploaded_file($_FILES['vehicle_image']['tmp_name'], $dest1)) {
                    @copy($dest1, $dest2);
                    $imagePath = 'assets/images/vehicles/' . $filename;
                } else {
                    $uploadError = 'Could not save the uploaded image to the server. Please check folder permissions.';
                }
            }
        }
    }
    $imageUrl = $imagePath;

    if ($uploadError !== '') {
        flash_set('error', $uploadError);
    } elseif ($brand === '' || $model === '' || $plate === '' || $dailyRate < 500 || $seats < 1 || $imagePath === '') {
        flash_set('error', 'Please fill in brand, model, plate, a daily rate of at least ₱500, seating capacity, and upload a vehicle photo.');
    } else {
        $dup = $pdo->prepare("SELECT id FROM vehicles WHERE plate_number=? AND id<>?");
        $dup->execute([$plate, $id]);
        if ($dup->fetch()) {
            flash_set('error', 'That plate number already exists.');
        } else {
            if ($id) {
                $upd = $pdo->prepare("UPDATE vehicles SET category_id=?, branch_id=?, brand=?, make=?, model=?, year=?, category=?, tag_label=?, plate_number=?, daily_rate=?, image_path=?, weekly_rate=?, transmission=?, fuel_type=?, seating_capacity=?, seats=?, status=?, condition_status=?, condition_type=?, image_url=?, description=?, odometer=? WHERE id=?");
                $upd->execute([$categoryId, $branchId, $brand, $make, $model, $year, $category, $tagLabel, $plate, $dailyRate, $imagePath, $weeklyRate, $transmission, $fuelType, $seatingCapacity, $seats, $status, $condStatus, $condType, $imageUrl, $description, $odometer, $id]);
            } else {
                $ins = $pdo->prepare("INSERT INTO vehicles (category_id, branch_id, brand, make, model, year, category, tag_label, plate_number, daily_rate, image_path, weekly_rate, transmission, fuel_type, seating_capacity, seats, status, condition_status, condition_type, is_posted, image_url, description, odometer) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,?)");
                $ins->execute([$categoryId, $branchId, $brand, $make, $model, $year, $category, $tagLabel, $plate, $dailyRate, $imagePath, $weeklyRate, $transmission, $fuelType, $seatingCapacity, $seats, $status, $condStatus, $condType, $imageUrl, $description, $odometer]);
            }
            flash_set('success', 'Vehicle saved successfully.');
            redirect($back);
        }
    }
    $v = array_merge($v, $_POST);
    $v['seats'] = $seats;
    $v['seating_capacity'] = $seatingCapacity;
}
flash_show();
$allBranches = $pdo->query("SELECT id, name, city FROM branches ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<div class="crumb"><a href="<?= e($backUrlFull) ?>">&larr; Back to Manage Vehicles</a></div>
<form method="post" enctype="multipart/form-data" class="card" style="max-width:820px">
  <?= csrf_field() ?>
  <input type="hidden" name="back" value="<?= e($back) ?>">
  <h1 class="t"><?= $id ? 'Edit Vehicle' : 'Add Vehicle' ?></h1>

  <div id="vehiclePhotoPreviewWrap" style="margin-bottom: 20px; display: <?= !empty($v['image_path']) ? 'flex' : 'none' ?>; align-items: center; gap: 16px; background: #f8fafc; padding: 12px; border-radius: 8px; border: 1px solid #e2e8f0;">
    <img id="vehiclePhotoPreviewImg" src="<?= !empty($v['image_path']) ? e(vehicle_image_url($v['image_path'])) : '' ?>" alt="Vehicle Photo" style="width: 120px; height: 80px; object-fit: cover; border-radius: 6px;">
    <div>
      <strong id="vehiclePhotoPreviewLabel">Current Vehicle Photo</strong><br>
      <span id="vehiclePhotoPreviewName" style="font-size: 12px; color: #64748b;"><?= !empty($v['image_path']) ? e(basename($v['image_path'])) : '' ?></span>
    </div>
  </div>

  <div class="row2">
    <div class="field"><label>Brand / Manufacturer</label><input name="brand" required value="<?= e($v['brand'] ?: $v['make']) ?>" placeholder="e.g. Toyota, Honda"></div>
    <div class="field"><label>Model</label><input name="model" required value="<?= e($v['model']) ?>" placeholder="e.g. Vios 1.5 G"></div>
    <div class="field"><label>Model Year</label><input type="number" min="2000" max="2030" name="year" required value="<?= (int)($v['year'] ?: date('Y')) ?>"></div>
    <div class="field"><label>Vehicle Category</label>
      <select name="category_id" required>
        <?php foreach ($cats as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= (int)$v['category_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field"><label>Assigned Hub Branch</label>
      <select name="branch_id" required>
        <?php foreach ($allBranches as $b): ?>
          <option value="<?= (int)$b['id'] ?>" <?= ((int)($v['branch_id'] ?? 1) === (int)$b['id']) ? 'selected' : '' ?>>
            <?= e($b['name']) ?> (<?= e($b['city']) ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field"><label>Tag Label (Optional)</label><input name="tag_label" value="<?= e($v['tag_label']) ?>" placeholder="e.g. 4x4 Flagship SUV"></div>
    <div class="field"><label>Philippine Plate Number</label><input name="plate_number" required value="<?= e($v['plate_number']) ?>" placeholder="e.g. NQM 5520"></div>
    <div class="field"><label>Status</label>
      <select name="status">
        <?php foreach (['available', 'maintenance', 'rented'] as $s): ?>
          <option value="<?= $s ?>" <?= $v['status'] === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field"><label>Daily Rate (₱ PHP)</label><input type="number" step="0.01" min="500" name="daily_rate" required value="<?= e($v['daily_rate']) ?>" placeholder="e.g. 1800"></div>
    <div class="field"><label>Weekly Rate (₱ PHP, Optional)</label><input type="number" step="0.01" min="0" name="weekly_rate" value="<?= e($v['weekly_rate']) ?>"></div>
    <div class="field"><label>Transmission</label><input name="transmission" required value="<?= e($v['transmission']) ?>" placeholder="Automatic or Manual"></div>
    <div class="field"><label>Fuel Type</label><input name="fuel_type" required value="<?= e($v['fuel_type']) ?>" placeholder="Gasoline, Diesel, or Hybrid"></div>
    <div class="field"><label>Seating Capacity</label><input type="number" min="1" max="30" name="seating_capacity" required value="<?= (int)($v['seating_capacity'] ?: $v['seats']) ?>"></div>
    <div class="field"><label>Odometer (km)</label><input type="number" min="0" name="odometer" value="<?= e($v['odometer']) ?>"></div>
  </div>

  <div class="field" style="margin-top: 8px;">
    <label>Upload Vehicle Image (JPG, PNG, or WebP &mdash; max 5 MB)<?= !$id ? ' <span style="color:#dc2626">*</span>' : '' ?></label>
    <input type="file" name="vehicle_image" id="vehicleImageInput" accept="image/jpeg,image/png,image/webp" <?= !$id ? 'required' : '' ?>>
    <?php if ($id): ?>
      <small style="font-size: 11.5px; color: #64748b;">Leave empty to keep the current vehicle photo, or choose a new image file to replace it.</small>
    <?php endif; ?>
  </div>

  <div class="field"><label>Short Description</label><textarea name="description" rows="3"><?= e($v['description']) ?></textarea></div>

  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
    <div style="display:flex; gap:8px;">
      <button type="submit" class="btn-d">Save Vehicle</button>
      <a class="btn-o" href="<?= e($backUrlFull) ?>">Cancel</a>
    </div>
  </div>
</form>

<?php if ($id): ?>
<form method="post" action="<?= $A ?>action.php" data-confirm="Permanently delete this vehicle? Vehicles with existing rental records cannot be deleted." style="max-width:820px; margin-top:12px; text-align:right;">
  <?= csrf_field() ?>
  <input type="hidden" name="op" value="vehicle_delete">
  <input type="hidden" name="id" value="<?= (int)$id ?>">
  <input type="hidden" name="back" value="admin/manage.php">
  <button type="submit" class="btn-r btn-sm"><i class="fa-solid fa-trash"></i> Delete Vehicle</button>
</form>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
  var inp = document.getElementById('vehicleImageInput');
  var wrap = document.getElementById('vehiclePhotoPreviewWrap');
  var img = document.getElementById('vehiclePhotoPreviewImg');
  var lbl = document.getElementById('vehiclePhotoPreviewLabel');
  var nm = document.getElementById('vehiclePhotoPreviewName');
  if (inp && wrap && img) {
    inp.addEventListener('change', function() {
      var file = inp.files && inp.files[0];
      if (!file) return;
      var reader = new FileReader();
      reader.onload = function(e) {
        img.src = e.target.result;
        if (lbl) lbl.textContent = 'New Photo Selected (Save to Apply)';
        if (nm) nm.textContent = file.name;
        wrap.style.display = 'flex';
      };
      reader.readAsDataURL(file);
    });
  }
});
</script>
<?php require __DIR__ . '/../includes/admin_footer.php'; ?>
