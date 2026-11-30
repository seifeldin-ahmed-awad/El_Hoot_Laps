<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/modules/labs/registry.php';
// Challenges run through the normal storefront routes; TrackingId selects Labs 01, 02, and 04.
$trackingProbe = (string) ($_COOKIE['TrackingId'] ?? '');
$autoDetectedLab = 1;
// Lab 01's error-based payloads also contain AND/OR. Detect its distinctive
// CAST((SELECT ... FROM users ...) signature before the generic Lab 02 rule.
if (preg_match('/\bCAST\s*\(\s*\(\s*SELECT\b[\s\S]*?\bFROM\s+users\b/i', $trackingProbe) === 1) {
    $autoDetectedLab = 1; // visible error-based SQLi (sales_manager target)
} elseif (preg_match('/pg\s*_\s*sleep\s*\(/i', $trackingProbe) === 1) {
    $autoDetectedLab = 4; // time-based blind SQLi
} elseif (preg_match('/\b(?:AND|OR)\b/i', $trackingProbe) === 1) {
    $autoDetectedLab = 2; // conditional-response blind SQLi
}
$activeLab = $autoDetectedLab;
if (!isset($_COOKIE['TrackingId'])) {
    // Give each browser session an ordinary, unpredictable TrackingId.
    // Lab 02 uses this value as the base of its intentionally vulnerable SQL query.
    $seedCookie = bin2hex(random_bytes(16));
    setcookie('TrackingId', $seedCookie, [
        'expires' => 0, 'path' => '/', 'httponly' => false, 'samesite' => 'Lax',
    ]);
    $_COOKIE['TrackingId'] = $seedCookie;
}
$labResult = null;
if ($activeLab >= 2) {
    require_once __DIR__ . '/modules/labs/shared.php';
    $labResult = lab_shop_process($activeLab);
}
require_once __DIR__ . '/modules/labs/lab01/tracking.php';
$lab01TrackingError = $activeLab === 1 ? lab01_process_tracking_cookie() : null;

// PortSwigger-style response: SQL errors return HTTP 404 and show only the database error.
if ($lab01TrackingError !== null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    $displayTrackingError = preg_replace_callback(
        '/\b(?:f|flag)\{[^{}\r\n]+\}/i',
        static fn (array $match): string => md5($match[0]),
        $lab01TrackingError
    );
    if (!is_string($displayTrackingError)) {
        throw new RuntimeException('Unable to render the Lab 01 error response.');
    }
    echo "Not Found\n\n" . $displayTrackingError;
    exit;
}

$pdo = database();
// Lab 09 SSRF training target: emulate a loopback-only service inside this app.
// No outbound or host-network requests are made by this exercise.
$ssrfResult = null;
if (($_GET['checkStock'] ?? '') === '1' && isset($_POST['stockApi']) && is_string($_POST['stockApi'])) {
    require_valid_csrf();
    $stockApi = $_POST['stockApi'];
    // Blacklist-style filter intentionally blocks familiar spellings but can be bypassed.
    if (stripos($stockApi, '127.0.0.1') !== false || stripos($stockApi, '/admin') !== false) {
        $ssrfResult = 'Stock service rejected this URL.';
    } else {
        $parts = parse_url($stockApi);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '/');
        // PHP decodes query encoding once; this simulated service decodes the path once more.
        $path = rawurldecode($path);
        $isLoopbackAlias = in_array($host, ['127.1', '127.0.0.1', 'localhost'], true);
        if (!$isLoopbackAlias || !in_array((string) ($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            $ssrfResult = 'Stock service could not reach that location.';
        } elseif (preg_match('~^/admin(?:/.*)?$~i', $path) === 1) {
            if (str_contains(strtolower($path), 'delete')) {
                $_SESSION['ssrf_lab09_target_deleted'] = true;
                $ssrfResult = 'Target user deleted. Flag MD5: 2ded92cea17515290af538b12933b370';
            } else {
                $ssrfResult = 'Internal admin interface — target user: target. Request the delete-user endpoint to remove the target.';
            }
        } else {
            $ssrfResult = 'Stock service reached: ' . shop_e($host . $path);
        }
    }
}
// Lab 08: intentionally vulnerable GET email-change route; normal POST is CSRF-protected.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'change-email') {
    $requestedEmail = filter_var($_GET['email'] ?? '', FILTER_VALIDATE_EMAIL);
    if ($requestedEmail !== false && strlen($requestedEmail) <= 190) {
        $_SESSION['csrf_lab08_email'] = $requestedEmail;
        $_SESSION['csrf_lab08_solved_at'] = time();
    }
    header('Location: ' . shop_url('account'));
    exit;
}
if (isset($_SESSION['csrf_lab08_solved_at']) && time() - (int) $_SESSION['csrf_lab08_solved_at'] >= 30) {
    $_SESSION['csrf_lab08_email'] = 'customer@kansogoods.test';
    unset($_SESSION['csrf_lab08_solved_at']);
}
if (isset($_SESSION['clickjack_lab10_solved_at']) &&
    time() - (int) $_SESSION['clickjack_lab10_solved_at'] >= 30) {
    unset($_SESSION['clickjack_lab10_solved_at']);
}

$page = $_GET['page'] ?? 'home';
$allowedPages = ['home', 'products', 'category', 'product', 'cart', 'checkout', 'account', 'login', 'register', 'order', 'labs', 'info', 'lab01'];
if (!is_string($page) || !in_array($page, $allowedPages, true)) {
    http_response_code(404);
    $page = 'home';
}
if ($page === 'account' && isset($_SESSION['shop_customer_id'])) {
    $customerId = filter_var($_SESSION['shop_customer_id'], FILTER_VALIDATE_INT);
    $customerExists = false;
    if ($customerId !== false && $customerId !== null && $customerId > 0) {
        $customerCheck = $pdo->prepare('SELECT id FROM shop_customers WHERE id = :id LIMIT 1');
        $customerCheck->execute(['id' => $customerId]);
        $customerExists = $customerCheck->fetchColumn() !== false;
    }
    if (!$customerExists) {
        unset($_SESSION['shop_customer_id'], $_SESSION['shop_customer_email'], $_SESSION['shop_after_login']);
    }
}
if ($page === 'account' && empty($_SESSION['shop_customer_id'])) {
    $_SESSION['shop_after_login'] = shop_url('account');
    header('Location: ' . shop_url('login'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !(($_GET['checkStock'] ?? '') === '1' && isset($_POST['stockApi']))) {
    require_valid_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'delete-account') {
        $customerId = filter_var($_SESSION['shop_customer_id'] ?? null, FILTER_VALIDATE_INT);
        if ($customerId === false || $customerId === null || $customerId < 1) {
            shop_flash('error', 'Sign in to manage your account.');
            header('Location: ' . shop_url('login'));
            exit;
        }

        $customerCheck = $pdo->prepare('SELECT id FROM shop_customers WHERE id = :id LIMIT 1');
        $customerCheck->execute(['id' => $customerId]);
        if ($customerCheck->fetchColumn() === false) {
            unset($_SESSION['shop_customer_id'], $_SESSION['shop_customer_email'], $_SESSION['shop_after_login']);
            session_regenerate_id(true);
            shop_flash('error', 'Your shop account is no longer available. Please sign in again.');
            header('Location: ' . shop_url('login'));
            exit;
        }

        shop_flash('success', 'Account deletion is simulated in this training shop. No account was removed.');
        $fetchDestination = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '';
        if ($fetchDestination === 'iframe' || $fetchDestination === 'frame') {
            $_SESSION['clickjack_lab10_solved_at'] = time();
        }
        header('Location: ' . shop_url('account'));
        exit;
    }

    if ($action === 'customer-register' || $action === 'customer-login') {
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $destinationPage = $action === 'customer-register' ? 'register' : 'login';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190 || $password === '') {
            shop_flash('error', 'Enter a valid email and password.');
            header('Location: ' . shop_url($destinationPage)); exit;
        }
        if ($action === 'customer-register') {
            if (strlen($password) < 6) { shop_flash('error', 'Use a password with at least 6 characters.'); header('Location: ' . shop_url('register')); exit; }
            try {
                $statement = $pdo->prepare('INSERT INTO shop_customers (email, password_hash) VALUES (:email, :password_hash)');
                $statement->execute(['email'=>$email, 'password_hash'=>password_hash($password, PASSWORD_DEFAULT)]);
                $customerId = (int)$pdo->lastInsertId();
            } catch (PDOException $e) { shop_flash('error', 'An account with that email may already exist.'); header('Location: ' . shop_url('register')); exit; }
        } else {
            $statement = $pdo->prepare('SELECT id, password_hash FROM shop_customers WHERE email = :email LIMIT 1');
            $statement->execute(['email'=>$email]); $customer = $statement->fetch();
            if (!$customer || !password_verify($password, (string)$customer['password_hash'])) { shop_flash('error', 'Email or password is incorrect.'); header('Location: ' . shop_url('login')); exit; }
            $customerId = (int)$customer['id'];
        }
        session_regenerate_id(true); $_SESSION['shop_customer_id']=$customerId; $_SESSION['shop_customer_email']=$email;
        $destination = $_SESSION['shop_after_login'] ?? shop_url('account'); unset($_SESSION['shop_after_login']);
        header('Location: ' . $destination); exit;
    }
    if ($action === 'customer-logout') {
        unset($_SESSION['shop_customer_id'], $_SESSION['shop_customer_email'], $_SESSION['shop_after_login']);
        session_regenerate_id(true); header('Location: ' . shop_url()); exit;
    }
    if ($action === 'change-email') {
        $requestedEmail = filter_var($_POST['email'] ?? '', FILTER_VALIDATE_EMAIL);
        if ($requestedEmail === false || strlen($requestedEmail) > 190) shop_flash('error', 'Enter a valid email address.');
        else { $_SESSION['csrf_lab08_email']=$requestedEmail; unset($_SESSION['csrf_lab08_solved_at']); shop_flash('success', 'Your account email has been updated.'); }
        header('Location: ' . shop_url('account')); exit;
    }

    if ($action === 'submit-review') {
        $reviewProductId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
        $reviewName = trim((string) ($_POST['review_name'] ?? ''));
        $reviewBody = trim((string) ($_POST['review_body'] ?? ''));
        $reviewWebsite = trim((string) ($_POST['review_website'] ?? ''));

        if ($reviewProductId === false || $reviewProductId === null || $reviewProductId < 1 ||
            $reviewName === '' || $reviewBody === '' || strlen($reviewName) > 100 ||
            strlen($reviewBody) > 2000 || strlen($reviewWebsite) > 500) {
            shop_flash('error', 'Please provide a name and review within the allowed length.');
        } else {
            $exists = $pdo->prepare('SELECT id FROM shop_products WHERE id = :id');
            $exists->execute(['id' => $reviewProductId]);
            if ($exists->fetchColumn() === false) {
                shop_flash('error', 'The product for this review was not found.');
            } else {
                $insertReview = $pdo->prepare(
                    'INSERT INTO shop_product_reviews (product_id, reviewer_name, review_body, website)
                     VALUES (:product_id, :reviewer_name, :review_body, :website)'
                );
                $insertReview->execute([
                    'product_id' => $reviewProductId,
                    'reviewer_name' => $reviewName,
                    'review_body' => $reviewBody,
                    'website' => $reviewWebsite,
                ]);
                shop_flash('success', 'Your review has been posted.');
            }
        }
        header('Location: ' . shop_url('product', ['slug' => (string) ($_POST['product_slug'] ?? '')]));
        exit;
    }

    if ($action === 'add') {
        $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
        $quantity = filter_var($_POST['quantity'] ?? 1, FILTER_VALIDATE_INT);
        if ($productId === false || $productId === null || $productId < 1 ||
            $quantity === false || $quantity < 1 || $quantity > 99) {
            shop_flash('error', 'Choose a valid item quantity.');
        } else {
            $statement = $pdo->prepare('SELECT stock FROM shop_products WHERE id = :id');
            $statement->execute(['id' => $productId]);
            $stock = $statement->fetchColumn();
            if ($stock === false || (int) $stock < 1) {
                shop_flash('error', 'This item is currently unavailable.');
            } else {
                $cart = $_SESSION['shop_cart'] ?? [];
                $current = isset($cart[$productId]) ? (int) $cart[$productId] : 0;
                $_SESSION['shop_cart'][$productId] = min($current + $quantity, (int) $stock, 99);
                shop_flash('success', 'Added to your bag.');
            }
        }
        header('Location: ' . shop_url('cart'));
        exit;
    }

    if ($action === 'update') {
        $quantities = $_POST['quantities'] ?? [];
        if (!is_array($quantities)) {
            shop_flash('error', 'Your bag could not be updated.');
        } else {
            foreach ($quantities as $rawId => $rawQuantity) {
                $productId = filter_var($rawId, FILTER_VALIDATE_INT);
                $quantity = filter_var($rawQuantity, FILTER_VALIDATE_INT);
                if ($productId === false || $productId === null || $productId < 1 ||
                    $quantity === false || $quantity < 0 || $quantity > 99) {
                    continue;
                }
                if ($quantity === 0) {
                    unset($_SESSION['shop_cart'][$productId]);
                    continue;
                }
                $statement = $pdo->prepare('SELECT stock FROM shop_products WHERE id = :id');
                $statement->execute(['id' => $productId]);
                $stock = $statement->fetchColumn();
                if ($stock === false) {
                    unset($_SESSION['shop_cart'][$productId]);
                } else {
                    $_SESSION['shop_cart'][$productId] = min($quantity, (int) $stock, 99);
                }
            }
            shop_flash('success', 'Your bag has been updated.');
        }
        header('Location: ' . shop_url('cart'));
        exit;
    }

    if ($action === 'remove') {
        $productId = filter_var($_POST['product_id'] ?? null, FILTER_VALIDATE_INT);
        if ($productId !== false && $productId !== null && $productId > 0) {
            unset($_SESSION['shop_cart'][$productId]);
        }
        header('Location: ' . shop_url('cart'));
        exit;
    }

    if ($action === 'place-order') {
        $cart = $_SESSION['shop_cart'] ?? [];
        if (!is_array($cart) || $cart === []) {
            shop_flash('error', 'Your bag is empty.');
            header('Location: ' . shop_url('cart'));
            exit;
        }

        $pdo->beginTransaction();
        $lockedProducts = [];
        $stockIssue = false;
        foreach ($cart as $rawId => $rawQuantity) {
            $productId = filter_var($rawId, FILTER_VALIDATE_INT);
            $quantity = filter_var($rawQuantity, FILTER_VALIDATE_INT);
            if ($productId === false || $productId === null || $productId < 1 ||
                $quantity === false || $quantity < 1 || $quantity > 99) {
                $stockIssue = true;
                break;
            }
            $statement = $pdo->prepare(
                'SELECT id, name, price, stock FROM shop_products WHERE id = :id FOR UPDATE'
            );
            $statement->execute(['id' => $productId]);
            $product = $statement->fetch();
            if ($product === false || (int) $product['stock'] < $quantity) {
                $stockIssue = true;
                break;
            }
            $product['quantity'] = $quantity;
            $lockedProducts[] = $product;
        }

        if ($stockIssue) {
            $pdo->rollBack();
            shop_flash('error', 'An item changed availability. Review your bag and try again.');
            header('Location: ' . shop_url('cart'));
            exit;
        }

        $subtotal = 0.0;
        foreach ($lockedProducts as $product) {
            $subtotal += (float) $product['price'] * (int) $product['quantity'];
        }
        $order = $pdo->prepare(
            'INSERT INTO shop_orders (order_token, subtotal) VALUES (:token, :subtotal)'
        );
        $order->execute([
            'token' => bin2hex(random_bytes(16)),
            'subtotal' => number_format($subtotal, 2, '.', ''),
        ]);
        $orderId = (int) $pdo->lastInsertId();
        $orderItem = $pdo->prepare(
            'INSERT INTO shop_order_items
             (order_id, product_id, product_name, unit_price, quantity)
             VALUES (:order_id, :product_id, :product_name, :unit_price, :quantity)'
        );
        $stockUpdate = $pdo->prepare(
            'UPDATE shop_products SET stock = stock - :quantity WHERE id = :id'
        );
        foreach ($lockedProducts as $product) {
            $orderItem->execute([
                'order_id' => $orderId,
                'product_id' => $product['id'],
                'product_name' => $product['name'],
                'unit_price' => $product['price'],
                'quantity' => $product['quantity'],
            ]);
            $stockUpdate->execute([
                'quantity' => $product['quantity'],
                'id' => $product['id'],
            ]);
        }
        $pdo->commit();
        $previousOrders = $_SESSION['shop_orders'] ?? [];
        $previousOrders = is_array($previousOrders) ? $previousOrders : [];
        $_SESSION['shop_orders'] = array_slice(
            array_merge([(string) $orderId], $previousOrders),
            0,
            20
        );
        $_SESSION['shop_cart'] = [];
        shop_flash('success', 'Your studio order has been placed. No payment was collected.');
        header('Location: ' . shop_url('order', ['id' => $orderId]));
        exit;
    }

    http_response_code(400);
    exit('Unknown shop action.');
}

$categories = shop_categories($pdo);
$cartItems = shop_cart_items($pdo);
$cartSubtotal = shop_cart_subtotal($cartItems);
$flash = shop_take_flash();
$GLOBALS['lab03_search_error'] = null;
$rawSearch = $_GET['q'] ?? '';
$rawSearch = is_string($rawSearch) ? substr($rawSearch, 0, 1000) : '';
$search = trim($rawSearch);
$sort = $_GET['sort'] ?? 'featured';
$sort = is_string($sort) ? $sort : 'featured';
$categorySlug = $_GET['category'] ?? '';
$categorySlug = is_string($categorySlug) ? $categorySlug : '';
$productSlug = $_GET['slug'] ?? '';
$productSlug = is_string($productSlug) ? $productSlug : '';
$product = $productSlug === '' ? null : shop_product($pdo, $productSlug);
$productReviews = [];
if ($product !== null) {
    $reviewStatement = $pdo->prepare(
        'SELECT reviewer_name, review_body, website, created_at
         FROM shop_product_reviews
         WHERE product_id = :product_id
         ORDER BY id DESC'
    );
    $reviewStatement->execute(['product_id' => (int) $product['id']]);
    $productReviews = $reviewStatement->fetchAll();
}
$products = shop_products(
    $pdo,
    $search,
    in_array($page, ['category', 'products'], true) && $categorySlug !== '' ? $categorySlug : null,
    $sort,
    $search !== '',
    $rawSearch
);
$selectedCategory = null;
foreach ($categories as $category) {
    if ($category['slug'] === $categorySlug) {
        $selectedCategory = $category;
        break;
    }
}

$orderId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
$order = null;
$orderItems = [];
if ($page === 'order' && $orderId !== false && $orderId !== null &&
    $orderId > 0 && shop_order_is_in_session($orderId)) {
    $statement = $pdo->prepare('SELECT id, status, subtotal, created_at FROM shop_orders WHERE id = :id');
    $statement->execute(['id' => $orderId]);
    $order = $statement->fetch() ?: null;
    if ($order !== null) {
        $statement = $pdo->prepare(
            'SELECT product_name, unit_price, quantity
             FROM shop_order_items WHERE order_id = :order_id ORDER BY id'
        );
        $statement->execute(['order_id' => $orderId]);
        $orderItems = $statement->fetchAll();
    }
}

$orderHistory = [];
$sessionOrders = $_SESSION['shop_orders'] ?? [];
if (!is_array($sessionOrders)) {
    $sessionOrders = [];
}
foreach (array_slice($sessionOrders, 0, 20) as $ownedOrderId) {
    $statement = $pdo->prepare(
        'SELECT id, status, subtotal, created_at FROM shop_orders WHERE id = :id'
    );
    $statement->execute(['id' => (int) $ownedOrderId]);
    $historyOrder = $statement->fetch();
    if ($historyOrder !== false) {
        $orderHistory[] = $historyOrder;
    }
}

$labs = shop_lab_registry($pdo);
$title = match ($page) {
    'products' => 'Shop All',
    'category' => $selectedCategory['name'] ?? 'Collection',
    'product' => $product['name'] ?? 'Object',
    'cart' => 'Your Bag',
    'checkout' => 'Checkout',
    'account' => 'Your Account',
    'order' => 'Order Details',
    'labs' => 'Studio Notes',
    'info' => 'Information',
    'lab01' => 'Lab 01 — Error-Based SQL Injection',
    default => 'Kanso Goods',
};
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#FAF8F5">
  <title><?= $page === 'home' ? 'Kanso Goods' : shop_e($title . ' — Kanso Goods') ?></title>
  <link rel="stylesheet" href="assets/css/shop.css">
  <script src="assets/js/lab05.js"></script>
  <script src="assets/js/lab07.js" defer></script>
  <script src="assets/js/shop.js" defer></script>
</head>
<body class="shop-body">
  <?php require __DIR__ . '/includes/header.php'; ?>
  <main class="shop-main">
    <?php if ($flash !== null): ?>
      <p class="shop-flash <?= $flash['type'] === 'error' ? 'is-error' : 'is-success' ?>" role="status"><?= shop_e($flash['message']) ?></p>
    <?php endif; ?>
    <?php if ($labResult !== null && ($labResult['message'] !== '' || $labResult['error'] !== '' || $activeLab === 4)): ?>
      <section class="shop-flash <?= $labResult['error'] !== '' ? 'is-error' : 'is-success' ?>" id="lab-result" role="status" aria-live="polite">
        <?php if ($labResult['message'] !== ''): ?><pre><?= shop_e($labResult['message']) ?></pre><?php endif; ?>
        <?php if ($labResult['error'] !== ''): ?><pre><?= shop_e($labResult['error']) ?></pre><?php endif; ?>
        <?php if ($activeLab === 4): ?><small>Request time: <?= number_format((float) $labResult['duration'], 2) ?> seconds</small><?php endif; ?>
      </section>
    <?php endif; ?>
    <?php
    $pageFile = __DIR__ . '/pages/' . $page . '.php';
    require is_file($pageFile) ? $pageFile : __DIR__ . '/pages/home.php';
    ?>
  </main>
  <?php require __DIR__ . '/includes/footer.php'; ?>
</body>
</html>
