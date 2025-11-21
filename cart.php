<?php
// cart.php
if (session_status() === PHP_SESSION_NONE) session_start();

// --- START: Order Success Popup Handler ---
if (isset($_SESSION['order_success']) && $_SESSION['order_success'] === true) {
    // Escape the message for JavaScript safety
    $success_msg = '🎉 Your Order has been Placed Successfully!';
    
    // Output the JS call to show the custom modal after the DOM is loaded
    echo "
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            showSuccessModal(".json_encode($success_msg).");
        });
    </script>";
    
    // Clear the session variable so the message doesn't reappear on refresh
    unset($_SESSION['order_success']);
}

if (isset($_SESSION['order_error'])) {
    // Optional: Handle order error display
    $error_msg = htmlspecialchars($_SESSION['order_error']);
    echo "<script>alert('Error placing order: $error_msg');</script>";
    unset($_SESSION['order_error']);
}
// --- END: Order Success Popup Handler ---

include('BeUrPreneur.php'); // expects $conn mysqli

if (!isset($_SESSION['user_id'])) die("You must be logged in to view the cart.");
$user_id = intval($_SESSION['user_id']);

// =========================================================
// 1. IMAGE PATHING SETUP
// =========================================================
$image_folder_stall = '../stall/uploads/';
$image_folder_owner = 'uploads/'; 

// =========================================================

// Fetch student info
$stmt_user = $conn->prepare("SELECT full_name, email, phone, course, year_level, student_number, image 
                             FROM users WHERE user_id = ? AND role IN ('student','student/owner')");
$stmt_user->bind_param("i", $user_id);
$stmt_user->execute();
$res_user = $stmt_user->get_result();
$student = $res_user->fetch_assoc() ?? null;
$stmt_user->close();
if (!$student) die("Student not found.");

// Handle AJAX quantity update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_quantity'])) {
    $product_id = (int)$_POST['product_id'];
    $new_quantity = max(1, min(99, (int)$_POST['new_quantity']));
    $stmt = $conn->prepare("UPDATE cart SET quantity = ? WHERE user_id = ? AND product_id = ?");
    $stmt->bind_param("iii", $new_quantity, $user_id, $product_id);
    $stmt->execute();
    echo json_encode(['success' => $stmt->affected_rows > 0, 'new_quantity' => $new_quantity]); 
    exit;
}

// Handle AJAX remove product
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_product'])) {
    $product_id = (int)$_POST['product_id'];
    $stmt = $conn->prepare("DELETE FROM cart WHERE user_id = ? AND product_id = ?");
    $stmt->bind_param("ii", $user_id, $product_id);
    $stmt->execute();
    echo json_encode(['success' => $stmt->affected_rows > 0]);
    exit;
}

// Fetch cart items - UPDATED SQL TO INCLUDE availability_status AND stock
$sql = "
SELECT 
  c.cart_id,
  p.product_id,
  p.product_name,
  p.description,
  p.price,
  p.image,
  p.assignment_id,
  p.business_id,
  p.availability_status, 
  p.stock,               
  c.quantity,
  sa.stall_name AS stall_name,
  ba.requested_business_name AS business_name
FROM cart c
INNER JOIN products p ON c.product_id = p.product_id
LEFT JOIN stall_assignments sa ON p.assignment_id = sa.assignment_id
LEFT JOIN business_application ba ON p.business_id = ba.application_id
WHERE c.user_id = ?
ORDER BY COALESCE(sa.stall_name, ba.requested_business_name), p.product_name
";
$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $user_id);
$stmt->execute();
$res = $stmt->get_result();

$groups = [];
while ($row = $res->fetch_assoc()) {
    $label = !empty($row['stall_name']) ? "STALL: ".$row['stall_name']
             : (!empty($row['business_name']) ? "BUSINESS: ".$row['business_name']
             : (!empty($row['assignment_id']) ? "STALL (ID: ".$row['assignment_id'].")"
             : (!empty($row['business_id']) ? "BUSINESS (ID: ".$row['business_id'].")" : "OTHER")));

    $groupID = 'g'.substr(md5($label),0,8);
    if (!isset($groups[$label])) $groups[$label] = ['id'=>$groupID, 'items'=>[]];
    $groups[$label]['items'][] = $row;
}
$stmt->close();

function calc_group_total($items){
    $t = 0.0;
    foreach ($items as $it) $t += floatval($it['price']) * intval($it['quantity']);
    return $t;
}

include 'studentnavbar.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Cart</title>
<link rel="stylesheet" href="cart.css">
</head>
<body>

<div class="cart-container">
    <h2>My Cart</h2>

    <?php if (count($groups) === 0): ?>
        <p>Your cart is empty.</p>
    <?php else: ?>
        
        <div class="scrollable-table-wrapper">

        <?php foreach ($groups as $label=>$g):
            $items = $g['items']; $groupID = $g['id']; $group_total = calc_group_total($items);
        ?>
        <div class="group-header">
            <h3><?php echo htmlspecialchars($label); ?></h3>
            <small class="group-total">Group total: ₱<?php echo number_format($group_total,2); ?></small>
        </div>
        <table class="group-table">
            <thead>
                <tr>
                    <th style="width:40px;"></th>
                    <th style="width:250px;">Product</th>
                    <th style="width:120px;">Quantity</th>
                    <th style="width:120px;">Price</th>
                    <th style="width:120px;">Total</th>
                    <th style="width:100px;"></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $row):
                $pid=intval($row['product_id']); 
                $qty=intval($row['quantity']); 
                $price=floatval($row['price']); 
                $line_total=$price*$qty; 
                
                // =========================================================
                // START: ENHANCED AVAILABILITY LOGIC (With Low Stock)
                // =========================================================
                $status_raw = $row['availability_status'] ?? 'available';
                $stock      = intval($row['stock'] ?? 0);

                // Default state
                $is_available = false;
                $status_text = "";
                $status_color = "";

                if ($stock <= 0) {
                    // Priority 1: No Stock
                    $is_available = false;
                    $status_text  = "Out of Stock";
                    $status_color = "#dc3545"; // Red
                } elseif (strtolower($status_raw) !== 'available') {
                    // Priority 2: Manually set to Out of Order
                    $is_available = false;
                    $status_text  = "Out of Order"; 
                    $status_color = "#dc3545"; // Red
                } elseif ($stock <= 10) {
                    // Priority 3: Low Stock (NEW)
                    // Item is still available to buy, just warns user
                    $is_available = true;
                    $status_text  = "Low Stock";
                    $status_color = "#ff8800"; // Orange
                } else {
                    // Priority 4: Available
                    $is_available = true;
                    $status_text  = "Available";
                    $status_color = "#28a745"; // Green
                }
                // =========================================================
                // END LOGIC
                // =========================================================

                // Logic to determine image path
                $product_image = $row['image'] ?? '';
                $product_image_base_dir = '';
                
                if (!empty($row['business_id'])) {
                    $product_image_base_dir = $image_folder_owner;
                } else {
                    $product_image_base_dir = $image_folder_stall;
                }

                $final_image_path = ($product_image && file_exists($product_image_base_dir . $product_image))
                                    ? $product_image_base_dir . $product_image
                                    : $product_image_base_dir . 'default_product.png';
            ?>
                <tr id="row-<?php echo $pid; ?>">
                    <td data-label="Select">
                        <input type="checkbox" class="product-check <?php echo $groupID; ?>" 
                               value="<?php echo $pid; ?>"
                               <?php echo $is_available ? '' : 'disabled'; ?>>
                    </td>
                    <td data-label="Product">
                        <img src="<?php echo htmlspecialchars($final_image_path); ?>?v=<?= time(); ?>" alt="" width="80" height="80" style="object-fit:cover;">
                        
                        <div style="display:inline-block; vertical-align:top; margin-left:10px; max-width:560px;">
                            <strong><?php echo htmlspecialchars($row['product_name']); ?></strong><br>
                            
                            <span style="font-size: 0.85em; font-weight: bold; color: <?php echo $status_color; ?>; text-transform: uppercase;">
                                <?php echo htmlspecialchars($status_text); ?>
                            </span><br>
                            
                            <small><?php echo nl2br(htmlspecialchars($row['description'])); ?></small>
                        </div>
                    </td>
                    <td data-label="Quantity">
                        <div class="qty-control">
                            <button type="button" onclick="changeQty(<?php echo $pid; ?>, -1)" class="qty-btn">-</button>
                            <input type="number" id="qty-<?php echo $pid; ?>" min="1" max="99" value="<?php echo $qty; ?>" onchange="updateCartQuantity(<?php echo $pid; ?>, this.value)">
                            <button type="button" onclick="changeQty(<?php echo $pid; ?>, 1)" class="qty-btn">+</button>
                        </div>
                    </td>
                    <td data-label="Price">₱<?php echo number_format($price,2); ?></td>
                    <td data-label="Total" class="line-total">₱<?php echo number_format($line_total,2); ?></td>
                    <td data-label="Action"><button type="button" onclick="removeProduct(<?php echo $pid; ?>)" class="remove-link">Remove</button></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endforeach; ?>
        
        </div> <form id="globalCheckoutForm" onsubmit="return false;">
            <div class="selected-products"></div>
            <button type="button" id="checkoutBtn" class="buy-now">Buy Now</button>
        </form>
    <?php endif; ?>
</div>

<div id="orderModal" class="modal" style="display:none;">
    <div class="modal-content">
        <span class="close-modal">&times;</span>
        <div id="orderModalContent"></div>
    </div>
</div>

<div id="orderSuccessModal" class="modal" style="display:none;">
    <div class="modal-content" style="padding:20px; border-radius:10px; width:300px; text-align:center;">
        <h3 id="successMessage">Success!</h3>
        <button onclick="closeSuccessModal()" style="
            margin-top:15px; padding:10px 20px; background:var(--primary-color); color:white;
            border:none; border-radius:5px; cursor:pointer;">OK</button>
    </div>
</div>
<div id="noProductSelectedModal" class="modal" style="display:none;">
    <div class="modal-content" style="padding:20px; border-radius:10px; width:300px; text-align:center;">
        <h3 style="color:#D32F2F;">🚫 No Products Selected</h3>
        <p>Please select at least one product using the checkboxes to proceed to checkout.</p>
        <button onclick="closeNoProductSelectedModal()" style="
            margin-top:15px; padding:10px 20px; background:#D32F2F; color:white;
            border:none; border-radius:5px; cursor:pointer;">OK</button>
    </div>
</div>
<script>
// Helper selectors
const q = s => document.querySelector(s);
const qAll = s => document.querySelectorAll(s);

// ------------------------
// CART TABLE FUNCTIONS
// ------------------------

// --- MAIN CART QUANTITY CONTROL ---
function changeQty(productId, delta){
    const input = q('#qty-'+productId);
    let current = parseInt(input.value) || 1;
    current += delta;
    if(current < 1) current = 1;
    if(current > 99) current = 99;
    input.value = current;
    updateCartQuantity(productId, current);
}

// --- UPDATE CART QUANTITY (DB) ---
function updateCartQuantity(productId, newQty){
    const xhr = new XMLHttpRequest();
    xhr.open("POST","cart.php",true);
    xhr.setRequestHeader("Content-type","application/x-www-form-urlencoded");
    xhr.onload = function() {
        if(xhr.status === 200){
            try {
                const res = JSON.parse(xhr.responseText);
                if(res.success){
                    const row = q('#row-'+productId);
                    // Use a specific class/selector for the price column for robustness
                    const price = parseFloat(row.querySelector('td[data-label="Price"]').innerText.replace(/₱|,/g,'')) || 0; 
                    
                    // Update main cart UI
                    row.querySelector('.line-total').innerText = `₱${(price*newQty).toLocaleString('en-PH',{minimumFractionDigits:2})}`;
                    updateCartGrandTotal();
                    
                    // Synchronize the modal if it's open
                    if (window.orderDetailsModalUpdateQuantity) {
                         window.orderDetailsModalUpdateQuantity(productId, res.new_quantity);
                    }
                } else alert('Quantity update failed.');
            } catch(e){ console.error(e); location.reload(); }
        }
    };
    xhr.send(`update_quantity=1&product_id=${encodeURIComponent(productId)}&new_quantity=${encodeURIComponent(newQty)}`);
}

// --- UPDATE CART GRAND TOTAL ---
function updateCartGrandTotal() {
    let grandTotal = 0;

    // Loop through each group table
    qAll('.group-table').forEach(table => {
        let groupTotal = 0;

        // Sum line totals in this group
        table.querySelectorAll('tbody tr').forEach(row => {
            const subtotalText = row.querySelector('.line-total').innerText.replace(/₱|,/g, '');
            groupTotal += parseFloat(subtotalText) || 0;
        });

        // Update the group total display
        const header = table.previousElementSibling; // assumes header is just above table
        const small = header.querySelector('.group-total');
        if (small) {
            small.innerText = `Group total: ₱${groupTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}`;
        }

        // Add to grand total
        grandTotal += groupTotal;
    });

    // Optional: update cart grand total element if exists
    const grandEl = q('#cart-grand-total');
    if (grandEl) {
        grandEl.innerText = `₱${grandTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}`;
    }
}

// --- CART REMOVE BUTTON ---
function removeProduct(productId){
    // AJAX call to remove from DB
    const xhr = new XMLHttpRequest();
    xhr.open("POST","cart.php",true);
    xhr.setRequestHeader("Content-type","application/x-www-form-urlencoded");
    xhr.onload = function() {
        if(xhr.status === 200){
            try {
                const res = JSON.parse(xhr.responseText);
                if(res.success){
                    // Remove from main cart UI
                    const row = q('#row-'+productId);
                    if(row) row.remove();
                    
                    // Synchronize the modal if it's open
                    if (window.orderDetailsModalRemoveProduct) {
                         window.orderDetailsModalRemoveProduct(productId);
                    }
                    updateCartGrandTotal();
                    
                    // Simple check: if cart is empty, reload to show "Your cart is empty."
                    if(qAll('.group-table tbody tr').length === 0) location.reload();
                    
                } else alert('Product removal failed in database.');
            } catch(e){ console.error(e); alert('Error processing removal.'); }
        }
    };
    xhr.send(`remove_product=1&product_id=${encodeURIComponent(productId)}`);
}

// ------------------------
// ORDER DETAILS MODAL FUNCTIONS (Simplified)
// ------------------------

function openOrderModal(){ q('#orderModal').style.display='flex'; }
q('.close-modal').addEventListener('click', ()=>q('#orderModal').style.display='none');
window.addEventListener('click', e=>{ if(e.target===q('#orderModal')) q('#orderModal').style.display='none'; });

// Re-enable listeners on modal load
function activateOrderDetailsListeners() {
    // [Your existing activateOrderDetailsListeners logic for modal qty/remove stays the same]
    
    const form = q('#PlaceOrderForm');
    if(!form) return;

    // --- QUANTITY CONTROL IN MODAL ---
    qAll('.increase-btn').forEach(btn=>{
        btn.addEventListener('click', ()=>{
            const idx = btn.dataset.index;
            const input = q(`#qty-input-${idx}`);
            input.value = parseInt(input.value||1)+1;
            input.dispatchEvent(new Event('change'));
        });
    });

    qAll('.decrease-btn').forEach(btn=>{
        btn.addEventListener('click', ()=>{
            const idx = btn.dataset.index;
            const input = q(`#qty-input-${idx}`);
            input.value = Math.max(1, parseInt(input.value||1)-1);
            input.dispatchEvent(new Event('change'));
        });
    });

    // --- MANUAL QUANTITY CHANGE IN MODAL ---
    qAll('.qty-input').forEach(input=>{
        input.addEventListener('change', ()=>{
            const idx = input.dataset.index;
            const qty = Math.max(1, parseInt(input.value||1));
            input.value = qty;

            const price = parseFloat(input.dataset.price||0);
            const subtotalEl = q(`#subtotal-${idx}`);
            subtotalEl.innerText = (price*qty).toLocaleString('en-PH',{minimumFractionDigits:2});

            // Update hidden input for PlaceOrderForm
            const hiddenQty = form.querySelector(`input[name="products[${idx}][quantity]"]`);
            if(hiddenQty) hiddenQty.value = qty;

            // Recalculate modal grand total
            let grandTotal=0;
            qAll('.subtotal').forEach(el=>grandTotal+=parseFloat(el.innerText.replace(/,/g,''))||0);
            const grandEl = q('#grand-total');
            if(grandEl) grandEl.innerText = grandTotal.toLocaleString('en-PH',{minimumFractionDigits:2});
            const totalInput = q('#total-input');
            if(totalInput) totalInput.value = grandTotal.toFixed(2);
        });
    });

    // --- REMOVE PRODUCT IN MODAL ONLY ---
    qAll('.remove-product-btn').forEach(btn=>{
        btn.addEventListener('click', ()=>{
            const idx = btn.dataset.index;
            const itemEl = q(`.order-item[data-index="${idx}"]`);

            if(!confirm('Remove this product from order details?')) return;

            // Remove from modal UI
            if(itemEl) itemEl.remove();

            // Remove hidden inputs
            ['product_id','price','quantity','name'].forEach(field=>{
                const el = form.querySelector(`input[name="products[${idx}][${field}]"]`);
                if(el) el.remove();
            });

            // Recalculate modal grand total
            let grandTotal=0;
            qAll('.subtotal').forEach(el=>grandTotal+=parseFloat(el.innerText.replace(/,/g,''))||0);
            const grandEl = q('#grand-total');
            if(grandEl) grandEl.innerText = grandTotal.toLocaleString('en-PH',{minimumFractionDigits:2});
            const totalInput = q('#total-input');
            if(totalInput) totalInput.value = grandTotal.toFixed(2);
        });
    });
}
// ------------------------
// NO PRODUCT SELECTED MODAL FUNCTIONS
// ------------------------

function openNoProductSelectedModal(){
    q('#noProductSelectedModal').style.display='flex';
}

function closeNoProductSelectedModal() {
    q('#noProductSelectedModal').style.display = "none";
}

window.addEventListener('click', e=>{ 
    if(e.target===q('#noProductSelectedModal')) q('#noProductSelectedModal').style.display='none'; 
});

// GLOBAL CHECKOUT BUTTON
// ------------------------
q('#checkoutBtn').addEventListener('click', ()=>{
    // UPDATED: This will only select enabled checkboxes. 
    // Disabled checkboxes (Out of Order/No Stock) won't be included.
    const selected = qAll('.product-check:checked');
    
    if(selected.length===0){ 
        openNoProductSelectedModal(); 
        return; 
    }

    const formData = new FormData();
    let grandTotal=0;
    
    // ... rest of the checkout logic

    selected.forEach((cb, idx)=>{
        const pid = cb.value;
        const row = q('#row-'+pid);
        const qty = parseInt(row.querySelector('input[type=number]').value||1);
        const price = parseFloat(row.querySelector('td[data-label="Price"]').innerText.replace(/₱|,/g,''))||0;
        const name = row.querySelector('strong').innerText;

        grandTotal += price*qty;

        // Create hidden inputs for modal form
        formData.append(`products[${idx}][product_id]`, pid);
        formData.append(`products[${idx}][quantity]`, qty);
        formData.append(`products[${idx}][price]`, price);
        formData.append(`products[${idx}][name]`, name);
    });

    formData.append('total', grandTotal.toFixed(2));

    // NOTE: This now calls cart_OrderDetails.php which generates the HTML form that POSTs to PlaceOrder.php
    fetch('cart_OrderDetails.php',{method:'POST',body:formData}) 
        .then(res=>res.text())
        .then(html=>{
            q('#orderModalContent').innerHTML = html;
            activateOrderDetailsListeners();
            openOrderModal();
        })
        .catch(err=>{ console.error(err); alert('Failed to load order details.'); });
});

// ========== Cross-window/modal sync functions ==========

window.orderDetailsModalUpdateQuantity = function(productId, newQty){
    try{
        const form = document.querySelector('#orderModalContent form#PlaceOrderForm') || document.querySelector('#orderModalContent form');
        if(!form) return;

        const pidInputs = form.querySelectorAll('input[name^="products"][name$="[product_id]"]');
        for(const pidInput of pidInputs){
            if(String(pidInput.value) === String(productId)){
                const name = pidInput.getAttribute('name');
                const m = name.match(/^products\[(\d+)\]\[product_id\]$/);
                if(!m) continue;
                const idx = m[1];

                const hiddenQty = form.querySelector(`input[name="products[${idx}][quantity]"]`);
                if(hiddenQty) hiddenQty.value = newQty;

                const visibleQty = document.querySelector(`#qty-input-${idx}`);
                if(visibleQty) visibleQty.value = newQty;

                const priceInput = form.querySelector(`input[name="products[${idx}][price]"]`);
                const price = priceInput ? parseFloat(priceInput.value||0) : 0;
                const subtotalEl = document.querySelector(`#subtotal-${idx}`);
                if(subtotalEl) subtotalEl.innerText = (price*newQty).toLocaleString('en-PH',{minimumFractionDigits:2});

                let grandTotal=0;
                form.querySelectorAll('.subtotal').forEach(el=>{ grandTotal += parseFloat(el.innerText.replace(/,/g,''))||0; });
                const grandEl = document.getElementById('grand-total');
                if(grandEl) grandEl.innerText = grandTotal.toLocaleString('en-PH',{minimumFractionDigits:2});
                const totalInput = form.querySelector('#total-input');
                if(totalInput) totalInput.value = grandTotal.toFixed(2);

                break;
            }
        }
    }catch(e){
        console.error('orderDetailsModalUpdateQuantity error', e);
    }
};

window.orderDetailsModalRemoveProduct = function(productId){
    try{
        const form = document.querySelector('#orderModalContent form#PlaceOrderForm') || document.querySelector('#orderModalContent form');
        if(!form) return;

        const pidInputs = form.querySelectorAll('input[name^="products"][name$="[product_id]"]');
        for(const pidInput of pidInputs){
            if(String(pidInput.value) === String(productId)){
                const name = pidInput.getAttribute('name');
                const m = name.match(/^products\[(\d+)\]\[product_id\]$/);
                if(!m) continue;
                const idx = m[1];

                const itemEl = document.querySelector(`.order-item[data-index="${idx}"]`);
                if(itemEl) itemEl.remove();

                const qpid = form.querySelector(`input[name="products[${idx}][product_id]"]`);
                if(qpid) qpid.remove();
                const qprice = form.querySelector(`input[name="products[${idx}][price]"]`);
                if(qprice) qprice.remove();
                const qqty = form.querySelector(`input[name="products[${idx}][quantity]"]`);
                if(qqty) qqty.remove();
                const qname = form.querySelector(`input[name="products[${idx}][name]"]`); 
                if(qname) qname.remove();

                let grandTotal=0;
                form.querySelectorAll('.subtotal').forEach(el=>{ grandTotal += parseFloat(el.innerText.replace(/,/g,''))||0; });
                const grandEl = document.getElementById('grand-total');
                if(grandEl) grandEl.innerText = grandTotal.toLocaleString('en-PH',{minimumFractionDigits:2});
                const totalInput = form.querySelector('#total-input');
                if(totalInput) totalInput.value = grandTotal.toFixed(2);

                break;
            }
        }
    }catch(e){
        console.error('orderDetailsModalRemoveProduct error', e);
    }
};

function showSuccessModal(message) {
    document.getElementById("successMessage").innerText = message;
    document.getElementById("orderSuccessModal").style.display = "flex";
    q('#orderModal').style.display='none'; // Close the details modal if it's open
}

function closeSuccessModal() {
    document.getElementById("orderSuccessModal").style.display = "none";
    // Redirect to cart.php as requested (This is safe because PlaceOrder.php clears the DB cart)
    window.location.href = "cart.php"; 
}

</script>

</body>
</html>