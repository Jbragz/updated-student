<?php
session_start();
include('BeUrPreneur.php'); // Your database connection

// We will return a JSON response
header('Content-Type: application/json');

$response = [
    'status' => 'error',
    'message' => 'An unknown error occurred.'
];

// 1. Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    $response['message'] = 'You must be logged in to place an order.';
    echo json_encode($response);
    exit;
}

// 2. Check if products were submitted
if (!isset($_POST['products']) || empty($_POST['products'])) {
    $response['message'] = 'Your cart is empty.';
    echo json_encode($response);
    exit;
}

$user_id = $_SESSION['user_id'];
$products = $_POST['products'];

// --- Get Order Details from POST ---
$service_mode = $_POST['service_mode'] ?? 'DINE IN';
$order_type = 'ONLINE';
$payment_method = 'Cash on Delivery';
$order_status = 'P';
$tracking_number = '';
$customer_name = '';

// The ID that determines the vendor (either assignment or business)
$vendor_assignment_id = null;
$vendor_business_id = null;
$seller_id_column = ''; // Will hold 'assignment_id' or 'business_id'

try {
    // 3. Get Customer Name
    $stmt_user = $conn->prepare("SELECT full_name FROM users WHERE user_id = ?");
    $stmt_user->bind_param("i", $user_id);
    $stmt_user->execute();
    $result_user = $stmt_user->get_result();
    
    if ($result_user->num_rows === 0) {
        throw new Exception("Customer account not found.");
    }
    $customer_name = $result_user->fetch_assoc()['full_name'];
    $stmt_user->close();

    // 4. Determine Seller/Vendor ID (Assignment or Business)
    $first_product_id = intval($products[0]['product_id']);
    
    // Select both assignment_id and business_id
    $stmt_assign = $conn->prepare("SELECT assignment_id, business_id FROM products WHERE product_id = ?");
    $stmt_assign->bind_param("i", $first_product_id);
    $stmt_assign->execute();
    $result_assign = $stmt_assign->get_result();
    
    if ($result_assign->num_rows === 0) {
        throw new Exception("Seller information not found for product.");
    }
    $row = $result_assign->fetch_assoc();
    $stmt_assign->close();

    // Prioritize assignment_id (stall) if available, otherwise use business_id (owner)
    if ($row['assignment_id'] !== null) {
        $vendor_assignment_id = $row['assignment_id'];
        $seller_id_column = 'assignment_id';
    } elseif ($row['business_id'] !== null) {
        $vendor_business_id = $row['business_id'];
        $seller_id_column = 'business_id';
    } else {
        throw new Exception("Product is not linked to any active stall or business.");
    }

    // 5. Generate unique 8-digit tracking number
    $is_unique = false;
    $stmt_check_track = $conn->prepare("SELECT 1 FROM orders WHERE tracking_number = ? LIMIT 1");
    
    do {
        $tracking_number = (string)mt_rand(10000000, 99999999);
        $stmt_check_track->bind_param("s", $tracking_number);
        $stmt_check_track->execute();
        $result_track = $stmt_check_track->get_result();
        
        if ($result_track->num_rows === 0) { 
            $is_unique = true;
        }
    } while (!$is_unique);
    
    $stmt_check_track->close();

    // 6. Begin Transaction
    $conn->begin_transaction();

    // SQL: 11 placeholders
    $sql_insert_order = "INSERT INTO orders 
        (user_id, assignment_id, business_id, product_id, customer_name, quantity, payment_method, 
         total_price, service_mode, order_status, order_type, tracking_number) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    $stmt_insert = $conn->prepare($sql_insert_order);

    $stmt_check_stock = $conn->prepare("SELECT stock FROM products WHERE product_id = ? FOR UPDATE");
    $stmt_update_stock = $conn->prepare("UPDATE products SET stock = ? WHERE product_id = ?");

    // 7. Loop Products
    foreach ($products as $item) {
        $product_id = intval($item['product_id']);
        $quantity = intval($item['quantity']);
        $price = floatval($item['price']);
        $total_price = $price * $quantity;
        
        if ($quantity <= 0) {
            throw new Exception("Invalid quantity for product ID $product_id.");
        }

        // STOCK CHECK
        $stmt_check_stock->bind_param("i", $product_id);
        $stmt_check_stock->execute();
        $result_stock = $stmt_check_stock->get_result();
        
        if ($result_stock->num_rows === 0) {
            throw new Exception("Product ID $product_id not found.");
        }
        
        $current_stock = $result_stock->fetch_assoc()['stock'];
        
        if ($current_stock < $quantity) {
            // Fetch product name for better error message
            $stmt_name = $conn->prepare("SELECT product_name FROM products WHERE product_id = ?");
            $stmt_name->bind_param("i", $product_id);
            $stmt_name->execute();
            $product_name = $stmt_name->get_result()->fetch_assoc()['product_name'] ?? "ID $product_id";
            $stmt_name->close();
            throw new Exception("Not enough stock for $product_name. Only $current_stock left.");
        }

        // UPDATE STOCK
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

        // Prepare variables for insertion
        $params = [
            'iiiisisdssss', 
            &$user_id,
            &$vendor_assignment_id, 
            &$vendor_business_id,   
            &$product_id,
            &$customer_name, 
            &$quantity,      
            &$payment_method,
            &$total_price,
            &$service_mode,
            &$order_status,
            &$order_type,
            &$tracking_number
        ];
        
        if (!($stmt_insert->bind_param(...$params))) {
            throw new Exception("Failed to bind parameters for order item: " . $stmt_insert->error);
        }
        
        if (!$stmt_insert->execute()) {
            throw new Exception("Failed to save order item: " . $stmt_insert->error);
        }
    }

    // 8. Commit
    $conn->commit();

    // Success response
    $response['status'] = 'success';
    $response['message'] = 'Order placed successfully!';
    $response['tracking_no'] = $tracking_number;

    $stmt_insert->close();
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