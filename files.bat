@echo off
title Sauna Management System v3 - Structure Generator (POS + Expenses + Barcode + Banking)

echo =========================================================
echo Creating Sauna System v3 (Receipts + POS + Expenses + Barcode + Banking Declarations)
echo =========================================================

mkdir sauna-system
cd sauna-system

REM Root files
type nul > index.php
type nul > login.php
type nul > logout.php
type nul > README.txt

REM Database
mkdir database
type nul > database\sauna_system.sql

REM Config
mkdir config
type nul > config\db.php
type nul > config\app.php

REM Includes
mkdir includes
type nul > includes\auth.php
type nul > includes\functions.php
type nul > includes\header.php
type nul > includes\footer.php
type nul > includes\sidebar_admin.php
type nul > includes\sidebar_reception.php
type nul > includes\barcode.php

REM Assets
mkdir assets
mkdir assets\css
mkdir assets\js
mkdir assets\img

type nul > assets\css\bootstrap.min.css
type nul > assets\css\main.css
type nul > assets\css\print.css

type nul > assets\js\bootstrap.bundle.min.js
type nul > assets\js\main.js

type nul > assets\img\logo.png

REM Admin
mkdir admin
type nul > admin\dashboard.php
type nul > admin\users.php
type nul > admin\user_add.php
type nul > admin\user_edit.php
type nul > admin\services.php
type nul > admin\reports.php
type nul > admin\receipts.php
type nul > admin\receipt_view.php
type nul > admin\products.php
type nul > admin\expenses.php
type nul > admin\expense_categories.php
type nul > admin\banking.php
type nul > admin\finance_report.php

REM Reception
mkdir reception
type nul > reception\dashboard.php
type nul > reception\new_receipt.php
type nul > reception\receipts.php
type nul > reception\view_receipt.php
type nul > reception\scan.php
type nul > reception\pos_new_sale.php
type nul > reception\pos_sales.php
type nul > reception\pos_view_sale.php
type nul > reception\banking_new.php
type nul > reception\banking_list.php
type nul > reception\banking_view.php

REM Vendor placeholder
mkdir vendor
type nul > vendor\README_vendor.txt

echo.
echo =========================================================
echo DONE! Sauna System v3 structure created.
echo Folder: sauna-system
echo =========================================================
pause
