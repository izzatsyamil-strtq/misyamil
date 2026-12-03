<?php
/**
 * MedCare CRM - Entry Point & Login / Dashboard (PHP 5.6)
 *
 * The only page not behind require_login(). A successful login issues a JWT cookie
 * (includes/auth.php); while it is valid the dashboard is shown without a new login.
 */

require_once dirname(__FILE__) . '/../config/config.php';
require_once dirname(__FILE__) . '/../includes/auth.php';

$error = '';

if (isset($_GET['action']) && $_GET['action'] == 'logout') {
    auth_logout();
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['username'])) {
    if (authenticate_user((string) $_POST['username'], (string) ($_POST['password'] ?? ''))) {
        header('Location: patients.php');
        exit;
    } else {
        $error = 'Invalid clinic credentials.';
    }
}

// Before any output: may restore the session from the token or clear a stale one.
$isLoggedIn = auth_is_authenticated();
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title><?php echo APP_NAME; ?> - Login</title>
</head>
<body>
    <h1><?php echo APP_NAME; ?> (v<?php echo APP_VERSION; ?>)</h1>
    <?php if ($error != ''): ?>
        <p style="color:red;"><?php echo htmlspecialchars($error); ?></p>
    <?php endif; ?>

    <?php if ($isLoggedIn): ?>
        <p>Logged in as <strong><?php echo htmlspecialchars($_SESSION['full_name']); ?></strong> (Tenant #<?php echo current_tenant_id(); ?>)</p>
        <ul>
            <li><a href="patients.php">Patients Directory</a></li>
            <li><a href="appointments.php">Appointments</a></li>
            <li><a href="billing.php">Billing &amp; Invoices</a></li>
            <li><a href="reports.php">Clinic Reports</a></li>
            <li><a href="index.php?action=logout">Logout</a></li>
        </ul>
    <?php else: ?>
        <form method="post" action="index.php">
            <label>Username: <input type="text" name="username" value="admin_sunrise"></label><br>
            <label>Password: <input type="password" name="password" value="password123"></label><br>
            <button type="submit">Sign In</button>
        </form>
    <?php endif; ?>
</body>
</html>
