<?php
/**
 * RentFlow - Tenants Management (UPGRADED v2.0)
 * Tenant dashboard + Quick payments + Lease alerts
 */
$page_title = "Tenants";
$page_css = "tenants.css";
require_once '../../includes/auth.php';
require_once '../../config/config.php';
include '../../includes/header.php';

$owner_id = $_SESSION['owner_id'];

// Handle quick payment from tenant page
if ($_POST && isset($_POST['quick_payment'])) {
    $assignment_id = $_POST['assignment_id'];
    $amount = floatval($_POST['quick_amount']);
    $payment_date = $_POST['quick_date'];
    $method = $_POST['quick_method'];
    
    $payment_sql = "INSERT INTO payments (assignment_id, amount, payment_date, payment_method, created_at) 
                    VALUES (?, ?, ?, ?, NOW())";
    $stmt = $conn->prepare($payment_sql);
    $stmt->bind_param("idss", $assignment_id, $amount, $payment_date, $method);
    
    if ($stmt->execute()) {
        smartAllocatePayment($conn, $conn->insert_id, $assignment_id, $amount, $owner_id);
        $_SESSION['success'] = "Quick payment ₹" . number_format($amount, 2) . " recorded!";
    }
    $stmt->close();
    header("Location: tenants.php");
    exit;
}

// Fetch tenants with comprehensive data
$tenants_sql = "SELECT t.id, t.full_name, t.phone_number, t.email, t.created_at,
                       b.name as building_name, u.unit_name,
                       COALESCE(SUM(ri.amount - ri.amount_paid), 0) as rent_due,
                       COALESCE(SUM(bl.amount - bl.amount_paid), 0) as bill_due,
                       DATEDIFF(ua.end_date, CURDATE()) as days_left_lease,
                       CASE 
                           WHEN ua.end_date IS NULL THEN 'Active'
                           WHEN DATEDIFF(ua.end_date, CURDATE()) <= 30 THEN 'Expiring Soon'
                           ELSE 'Ended'
                       END as lease_status
                FROM tenants t
                JOIN unit_assignments ua ON t.id = ua.tenant_id
                JOIN buildings b ON ua.building_id = b.id
                JOIN units u ON ua.unit_id = u.id
                LEFT JOIN rent_items ri ON ua.id = ri.assignment_id AND ri.status IN ('Pending','Overdue','Partially Paid')
                LEFT JOIN bills bl ON ua.id = bl.assignment_id AND bl.status IN ('Pending','Overdue','Partially Paid')
                WHERE b.owner_id = ?
                GROUP BY t.id, ua.id, b.id, u.id
                ORDER BY rent_due DESC, t.full_name";
                
$stmt = $conn->prepare($tenants_sql);
$stmt->bind_param("i", $owner_id);
$stmt->execute();
$tenants = $stmt->get_result();
$stmt->close();
?>

<div class="tenants-container">
    <!-- Stats Row -->
    <div class="stats-row">
        <?php 
        $total_due_sql = "SELECT COALESCE(SUM(ri.amount - ri.amount_paid), 0) + COALESCE(SUM(bl.amount - bl.amount_paid), 0) as total
                          FROM unit_assignments ua 
                          JOIN buildings b ON ua.building_id = b.id
                          LEFT JOIN rent_items ri ON ua.id = ri.assignment_id AND ri.status IN ('Pending','Overdue','Partially Paid')
                          LEFT JOIN bills bl ON ua.id = bl.assignment_id AND bl.status IN ('Pending','Overdue','Partially Paid')
                          WHERE b.owner_id = ?";
        $stmt = $conn->prepare($total_due_sql);
        $stmt->bind_param("i", $owner_id);
        $stmt->execute();
        $total_due = $stmt->get_result()->fetch_assoc()['total'];
        $stmt->close();
        ?>
        
        <div class="stat-card critical">
            <div class="stat-icon"><i class="fas fa-exclamation-circle"></i></div>
            <div class="stat-content">
                <h3>₹<?= number_format($total_due, 2) ?></h3>
                <p>Total Due (All Tenants)</p>
            </div>
        </div>
    </div>

    <!-- Search & Filter -->
    <div class="search-section">
        <div class="search-box">
            <i class="fas fa-search"></i>
            <input type="text" id="tenant-search" placeholder="Search tenants by name, phone, unit...">
        </div>
        <div class="filter-buttons">
            <button class="filter-btn active" data-filter="all">All</button>
            <button class="filter-btn" data-filter="due">Has Due</button>
            <button class="filter-btn" data-filter="expiring">Lease Expiring</button>
        </div>
    </div>

    <!-- Tenants Grid -->
    <div class="tenants-grid" id="tenants-grid">
        <?php if($tenants->num_rows > 0): ?>
            <?php while($tenant = $tenants->fetch_assoc()): 
                $total_due_tenant = $tenant['rent_due'] + $tenant['bill_due'];
                $due_class = $total_due_tenant > 10000 ? 'critical' : ($total_due_tenant > 0 ? 'warning' : 'paid');
                $lease_class = $tenant['days_left_lease'] <= 7 ? 'critical' : 'ok';
            ?>
            <div class="tenant-card <?= $due_class ?>" data-name="<?= strtolower($tenant['full_name']) ?>" 
                 data-unit="<?= strtolower($tenant['unit_name']) ?>" data-has-due="<?= $total_due_tenant > 0 ? 1 : 0 ?>">
                <div class="tenant-header">
                    <div class="tenant-avatar">
                        <?= strtoupper(substr($tenant['full_name'], 0, 1)) ?>
                    </div>
                    <div class="tenant-info">
                        <h3><?= htmlspecialchars($tenant['full_name']) ?></h3>
                        <div class="contact-info">
                            <a href="tel:<?= $tenant['phone_number'] ?>" class="phone-link">
                                <i class="fas fa-phone"></i> <?= htmlspecialchars($tenant['phone_number']) ?>
                            </a>
                            <?php if($tenant['email']): ?>
                                <a href="mailto:<?= $tenant['email'] ?>" class="email-link">
                                    <i class="fas fa-envelope"></i> <?= htmlspecialchars($tenant['email']) ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="status-badges">
                        <span class="lease-status <?= $lease_class ?>">
                            <?= $tenant['lease_status'] ?>
                        </span>
                    </div>
                </div>

                <div class="tenant-property">
                    <i class="fas fa-building"></i>
                    <div>
                        <strong><?= htmlspecialchars($tenant['building_name']) ?></strong><br>
                        <small><?= htmlspecialchars($tenant['unit_name']) ?></small>
                    </div>
                </div>

				<div class="tenant-balances">
				    <div class="balance-item">
				        <span>Rent Due</span>
				        <strong>₹<?= number_format($tenant['rent_due'], 2) ?></strong>
				        <input type="hidden" name="rent_due" value="<?= $tenant['rent_due'] ?>">
				    </div>
				    <div class="balance-item">
				        <span>Bill Due</span>
				        <strong>₹<?= number_format($tenant['bill_due'], 2) ?></strong>
				        <input type="hidden" name="bill_due" value="<?= $tenant['bill_due'] ?>">
				    </div>
				    <div class="balance-item total">
				        <span>Total Due</span>
				        <strong class="<?= $due_class ?>">₹<?= number_format($total_due_tenant, 2) ?></strong>
				    </div>
				</div>

				<!-- ✅ FIXED QUICK PAY FORM -->
				<?php if($total_due_tenant > 0): ?>
				<div class="tenant-actions">
				    <form method="POST" class="quick-pay-form" style="display: flex; gap: 10px; align-items: center; flex: 1;">
				        <input type="hidden" name="quick_payment" value="1">
				        <input type="hidden" name="assignment_id" value="<?= $tenant['id'] ?>">
				        <input type="hidden" name="rent_due" value="<?= $tenant['rent_due'] ?>">
				        <input type="hidden" name="bill_due" value="<?= $tenant['bill_due'] ?>">
				        
				        <select name="quick_type" style="padding: 10px; border: 2px solid #e5e7eb; border-radius: 8px;">
				            <option value="rent">Rent (₹<?= number_format($tenant['rent_due'], 0) ?>)</option>
				            <option value="bill">Bill (₹<?= number_format($tenant['bill_due'], 0) ?>)</option>
				            <option value="total">Total (₹<?= number_format($total_due_tenant, 0) ?>)</option>
				        </select>
				        
				        <input type="date" name="quick_date" value="<?= date('Y-m-d') ?>" style="padding: 10px; border: 2px solid #e5e7eb; border-radius: 8px;">
				        
				        <button type="submit" class="btn-pay" style="white-space: nowrap;">
				            <i class="fas fa-check"></i> Pay Now
				        </button>
				    </form>
				    
				    <div class="action-buttons">
				        <a href="tenant_profile.php?id=<?= $tenant['id'] ?>" class="btn-profile" title="Profile">
				            <i class="fas fa-user"></i>
				        </a>
				        <button class="btn-sms" title="SMS Reminder">
				            <i class="fas fa-sms"></i>
				        </button>
				    </div>
				</div>
				<?php endif; ?>

                    </div>
                </div>
            </div>
            <?php endwhile; ?>
        <?php else: ?>
            <div class="empty-state">
                <i class="fas fa-users fa-4x text-muted"></i>
                <h3>No Tenants</h3>
                <p>Add your first tenant to get started</p>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
// Tenant search & filter
const searchInput = document.getElementById('tenant-search');
const filterBtns = document.querySelectorAll('.filter-btn');
const tenantCards = document.querySelectorAll('.tenant-card');

searchInput.addEventListener('input', filterTenants);
filterBtns.forEach(btn => btn.addEventListener('click', function() {
    filterBtns.forEach(b => b.classList.remove('active'));
    this.classList.add('active');
    filterTenants();
}));

function filterTenants() {
    const searchTerm = searchInput.value.toLowerCase();
    const activeFilter = document.querySelector('.filter-btn.active').dataset.filter;
    
    tenantCards.forEach(card => {
        const name = card.dataset.name;
        const unit = card.dataset.unit;
        const hasDue = card.dataset.hasDue;
        
        const matchesSearch = name.includes(searchTerm) || unit.includes(searchTerm);
        const matchesFilter = activeFilter === 'all' || 
                            (activeFilter === 'due' && hasDue === '1') ||
                            (activeFilter === 'expiring' && card.querySelector('.lease-status.critical'));
        
        card.style.display = matchesSearch && matchesFilter ? 'block' : 'none';
    });
}
</script>

<?php include '../../includes/footer.php'; ?>

<?php
function smartAllocatePayment($conn, $payment_id, $assignment_id, $amount, $owner_id) {
    // Same allocation logic as payments.php
    $rent_sql = "SELECT ri.id, ri.amount - ri.amount_paid as remaining 
                 FROM rent_items ri WHERE ri.assignment_id = ? AND ri.status IN ('Pending', 'Overdue', 'Partially Paid')
                 ORDER BY ri.due_date ASC";
    $stmt = $conn->prepare($rent_sql);
    $stmt->bind_param("i", $assignment_id);
    $stmt->execute();
    $rents = $stmt->get_result();
    
    while ($rent = $rents->fetch_assoc() && $amount > 0) {
        $allocate = min($amount, $rent['remaining']);
        $alloc_sql = "INSERT INTO payment_allocations (payment_id, item_id, item_type, amount) VALUES (?, ?, 'RENT', ?)";
        $alloc_stmt = $conn->prepare($alloc_sql);
        $alloc_stmt->bind_param("iid", $payment_id, $rent['id'], $allocate);
        $alloc_stmt->execute();
        $alloc_stmt->close();
        
        $new_paid = ($rent['amount'] - $rent['remaining']) + $allocate;
        $new_status = $rent['remaining'] <= $allocate ? 'Paid' : 'Partially Paid';
        $update_sql = "UPDATE rent_items SET amount_paid = ?, status = ? WHERE id = ?";
        $update_stmt = $conn->prepare($update_sql);
        $update_stmt->bind_param("dsi", $new_paid, $new_status, $rent['id']);
        $update_stmt->execute();
        $update_stmt->close();
        $amount -= $allocate;
    }
    $stmt->close();
}
?>
