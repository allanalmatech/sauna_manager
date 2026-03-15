<?php

declare(strict_types=1);

$db_host = 'localhost';
$db_user = 'root';
$db_pass = '';
$db_name = 'sauna_manager';

// Connect to MySQL server first, then create/select DB if missing.
$mysqli = new mysqli($db_host, $db_user, $db_pass);
if ($mysqli->connect_errno) {
    http_response_code(500);
    die('Database server connection failed: ' . $mysqli->connect_error);
}

$mysqli->set_charset('utf8mb4');

if (!$mysqli->query("CREATE DATABASE IF NOT EXISTS `{$db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")) {
    http_response_code(500);
    die('Failed to create database: ' . $mysqli->error);
}

if (!$mysqli->select_db($db_name)) {
    http_response_code(500);
    die('Failed to select database: ' . $mysqli->error);
}

$mysqli->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");

function ensure_schema(mysqli $db): void {
    $queries = [
        "CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            full_name VARCHAR(100) NOT NULL,
            username VARCHAR(50) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(30) NOT NULL DEFAULT 'receptionist',
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS services (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            price DECIMAL(12,2) NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS products (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            sku VARCHAR(80) NULL,
            price DECIMAL(12,2) NOT NULL DEFAULT 0,
            cost DECIMAL(12,2) NOT NULL DEFAULT 0,
            stock_qty INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            image_path VARCHAR(255) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS product_stock_adjust_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            requested_by INT NOT NULL,
            previous_stock INT NOT NULL DEFAULT 0,
            requested_stock INT NOT NULL DEFAULT 0,
            reason TEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'Pending',
            reviewed_by INT NULL,
            reviewed_at DATETIME NULL,
            review_note TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_psar_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
            CONSTRAINT fk_psar_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_psar_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS receipts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            receipt_no VARCHAR(60) NOT NULL UNIQUE,
            customer_name VARCHAR(100) NULL,
            customer_phone VARCHAR(30) NULL,
            service_id INT NULL,
            service_price DECIMAL(12,2) NOT NULL DEFAULT 0,
            amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
            payment_method VARCHAR(30) NOT NULL DEFAULT 'Cash',
            tag_number VARCHAR(50) NULL,
            valuables_text TEXT NULL,
            valuables_note TEXT NULL,
            barcode_value VARCHAR(120) NULL,
            receptionist_id INT NULL,
            created_by INT NULL,
            approval_status VARCHAR(20) NOT NULL DEFAULT 'Pending',
            approved_by INT NULL,
            approved_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_receipts_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE SET NULL,
            CONSTRAINT fk_receipts_receptionist FOREIGN KEY (receptionist_id) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_receipts_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_receipts_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS sales (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sale_no VARCHAR(60) NOT NULL UNIQUE,
            total_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            total_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
            payment_method VARCHAR(30) NOT NULL DEFAULT 'Cash',
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_sales_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS sale_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sale_id INT NOT NULL,
            product_id INT NULL,
            quantity INT NOT NULL DEFAULT 1,
            unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
            line_total DECIMAL(12,2) NOT NULL DEFAULT 0,
            total_price DECIMAL(12,2) NOT NULL DEFAULT 0,
            CONSTRAINT fk_sale_items_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
            CONSTRAINT fk_sale_items_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS expense_categories (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL UNIQUE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS expenses (
            id INT AUTO_INCREMENT PRIMARY KEY,
            category_id INT NULL,
            amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            payment_method VARCHAR(30) NOT NULL DEFAULT 'Cash',
            description TEXT NULL,
            expense_date DATETIME DEFAULT CURRENT_TIMESTAMP,
            recorded_by INT NULL,
            created_by INT NULL,
            CONSTRAINT fk_expenses_category FOREIGN KEY (category_id) REFERENCES expense_categories(id) ON DELETE SET NULL,
            CONSTRAINT fk_expenses_recorded_by FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_expenses_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS expense_edit_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            expense_id INT NOT NULL,
            requested_by INT NOT NULL,
            requested_data LONGTEXT NULL,
            reason TEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'Pending',
            reviewed_by INT NULL,
            reviewed_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_eer_expense FOREIGN KEY (expense_id) REFERENCES expenses(id) ON DELETE CASCADE,
            CONSTRAINT fk_eer_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_eer_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS banking_declarations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            declaration_no VARCHAR(60) NOT NULL UNIQUE,
            declaration_date DATE NOT NULL,
            shift VARCHAR(20) NULL,
            opening_float DECIMAL(12,2) NOT NULL DEFAULT 0,
            expected_cash DECIMAL(12,2) NOT NULL DEFAULT 0,
            declared_cash DECIMAL(12,2) NOT NULL DEFAULT 0,
            amount_banked DECIMAL(12,2) NOT NULL DEFAULT 0,
            banked_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            cash_at_hand_after DECIMAL(12,2) NOT NULL DEFAULT 0,
            cash_at_hand DECIMAL(12,2) NOT NULL DEFAULT 0,
            variance DECIMAL(12,2) NOT NULL DEFAULT 0,
            bank_name VARCHAR(100) NULL,
            bank_account VARCHAR(80) NULL,
            deposit_reference VARCHAR(120) NULL,
            notes TEXT NULL,
            declared_by INT NULL,
            approved_by INT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'Pending',
            declared_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_banking_declared_by FOREIGN KEY (declared_by) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_banking_approved_by FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS banking_declaration_edit_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            declaration_id INT NOT NULL,
            requested_by INT NULL,
            reason TEXT NULL,
            requested_data LONGTEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            reviewed_by INT NULL,
            reviewed_at DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_banking_edit_declaration FOREIGN KEY (declaration_id) REFERENCES banking_declarations(id) ON DELETE CASCADE,
            CONSTRAINT fk_banking_edit_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE SET NULL,
            CONSTRAINT fk_banking_edit_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NULL,
            role_target VARCHAR(30) NULL,
            title VARCHAR(150) NOT NULL,
            message TEXT NOT NULL,
            link VARCHAR(255) NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS audit_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NULL,
            action VARCHAR(100) NOT NULL,
            details TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS app_settings (
            id INT AUTO_INCREMENT PRIMARY KEY,
            setting_key VARCHAR(120) NOT NULL UNIQUE,
            setting_value TEXT NULL,
            updated_by INT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            CONSTRAINT fk_app_settings_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];

    foreach ($queries as $sql) {
        if (!$db->query($sql)) {
            http_response_code(500);
            die('Schema initialization failed: ' . $db->error);
        }
    }

    $hasCol = static function (mysqli $db, string $table, string $column): bool {
        $tbl = $db->real_escape_string($table);
        $col = $db->real_escape_string($column);
        $rs = $db->query("SHOW COLUMNS FROM `{$tbl}` LIKE '{$col}'");
        return $rs ? ($rs->num_rows > 0) : false;
    };

    if (!$hasCol($db, 'products', 'status')) {
        $db->query("ALTER TABLE products ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active' AFTER is_active");
    }
    if (!$hasCol($db, 'products', 'image_path')) {
        $db->query("ALTER TABLE products ADD COLUMN image_path VARCHAR(255) NULL AFTER is_active");
    }
    if (!$hasCol($db, 'products', 'approval_status')) {
        $db->query("ALTER TABLE products ADD COLUMN approval_status VARCHAR(20) NOT NULL DEFAULT 'Approved' AFTER status");
    }
    if (!$hasCol($db, 'products', 'created_by')) {
        $db->query("ALTER TABLE products ADD COLUMN created_by INT NULL AFTER approval_status");
    }
    if (!$hasCol($db, 'products', 'approved_by')) {
        $db->query("ALTER TABLE products ADD COLUMN approved_by INT NULL AFTER created_by");
    }
    if (!$hasCol($db, 'products', 'approved_at')) {
        $db->query("ALTER TABLE products ADD COLUMN approved_at DATETIME NULL AFTER approved_by");
    }

    if (!$hasCol($db, 'receipts', 'created_by')) {
        $db->query("ALTER TABLE receipts ADD COLUMN created_by INT NULL AFTER receptionist_id");
    }
    if (!$hasCol($db, 'receipts', 'approval_status')) {
        $db->query("ALTER TABLE receipts ADD COLUMN approval_status VARCHAR(20) NOT NULL DEFAULT 'Approved' AFTER created_by");
    }
    if (!$hasCol($db, 'receipts', 'approved_by')) {
        $db->query("ALTER TABLE receipts ADD COLUMN approved_by INT NULL AFTER approval_status");
    }
    if (!$hasCol($db, 'receipts', 'approved_at')) {
        $db->query("ALTER TABLE receipts ADD COLUMN approved_at DATETIME NULL AFTER approved_by");
    }

    if (!$hasCol($db, 'expenses', 'recorded_by')) {
        $db->query("ALTER TABLE expenses ADD COLUMN recorded_by INT NULL AFTER expense_date");
    }
    if (!$hasCol($db, 'expenses', 'created_by')) {
        $db->query("ALTER TABLE expenses ADD COLUMN created_by INT NULL AFTER recorded_by");
    }

    $db->query("INSERT IGNORE INTO expense_categories (name) VALUES
        ('Utilities'),('Cleaning Supplies'),('Staff Allowance'),('Maintenance'),('Stock Purchase')");

    $adminHash = password_hash('admin123', PASSWORD_DEFAULT);
    $stmt = $db->prepare("INSERT IGNORE INTO users (full_name, username, password_hash, role, status) VALUES (?, ?, ?, 'admin', 'active')");
    if ($stmt) {
        $full = 'System Administrator';
        $user = 'admin';
        $stmt->bind_param('sss', $full, $user, $adminHash);
        $stmt->execute();
        $stmt->close();
    }

    $prodCountRes = $db->query("SELECT COUNT(*) AS cnt FROM products");
    $prodCountRow = $prodCountRes ? $prodCountRes->fetch_assoc() : ['cnt' => 0];
    $prodCount = (int)($prodCountRow['cnt'] ?? 0);
    if ($prodCount === 0) {
        $db->query("INSERT INTO products (name, sku, price, cost, stock_qty, is_active, approval_status) VALUES
            ('Mineral Water', 'DRINK-001', 3000, 1800, 100, 1, 'Approved'),
            ('Soda', 'DRINK-002', 4000, 2200, 80, 1, 'Approved'),
            ('Juice', 'DRINK-003', 5000, 2600, 60, 1, 'Approved'),
            ('Towel', 'ITEM-001', 10000, 6000, 20, 1, 'Approved'),
            ('Red Cup', 'ITEM-002', 3000, 1200, 45, 1, 'Approved')");
    }

    $db->query("UPDATE products SET approval_status='Approved' WHERE approval_status IS NULL OR approval_status=''");
    $db->query("UPDATE receipts SET approval_status='Approved' WHERE approval_status IS NULL OR approval_status=''");
    $db->query("UPDATE expenses SET created_by = recorded_by WHERE created_by IS NULL AND recorded_by IS NOT NULL");
}

ensure_schema($mysqli);
