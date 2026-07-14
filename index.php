<?php
/**************************************************************
 * SAJAN STORE - Monolithic PHP Application
 * All-in-one file: no separate includes, just this file.
 **************************************************************/

// ─── CONFIGURATION ───────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_NAME', 'sajan_store');
define('DB_USER', 'root');
define('DB_PASS', '');
define('APP_NAME', 'SAJAN STORE');
define('CSRF_TOKEN_LENGTH', 32);
session_start();

// ─── DATABASE CLASS ──────────────────────────────────────────
class Database {
    private static $instance = null;
    private $pdo;
    private function __construct() {
        try {
            $dsn = "mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=utf8mb4";
            $this->pdo = new PDO($dsn, DB_USER, DB_PASS);
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            die("Database connection failed: " . $e->getMessage());
        }
    }
    public static function getInstance() {
        if (!self::$instance) self::$instance = new Database();
        return self::$instance;
    }
    public function getConnection() { return $this->pdo; }
}

// ─── AUTH FUNCTIONS ──────────────────────────────────────────
function login($email, $password) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT * FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if ($user && password_verify($password, $user['password'])) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['role'] = $user['role'];
        return true;
    }
    return false;
}
function logout() { session_destroy(); }
function isLoggedIn() { return isset($_SESSION['user_id']); }
function isAdmin() { return isset($_SESSION['role']) && $_SESSION['role'] === 'admin'; }
function getCurrentUser() {
    if (!isLoggedIn()) return null;
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch();
}
function requireLogin() { if (!isLoggedIn()) { header('Location: ?page=login'); exit; } }
function requireAdmin() { requireLogin(); if (!isAdmin()) { header('Location: ?page=dashboard'); exit; } }

// ─── HELPER FUNCTIONS ────────────────────────────────────────
function getUserBalance($userId) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT balance FROM users WHERE id = ?");
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ? (float)$row['balance'] : 0;
}
function updateUserBalance($userId, $newBalance) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("UPDATE users SET balance = ? WHERE id = ?");
    return $stmt->execute([$newBalance, $userId]);
}
function processPurchase($userId, $productId, $planId, $amount, $paymentMethod = 'wallet') {
    $db = Database::getInstance()->getConnection();
    $db->beginTransaction();
    try {
        $balance = getUserBalance($userId);
        if ($balance < $amount) throw new Exception("Insufficient balance.");
        $newBalance = $balance - $amount;
        updateUserBalance($userId, $newBalance);
        $stmt = $db->prepare("INSERT INTO purchases (user_id, product_id, plan_id, amount, payment_method, status, key_status) VALUES (?, ?, ?, ?, ?, 'pending', 'pending')");
        $stmt->execute([$userId, $productId, $planId, $amount, $paymentMethod]);
        $purchaseId = $db->lastInsertId();
        $stmt = $db->prepare("INSERT INTO transactions (user_id, type, amount, balance_after, status) VALUES (?, 'purchase', ?, ?, 'completed')");
        $stmt->execute([$userId, -$amount, $newBalance]);
        $stmt = $db->prepare("UPDATE users SET total_spent = total_spent + ?, total_purchases = total_purchases + 1 WHERE id = ?");
        $stmt->execute([$amount, $userId]);
        $stmt = $db->prepare("INSERT INTO notifications (user_id, title, message, type, icon) VALUES (1, 'New Purchase', ?, 'info', 'fa-key')");
        $stmt->execute(["User $userId bought product $productId"]);
        $db->commit();
        return ['success' => true, 'purchase_id' => $purchaseId, 'new_balance' => $newBalance];
    } catch (Exception $e) {
        $db->rollBack();
        return ['success' => false, 'message' => $e->getMessage()];
    }
}
function getProducts($category = 'all') {
    $db = Database::getInstance()->getConnection();
    $sql = "SELECT p.*, 
            (SELECT JSON_ARRAYAGG(JSON_OBJECT('id', pl.id, 'label', pl.label, 'price', pl.price, 'duration', pl.duration)) 
             FROM plans pl WHERE pl.product_id = p.id AND pl.is_active = 1) as plans
            FROM products p WHERE p.status = 'active'";
    if ($category !== 'all') $sql .= " AND p.category = ?";
    $stmt = $category !== 'all' ? $db->prepare($sql) : $db->prepare($sql);
    $stmt->execute($category !== 'all' ? [$category] : []);
    return $stmt->fetchAll();
}
function getPendingKeysCount($userId) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT COUNT(*) FROM purchases WHERE user_id = ? AND key_status = 'pending'");
    $stmt->execute([$userId]);
    return $stmt->fetchColumn();
}
function getTopSellers() {
    $db = Database::getInstance()->getConnection();
    return $db->query("SELECT u.username, SUM(p.amount) as revenue FROM purchases p JOIN users u ON p.user_id = u.id WHERE p.status = 'completed' GROUP BY u.id ORDER BY revenue DESC LIMIT 10")->fetchAll();
}
function getRecentPurchases($userId) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT p.*, pr.name as product_name FROM purchases p JOIN products pr ON p.product_id = pr.id WHERE p.user_id = ? ORDER BY p.purchase_date DESC LIMIT 5");
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}
function getUserPurchases($userId) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT p.*, pr.name as product_name FROM purchases p JOIN products pr ON p.product_id = pr.id WHERE p.user_id = ? ORDER BY p.purchase_date DESC");
    $stmt->execute([$userId]);
    return $stmt->fetchAll();
}

// ─── HANDLE REQUESTS ─────────────────────────────────────────
$page = isset($_GET['page']) ? $_GET['page'] : 'dashboard';
$error = $success = '';

// Handle logout
if ($page === 'logout') { logout(); header('Location: ?page=login'); exit; }

// Handle login
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    if (login($email, $password)) {
        header('Location: ?page=dashboard');
        exit;
    } else $error = 'Invalid credentials.';
}

// Handle register
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $ref = trim($_POST['referral'] ?? '');
    if (strlen($password) < 6) $error = 'Password min 6 chars.';
    else {
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) $error = 'Email already registered.';
        else {
            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $refCode = 'REF' . bin2hex(random_bytes(4));
            $stmt = $db->prepare("INSERT INTO users (email, password, referral_code, role, balance) VALUES (?, ?, ?, 'reseller', 0)");
            $stmt->execute([$email, $hashed, $refCode]);
            $userId = $db->lastInsertId();
            if ($ref) {
                $stmt = $db->prepare("SELECT id FROM users WHERE referral_code = ?");
                $stmt->execute([$ref]);
                $referrer = $stmt->fetch();
                if ($referrer) {
                    $stmt = $db->prepare("UPDATE users SET balance = balance + 50 WHERE id = ?");
                    $stmt->execute([$referrer['id']]);
                    $stmt = $db->prepare("INSERT INTO referrals (referrer_id, referred_id, commission, status) VALUES (?, ?, 50, 'completed')");
                    $stmt->execute([$referrer['id'], $userId]);
                }
            }
            $success = 'Account created! Please login.';
        }
    }
}

// Handle deposit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['deposit']) && isLoggedIn()) {
    $amount = floatval($_POST['amount']);
    $utr = trim($_POST['utr']);
    $phone = trim($_POST['phone']);
    if ($amount > 0 && $utr) {
        $db = Database::getInstance()->getConnection();
        $user = getCurrentUser();
        $stmt = $db->prepare("INSERT INTO transactions (user_id, type, amount, utr, phone, status) VALUES (?, 'deposit', ?, ?, ?, 'pending')");
        $stmt->execute([$user['id'], $amount, $utr, $phone]);
        $success = 'Deposit request submitted for verification.';
    } else $error = 'Enter valid amount and UTR.';
}

// Handle purchase via AJAX (API) – we handle JSON requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
    header('Content-Type: application/json');
    requireLogin();
    $input = json_decode(file_get_contents('php://input'), true);
    if (!$input || !isset($input['product_id'], $input['plan_id'], $input['amount'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Missing fields']);
        exit;
    }
    $user = getCurrentUser();
    $result = processPurchase($user['id'], $input['product_id'], $input['plan_id'], $input['amount']);
    echo json_encode($result);
    exit;
}

// Handle admin actions
if (isAdmin()) {
    // Add/Edit Product
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_product'])) {
        $id = $_POST['id'] ?? null;
        $name = $_POST['name'];
        $category = $_POST['category'];
        $description = $_POST['description'];
        $image_url = $_POST['image_url'];
        $video_url = $_POST['video_url'];
        $status = $_POST['status'];
        $files = $_POST['files'] ?? '[]';
        $db = Database::getInstance()->getConnection();
        if ($id) {
            $stmt = $db->prepare("UPDATE products SET name=?, category=?, description=?, image_url=?, video_url=?, status=?, files=? WHERE id=?");
            $stmt->execute([$name, $category, $description, $image_url, $video_url, $status, $files, $id]);
        } else {
            $product_id = 'PID_' . str_pad(rand(100,999), 3, '0', STR_PAD_LEFT);
            $stmt = $db->prepare("INSERT INTO products (product_id, name, category, description, image_url, video_url, status, files) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$product_id, $name, $category, $description, $image_url, $video_url, $status, $files]);
        }
        header('Location: ?page=admin_products');
        exit;
    }
    // Delete Product
    if (isset($_GET['delete_product'])) {
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("DELETE FROM products WHERE id = ?");
        $stmt->execute([$_GET['delete_product']]);
        header('Location: ?page=admin_products');
        exit;
    }
    // Approve Payment
    if (isset($_GET['approve_payment'])) {
        $db = Database::getInstance()->getConnection();
        $pid = $_GET['approve_payment'];
        $stmt = $db->prepare("UPDATE transactions SET status = 'approved' WHERE id = ?");
        $stmt->execute([$pid]);
        // Add balance to user
        $stmt = $db->prepare("SELECT user_id, amount FROM transactions WHERE id = ?");
        $stmt->execute([$pid]);
        $tx = $stmt->fetch();
        if ($tx) {
            $stmt = $db->prepare("UPDATE users SET balance = balance + ? WHERE id = ?");
            $stmt->execute([$tx['amount'], $tx['user_id']]);
        }
        header('Location: ?page=admin_payments');
        exit;
    }
    // Reject Payment
    if (isset($_GET['reject_payment'])) {
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE transactions SET status = 'rejected' WHERE id = ?");
        $stmt->execute([$_GET['reject_payment']]);
        header('Location: ?page=admin_payments');
        exit;
    }
    // Deliver Key
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['deliver_key'])) {
        $purchase_id = $_POST['purchase_id'];
        $license_key = trim($_POST['license_key']);
        if ($license_key) {
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare("UPDATE purchases SET license_key = ?, key_status = 'delivered', delivery_date = NOW() WHERE id = ?");
            $stmt->execute([$license_key, $purchase_id]);
            // Notify user
            $stmt = $db->prepare("SELECT user_id FROM purchases WHERE id = ?");
            $stmt->execute([$purchase_id]);
            $p = $stmt->fetch();
            if ($p) {
                $stmt = $db->prepare("INSERT INTO notifications (user_id, title, message, type, icon) VALUES (?, 'Key Delivered', 'Your license key is now available.', 'success', 'fa-key')");
                $stmt->execute([$p['user_id']]);
            }
            header('Location: ?page=admin_key_delivery');
            exit;
        }
    }
    // Add/Delete Coupon (simple array in session)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_coupon'])) {
        $code = strtoupper(trim($_POST['coupon_code']));
        $discount = floatval($_POST['discount']);
        if ($code && $discount > 0) {
            if (!isset($_SESSION['coupons'])) $_SESSION['coupons'] = [];
            $_SESSION['coupons'][$code] = ['discount' => $discount, 'uses' => 0];
            $success = 'Coupon added!';
        } else $error = 'Invalid coupon data.';
    }
    if (isset($_GET['delete_coupon'])) {
        $code = $_GET['delete_coupon'];
        if (isset($_SESSION['coupons'][$code])) unset($_SESSION['coupons'][$code]);
        header('Location: ?page=admin_coupons');
        exit;
    }
    // Add Admin (simple)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_admin'])) {
        $email = trim($_POST['email']);
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE users SET role = 'admin' WHERE email = ?");
        $stmt->execute([$email]);
        header('Location: ?page=admin_admins');
        exit;
    }
    // Remove Admin
    if (isset($_GET['remove_admin'])) {
        $id = $_GET['remove_admin'];
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE users SET role = 'reseller' WHERE id = ?");
        $stmt->execute([$id]);
        header('Location: ?page=admin_admins');
        exit;
    }
    // Add User Balance
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_balance'])) {
        $user_id = $_POST['user_id'];
        $amount = floatval($_POST['amount']);
        if ($amount > 0) {
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare("UPDATE users SET balance = balance + ? WHERE id = ?");
            $stmt->execute([$amount, $user_id]);
            header('Location: ?page=admin_users');
            exit;
        }
    }
    // Promotions (simple session storage)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_promo'])) {
        $id = $_POST['promo_id'] ?? null;
        $title = $_POST['title'];
        $image = $_POST['image'];
        $link = $_POST['link'];
        $status = $_POST['status'];
        if (!isset($_SESSION['promotions'])) $_SESSION['promotions'] = [];
        if ($id) {
            foreach ($_SESSION['promotions'] as &$p) if ($p['id'] == $id) { $p = ['id'=>$id,'title'=>$title,'image'=>$image,'link'=>$link,'status'=>$status]; break; }
        } else {
            $newId = count($_SESSION['promotions']) + 1;
            $_SESSION['promotions'][] = ['id'=>$newId,'title'=>$title,'image'=>$image,'link'=>$link,'status'=>$status];
        }
        header('Location: ?page=admin_promotions');
        exit;
    }
    if (isset($_GET['delete_promo'])) {
        $id = $_GET['delete_promo'];
        if (isset($_SESSION['promotions'])) {
            $_SESSION['promotions'] = array_filter($_SESSION['promotions'], function($p) use ($id) { return $p['id'] != $id; });
        }
        header('Location: ?page=admin_promotions');
        exit;
    }
}

// ─── RENDER PAGE ──────────────────────────────────────────────
// If not logged in, only show login/register pages
if (!isLoggedIn() && !in_array($page, ['login','register'])) $page = 'login';

// If logged in, redirect login/register to dashboard
if (isLoggedIn() && in_array($page, ['login','register'])) $page = 'dashboard';

// Admin pages require admin
$adminPages = ['admin_dashboard','admin_products','admin_promotions','admin_key_delivery','admin_payments','admin_coupons','admin_users','admin_admins','admin_settings'];
if (in_array($page, $adminPages) && !isAdmin()) $page = 'dashboard';

// ─── START HTML OUTPUT ──────────────────────────────────────
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.5, user-scalable=yes" />
    <title><?= APP_NAME ?> · <?= ucfirst(str_replace('_',' ',$page)) ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css" />
    <style>
        /* ─── CSS (same as before, included inline) ─── */
        :root {
            --bg-color: #05080f;
            --card-bg: rgba(15, 20, 35, 0.8);
            --card-border: rgba(0, 180, 255, 0.15);
            --neon-blue: #00b4ff;
            --neon-blue-dim: rgba(0, 180, 255, 0.3);
            --neon-purple: #8b5cf6;
            --neon-purple-dim: rgba(139, 92, 246, 0.3);
            --text-main: #ffffff;
            --text-muted: #8892a8;
            --error: #ff2a5f;
            --success: #00ff66;
            --warning: #ffb800;
            --gold: #ffd700;
            --tg-color: #0088cc;
            --wa-color: #25D366;
            --gradient-1: linear-gradient(135deg, #00b4ff, #8b5cf6);
            --gradient-2: linear-gradient(135deg, #8b5cf6, #ff2a5f);
            --radius: 18px;
            --transition: 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Poppins', sans-serif; }
        body { background: var(--bg-color); color: var(--text-main); overflow-x: hidden; min-height: 100vh; }
        .hidden { display: none !important; }
        .glass { background: var(--card-bg); backdrop-filter: blur(20px); border: 1px solid var(--card-border); border-radius: var(--radius); transition: var(--transition); }
        .glass:hover { border-color: var(--neon-blue); box-shadow: 0 0 50px var(--neon-blue-dim), inset 0 0 30px var(--neon-blue-dim); }
        @keyframes fadeInScale { from { opacity: 0; transform: scale(0.92) translateY(20px) rotateX(5deg); } to { opacity: 1; transform: scale(1) translateY(0) rotateX(0); } }
        @keyframes slideUp { from { opacity: 0; transform: translateY(30px) rotateX(10deg); } to { opacity: 1; transform: translateY(0) rotateX(0); } }
        @keyframes spin { 100% { transform: rotate(360deg); } }
        @keyframes glowPulse { 0%,100% { box-shadow: 0 0 20px rgba(0,180,255,0.1); } 50% { box-shadow: 0 0 60px rgba(0,180,255,0.3); } }
        @keyframes float3d { 0%,100% { transform: translateY(0) rotateX(0); } 50% { transform: translateY(-10px) rotateX(2deg); } }
        @keyframes cardHover3d { 0% { transform: rotateY(0) rotateX(0) scale(1); } 100% { transform: rotateY(5deg) rotateX(3deg) scale(1.02); } }
        @keyframes neonPulse { 0%,100% { text-shadow: 0 0 20px rgba(0,180,255,0.3); } 50% { text-shadow: 0 0 60px rgba(0,180,255,0.6), 0 0 120px rgba(139,92,246,0.3); } }
        .animate-fade { animation: fadeInScale 0.5s ease; }
        .card-3d { transition: transform 0.4s cubic-bezier(0.4,0,0.2,1); transform-style: preserve-3d; }
        .card-3d:hover { animation: cardHover3d 0.4s forwards; }

        /* Auth */
        .auth-card { width:100%; max-width:440px; padding:40px 30px; text-align:center; background:rgba(10,14,28,0.95); backdrop-filter:blur(20px); border:1px solid var(--card-border); border-radius:20px; margin:40px auto; border-top:3px solid var(--neon-blue); }
        .auth-card .store-logo { font-size:32px; font-weight:900; margin-bottom:4px; }
        .auth-card .store-logo span { color:var(--neon-blue); }
        .auth-card .input-group { margin-bottom:14px; text-align:left; }
        .auth-card .input-group label { color:var(--text-muted); font-size:12px; font-weight:600; display:block; margin-bottom:4px; }
        .auth-card .input-group input { width:100%; padding:0 18px; height:50px; background:rgba(0,0,0,0.5); border:1px solid rgba(255,255,255,0.06); border-radius:12px; color:white; outline:none; font-size:14px; }
        .auth-card .btn { background:var(--gradient-1); border:none; color:white; font-weight:700; padding:14px; border-radius:12px; cursor:pointer; width:100%; font-size:15px; display:flex; align-items:center; justify-content:center; gap:10px; transition:var(--transition); }
        .auth-card .btn:hover { transform:translateY(-3px); box-shadow:0 10px 40px rgba(0,180,255,0.3); }
        .auth-toggle { margin-top:16px; font-size:13px; color:var(--text-muted); }
        .auth-toggle a { color:var(--neon-blue); text-decoration:none; font-weight:600; }
        .auth-divider { display:flex; align-items:center; gap:15px; margin:20px 0; }
        .auth-divider::before, .auth-divider::after { content:''; flex:1; height:1px; background:linear-gradient(90deg, transparent, var(--card-border), transparent); }
        .contact-buttons { display:flex; gap:10px; }
        .btn-contact { flex:1; padding:10px; border-radius:10px; border:1px solid var(--card-border); background:transparent; color:var(--text-muted); text-decoration:none; display:flex; align-items:center; justify-content:center; gap:8px; font-size:13px; transition:var(--transition); }
        .btn-contact:hover { border-color:var(--neon-blue); color:var(--neon-blue); transform:translateY(-2px); }

        /* Navbar */
        .navbar { position:fixed; top:0; left:0; width:100%; height:72px; display:flex; justify-content:space-between; align-items:center; padding:0 25px; z-index:1000; background:rgba(5,8,15,0.92); backdrop-filter:blur(20px); border-bottom:1px solid var(--card-border); }
        .nav-left { display:flex; align-items:center; gap:15px; }
        .nav-logo { font-size:22px; font-weight:900; color:var(--text-main); }
        .nav-logo span { color:var(--neon-blue); }
        .nav-logo small { font-size:9px; color:var(--gold); margin-left:4px; }
        .menu-btn { background:none; border:none; color:white; font-size:22px; cursor:pointer; width:42px; height:42px; border-radius:12px; display:flex; align-items:center; justify-content:center; transition:var(--transition); }
        .menu-btn:hover { background:rgba(0,180,255,0.1); color:var(--neon-blue); }
        .nav-right { display:flex; gap:12px; align-items:center; }
        .nav-icon { background:none; border:none; color:var(--text-muted); font-size:18px; cursor:pointer; width:42px; height:42px; border-radius:12px; display:flex; align-items:center; justify-content:center; position:relative; transition:var(--transition); }
        .nav-icon:hover { background:rgba(0,180,255,0.08); color:var(--neon-blue); }
        .nav-icon .badge { position:absolute; top:4px; right:4px; background:var(--error); color:white; font-size:9px; font-weight:700; width:18px; height:18px; border-radius:50%; display:flex; align-items:center; justify-content:center; }
        .balance-badge { background:rgba(0,180,255,0.1); border:1px solid var(--neon-blue); color:var(--neon-blue); padding:6px 16px; border-radius:30px; font-size:13px; font-weight:600; display:flex; align-items:center; gap:8px; cursor:default; transition:var(--transition); }
        .balance-badge:hover { transform:rotateY(5deg); box-shadow:0 0 20px var(--neon-blue-dim); }
        .admin-toggle-btn { background:rgba(139,92,246,0.15); border:1px solid var(--neon-purple); color:var(--neon-purple); padding:6px 14px; border-radius:30px; font-size:11px; font-weight:700; cursor:pointer; transition:var(--transition); display:flex; align-items:center; gap:6px; }
        .admin-toggle-btn:hover { background:rgba(139,92,246,0.3); box-shadow:0 0 30px var(--neon-purple-dim); transform:scale(1.05); }
        .admin-toggle-btn.active { background:var(--neon-purple); color:#fff; }

        /* Dropdown */
        .dropdown { position:absolute; top:78px; left:25px; width:250px; background:rgba(10,14,28,0.96); backdrop-filter:blur(20px); border-radius:16px; border:1px solid var(--card-border); transform:scale(0.9); opacity:0; visibility:hidden; transition:all 0.3s; z-index:1001; }
        .dropdown.active { transform:scale(1); opacity:1; visibility:visible; }
        .dropdown-item { padding:14px 22px; cursor:pointer; display:flex; align-items:center; gap:14px; transition:var(--transition); font-size:14px; color:var(--text-muted); }
        .dropdown-item:hover { background:rgba(0,180,255,0.06); color:var(--neon-blue); padding-left:28px; }
        .dropdown-item i { width:20px; }
        .dropdown-divider { border-top:1px solid var(--card-border); margin:6px 12px; }

        /* Page Content */
        .page-content { padding:95px 20px 80px; max-width:1300px; margin:0 auto; min-height:100vh; animation:fadeInScale 0.4s ease; }
        .page-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:30px; flex-wrap:wrap; gap:15px; }
        .page-title { font-size:26px; font-weight:800; text-transform:uppercase; color:var(--text-main); }
        .page-title span { color:var(--neon-blue); }

        .search-filters { display:flex; gap:12px; flex-wrap:wrap; align-items:center; margin-bottom:25px; }
        .search-box { flex:1; min-width:200px; max-width:450px; position:relative; }
        .search-box input { width:100%; padding:0 18px 0 45px; height:48px; border-radius:30px; background:rgba(255,255,255,0.03); border:1px solid rgba(255,255,255,0.06); color:white; outline:none; font-size:14px; }
        .search-box input:focus { border-color:var(--neon-blue); box-shadow:0 0 20px var(--neon-blue-dim); }
        .search-box i { position:absolute; left:18px; top:50%; transform:translateY(-50%); color:var(--text-muted); }
        .category-filters { display:flex; gap:8px; flex-wrap:wrap; }
        .category-btn { padding:8px 18px; border-radius:30px; border:1px solid var(--card-border); background:transparent; color:var(--text-muted); cursor:pointer; font-size:12px; font-weight:600; transition:var(--transition); }
        .category-btn:hover { border-color:var(--neon-blue); color:var(--neon-blue); transform:translateY(-2px); }
        .category-btn.active { background:var(--gradient-1); border-color:transparent; color:white; box-shadow:0 0 30px rgba(0,180,255,0.2); }

        .panel-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(300px,1fr)); gap:25px; }
        .panel-card { background:var(--card-bg); backdrop-filter:blur(20px); border:1px solid var(--card-border); border-radius:20px; overflow:hidden; transition:all 0.5s cubic-bezier(0.4,0,0.2,1); position:relative; transform-style:preserve-3d; }
        .panel-card:hover { transform:translateY(-10px) rotateX(2deg); border-color:var(--neon-blue); box-shadow:0 20px 60px var(--neon-blue-dim); }
        .panel-card .media-container { position:relative; width:100%; padding-bottom:56.25%; background:#0a0e1c; overflow:hidden; }
        .panel-card .media-container img { position:absolute; top:0; left:0; width:100%; height:100%; object-fit:cover; }
        .panel-card .media-container iframe { position:absolute; top:0; left:0; width:100%; height:100%; border:none; }
        .panel-card .badge-top { position:absolute; top:12px; left:12px; padding:4px 12px; border-radius:30px; font-size:10px; font-weight:700; text-transform:uppercase; background:var(--gradient-2); color:white; z-index:2; }
        .panel-card .panel-info { padding:22px; }
        .panel-card .panel-title { font-size:18px; font-weight:800; color:var(--text-main); margin-bottom:8px; }
        .panel-card .panel-meta { display:flex; gap:15px; font-size:12px; color:var(--text-muted); margin-bottom:12px; }
        .panel-card .features-list { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:15px; }
        .panel-card .feature-chip { background:rgba(0,180,255,0.06); border:1px solid rgba(0,180,255,0.1); color:var(--neon-blue); padding:4px 12px; border-radius:8px; font-size:10px; font-weight:600; }
        .panel-card .plan-select { width:100%; padding:0 15px; height:44px; background:rgba(0,0,0,0.5); border:1px solid var(--card-border); border-radius:12px; color:white; margin-bottom:12px; cursor:pointer; font-size:14px; }
        .panel-card .btn-purchase { width:100%; padding:12px; border:none; border-radius:12px; background:var(--gradient-1); color:white; font-weight:700; font-size:14px; cursor:pointer; transition:var(--transition); }
        .panel-card .btn-purchase:hover { transform:translateY(-2px); box-shadow:0 10px 40px rgba(0,180,255,0.3); }
        .panel-card .file-download-btn { display:block; margin-top:10px; padding:8px 16px; background:rgba(0,180,255,0.1); border:1px solid var(--neon-blue); border-radius:8px; color:var(--neon-blue); font-size:12px; font-weight:600; text-decoration:none; text-align:center; transition:var(--transition); }
        .panel-card .file-download-btn:hover { background:var(--neon-blue); color:#000; }

        .admin-stats { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px,1fr)); gap:18px; margin-bottom:30px; }
        .stat-card { padding:20px; text-align:center; background:var(--card-bg); border-radius:16px; border:1px solid var(--card-border); transition:var(--transition); }
        .stat-card:hover { border-color:var(--neon-blue); transform:translateY(-4px); box-shadow:0 10px 30px var(--neon-blue-dim); }
        .stat-card h3 { font-size:28px; font-weight:800; color:var(--neon-blue); }
        .stat-card p { font-size:12px; color:var(--text-muted); margin-top:4px; }

        .admin-card { background:var(--card-bg); border:1px solid var(--card-border); border-radius:16px; padding:20px; margin-bottom:25px; transition:var(--transition); }
        .admin-card:hover { border-color:var(--neon-blue-dim); transform:rotateX(1deg); }
        .admin-card-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; padding-bottom:14px; border-bottom:1px solid var(--card-border); }
        .admin-card-header h3 { font-size:18px; font-weight:700; color:var(--text-main); }

        .table-responsive { overflow-x:auto; }
        table { width:100%; border-collapse:collapse; font-size:13px; }
        th, td { padding:12px 10px; text-align:left; vertical-align:middle; }
        th { color:var(--neon-blue); font-weight:600; border-bottom:2px solid var(--neon-blue-dim); font-size:11px; text-transform:uppercase; letter-spacing:0.5px; }
        tr { border-bottom:1px solid rgba(255,255,255,0.03); transition:var(--transition); }
        tr:hover { background:rgba(0,180,255,0.04); transform:scale(1.01); }

        .btn-sm { padding:4px 12px; border-radius:8px; border:none; font-size:11px; font-weight:600; cursor:pointer; transition:var(--transition); }
        .btn-sm:hover { transform:scale(1.05); }
        .btn-sm.primary { background:var(--neon-blue); color:#000; }
        .btn-sm.danger { background:var(--error); color:#fff; }
        .btn-sm.success { background:var(--success); color:#000; }
        .btn-sm.warning { background:var(--warning); color:#000; }

        .badge-status { padding:3px 10px; border-radius:20px; font-size:11px; font-weight:600; }
        .badge-pending { background:rgba(255,184,0,0.15); color:var(--warning); }
        .badge-active { background:rgba(0,255,102,0.15); color:var(--success); }
        .badge-inactive { background:rgba(255,42,95,0.15); color:var(--error); }

        .order-pending { border-left:3px solid var(--warning); background:rgba(255,184,0,0.05); }
        .order-delivered { border-left:3px solid var(--success); }

        .profile-stat { display:flex; justify-content:space-between; padding:14px 20px; border-bottom:1px solid rgba(255,255,255,0.05); }
        .profile-stat span { color:var(--text-muted); }
        .profile-stat strong { color:var(--text-main); }

        .deposit-premium { background:linear-gradient(145deg, rgba(0,180,255,0.05), rgba(139,92,246,0.05)); border:1px solid rgba(0,180,255,0.15); border-radius:var(--radius); padding:30px; max-width:600px; margin:0 auto; }
        .deposit-premium .method-grid { display:grid; grid-template-columns:repeat(3,1fr); gap:12px; margin:20px 0; }
        .deposit-premium .method-btn { padding:14px 10px; border-radius:12px; border:1px solid var(--card-border); background:rgba(0,0,0,0.3); color:var(--text-muted); cursor:pointer; transition:var(--transition); text-align:center; font-weight:600; font-size:12px; }
        .deposit-premium .method-btn.active { background:var(--gradient-1); border-color:transparent; color:white; box-shadow:0 0 30px rgba(0,180,255,0.2); }
        .deposit-premium .method-btn i { display:block; font-size:24px; margin-bottom:4px; }

        .referral-box { background:var(--card-bg); border-radius:16px; padding:25px; text-align:center; border:1px solid var(--card-border); transition:var(--transition); }
        .referral-box:hover { border-color:var(--neon-blue); box-shadow:0 0 50px var(--neon-blue-dim); }
        .referral-box .code { font-size:28px; font-weight:800; color:var(--neon-blue); letter-spacing:4px; padding:15px; background:rgba(0,0,0,0.3); border-radius:12px; margin:15px 0; }

        .telegram-float { position:fixed; bottom:25px; right:25px; width:55px; height:55px; border-radius:50%; background:linear-gradient(135deg, var(--tg-color), #005580); display:flex; align-items:center; justify-content:center; font-size:26px; color:white; z-index:999; text-decoration:none; box-shadow:0 5px 30px rgba(0,136,204,0.4); transition:var(--transition); }
        .telegram-float:hover { transform:scale(1.12) rotateY(10deg); box-shadow:0 5px 50px rgba(0,136,204,0.6); }

        .admin-sidebar { position:fixed; top:72px; left:0; width:240px; height:calc(100% - 72px); background:rgba(5,8,15,0.96); backdrop-filter:blur(20px); border-right:1px solid var(--card-border); padding:16px 0; overflow-y:auto; z-index:99; transform:translateX(-100%); transition:0.4s cubic-bezier(0.4,0,0.2,1); }
        .admin-sidebar.open { transform:translateX(0); }
        .admin-sidebar-item { padding:12px 24px; display:flex; align-items:center; gap:14px; cursor:pointer; transition:var(--transition); color:var(--text-muted); font-size:14px; border-left:3px solid transparent; }
        .admin-sidebar-item:hover { background:rgba(0,180,255,0.06); color:var(--neon-blue); padding-left:28px; }
        .admin-sidebar-item.active { background:rgba(0,180,255,0.08); color:var(--neon-blue); border-left-color:var(--neon-blue); }
        .admin-sidebar-item i { width:22px; font-size:16px; }
        .admin-sidebar-header { padding:10px 24px 20px; border-bottom:1px solid var(--card-border); font-size:11px; color:var(--text-muted); text-transform:uppercase; letter-spacing:1px; }
        .admin-content { margin-left:0; padding:95px 20px 40px; min-height:100vh; transition:0.4s; }
        .admin-content.expanded { margin-left:240px; }
        @media (max-width:768px) { .admin-content.expanded { margin-left:0; } .admin-sidebar { width:260px; } }

        /* Toast */
        #toast-container { position:fixed; bottom:25px; left:50%; transform:translateX(-50%); z-index:10000; width:90%; max-width:400px; }
        .toast { padding:14px 20px; border-radius:12px; color:white; font-weight:600; background:var(--card-bg); backdrop-filter:blur(10px); border-left:4px solid var(--neon-blue); animation:slideUp 0.3s forwards; margin-bottom:10px; display:flex; align-items:center; gap:12px; }
        .toast.error { border-left-color:var(--error); }
        .toast.success { border-left-color:var(--success); }

        /* Modal */
        .modal-overlay { display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.85); z-index:2000; align-items:center; justify-content:center; backdrop-filter:blur(4px); }
        .modal-content { background:rgba(20,28,48,0.98); border:1px solid var(--neon-blue); border-radius:20px; width:90%; max-width:440px; padding:30px; max-height:90vh; overflow-y:auto; }
        .modal-content h3 { color:var(--text-main); margin-bottom:20px; }
        .modal-content .close-btn { float:right; background:none; border:none; color:white; font-size:28px; cursor:pointer; }

        /* Responsive */
        @media (max-width:480px) { .page-content { padding:85px 12px 30px; } .panel-grid { grid-template-columns:1fr; } .search-filters { flex-direction:column; align-items:stretch; } .search-box { max-width:100%; } .nav-logo { font-size:18px; } .deposit-premium .method-grid { grid-template-columns:1fr 1fr; } }

        /* Misc */
        .toast-container { position:fixed; bottom:25px; left:50%; transform:translateX(-50%); z-index:10000; width:90%; max-width:400px; }
        .quick-actions { display:flex; gap:15px; flex-wrap:wrap; margin:20px 0; }
        .quick-actions .btn { padding:12px 25px; border-radius:30px; font-weight:700; text-decoration:none; display:inline-flex; align-items:center; gap:10px; background:var(--gradient-1); color:#fff; transition:var(--transition); }
        .quick-actions .btn:hover { transform:translateY(-3px); box-shadow:0 10px 40px rgba(0,180,255,0.3); }
        .dashboard-stats { display:grid; grid-template-columns:repeat(auto-fit, minmax(180px,1fr)); gap:20px; margin-bottom:30px; }
        .dashboard-stats .stat-card { padding:20px; text-align:center; background:var(--card-bg); border-radius:16px; border:1px solid var(--card-border); transition:var(--transition); }
        .dashboard-stats .stat-card:hover { border-color:var(--neon-blue); transform:translateY(-4px); box-shadow:0 10px 30px var(--neon-blue-dim); }
        .dashboard-stats .stat-card i { font-size:28px; color:var(--neon-blue); }
        .dashboard-stats .stat-card h3 { font-size:24px; font-weight:800; margin:8px 0; color:var(--neon-blue); }
        .dashboard-stats .stat-card p { color:var(--text-muted); font-size:12px; }
        .history-list { display:grid; grid-template-columns:repeat(auto-fit, minmax(300px,1fr)); gap:20px; }
        .activity-item { display:flex; justify-content:space-between; padding:10px 0; border-bottom:1px solid rgba(255,255,255,0.03); }
        .activity-item span { color:var(--text-muted); }
        .activity-item .badge-status { font-size:11px; }

        /* Theme picker */
        .theme-picker { display:flex; gap:10px; flex-wrap:wrap; }
        .theme-option { width:40px; height:40px; border-radius:50%; cursor:pointer; border:2px solid transparent; transition:var(--transition); }
        .theme-option:hover { transform:scale(1.2); }
        .theme-option.active { border-color:#fff; box-shadow:0 0 30px rgba(255,255,255,0.3); }
        input[type="color"] { width:40px; height:40px; border:none; cursor:pointer; background:transparent; padding:0; }
    </style>
</head>
<body>

<div id="toast-container"></div>

<?php if (!isLoggedIn()): ?>
    <!-- AUTH SCREEN -->
    <div style="min-height:100vh;display:flex;justify-content:center;align-items:center;padding:20px;background:var(--bg-color);">
        <?php if ($page === 'login'): ?>
        <div class="auth-card">
            <div class="store-logo">SAJAN <span>STORE</span></div>
            <p class="subtitle">🔐 PREMIUM RESELLERS DASHBOARD</p>
            <?php if ($error): ?><div class="toast error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
            <?php if ($success): ?><div class="toast success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
            <form method="POST">
                <input type="hidden" name="login" value="1">
                <div class="input-group"><label><i class="fas fa-envelope"></i> Email</label><input type="email" name="email" placeholder="Enter email" value="demo@gmail.com" required></div>
                <div class="input-group"><label><i class="fas fa-lock"></i> Password</label><input type="password" name="password" placeholder="Enter password" value="PAPA@123" required></div>
                <button type="submit" class="btn"><i class="fas fa-sign-in-alt"></i> Secure Login</button>
            </form>
            <p class="auth-toggle">New user? <a href="?page=register">Create Account</a></p>
            <div class="auth-divider">Connect</div>
            <div class="contact-buttons">
                <a class="btn-contact btn-wa" href="#" target="_blank"><i class="fab fa-whatsapp"></i> WhatsApp</a>
                <a class="btn-contact btn-tg" href="#" target="_blank"><i class="fab fa-telegram-plane"></i> Telegram</a>
            </div>
        </div>
        <?php elseif ($page === 'register'): ?>
        <div class="auth-card">
            <div class="store-logo">SAJAN <span>STORE</span></div>
            <p class="subtitle">🔐 Create Account</p>
            <?php if ($error): ?><div class="toast error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
            <?php if ($success): ?><div class="toast success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
            <form method="POST">
                <input type="hidden" name="register" value="1">
                <div class="input-group"><label><i class="fas fa-envelope"></i> Email</label><input type="email" name="email" placeholder="Enter email" required></div>
                <div class="input-group"><label><i class="fas fa-lock"></i> Password (min 6)</label><input type="password" name="password" placeholder="Create password" required></div>
                <div class="input-group"><label><i class="fas fa-gift"></i> Referral Code (optional)</label><input type="text" name="referral" placeholder="Enter referral code"></div>
                <button type="submit" class="btn"><i class="fas fa-user-plus"></i> Create Account</button>
            </form>
            <p class="auth-toggle">Already registered? <a href="?page=login">Login here</a></p>
        </div>
        <?php else: ?>
            <p>Redirecting...</p>
            <script>window.location='?page=login';</script>
        <?php endif; ?>
    </div>
<?php else: ?>
    <!-- MAIN APP -->
    <?php $user = getCurrentUser(); $balance = getUserBalance($user['id']); ?>
    <!-- Navbar -->
    <nav class="navbar">
        <div class="nav-left">
            <button class="menu-btn" id="menu-toggle"><i class="fas fa-bars"></i></button>
            <div class="nav-logo">SAJAN <span>STORE</span> <small>v3.0</small></div>
        </div>
        <div class="nav-right">
            <button class="nav-icon" id="notif-toggle"><i class="fas fa-bell"></i><span class="badge" id="notif-badge">0</span></button>
            <?php if (isAdmin()): ?>
            <button class="admin-toggle-btn" id="admin-toggle-btn"><i class="fas fa-shield-alt"></i> <span>Admin</span></button>
            <?php endif; ?>
            <div class="balance-badge"><i class="fas fa-wallet"></i> ₹<span id="nav-balance"><?= number_format($balance,2) ?></span></div>
        </div>
        <div class="dropdown" id="dropdown-menu">
            <a class="dropdown-item" href="?page=dashboard"><i class="fas fa-home"></i> Dashboard</a>
            <a class="dropdown-item" href="?page=wallet"><i class="fas fa-plus-circle"></i> Add Funds</a>
            <a class="dropdown-item" href="?page=mykeys"><i class="fas fa-key"></i> My Keys</a>
            <a class="dropdown-item" href="?page=profile"><i class="fas fa-user"></i> Profile</a>
            <a class="dropdown-item" href="?page=notifications"><i class="fas fa-bell"></i> Notifications</a>
            <a class="dropdown-item" href="?page=referral"><i class="fas fa-gift"></i> Referral</a>
            <div class="dropdown-divider"></div>
            <a class="dropdown-item" href="?page=logout"><i class="fas fa-sign-out-alt"></i> Logout</a>
        </div>
    </nav>

    <!-- Admin Sidebar (if admin) -->
    <?php if (isAdmin()): ?>
    <div class="admin-sidebar" id="admin-sidebar">
        <div class="admin-sidebar-header"><i class="fas fa-shield-alt"></i> ADMIN PANEL</div>
        <a class="admin-sidebar-item <?= $page=='admin_dashboard'?'active':'' ?>" href="?page=admin_dashboard"><i class="fas fa-tachometer-alt"></i> DASHBOARD</a>
        <a class="admin-sidebar-item <?= $page=='admin_products'?'active':'' ?>" href="?page=admin_products"><i class="fas fa-box"></i> PANEL MANAGEMENT</a>
        <a class="admin-sidebar-item <?= $page=='admin_promotions'?'active':'' ?>" href="?page=admin_promotions"><i class="fas fa-sliders-h"></i> PROMOTIONS</a>
        <a class="admin-sidebar-item <?= $page=='admin_key_delivery'?'active':'' ?>" href="?page=admin_key_delivery"><i class="fas fa-key"></i> KEY DELIVERY</a>
        <a class="admin-sidebar-item <?= $page=='admin_payments'?'active':'' ?>" href="?page=admin_payments"><i class="fas fa-money-bill-wave"></i> PAYMENTS</a>
        <a class="admin-sidebar-item <?= $page=='admin_coupons'?'active':'' ?>" href="?page=admin_coupons"><i class="fas fa-ticket-alt"></i> COUPONS</a>
        <a class="admin-sidebar-item <?= $page=='admin_settings'?'active':'' ?>" href="?page=admin_settings"><i class="fas fa-cog"></i> SETTINGS</a>
        <a class="admin-sidebar-item <?= $page=='admin_users'?'active':'' ?>" href="?page=admin_users"><i class="fas fa-users"></i> USERS</a>
        <a class="admin-sidebar-item <?= $page=='admin_admins'?'active':'' ?>" href="?page=admin_admins"><i class="fas fa-user-shield"></i> ADMINS</a>
    </div>
    <?php endif; ?>

    <!-- Page Content -->
    <div class="page-content" style="<?= isAdmin() && in_array($page, $adminPages) ? 'padding-left:260px;' : '' ?>">

        <?php if ($page === 'dashboard'): ?>
            <?php
            $pendingKeys = getPendingKeysCount($user['id']);
            $topSellers = getTopSellers();
            $recent = getRecentPurchases($user['id']);
            ?>
            <div class="page-header"><h2 class="page-title">Premium <span>Store</span></h2></div>
            <div class="dashboard-stats">
                <div class="stat-card"><i class="fas fa-wallet"></i><h3>₹<?= number_format($balance,2) ?></h3><p>Balance</p></div>
                <div class="stat-card"><i class="fas fa-shopping-cart"></i><h3><?= $user['total_purchases'] ?? 0 ?></h3><p>Purchases</p></div>
                <div class="stat-card"><i class="fas fa-key"></i><h3><?= $pendingKeys ?></h3><p>My Keys</p></div>
                <div class="stat-card"><i class="fas fa-chart-line"></i><h3>₹<?= number_format($user['total_spent'] ?? 0,2) ?></h3><p>Total Spent</p></div>
            </div>
            <div class="quick-actions">
                <a href="?page=buykeys" class="btn"><i class="fas fa-shopping-bag"></i> Buy Keys</a>
                <a href="?page=wallet" class="btn"><i class="fas fa-plus-circle"></i> Add Funds</a>
                <a href="?page=referral" class="btn"><i class="fas fa-gift"></i> Refer & Earn</a>
            </div>
            <div class="admin-card">
                <div class="admin-card-header"><h3>🏆 Top 10 Sellers</h3></div>
                <div class="table-responsive">
                    <table><thead><tr><th>#</th><th>User</th><th>Revenue</th></tr></thead><tbody>
                    <?php foreach ($topSellers as $idx => $s): ?>
                    <tr><td><?= $idx+1 ?></td><td><?= htmlspecialchars($s['username']) ?></td><td>₹<?= number_format($s['revenue'],2) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </div>
            </div>
            <div class="admin-card">
                <div class="admin-card-header"><h3>🕒 Recent Purchases</h3></div>
                <div id="recent-activity">
                    <?php foreach ($recent as $item): ?>
                    <div class="activity-item">
                        <span><?= htmlspecialchars($item['product_name']) ?></span>
                        <span>₹<?= number_format($item['amount'],2) ?></span>
                        <span class="badge-status <?= $item['status'] === 'completed' ? 'badge-active' : 'badge-pending' ?>"><?= $item['status'] ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

        <?php elseif ($page === 'buykeys'): ?>
            <?php
            $category = $_GET['category'] ?? 'all';
            $products = getProducts($category);
            ?>
            <div class="page-header">
                <h2 class="page-title">Buy <span>Keys</span></h2>
                <div class="balance-badge"><i class="fas fa-wallet"></i> ₹<?= number_format($balance,2) ?> <a href="?page=wallet" class="btn-sm primary" style="margin-left:10px;">Add Funds</a></div>
            </div>
            <div class="search-filters">
                <div class="search-box"><i class="fas fa-search"></i><input id="search-input" placeholder="Search panels..."></div>
                <div class="category-filters">
                    <a href="?page=buykeys&category=all" class="category-btn <?= $category=='all'?'active':'' ?>">All</a>
                    <a href="?page=buykeys&category=root" class="category-btn <?= $category=='root'?'active':'' ?>">Root</a>
                    <a href="?page=buykeys&category=non-root" class="category-btn <?= $category=='non-root'?'active':'' ?>">Non Root</a>
                </div>
            </div>
            <div class="panel-grid">
                <?php foreach ($products as $p): 
                    $plans = json_decode($p['plans'], true) ?: [];
                ?>
                <div class="panel-card">
                    <div class="media-container">
                        <?php if ($p['video_url']): ?>
                            <iframe src="<?= htmlspecialchars($p['video_url']) ?>" allowfullscreen></iframe>
                        <?php elseif ($p['image_url']): ?>
                            <img src="<?= htmlspecialchars($p['image_url']) ?>" alt="<?= htmlspecialchars($p['name']) ?>">
                        <?php else: ?>
                            <div style="display:flex;align-items:center;justify-content:center;height:100%;color:var(--text-muted);background:rgba(0,0,0,0.3);"><i class="fas fa-image" style="font-size:32px;opacity:0.3;"></i></div>
                        <?php endif; ?>
                        <span class="badge-top"><?= htmlspecialchars($p['category']) ?></span>
                    </div>
                    <div class="panel-info">
                        <div class="panel-title"><?= htmlspecialchars($p['name']) ?></div>
                        <div class="panel-meta"><span><i class="fas fa-star" style="color:var(--gold);"></i> 4.5</span></div>
                        <div class="features-list"><?= htmlspecialchars($p['features']) ?></div>
                        <?php if (count($plans) > 0): ?>
                        <select class="plan-select" id="plan-<?= $p['id'] ?>">
                            <?php foreach ($plans as $plan): ?>
                            <option value='<?= json_encode(['id'=>$plan['id'],'label'=>$plan['label'],'price'=>$plan['price']]) ?>'><?= $plan['label'] ?> - ₹<?= $plan['price'] ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php endif; ?>
                        <button class="btn-purchase" onclick="purchaseProduct(<?= $p['id'] ?>, '<?= addslashes($p['name']) ?>')">PURCHASE NOW</button>
                        <?php 
                        $files = json_decode($p['files'], true);
                        if (is_array($files) && count($files) > 0):
                        ?>
                        <div style="margin-top:12px;border-top:1px solid rgba(255,255,255,0.05);padding-top:12px;">
                            <?php foreach ($files as $file): ?>
                            <a href="<?= htmlspecialchars($file['url']) ?>" target="_blank" class="file-download-btn"><i class="fas fa-download"></i> <?= htmlspecialchars($file['name']) ?></a>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <script>
                function purchaseProduct(productId, productName) {
                    const select = document.getElementById('plan-' + productId);
                    if (!select) return alert('No plan selected');
                    const planData = JSON.parse(select.value);
                    if (confirm(`Purchase ${productName} - ${planData.label} for ₹${planData.price}?`)) {
                        fetch('?page=buykeys', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            body: JSON.stringify({ product_id: productId, plan_id: planData.id, amount: planData.price })
                        })
                        .then(res => res.json())
                        .then(data => {
                            if (data.success) {
                                alert('Purchase successful! Order ID: ' + data.purchase_id);
                                location.reload();
                            } else {
                                alert('Error: ' + data.message);
                            }
                        });
                    }
                }
            </script>

        <?php elseif ($page === 'wallet'): ?>
            <?php
            $db = Database::getInstance()->getConnection();
            $transactions = $db->prepare("SELECT * FROM transactions WHERE user_id = ? ORDER BY transaction_date DESC");
            $transactions->execute([$user['id']]);
            $txs = $transactions->fetchAll();
            ?>
            <h2 class="page-title">Add <span>Funds</span></h2>
            <?php if ($error): ?><div class="toast error"><?= htmlspecialchars($error) ?></div><?php endif; ?>
            <?php if ($success): ?><div class="toast success"><?= htmlspecialchars($success) ?></div><?php endif; ?>
            <div class="deposit-premium">
                <h3 style="color:var(--text-main);"><i class="fas fa-wallet" style="color:var(--neon-blue);"></i> Premium Deposit</h3>
                <p style="color:var(--text-muted);font-size:13px;margin-bottom:20px;">Choose your preferred method</p>
                <div class="method-grid">
                    <button class="method-btn active" data-method="upi"><i class="fas fa-mobile-alt"></i> UPI</button>
                    <button class="method-btn" data-method="crypto"><i class="fab fa-bitcoin"></i> Crypto</button>
                    <button class="method-btn" data-method="manual"><i class="fas fa-hand-holding-usd"></i> Manual</button>
                </div>
                <div id="upi-details" class="payment-details">
                    <div style="background:rgba(0,0,0,0.3);padding:16px;border-radius:12px;border:1px solid var(--neon-blue);margin:16px 0;text-align:center;">
                        <p style="color:var(--text-muted);font-size:12px;">UPI ID</p>
                        <p style="font-size:20px;font-weight:700;color:var(--neon-blue);" id="display-upi">sajan@paytm</p>
                    </div>
                </div>
                <div id="crypto-details" class="payment-details hidden">
                    <div style="background:rgba(0,0,0,0.3);padding:16px;border-radius:12px;border:1px solid var(--gold);margin:16px 0;text-align:center;">
                        <p style="color:var(--text-muted);font-size:12px;">USDT (BEP20)</p>
                        <p style="font-size:14px;font-weight:600;color:var(--gold);word-break:break-all;">0x7a2b8c9d3e4f5a6b7c8d9e0f1a2b3c4d5e6f7a8b</p>
                    </div>
                </div>
                <div id="manual-details" class="payment-details hidden">
                    <div style="background:rgba(0,0,0,0.3);padding:16px;border-radius:12px;border:1px solid var(--warning);margin:16px 0;text-align:center;">
                        <p style="color:var(--text-muted);font-size:12px;">Manual Bank Transfer</p>
                        <p style="font-size:14px;font-weight:600;color:var(--warning);">Bank: SBI | Account: 1234567890</p>
                    </div>
                </div>
                <form method="POST">
                    <input type="hidden" name="deposit" value="1">
                    <div class="input-group" style="margin:16px 0;">
                        <label style="color:var(--text-muted);font-size:0.8rem;">Amount (₹)</label>
                        <input type="number" name="amount" placeholder="Enter amount" style="width:100%;padding:14px 18px;background:rgba(255,255,255,0.04);border:1px solid rgba(255,255,255,0.06);border-radius:14px;color:white;font-size:0.95rem;">
                    </div>
                    <div class="input-group" style="margin-bottom:14px;">
                        <label style="color:var(--text-muted);font-size:0.8rem;">UTR / Transaction ID</label>
                        <input type="text" name="utr" placeholder="Enter UTR" style="width:100%;padding:14px 18px;background:rgba(255,255,255,0.04);border:1px solid rgba(255,255,255,0.06);border-radius:14px;color:white;font-size:0.95rem;">
                    </div>
                    <div class="input-group" style="margin-bottom:14px;">
                        <label style="color:var(--text-muted);font-size:0.8rem;">Phone Number</label>
                        <input type="tel" name="phone" placeholder="Enter phone" style="width:100%;padding:14px 18px;background:rgba(255,255,255,0.04);border:1px solid rgba(255,255,255,0.06);border-radius:14px;color:white;font-size:0.95rem;">
                    </div>
                    <button type="submit" class="btn" style="width:100%;justify-content:center;"><i class="fas fa-paper-plane"></i> Submit Deposit</button>
                </form>
            </div>
            <div style="margin-top:30px;">
                <h4 style="color:var(--text-main);">📜 Transaction History</h4>
                <div class="table-responsive">
                    <table><thead><tr><th>Amount</th><th>UTR</th><th>Status</th><th>Date</th></tr></thead><tbody>
                    <?php if (count($txs) == 0): ?>
                        <tr><td colspan="4" style="text-align:center;color:var(--text-muted);">No transactions.</td></tr>
                    <?php else: ?>
                        <?php foreach ($txs as $t): ?>
                        <tr>
                            <td>₹<?= number_format($t['amount'],2) ?></td>
                            <td><?= htmlspecialchars($t['utr'] ?? '-') ?></td>
                            <td><span class="badge-status <?= $t['status'] === 'approved' ? 'badge-active' : 'badge-pending' ?>"><?= $t['status'] ?></span></td>
                            <td><?= date('d M Y', strtotime($t['transaction_date'])) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody></table>
                </div>
            </div>

        <?php elseif ($page === 'mykeys'): ?>
            <?php $purchases = getUserPurchases($user['id']); ?>
            <div class="page-header"><h2 class="page-title">My <span>Keys</span></h2></div>
            <div class="history-list">
                <?php if (count($purchases) == 0): ?>
                    <div style="text-align:center;padding:40px;color:var(--text-muted);grid-column:1/-1;"><i class="fas fa-key" style="font-size:48px;opacity:0.4;display:block;margin-bottom:15px;"></i><p>No purchases yet</p></div>
                <?php else: ?>
                    <?php foreach ($purchases as $p): ?>
                    <div class="glass <?= $p['key_status'] === 'delivered' ? 'order-delivered' : 'order-pending' ?>" style="padding:20px;border-radius:16px;">
                        <div><strong style="color:var(--text-main);"><?= htmlspecialchars($p['product_name']) ?></strong> - <?= $p['plan_id'] ?></div>
                        <div style="color:var(--text-muted);">Amount: ₹<?= number_format($p['amount'],2) ?></div>
                        <div style="color:<?= $p['key_status'] === 'delivered' ? 'var(--success)' : 'var(--warning)' ?>;font-weight:600;font-size:14px;">
                            <?= $p['key_status'] === 'delivered' ? '✅ DELIVERED' : '⏳ PENDING' ?>
                        </div>
                        <?php if ($p['key_status'] === 'delivered' && $p['license_key']): ?>
                        <div style="background:rgba(0,0,0,0.6);padding:12px;border-radius:8px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin:15px 0;">
                            <span style="font-family:monospace;font-size:14px;color:var(--success);font-weight:bold;"><?= htmlspecialchars($p['license_key']) ?></span>
                            <button class="btn-sm primary" onclick="navigator.clipboard.writeText('<?= addslashes($p['license_key']) ?>');alert('Copied!')">COPY</button>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

        <?php elseif ($page === 'profile'): ?>
            <?php
            $purchases = getUserPurchases($user['id']);
            $totalSpent = array_sum(array_column($purchases, 'amount'));
            ?>
            <h2 class="page-title">My <span>Profile</span></h2>
            <div class="glass" style="padding:20px;max-width:500px;margin:0 auto;">
                <div style="text-align:center;margin-bottom:20px;">
                    <div style="width:80px;height:80px;border-radius:50%;background:var(--gradient-1);margin:0 auto 10px;display:flex;align-items:center;justify-content:center;font-size:32px;font-weight:700;color:#fff;"><?= strtoupper(substr($user['username'] ?? $user['email'], 0, 1)) ?></div>
                </div>
                <div class="profile-stat"><span><i class="fas fa-envelope"></i> Email</span><strong><?= htmlspecialchars($user['email']) ?></strong></div>
                <div class="profile-stat"><span><i class="fas fa-wallet"></i> Balance</span><strong>₹<?= number_format($balance,2) ?></strong></div>
                <div class="profile-stat"><span><i class="fas fa-shopping-cart"></i> Purchases</span><strong><?= count($purchases) ?></strong></div>
                <div class="profile-stat"><span><i class="fas fa-chart-line"></i> Total Spent</span><strong>₹<?= number_format($totalSpent,2) ?></strong></div>
                <div class="profile-stat"><span><i class="fas fa-calendar"></i> Joined</span><strong><?= date('d M Y', strtotime($user['created_at'])) ?></strong></div>
                <div class="profile-stat"><span><i class="fas fa-gift"></i> Referral Code</span><strong><?= htmlspecialchars($user['referral_code']) ?></strong></div>
            </div>

        <?php elseif ($page === 'referral'): ?>
            <?php
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT * FROM referrals WHERE referrer_id = ? ORDER BY created_at DESC");
            $stmt->execute([$user['id']]);
            $referrals = $stmt->fetchAll();
            $totalComm = array_sum(array_column($referrals, 'commission'));
            ?>
            <h2 class="page-title">Referral <span>Program</span></h2>
            <div class="referral-box">
                <p style="color:var(--text-muted);">Share your referral code and earn rewards!</p>
                <div class="code"><?= htmlspecialchars($user['referral_code']) ?></div>
                <button class="btn-sm primary" onclick="navigator.clipboard.writeText('<?= $user['referral_code'] ?>');alert('Copied!')" style="padding:10px 30px;border-radius:30px;font-size:14px;"><i class="fas fa-copy"></i> Copy Code</button>
                <p style="margin-top:15px;font-size:13px;color:var(--text-muted);">You earn <strong style="color:var(--success);">₹50</strong> for each referral!</p>
                <p style="margin-top:10px;font-size:13px;color:var(--text-muted);">Total Commission: <strong style="color:var(--neon-blue);">₹<?= number_format($totalComm,2) ?></strong></p>
            </div>
            <div style="margin-top:30px;">
                <h3 style="color:var(--text-main);">📋 Referral List</h3>
                <?php if (count($referrals) == 0): ?>
                    <p style="color:var(--text-muted);">No referrals yet.</p>
                <?php else: ?>
                <div class="table-responsive">
                    <table><thead><tr><th>Referred User</th><th>Commission</th><th>Status</th><th>Date</th></tr></thead><tbody>
                    <?php foreach ($referrals as $r): ?>
                    <tr>
                        <td><?= $r['referred_id'] ?></td>
                        <td>₹<?= number_format($r['commission'],2) ?></td>
                        <td><span class="badge-status <?= $r['status'] === 'completed' ? 'badge-active' : 'badge-pending' ?>"><?= $r['status'] ?></span></td>
                        <td><?= date('d M Y', strtotime($r['created_at'])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </div>
                <?php endif; ?>
            </div>

        <?php elseif ($page === 'notifications'): ?>
            <?php
            $db = Database::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT * FROM notifications WHERE user_id = ? OR user_id = 1 ORDER BY created_at DESC");
            $stmt->execute([$user['id']]);
            $notifs = $stmt->fetchAll();
            ?>
            <h2 class="page-title">Notifications</h2>
            <div class="notif-list">
                <?php if (count($notifs) == 0): ?>
                    <div style="text-align:center;padding:40px;color:var(--text-muted);"><i class="fas fa-bell" style="font-size:48px;opacity:0.4;display:block;margin-bottom:15px;"></i><p>No notifications</p></div>
                <?php else: ?>
                    <?php foreach ($notifs as $n): ?>
                    <div class="notif-item">
                        <div class="notif-icon"><i class="fas <?= $n['icon'] ?? 'fa-bell' ?>"></i></div>
                        <div class="notif-content"><div class="title"><?= htmlspecialchars($n['title']) ?></div><div class="desc"><?= htmlspecialchars($n['message']) ?></div></div>
                        <div class="notif-time"><?= date('d M Y', strtotime($n['created_at'])) ?></div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

        <?php elseif (in_array($page, $adminPages)): ?>
            <?php $db = Database::getInstance()->getConnection(); ?>
            <?php if ($page === 'admin_dashboard'): 
                $totalUsers = $db->query("SELECT COUNT(*) FROM users")->fetchColumn();
                $activePanels = $db->query("SELECT COUNT(*) FROM products WHERE status='active'")->fetchColumn();
                $pendingKeys = $db->query("SELECT COUNT(*) FROM purchases WHERE key_status='pending'")->fetchColumn();
                $pendingPayments = $db->query("SELECT COUNT(*) FROM transactions WHERE status='pending'")->fetchColumn();
                $totalRevenue = $db->query("SELECT SUM(amount) FROM purchases WHERE status='completed'")->fetchColumn() ?: 0;
                $topSellers = getTopSellers();
                $recentAct = $db->query("SELECT * FROM purchases ORDER BY purchase_date DESC LIMIT 10")->fetchAll();
            ?>
                <div class="page-header"><h2 class="page-title">Admin <span>Dashboard</span></h2></div>
                <div class="admin-stats">
                    <div class="stat-card"><h3><?= $totalUsers ?></h3><p><i class="fas fa-users"></i> Total Users</p></div>
                    <div class="stat-card"><h3><?= $activePanels ?></h3><p><i class="fas fa-box"></i> Active Panels</p></div>
                    <div class="stat-card"><h3><?= $pendingKeys ?></h3><p><i class="fas fa-key"></i> Pending Keys</p></div>
                    <div class="stat-card"><h3><?= $pendingPayments ?></h3><p><i class="fas fa-clock"></i> Pending Payments</p></div>
                    <div class="stat-card"><h3>₹<?= number_format($totalRevenue,2) ?></h3><p><i class="fas fa-rupee-sign"></i> Total Revenue</p></div>
                </div>
                <div class="admin-card"><div class="admin-card-header"><h3>🏆 Top 10 Sellers</h3></div><div class="table-responsive"><table><thead><tr><th>#</th><th>User</th><th>Revenue</th></tr></thead><tbody><?php foreach ($topSellers as $i=>$s): ?><tr><td><?= $i+1 ?></td><td><?= htmlspecialchars($s['username']) ?></td><td>₹<?= number_format($s['revenue'],2) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
                <div class="admin-card"><div class="admin-card-header"><h3>🕒 Recent Activity</h3></div><?php foreach ($recentAct as $act): ?><div class="activity-item"><span>Purchase #<?= $act['id'] ?></span><span>₹<?= number_format($act['amount'],2) ?></span><span class="badge-status <?= $act['status']==='completed'?'badge-active':'badge-pending' ?>"><?= $act['status'] ?></span></div><?php endforeach; ?></div>

            <?php elseif ($page === 'admin_products'): ?>
                <?php
                $products = $db->query("SELECT * FROM products ORDER BY id DESC")->fetchAll();
                $editProduct = null;
                if (isset($_GET['edit'])) {
                    $stmt = $db->prepare("SELECT * FROM products WHERE id = ?");
                    $stmt->execute([$_GET['edit']]);
                    $editProduct = $stmt->fetch();
                }
                ?>
                <div class="page-header"><h2 class="page-title">Product <span>Management</span></h2></div>
                <div class="admin-card">
                    <div class="admin-card-header"><h3><?= $editProduct ? 'Edit' : 'Add' ?> Product</h3></div>
                    <form method="POST">
                        <input type="hidden" name="save_product" value="1">
                        <input type="hidden" name="id" value="<?= $editProduct['id'] ?? '' ?>">
                        <div class="input-group"><label>Name</label><input type="text" name="name" value="<?= htmlspecialchars($editProduct['name'] ?? '') ?>" required></div>
                        <div class="input-group"><label>Category</label><select name="category"><option value="root" <?= ($editProduct['category']??'')=='root'?'selected':'' ?>>Root</option><option value="non-root" <?= ($editProduct['category']??'')=='non-root'?'selected':'' ?>>Non Root</option><option value="General" <?= ($editProduct['category']??'')=='General'?'selected':'' ?>>General</option></select></div>
                        <div class="input-group"><label>Description</label><textarea name="description"><?= htmlspecialchars($editProduct['description'] ?? '') ?></textarea></div>
                        <div class="input-group"><label>Image URL</label><input type="text" name="image_url" value="<?= htmlspecialchars($editProduct['image_url'] ?? '') ?>"></div>
                        <div class="input-group"><label>Video URL</label><input type="text" name="video_url" value="<?= htmlspecialchars($editProduct['video_url'] ?? '') ?>"></div>
                        <div class="input-group"><label>Files (JSON)</label><input type="text" name="files" value='<?= htmlspecialchars($editProduct['files'] ?? '[]') ?>' placeholder='[{"name":"Setup.exe","url":"https://...","size":"245 MB"}]'></div>
                        <div class="input-group"><label>Status</label><select name="status"><option value="active" <?= ($editProduct['status']??'')=='active'?'selected':'' ?>>Active</option><option value="inactive" <?= ($editProduct['status']??'')=='inactive'?'selected':'' ?>>Inactive</option></select></div>
                        <button type="submit" class="btn">Save Product</button>
                    </form>
                </div>
                <div class="table-responsive">
                    <table><thead><tr><th>ID</th><th>Name</th><th>Category</th><th>Image</th><th>Video</th><th>Status</th><th>Actions</th></tr></thead><tbody>
                    <?php foreach ($products as $p): ?>
                    <tr>
                        <td><?= $p['product_id'] ?></td>
                        <td><?= htmlspecialchars($p['name']) ?></td>
                        <td><?= $p['category'] ?></td>
                        <td><?= $p['image_url'] ? '✅' : '❌' ?></td>
                        <td><?= $p['video_url'] ? '✅' : '❌' ?></td>
                        <td><span style="color:<?= $p['status']==='active'?'var(--success)':'var(--error)' ?>">● <?= $p['status'] ?></span></td>
                        <td>
                            <a href="?page=admin_products&edit=<?= $p['id'] ?>" class="btn-sm primary"><i class="fas fa-edit"></i></a>
                            <a href="?page=admin_products&delete_product=<?= $p['id'] ?>" onclick="return confirm('Delete?')" class="btn-sm danger"><i class="fas fa-trash"></i></a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </div>

            <?php elseif ($page === 'admin_promotions'): ?>
                <?php
                $promotions = $_SESSION['promotions'] ?? [];
                $editPromo = null;
                if (isset($_GET['edit_promo'])) {
                    foreach ($promotions as $promo) if ($promo['id'] == $_GET['edit_promo']) { $editPromo = $promo; break; }
                }
                ?>
                <div class="page-header"><h2 class="page-title">Promotions</h2></div>
                <div class="admin-card">
                    <div class="admin-card-header"><h3><?= $editPromo ? 'Edit' : 'Add' ?> Promotion</h3></div>
                    <form method="POST">
                        <input type="hidden" name="save_promo" value="1">
                        <input type="hidden" name="promo_id" value="<?= $editPromo['id'] ?? '' ?>">
                        <div class="input-group"><label>Title</label><input type="text" name="title" value="<?= htmlspecialchars($editPromo['title'] ?? '') ?>" required></div>
                        <div class="input-group"><label>Image URL</label><input type="text" name="image" value="<?= htmlspecialchars($editPromo['image'] ?? '') ?>"></div>
                        <div class="input-group"><label>Link</label><input type="text" name="link" value="<?= htmlspecialchars($editPromo['link'] ?? '') ?>"></div>
                        <div class="input-group"><label>Status</label><select name="status"><option value="Active" <?= ($editPromo['status']??'')=='Active'?'selected':'' ?>>Active</option><option value="Inactive" <?= ($editPromo['status']??'')=='Inactive'?'selected':'' ?>>Inactive</option></select></div>
                        <button type="submit" class="btn">Save</button>
                    </form>
                </div>
                <div class="table-responsive">
                    <table><thead><tr><th>Title</th><th>Image</th><th>Status</th><th>Actions</th></tr></thead><tbody>
                    <?php foreach ($promotions as $p): ?>
                    <tr>
                        <td><?= htmlspecialchars($p['title']) ?></td>
                        <td><?= $p['image'] ? '<img src="'.$p['image'].'" style="width:40px;height:30px;object-fit:cover;border-radius:6px;">' : '-' ?></td>
                        <td><span style="color:<?= $p['status']==='Active'?'var(--success)':'var(--error)' ?>">● <?= $p['status'] ?></span></td>
                        <td>
                            <a href="?page=admin_promotions&edit_promo=<?= $p['id'] ?>" class="btn-sm primary"><i class="fas fa-edit"></i></a>
                            <a href="?page=admin_promotions&delete_promo=<?= $p['id'] ?>" onclick="return confirm('Delete?')" class="btn-sm danger"><i class="fas fa-trash"></i></a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </div>

            <?php elseif ($page === 'admin_key_delivery'): ?>
                <?php
                $pending = $db->query("SELECT p.*, u.email as user_email, pr.name as product_name FROM purchases p JOIN users u ON p.user_id = u.id JOIN products pr ON p.product_id = pr.id WHERE p.key_status = 'pending' ORDER BY p.purchase_date DESC")->fetchAll();
                ?>
                <div class="page-header"><h2 class="page-title">🔑 Key Delivery</h2></div>
                <div class="table-responsive">
                    <table><thead><tr><th>User</th><th>Panel</th><th>Plan</th><th>Amount</th><th>Date</th><th>Action</th></tr></thead><tbody>
                    <?php foreach ($pending as $p): ?>
                    <tr>
                        <td><?= htmlspecialchars($p['user_email']) ?></td>
                        <td><?= htmlspecialchars($p['product_name']) ?></td>
                        <td><?= $p['plan_id'] ?></td>
                        <td>₹<?= number_format($p['amount'],2) ?></td>
                        <td><?= date('d M Y', strtotime($p['purchase_date'])) ?></td>
                        <td>
                            <button class="btn-sm warning" onclick="openKeyModal(<?= $p['id'] ?>, '<?= addslashes($p['user_email']) ?>', '<?= addslashes($p['product_name']) ?>', '<?= $p['plan_id'] ?>')"><i class="fas fa-key"></i> Deliver</button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </div>
                <!-- Key Modal -->
                <div class="modal-overlay" id="keyModal" style="display:none;">
                    <div class="modal-content">
                        <span class="close-btn" onclick="document.getElementById('keyModal').style.display='none'">&times;</span>
                        <h3>Deliver License Key</h3>
                        <form method="POST">
                            <input type="hidden" name="deliver_key" value="1">
                            <input type="hidden" name="purchase_id" id="kd_purchase_id">
                            <div class="input-group"><label>User</label><input type="text" id="kd_user" readonly style="background:rgba(0,0,0,0.3);"></div>
                            <div class="input-group"><label>Panel</label><input type="text" id="kd_panel" readonly style="background:rgba(0,0,0,0.3);"></div>
                            <div class="input-group"><label>Plan</label><input type="text" id="kd_plan" readonly style="background:rgba(0,0,0,0.3);"></div>
                            <div class="input-group"><label>License Key</label><input type="text" name="license_key" id="kd_key" placeholder="Enter license key" required></div>
                            <button type="submit" class="btn" style="background:var(--success);color:#000;">Deliver Key</button>
                        </form>
                    </div>
                </div>
                <script>
                    function openKeyModal(id, user, panel, plan) {
                        document.getElementById('kd_purchase_id').value = id;
                        document.getElementById('kd_user').value = user;
                        document.getElementById('kd_panel').value = panel;
                        document.getElementById('kd_plan').value = plan;
                        document.getElementById('keyModal').style.display = 'flex';
                    }
                </script>

            <?php elseif ($page === 'admin_payments'): ?>
                <?php
                $payments = $db->query("SELECT * FROM transactions WHERE type='deposit' ORDER BY transaction_date DESC")->fetchAll();
                ?>
                <div class="page-header"><h2 class="page-title">Payment Requests</h2></div>
                <div class="table-responsive">
                    <table><thead><tr><th>User</th><th>Amount</th><th>UTR</th><th>Phone</th><th>Status</th><th>Actions</th></tr></thead><tbody>
                    <?php foreach ($payments as $t): ?>
                    <tr>
                        <td><?= $t['user_id'] ?></td>
                        <td>₹<?= number_format($t['amount'],2) ?></td>
                        <td><?= htmlspecialchars($t['utr'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($t['phone'] ?? '-') ?></td>
                        <td><span class="badge-status <?= $t['status']==='approved'?'badge-active':($t['status']==='pending'?'badge-pending':'badge-inactive') ?>"><?= $t['status'] ?></span></td>
                        <td>
                            <?php if ($t['status'] === 'pending'): ?>
                            <a href="?page=admin_payments&approve_payment=<?= $t['id'] ?>" class="btn-sm success"><i class="fas fa-check"></i></a>
                            <a href="?page=admin_payments&reject_payment=<?= $t['id'] ?>" class="btn-sm danger"><i class="fas fa-times"></i></a>
                            <?php else: ?>
                            -
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </div>

            <?php elseif ($page === 'admin_coupons'): ?>
                <?php
                $coupons = $_SESSION['coupons'] ?? [];
                if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_coupon'])) {
                    // handled above
                }
                ?>
                <div class="page-header"><h2 class="page-title">Coupon Codes</h2></div>
                <div class="admin-card">
                    <div class="admin-card-header"><h3>Add Coupon</h3></div>
                    <form method="POST">
                        <input type="hidden" name="save_coupon" value="1">
                        <div class="input-group"><label>Code</label><input type="text" name="coupon_code" placeholder="SAJAN20" required></div>
                        <div class="input-group"><label>Discount %</label><input type="number" name="discount" placeholder="20" required></div>
                        <button type="submit" class="btn">Add Coupon</button>
                    </form>
                </div>
                <div class="table-responsive">
                    <table><thead><tr><th>Code</th><th>Discount %</th><th>Uses</th><th>Actions</th></tr></thead><tbody>
                    <?php foreach ($coupons as $code => $data): ?>
                    <tr>
                        <td><strong style="color:var(--neon-blue);"><?= htmlspecialchars($code) ?></strong></td>
                        <td><?= $data['discount'] ?>%</td>
                        <td><?= $data['uses'] ?? 0 ?></td>
                        <td><a href="?page=admin_coupons&delete_coupon=<?= urlencode($code) ?>" onclick="return confirm('Delete?')" class="btn-sm danger"><i class="fas fa-trash"></i></a></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </div>

            <?php elseif ($page === 'admin_users'): ?>
                <?php
                $users = $db->query("SELECT * FROM users ORDER BY id DESC")->fetchAll();
                ?>
                <div class="page-header"><h2 class="page-title">All Users</h2></div>
                <div class="table-responsive">
                    <table><thead><tr><th>Email</th><th>Balance</th><th>Purchases</th><th>Total Spent</th><th>Joined</th><th>Actions</th></tr></thead><tbody>
                    <?php foreach ($users as $u): 
                        $purchases = $db->prepare("SELECT COUNT(*) as cnt, SUM(amount) as total FROM purchases WHERE user_id = ?");
                        $purchases->execute([$u['id']]);
                        $pdata = $purchases->fetch();
                    ?>
                    <tr>
                        <td><?= htmlspecialchars($u['email']) ?></td>
                        <td style="color:var(--success);">₹<?= number_format($u['balance'],2) ?></td>
                        <td><?= $pdata['cnt'] ?? 0 ?></td>
                        <td>₹<?= number_format($pdata['total'] ?? 0,2) ?></td>
                        <td><?= date('d M Y', strtotime($u['created_at'])) ?></td>
                        <td>
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="add_balance" value="1">
                                <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                <input type="number" name="amount" placeholder="Add ₹" style="width:80px;background:rgba(0,0,0,0.5);border:1px solid var(--card-border);border-radius:6px;padding:4px;color:white;">
                                <button type="submit" class="btn-sm primary"><i class="fas fa-plus"></i></button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </div>

            <?php elseif ($page === 'admin_admins'): ?>
                <?php
                $admins = $db->query("SELECT * FROM users WHERE role='admin'")->fetchAll();
                ?>
                <div class="page-header"><h2 class="page-title">Admin Management</h2></div>
                <div class="admin-card">
                    <div class="admin-card-header"><h3>Add Admin</h3></div>
                    <form method="POST">
                        <input type="hidden" name="add_admin" value="1">
                        <div class="input-group"><label>Email</label><input type="email" name="email" placeholder="admin@example.com" required></div>
                        <button type="submit" class="btn">Add Admin</button>
                    </form>
                </div>
                <div class="table-responsive">
                    <table><thead><tr><th>Email</th><th>Actions</th></tr></thead><tbody>
                    <?php foreach ($admins as $a): ?>
                    <tr>
                        <td><?= htmlspecialchars($a['email']) ?> <?= $a['id'] == $user['id'] ? '<span style="color:var(--neon-blue);font-size:11px;">(you)</span>' : '' ?></td>
                        <td><?= $a['id'] == $user['id'] ? '-' : '<a href="?page=admin_admins&remove_admin='.$a['id'].'" onclick="return confirm(\'Remove admin?\')" class="btn-sm danger"><i class="fas fa-trash"></i></a>' ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </div>

            <?php elseif ($page === 'admin_settings'): ?>
                <div class="page-header"><h2 class="page-title">Settings</h2></div>
                <div class="admin-card">
                    <div class="admin-card-header"><h3>Payment Settings</h3></div>
                    <form method="POST" action="?page=admin_settings">
                        <div class="input-group"><label>UPI ID</label><input type="text" name="upi" value="sajan@paytm"></div>
                        <div class="input-group"><label>QR Image URL</label><input type="text" name="qr" value=""></div>
                        <button type="submit" class="btn">Save</button>
                    </form>
                    <p style="color:var(--text-muted);margin-top:10px;">These settings are stored in session for demo.</p>
                </div>
                <div class="admin-card">
                    <div class="admin-card-header"><h3>Support Links</h3></div>
                    <form method="POST" action="?page=admin_settings">
                        <div class="input-group"><label>WhatsApp</label><input type="text" name="wa" value="https://wa.me/"></div>
                        <div class="input-group"><label>Telegram</label><input type="text" name="tg" value="https://t.me/"></div>
                        <button type="submit" class="btn">Save</button>
                    </form>
                </div>

            <?php endif; ?>

        <?php else: ?>
            <h2 class="page-title">Page not found</h2>
            <p>Go to <a href="?page=dashboard">Dashboard</a></p>
        <?php endif; ?>
    </div>

    <a class="telegram-float" href="#" id="global-telegram-btn" target="_blank"><i class="fab fa-telegram-plane"></i></a>
<?php endif; ?>

<!-- Toast script -->
<script>
    function showToast(msg, type='success') {
        const container = document.getElementById('toast-container');
        const t = document.createElement('div');
        t.className = `toast ${type}`;
        t.innerHTML = `<i class="fas ${type==='error'?'fa-exclamation-circle':'fa-check-circle'}"></i> ${msg}`;
        container.appendChild(t);
        setTimeout(() => t.remove(), 3000);
    }
    // Dropdown toggle
    document.getElementById('menu-toggle')?.addEventListener('click', function(e) {
        e.stopPropagation();
        document.getElementById('dropdown-menu').classList.toggle('active');
    });
    document.addEventListener('click', function(e) {
        const drop = document.getElementById('dropdown-menu');
        const btn = document.getElementById('menu-toggle');
        if (drop && drop.classList.contains('active') && !drop.contains(e.target) && !btn.contains(e.target)) {
            drop.classList.remove('active');
        }
    });
    // Admin sidebar toggle
    <?php if (isAdmin()): ?>
    document.getElementById('admin-toggle-btn')?.addEventListener('click', function() {
        document.getElementById('admin-sidebar').classList.toggle('open');
        document.querySelector('.page-content').classList.toggle('expanded');
        this.classList.toggle('active');
    });
    <?php endif; ?>
    // Deposit method toggle
    document.querySelectorAll('.method-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            document.querySelectorAll('.method-btn').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            document.querySelectorAll('.payment-details').forEach(d => d.classList.add('hidden'));
            const target = document.getElementById(this.dataset.method + '-details');
            if (target) target.classList.remove('hidden');
        });
    });
    // Search filter on buy-keys
    document.getElementById('search-input')?.addEventListener('input', function() {
        const term = this.value.toLowerCase();
        document.querySelectorAll('.panel-card').forEach(card => {
            const name = card.querySelector('.panel-title')?.textContent?.toLowerCase() || '';
            card.style.display = name.includes(term) ? 'block' : 'none';
        });
    });
    // Close modals
    document.querySelectorAll('.modal-overlay .close-btn').forEach(btn => {
        btn.addEventListener('click', function() { this.closest('.modal-overlay').style.display = 'none'; });
    });
    window.addEventListener('click', function(e) {
        if (e.target.classList.contains('modal-overlay')) e.target.style.display = 'none';
    });
</script>

</body>
</html>