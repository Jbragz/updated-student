<?php
// OrderDetails.php
session_start();
include('BeUrPreneur.php'); // DB connection

if (!isset($_SESSION['user_id'])) {
    die("You must be logged in to view order details.");
}

$user_id = $_SESSION['user_id'];

// DEFAULT SERVICE MODE
$service_mode = $_POST['service_mode'] ?? 'DINE IN';

// ROBUSTNESS: Determine the Calling Page
// We capture 'source_page' to know which page to reload/redirect to.
// Default to products.php if not specified.
$source_page = $_POST['source_page'] ?? 'products.php';

// If JSON input exists (first load via JS)
$data = json_decode(file_get_contents("php://input"), true);
if ($data && isset($data['products'])) {
    $products = $data['products'];
    $service_mode = $data['service_mode'] ?? 'DINE IN';
    $source_page = $data['source_page'] ?? $source_page;
}
// Or normal POST from form submit (EDIT button)
elseif (isset($_POST['products_json'])) {
    $products = json_decode($_POST['products_json'], true);
    $service_mode = $_POST['service_mode'] ?? 'DINE IN';
}

// Get POST data
$products = $_POST['products'] ?? [];
$total = floatval($_POST['total'] ?? 0);
$type = $_POST['type'] ?? '';
$id = intval($_POST['id'] ?? 0);

// =========================================================
// 1. IMAGE PATHING SETUP (Integrated from cart.php)
// =========================================================
$image_folder_stall = '../stall/uploads/';
$image_folder_owner = 'uploads/'; 
// =========================================================

// ----------------------------------------------------
// Start output buffering to capture the HTML for the AJAX response
ob_start(); 
// ----------------------------------------------------
?>

<head>
    <link rel="stylesheet" href="OrderDetails.css"> 
</head>

<div class="order-details-container">

    <h3>Order Details</h3>

    <?php if (!empty($products)): ?>
        <div class="order-items">
            <?php 
            $grand_total = 0;
            
            // UPDATED SQL: Select business_id to determine image source
            $stmt = $conn->prepare("SELECT image, business_id FROM products WHERE product_id=? LIMIT 1");

            foreach ($products as $index => $p): 
                $pid = intval($p['product_id'] ?? 0);
                $name = htmlspecialchars($p['name'] ?? '');
                $price = floatval($p['price'] ?? 0);
                $qty = intval($p['quantity'] ?? 1);
                $subtotal = $price * $qty;
                $grand_total += $subtotal;

                // Fetch product image and business_id
                $stmt->bind_param("i", $pid);
                $stmt->execute();
                $result = $stmt->get_result();
                $row = $result->fetch_assoc();

                // =========================================================
                // INTEGRATED IMAGE LOGIC FROM cart.php
                // =========================================================
                $product_image = $row['image'] ?? '';
                $product_image_base_dir = '';
                
                // Check if it belongs to a business or a stall
                if (!empty($row['business_id'])) {
                    $product_image_base_dir = $image_folder_owner;
                } else {
                    $product_image_base_dir = $image_folder_stall;
                }

                // Verify file existence
                $final_image_path = ($product_image && file_exists($product_image_base_dir . $product_image))
                                    ? $product_image_base_dir . $product_image
                                    : $product_image_base_dir . 'default_product.png';
                // =========================================================
            ?>
                <div class="order-item" data-index="<?= $index ?>">
                    <img src="<?= htmlspecialchars($final_image_path); ?>?v=<?= time(); ?>" 
                         alt="<?= htmlspecialchars($name) ?>" 
                         style="object-fit:cover;"
                         onerror="this.src='../stall/uploads/default_product.png'">

                    <div style="flex:1;">
                        <p><?= strtoupper($name) ?></p>
                        <small>PRICE: ₱<?= number_format($price, 2) ?></small>

                        <div class="quantity-control">
                            <input type="number" id="qty-input-<?= $index ?>" class="qty-input" 
                                   value="<?= $qty ?>" min="1" data-price="<?= $price ?>" data-index="<?= $index ?>">
                                   <button type="button" class="decrease-btn" data-index="<?= $index ?>">-</button>
                            <button type="button" class="increase-btn" data-index="<?= $index ?>">+</button>
                        </div>
                        <small>SUBTOTAL: ₱<span class="subtotal" id="subtotal-<?= $index ?>"><?= number_format($subtotal, 2) ?></span></small>
                    </div>
                    
                    <button type="button" class="remove-product-btn" data-index="<?= $index ?>" 
                            style="background:none; border:none; color:red; font-size:1.5em; cursor:pointer; padding:0 5px; align-self:flex-start;" 
                            title="Remove Product">
                        &#x1F5D1; </button> 
                </div>
            <?php endforeach; 
            $stmt->close(); 
            ?>
            
            <div style="text-align:center; margin: 15px 0;">
                <button type="button" class="add-more-products-btn" title="Add more items from the menu">✚</button>
            </div>
        
        </div>
        
        <div class="total-display">
            <span>Total: ₱<span id="grand-total"><?= number_format($grand_total, 2) ?></span></span>
        </div>

        <form id="PlaceOrderForm" method="POST" action="PlaceOrder.php">
            <?php 
            foreach ($products as $idx => $p): 
                $pid = intval($p['product_id']);
                $price = floatval($p['price']);
            ?>
                <input type="hidden" name="products[<?= $idx ?>][product_id]" value="<?= $pid ?>" data-index="<?= $idx ?>">
                <input type="hidden" name="products[<?= $idx ?>][price]" value="<?= $price ?>" data-index="<?= $idx ?>">
                <input type="hidden" class="hidden-qty" name="products[<?= $idx ?>][quantity]" value="<?= intval($p['quantity']) ?>" data-index="<?= $idx ?>">
            <?php endforeach; ?>

            <label><strong>Select Service Mode</strong></label>
            <div class="service-options">
                <label>
                    <input type="radio" name="service_mode" value="DINE IN"
                        <?= ($service_mode === 'DINE IN') ? 'checked' : '' ?>>
                    DINE IN
                </label>

                <label>
                    <input type="radio" name="service_mode" value="TAKE OUT"
                        <?= ($service_mode === 'TAKE OUT') ? 'checked' : '' ?>>
                    TAKE OUT
                </label>
            </div>

            <input type="hidden" id="total-input" name="total" value="<?= number_format($grand_total, 2, '.', '') ?>">
            <input type="hidden" name="type" value="<?= htmlspecialchars($type) ?>">
            <input type="hidden" name="id" value="<?= intval($id) ?>">
            
            <input type="hidden" name="redirect_url" value="<?= htmlspecialchars($source_page) ?>">

            <button type="submit" class="confirm-btn">Place Order</button>
        </form>
    <?php else: ?>
        <p>No products selected.</p>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    // 1. Handle "Add More" (Plus Icon)
    // Robust Logic: Simply hide the modal container. This works for both products.php and owner_products.php
    const addMoreBtn = document.querySelector('.add-more-products-btn');
    if (addMoreBtn) {
        addMoreBtn.addEventListener('click', function() {
            // Try to find the parent modal and hide it
            const modal = document.getElementById('orderModal') || document.querySelector('.modal');
            if (modal) {
                modal.style.display = 'none';
            } else {
                console.warn("Order Modal not found to close.");
            }
        });
    }

    // 2. Handle Remove Buttons
    const removeButtons = document.querySelectorAll('.remove-product-btn');
    removeButtons.forEach(btn => {
        btn.addEventListener('click', function() {
            const productIndex = this.getAttribute('data-index');
            const itemElement = document.querySelector(`.order-item[data-index="${productIndex}"]`);
            const form = document.getElementById('PlaceOrderForm');
            
            // Get ID for parent notification
            const hiddenProductIdInput = form.querySelector(`input[name="products[${productIndex}][product_id]"]`);
            const removedProductId = hiddenProductIdInput ? parseInt(hiddenProductIdInput.value) : null;
            
            // Remove DOM elements
            if (itemElement) itemElement.remove();
            if (hiddenProductIdInput) {
                hiddenProductIdInput.remove();
                if(form.querySelector(`input[name="products[${productIndex}][price]"]`)) 
                   form.querySelector(`input[name="products[${productIndex}][price]"]`).remove();
                if(form.querySelector(`input[name="products[${productIndex}][quantity]"]`)) 
                   form.querySelector(`input[name="products[${productIndex}][quantity]"]`).remove();
            }

            // Recalculate Total
            let newGrandTotal = 0;
            document.querySelectorAll('.order-item .subtotal').forEach(subtotalEl => {
                const subtotalValue = parseFloat(subtotalEl.textContent.replace('₱', '').replace(',', ''));
                if (!isNaN(subtotalValue)) newGrandTotal += subtotalValue;
            });
            
            const grandTotalEl = document.getElementById('grand-total');
            const totalInput = document.getElementById('total-input');
            
            if(grandTotalEl) grandTotalEl.textContent = newGrandTotal.toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            if(totalInput) totalInput.value = newGrandTotal.toFixed(2);
            
            // Notify Parent Window (products.php or owner_products.php)
            if (removedProductId) {
                if (window.parent && typeof window.parent.handleProductRemoval === 'function') {
                    window.parent.handleProductRemoval(removedProductId);
                }
            }
            
            // Empty State
            if (document.querySelectorAll('.order-item').length === 0) {
                const orderItems = document.querySelector('.order-items');
                if(orderItems) orderItems.innerHTML = '<p style="text-align:center;">No products selected.</p>';
                const totalDisp = document.querySelector('.total-display');
                if(totalDisp) totalDisp.style.display = 'none';
                if(form) form.style.display = 'none';
            }
        });
    });
});
</script>
<?php
$htmlContent = ob_get_clean();
echo $htmlContent;
exit;
?>