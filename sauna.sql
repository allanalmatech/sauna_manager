-- =========================================
-- Sauna Management System Database
-- Core PHP | MySQL / MariaDB
-- =========================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "+00:00";

-- =========================================
-- USERS
-- =========================================
CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    full_name VARCHAR(100) NOT NULL,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin','receptionist') NOT NULL,
    status ENUM('active','disabled') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Default admin account
-- username: admin
-- password: admin123  (CHANGE AFTER FIRST LOGIN)
INSERT INTO users (full_name, username, password_hash, role)
VALUES (
    'System Administrator',
    'admin',
    '$2y$10$wH8q7F5Z5hZ7P4n0FZ9nOe0Jj8X5eW3w6k5lYz0K2tKq1Y8zYz7Ba',
    'admin'
);

-- =========================================
-- SERVICES (SAUNA PACKAGES)
-- =========================================
CREATE TABLE services (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    status ENUM('active','inactive') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Sample services
INSERT INTO services (name, price) VALUES
('Normal Sauna', 20000),
('VIP Sauna', 40000),
('Massage Add-on', 15000);

-- =========================================
-- RECEIPTS (SAUNA ENTRY)
-- =========================================
CREATE TABLE receipts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    receipt_no VARCHAR(50) NOT NULL UNIQUE,
    customer_name VARCHAR(100),
    customer_phone VARCHAR(20),
    service_id INT NOT NULL,
    service_price DECIMAL(10,2) NOT NULL,
    amount_paid DECIMAL(10,2) NOT NULL,
    payment_method ENUM('Cash','Mobile Money','Card','Bank') NOT NULL,
    tag_number VARCHAR(50),
    valuables_text TEXT,
    receptionist_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (service_id) REFERENCES services(id),
    FOREIGN KEY (receptionist_id) REFERENCES users(id)
) ENGINE=InnoDB;

-- =========================================
-- PRODUCTS (DRINKS & SAUNA ITEMS)
-- =========================================
CREATE TABLE products (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    price DECIMAL(10,2) NOT NULL,
    stock_qty INT DEFAULT 0,
    status ENUM('active','inactive') DEFAULT 'active',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Sample products
INSERT INTO products (name, price, stock_qty) VALUES
('Mineral Water', 3000, 100),
('Soda', 4000, 80),
('Juice', 5000, 60),
('Towel', 10000, 20);

-- =========================================
-- POS SALES (HEADER)
-- =========================================
CREATE TABLE sales (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sale_no VARCHAR(50) NOT NULL UNIQUE,
    total_amount DECIMAL(10,2) NOT NULL,
    payment_method ENUM('Cash','Mobile Money','Card','Bank') NOT NULL,
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- =========================================
-- POS SALE ITEMS (DETAILS)
-- =========================================
CREATE TABLE sale_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sale_id INT NOT NULL,
    product_id INT NOT NULL,
    quantity INT NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    total_price DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
    FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

-- =========================================
-- EXPENSE CATEGORIES
-- =========================================
CREATE TABLE expense_categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE
) ENGINE=InnoDB;

INSERT INTO expense_categories (name) VALUES
('Utilities'),
('Cleaning Supplies'),
('Staff Allowance'),
('Maintenance'),
('Stock Purchase');

-- =========================================
-- EXPENSES
-- =========================================
CREATE TABLE expenses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    payment_method ENUM('Cash','Mobile Money','Bank','Card') NOT NULL,
    description TEXT,
    expense_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    recorded_by INT NOT NULL,
    FOREIGN KEY (category_id) REFERENCES expense_categories(id),
    FOREIGN KEY (recorded_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- =========================================
-- BANKING DECLARATIONS (TRANSPARENCY)
-- =========================================
CREATE TABLE banking_declarations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    declaration_no VARCHAR(50) NOT NULL UNIQUE,
    declaration_date DATE NOT NULL,
    shift VARCHAR(20),
    opening_float DECIMAL(10,2) DEFAULT 0,
    expected_cash DECIMAL(10,2) NOT NULL,
    declared_cash DECIMAL(10,2) NOT NULL,
    amount_banked DECIMAL(10,2) NOT NULL,
    cash_at_hand_after DECIMAL(10,2) NOT NULL,
    variance DECIMAL(10,2) NOT NULL,
    bank_name VARCHAR(100),
    bank_account VARCHAR(50),
    deposit_reference VARCHAR(100),
    notes TEXT,
    declared_by INT NOT NULL,
    approved_by INT,
    status ENUM('Pending','Approved','Locked') DEFAULT 'Pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (declared_by) REFERENCES users(id),
    FOREIGN KEY (approved_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- =========================================
-- AUDIT LOGS (OPTIONAL BUT RECOMMENDED)
-- =========================================
CREATE TABLE audit_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    action VARCHAR(100) NOT NULL,
    details TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB;

-- =========================================
-- INDEXES (PERFORMANCE)
-- =========================================
CREATE INDEX idx_receipts_date ON receipts(created_at);
CREATE INDEX idx_sales_date ON sales(created_at);
CREATE INDEX idx_expenses_date ON expenses(expense_date);
CREATE INDEX idx_banking_date ON banking_declarations(declaration_date);
