<?php
session_start();
include('BeUrPreneur.php'); // Your database connection

header('Content-Type: application/json');

$response = [
    'status' => 'error',
    'message' => 'An unknown error occurred.'
];

// 1️⃣ Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    $response['message'] = 'You must be logged in to place an order.';
    echo json_encode($response);
    exit;
}

// 2️⃣ Check if products were submitted
if (!isset($_POST['products']) || empty($_POST['products'])) {
    $response['message'] = 'Your cart is empty.';
    echo json_encode($response);
    exit;
}

$user_id = $_SESSION['user_id'];
$products = $_POST['products'];

$service_mode = $_POST['service_mode'] ?? 'DINE IN';
$order_type = 'ONLINE';
$payment_method = 'Cash on Delivery';
$order_status = 'P';
$tracking_number = '';
$customer_name = '';

try {
    // 3️⃣ Get Customer Name
    $stmt_user = $conn->prepare("SELECT full_name FROM users WHERE user_id = ?");
    $stmt_user->bind_param("i", $user_id);
    $stmt_user->execute();
    $result_user = $stmt_user->get_result();
    if ($result_user->num_rows === 0) throw new Exception("Customer account not found.");
    $customer_name = $result_user->fetch_assoc()['full_name'];
    $stmt_user->close();

    // 4️⃣ Generate unique 8-digit tracking number
    $stmt_check_track = $conn->prepare("SELECT 1 FROM orders WHERE tracking_number = ? LIMIT 1");
    do {
        $tracking_number = (string)mt_rand(10000000, 99999999);
        $stmt_check_track->bind_param("s", $tracking_number);
        $stmt_check_track->execute();
        $result_track = $stmt_check_track->get_result();
    } while ($result_track->num_rows > 0);
    $stmt_check_track->close();

    // 5️⃣ Begin transaction
    $conn->begin_transaction();

    // 6️⃣ Prepare statements
    $stmt_insert_order = $conn->prepare("
        INSERT INTO orders 
        (user_id, assignment_id, business_id, product_id, customer_name, quantity, payment_method, 
         total_price, service_mode, order_status, order_type, tracking_number)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $stmt_check_stock = $conn->prepare("SELECT stock FROM products WHERE product_id = ? FOR UPDATE");
    $stmt_update_stock = $conn->prepare("UPDATE products SET stock = ? WHERE product_id = ?");

    // 7️⃣ Loop through products
    foreach ($products as $item) {
        $product_id = intval($item['product_id']);
        $quantity = intval($item['quantity']);
        $price = floatval($item['price']);
        $total_price = $price * $quantity;

        if ($quantity <= 0) throw new Exception("Invalid quantity for product ID $product_id.");

        // --- STOCK CHECK ---
        $stmt_check_stock->bind_param("i", $product_id);
        $stmt_check_stock->execute();
        $result_stock = $stmt_check_stock->get_result();
        if ($result_stock->num_rows === 0) throw new Exception("Product ID $product_id not found.");
        $current_stock = $result_stock->fetch_assoc()['stock'];
        if ($current_stock < $quantity) {
            $stmt_name = $conn->prepare("SELECT product_name FROM products WHERE product_id = ?");
            $stmt_name->bind_param("i", $product_id);
            $stmt_name->execute();
            $product_name = $stmt_name->get_result()->fetch_assoc()['product_name'] ?? "ID $product_id";
            $stmt_name->close();
            throw new Exception("Not enough stock for $product_name. Only $current_stock left.");
        }

        // --- UPDATE STOCK ---
        $new_stock = $current_stock - $quantity;
        $stmt_update_stock->bind_param("ii", $new_stock, $product_id);
        $stmt_update_stock->execute();

        // ==================================================================
        // ENHANCEMENT: Auto-update availability_status if stock hits 0
        // ==================================================================
        if ($new_stock === 0) {
            $stmt_auto_status = $conn->prepare("UPDATE products SET availability_status = 'out of order' WHERE product_id = ?");
            $stmt_auto_status->bind_param("i", $product_id);
            $stmt_auto_status->execute();
            $stmt_auto_status->close();
        }
        // ==================================================================

        // --- GET VENDOR INFO PER PRODUCT ---
        $stmt_vendor = $conn->prepare("SELECT assignment_id, business_id FROM products WHERE product_id = ?");
        $stmt_vendor->bind_param("i", $product_id);
        $stmt_vendor->execute();
        $vendor_row = $stmt_vendor->get_result()->fetch_assoc();
        $assignment_id = $vendor_row['assignment_id'];
        $business_id = $vendor_row['business_id'];
        $stmt_vendor->close();

        // --- INSERT ORDER ITEM ---
        $stmt_insert_order->bind_param(
            "iiiisisdssss",
            $user_id,
            $assignment_id,
            $business_id,
            $product_id,
            $customer_name,
            $quantity,
            $payment_method,
            $total_price,
            $service_mode,
            $order_status,
            $order_type,
            $tracking_number
        );
        if (!$stmt_insert_order->execute()) throw new Exception("Failed to save order item: ".$stmt_insert_order->error);
    }

    // 8️⃣ Commit transaction
    $conn->commit();

    // 9️⃣ Remove placed products from cart (DB)
    if (!empty($products)) {
        $product_ids = array_map(fn($p) => intval($p['product_id']), $products);
        $placeholders = implode(',', array_fill(0, count($product_ids), '?'));
        $types = str_repeat('i', count($product_ids) + 1);
        $params = array_merge([$user_id], $product_ids);

        $sql_delete_cart = "DELETE FROM cart WHERE user_id = ? AND product_id IN ($placeholders)";
        $stmt_delete_cart = $conn->prepare($sql_delete_cart);
        $stmt_delete_cart->bind_param($types, ...$params);
        $stmt_delete_cart->execute();
        $stmt_delete_cart->close();
    }

    // 10️⃣ Optional: clear session cart if used
    if (isset($_SESSION['cart'])) {
        $_SESSION['cart'] = array_filter($_SESSION['cart'], function($item) use ($products) {
            foreach ($products as $p) if ($p['product_id'] == $item['product_id']) return false;
            return true;
        });
        $_SESSION['cart'] = array_values($_SESSION['cart']); // Reindex
    }

    // 11️⃣ Prepare response
    $response['status'] = 'success';
    $response['message'] = 'Order placed successfully!';
    $response['tracking_no'] = $tracking_number;

    // 12️⃣ Close statements
    $stmt_insert_order->close();
    $stmt_check_stock->close();
    $stmt_update_stock->close();

} catch (Exception $e) {
    $conn->rollback();
    $response['message'] = $e->getMessage();
}


$conn->close();
echo json_encode($response);
exit;
?>