<?php
require_once __DIR__ . '/config/db.php';
$basePath = '';
$pageTitle = 'Reserve Live Slot — ' . SALON_NAME;

$servicesRes = $conn->query("SELECT * FROM services WHERE is_active = 1 ORDER BY FIELD(category, 'Bridal', 'Ayurvedic & Skin', 'Hair & Keratin', 'Mehendi & Spa'), id ASC");
$allServices = $servicesRes->fetch_all(MYSQLI_ASSOC);
$servicesById = [];
foreach ($allServices as $s) {
    $servicesById[(int)$s['id']] = $s;
}

$stylistsRes = $conn->query("SELECT id, name, specialty FROM staff_users WHERE role = 'Stylist' AND is_active = 1 ORDER BY id ASC");
$stylists = $stylistsRes->fetch_all(MYSQLI_ASSOC);

$preselectedIds = [];
if (!empty($_GET['services'])) {
    foreach (explode(',', (string)$_GET['services']) as $rawId) {
        $id = (int)trim($rawId);
        if (isset($servicesById[$id])) {
            $preselectedIds[] = $id;
        }
    }
}
if (empty($preselectedIds) && !empty($allServices)) {
    $preselectedIds[] = (int)$allServices[0]['id'];
}

$errors = [];
$formCustomer = trim((string)($_POST['customer_name'] ?? ''));
$formPhone = preg_replace('/\D/', '', (string)($_POST['phone'] ?? ''));
$formEmail = trim((string)($_POST['email'] ?? ''));
$formStylistId = (int)($_POST['stylist_id'] ?? ($stylists[0]['id'] ?? 0));
$formDate = trim((string)($_POST['booking_date'] ?? date('Y-m-d')));
$formSlot = trim((string)($_POST['time_slot'] ?? ''));
$formNotes = trim((string)($_POST['notes'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedIds = $_POST['service_ids'] ?? [];
    $validSelected = [];
    if (is_array($postedIds)) {
        foreach ($postedIds as $pid) {
            $sid = (int)$pid;
            if (isset($servicesById[$sid])) {
                $validSelected[$sid] = $servicesById[$sid];
            }
        }
    }
    $preselectedIds = array_keys($validSelected);

    if ($formCustomer === '' || strlen($formCustomer) < 2) {
        $errors[] = 'Please enter your full name.';
    }
    if (strlen($formPhone) !== 10) {
        $errors[] = 'Please enter a valid 10-digit Indian mobile number.';
    }
    if (empty($validSelected)) {
        $errors[] = 'Please select at least one salon or bridal ritual.';
    }
    if ($formStylistId <= 0) {
        $errors[] = 'Please select a preferred specialist.';
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $formDate) || $formDate < date('Y-m-d')) {
        $errors[] = 'Please select today or an upcoming date.';
    }
    if (!in_array($formSlot, getSalonTimeSlots(), true)) {
        $errors[] = 'Please choose an open time slot.';
    }

    if (empty($errors)) {
        $checkStmt = $conn->prepare("
            SELECT id FROM appointments
            WHERE booking_date = ? AND stylist_id = ? AND time_slot = ?
              AND status IN ('Pending', 'Approved', 'Completed')
            LIMIT 1
        ");
        $checkStmt->bind_param('sis', $formDate, $formStylistId, $formSlot);
        $checkStmt->execute();
        $conflict = $checkStmt->get_result()->fetch_assoc();
        $checkStmt->close();

        if ($conflict) {
            $errors[] = 'That slot was just booked for this specialist. Please select another available slot.';
        }
    }

    if (empty($errors)) {
        $subtotal = 0.0;
        $totalDuration = 0;
        $titles = [];
        foreach ($validSelected as $srv) {
            $subtotal += (float)$srv['price'];
            $totalDuration += (int)$srv['duration_mins'];
            $titles[] = $srv['title'];
        }

        $combo = calculateComboDiscount(count($validSelected), $subtotal);
        $bookingCode = 'MYR-' . random_int(100000, 999999);
        $serviceIdsStr = implode(',', array_keys($validSelected));
        $serviceSummary = implode(', ', $titles);

        $ins = $conn->prepare("
            INSERT INTO appointments
            (booking_code, customer_name, phone, email, service_ids, service_summary, stylist_id, booking_date, time_slot, total_duration, subtotal, discount_amount, final_amount, notes, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Approved')
        ");
        $ins->bind_param(
            'ssssssissiddds',
            $bookingCode,
            $formCustomer,
            $formPhone,
            $formEmail,
            $serviceIdsStr,
            $serviceSummary,
            $formStylistId,
            $formDate,
            $formSlot,
            $totalDuration,
            $subtotal,
            $combo['discount'],
            $combo['final'],
            $formNotes
        );
        $ins->execute();
        $ins->close();

        $defaultPin = substr($formPhone, -4);
        $walletStmt = $conn->prepare("
            INSERT IGNORE INTO loyalty_wallet (phone, customer_name, pin_code, total_visits, total_spent, points_balance, tier)
            VALUES (?, ?, ?, 0, 0.00, 50, 'Silver')
        ");
        $walletStmt->bind_param('sss', $formPhone, $formCustomer, $defaultPin);
        $walletStmt->execute();
        $walletStmt->close();

        header('Location: booking_pass.php?code=' . urlencode($bookingCode) . '&new=1');
        exit;
    }
}

require_once __DIR__ . '/includes/navbar.php';
?>

<section class="section-block">
  <div class="container">
    <div class="section-header">
      <span class="eyebrow">Real-Time Artist Calendar Lock</span>
      <h2 class="section-title">Reserve Your Bridal or Salon Appointment</h2>
      <p class="muted-text">Live slot sync prevents double bookings. First-time guests receive <strong>50 Privé Welcome Points</strong> automatically.</p>
    </div>

    <?php if (!empty($errors)): ?>
      <div class="alert alert-danger" style="max-width:980px;margin:0 auto 22px;">
        <strong>Please check the following:</strong>
        <ul style="margin:8px 0 0;padding-left:20px;">
          <?php foreach ($errors as $err): ?>
            <li><?= e($err) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <form method="POST" action="booking.php" style="display:grid;grid-template-columns:1.25fr 0.75fr;gap:26px;align-items:start;">
      <div class="glass-card">
        <h3 style="font-size:1.55rem;margin-bottom:14px;">1. Select Rituals &amp; Utsav Combo</h3>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:10px;max-height:315px;overflow-y:auto;padding-right:6px;margin-bottom:24px;">
          <?php foreach ($allServices as $srv): ?>
            <?php $checked = in_array((int)$srv['id'], $preselectedIds, true); ?>
            <label style="display:flex;align-items:flex-start;gap:10px;padding:12px;border-radius:10px;background:rgba(255,255,255,0.03);border:1px solid var(--border-subtle);cursor:pointer;">
              <input
                type="checkbox"
                name="service_ids[]"
                value="<?= (int)$srv['id'] ?>"
                class="booking-service-cb"
                data-price="<?= (float)$srv['price'] ?>"
                data-duration="<?= (int)$srv['duration_mins'] ?>"
                <?= $checked ? 'checked' : '' ?>
                style="margin-top:4px;accent-color:#e2b857;"
              >
              <div style="flex:1;">
                <div style="font-weight:600;font-size:0.9rem;"><?= e($srv['title']) ?></div>
                <div class="muted-text" style="font-size:0.78rem;">
                  <span class="text-gold"><?= formatINR($srv['price']) ?></span> • <?= (int)$srv['duration_mins'] ?> mins
                </div>
              </div>
            </label>
          <?php endforeach; ?>
        </div>

        <h3 style="font-size:1.55rem;margin-bottom:14px;">2. Choose Artist, Date &amp; Live Time Slot</h3>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="stylistId">Preferred Specialist</label>
            <select name="stylist_id" id="stylistId" class="form-control" required>
              <?php foreach ($stylists as $st): ?>
                <option value="<?= (int)$st['id'] ?>" <?= ($formStylistId === (int)$st['id']) ? 'selected' : '' ?>>
                  <?= e($st['name']) ?> (<?= e($st['specialty']) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-group">
            <label class="form-label" for="bookingDate">Appointment Date</label>
            <input
              type="date"
              name="booking_date"
              id="bookingDate"
              class="form-control"
              min="<?= date('Y-m-d') ?>"
              value="<?= e($formDate) ?>"
              required
            >
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Available Studio Slots (Red = Booked for Selected Artist)</label>
          <input type="hidden" name="time_slot" id="selectedTimeSlot" value="<?= e($formSlot) ?>">
          <div class="slots-grid" id="liveSlotsContainer"></div>
        </div>

        <h3 style="font-size:1.55rem;margin:22px 0 14px;">3. Guest Information</h3>
        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="customerName">Guest Full Name *</label>
            <input type="text" name="customer_name" id="customerName" class="form-control" placeholder="e.g. Anitha Karthikeyan" value="<?= e($formCustomer) ?>" required>
          </div>
          <div class="form-group">
            <label class="form-label" for="phone">Mobile Number (10 Digits) *</label>
            <input type="tel" name="phone" id="phone" class="form-control" maxlength="10" pattern="[0-9]{10}" placeholder="e.g. 9876543210" value="<?= e($formPhone) ?>" required>
          </div>
        </div>

        <div class="form-grid">
          <div class="form-group">
            <label class="form-label" for="email">Email Address (Optional)</label>
            <input type="email" name="email" id="email" class="form-control" placeholder="anitha@example.com" value="<?= e($formEmail) ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="notes">Bridal / Skin Notes (Optional)</label>
            <input type="text" name="notes" id="notes" class="form-control" placeholder="Muhurtham saree color, sensitive skin..." value="<?= e($formNotes) ?>">
          </div>
        </div>
      </div>

      <div class="glass-card" style="position:sticky;top:92px;">
        <h3 style="font-size:1.55rem;margin-bottom:14px;">Tariff &amp; Combo Summary</h3>
        <div style="display:flex;justify-content:space-between;margin-bottom:10px;">
          <span class="muted-text">Selected Rituals</span>
          <strong id="sumServiceCount">1 ritual(s)</strong>
        </div>
        <div style="display:flex;justify-content:space-between;margin-bottom:10px;">
          <span class="muted-text">Estimated Duration</span>
          <strong id="sumDuration">60 mins</strong>
        </div>
        <div style="display:flex;justify-content:space-between;margin-bottom:10px;">
          <span class="muted-text">Rituals Subtotal</span>
          <strong id="sumSubtotal">₹0</strong>
        </div>
        <div style="display:flex;justify-content:space-between;margin-bottom:6px;">
          <span class="muted-text">Utsav Combo Savings</span>
          <strong id="sumDiscount" class="text-emerald">- ₹0</strong>
        </div>
        <div id="sumPromoLabel" class="badge badge-gold" style="margin-bottom:16px;">Select 2+ rituals for Utsav OFF</div>

        <div style="border-top:1px solid var(--border-subtle);padding-top:14px;margin-bottom:20px;display:flex;justify-content:space-between;align-items:center;">
          <span style="font-weight:600;">Pay at Studio (UPI / Card / Cash)</span>
          <span id="sumFinalAmount" class="price-tag" style="font-size:1.55rem;">₹0</span>
        </div>

        <button type="submit" class="btn btn-gold" style="width:100%;">
          <i class="bi bi-qr-code"></i> Confirm &amp; Get VIP QR Pass
        </button>
        <p class="muted-text" style="font-size:0.78rem;margin-top:12px;text-align:center;">
          Zero advance fee. Privé Rewards PIN defaults to the last 4 digits of your mobile number.
        </p>
      </div>
    </form>
  </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
