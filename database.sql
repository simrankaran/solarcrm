-- ============================================================
--  SolarCRM - database schema (MySQL 5.7+ / MariaDB 10.3+)
--  Import with phpMyAdmin: create/select database "solar_crm",
--  then Import > choose this file > Go.
--  Default login:  admin@solarcrm.com  /  Admin@123
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Roles and their permission grid (one row per module / page). Managed in the app under Admin > Roles & Permissions.
CREATE TABLE IF NOT EXISTS roles (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(60) NOT NULL UNIQUE,
  description VARCHAR(255) NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
  role_id INT UNSIGNED NOT NULL,
  perm VARCHAR(40) NOT NULL,
  can_view TINYINT(1) NOT NULL DEFAULT 0,
  can_create TINYINT(1) NOT NULL DEFAULT 0,
  can_edit TINYINT(1) NOT NULL DEFAULT 0,
  can_delete TINYINT(1) NOT NULL DEFAULT 0,
  can_export TINYINT(1) NOT NULL DEFAULT 0,
  scope VARCHAR(10) NOT NULL DEFAULT 'all',
  PRIMARY KEY (role_id, perm)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(160) NOT NULL UNIQUE,
  phone VARCHAR(30) NULL,
  password_hash VARCHAR(255) NOT NULL,
  role_id INT UNSIGNED NULL,
  reports_to INT UNSIGNED NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  last_login DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  skey VARCHAR(60) PRIMARY KEY,
  svalue TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS leads (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  lead_no VARCHAR(20) NULL,
  name VARCHAR(150) NOT NULL,
  company VARCHAR(150) NULL,
  email VARCHAR(160) NULL,
  phone VARCHAR(30) NULL,
  alt_phone VARCHAR(30) NULL,
  address VARCHAR(255) NULL,
  city VARCHAR(80) NULL,
  state VARCHAR(80) NULL,
  pincode VARCHAR(12) NULL,
  customer_type VARCHAR(30) NULL,
  source VARCHAR(40) NULL,
  monthly_bill DECIMAL(12,2) NULL,
  sanctioned_load_kw DECIMAL(8,2) NULL,
  roof_type VARCHAR(40) NULL,
  roof_area_sqft DECIMAL(10,2) NULL,
  system_size_kw DECIMAL(8,2) NULL,
  system_type VARCHAR(20) NULL,
  estimated_value DECIMAL(14,2) NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'New',
  priority VARCHAR(10) NULL,
  assigned_to INT UNSIGNED NULL,
  next_follow_up DATE NULL,
  lost_reason VARCHAR(255) NULL,
  customer_id INT UNSIGNED NULL,
  notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_lead_status (status), KEY idx_lead_assigned (assigned_to), KEY idx_lead_follow (next_follow_up)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_no VARCHAR(20) NULL,
  name VARCHAR(150) NOT NULL,
  company VARCHAR(150) NULL,
  email VARCHAR(160) NULL,
  phone VARCHAR(30) NULL,
  alt_phone VARCHAR(30) NULL,
  address VARCHAR(255) NULL,
  city VARCHAR(80) NULL,
  state VARCHAR(80) NULL,
  pincode VARCHAR(12) NULL,
  customer_type VARCHAR(30) NULL,
  tax_no VARCHAR(40) NULL,
  consumer_no VARCHAR(60) NULL,
  utility_company VARCHAR(120) NULL,
  lead_id INT UNSIGNED NULL,
  notes TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_surveys (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  survey_no VARCHAR(20) NULL,
  lead_id INT UNSIGNED NULL,
  customer_id INT UNSIGNED NULL,
  survey_date DATE NULL,
  surveyor_id INT UNSIGNED NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'Scheduled',
  site_address VARCHAR(255) NULL,
  roof_type VARCHAR(40) NULL,
  roof_area_sqft DECIMAL(10,2) NULL,
  shadow_free_area_sqft DECIMAL(10,2) NULL,
  orientation VARCHAR(20) NULL,
  tilt_deg DECIMAL(5,2) NULL,
  shading VARCHAR(20) NULL,
  structure_type VARCHAR(40) NULL,
  floors INT NULL,
  sanctioned_load_kw DECIMAL(8,2) NULL,
  phase VARCHAR(20) NULL,
  meter_type VARCHAR(30) NULL,
  avg_monthly_units DECIMAL(10,2) NULL,
  avg_monthly_bill DECIMAL(12,2) NULL,
  recommended_kw DECIMAL(8,2) NULL,
  latitude VARCHAR(20) NULL,
  longitude VARCHAR(20) NULL,
  notes TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_survey_lead (lead_id), KEY idx_survey_cust (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS suppliers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  contact_person VARCHAR(120) NULL,
  email VARCHAR(160) NULL,
  phone VARCHAR(30) NULL,
  address VARCHAR(255) NULL,
  city VARCHAR(80) NULL,
  tax_no VARCHAR(40) NULL,
  supplies VARCHAR(255) NULL,
  notes TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS products (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sku VARCHAR(40) NULL,
  name VARCHAR(180) NOT NULL,
  category VARCHAR(40) NULL,
  brand VARCHAR(80) NULL,
  model VARCHAR(80) NULL,
  unit VARCHAR(20) NULL DEFAULT 'Nos',
  capacity_w DECIMAL(10,2) NULL,
  purchase_price DECIMAL(14,2) NULL DEFAULT 0,
  sale_price DECIMAL(14,2) NULL DEFAULT 0,
  tax_rate DECIMAL(5,2) NULL DEFAULT 0,
  hsn_code VARCHAR(20) NULL,
  warranty_years INT NULL,
  stock_qty DECIMAL(12,2) NOT NULL DEFAULT 0,
  reorder_level DECIMAL(12,2) NULL DEFAULT 0,
  supplier_id INT UNSIGNED NULL,
  is_active VARCHAR(5) NOT NULL DEFAULT 'Yes',
  description TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_movements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  product_id INT UNSIGNED NOT NULL,
  movement_type VARCHAR(20) NOT NULL,
  qty DECIMAL(12,2) NOT NULL,
  movement_date DATE NULL,
  supplier_id INT UNSIGNED NULL,
  project_id INT UNSIGNED NULL,
  reference VARCHAR(80) NULL,
  unit_cost DECIMAL(14,2) NULL,
  notes TEXT NULL,
  user_id INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_sm_product (product_id), KEY idx_sm_project (project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quotes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  quote_no VARCHAR(20) NULL,
  title VARCHAR(180) NOT NULL,
  lead_id INT UNSIGNED NULL,
  customer_id INT UNSIGNED NULL,
  quote_date DATE NULL,
  valid_until DATE NULL,
  system_size_kw DECIMAL(8,2) NULL,
  system_type VARCHAR(20) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'Draft',
  subtotal DECIMAL(14,2) NOT NULL DEFAULT 0,
  discount DECIMAL(14,2) NOT NULL DEFAULT 0,
  tax_total DECIMAL(14,2) NOT NULL DEFAULT 0,
  total DECIMAL(14,2) NOT NULL DEFAULT 0,
  subsidy_amount DECIMAL(14,2) NULL,
  terms TEXT NULL,
  notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_quote_lead (lead_id), KEY idx_quote_cust (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quote_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  parent_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NULL,
  description VARCHAR(255) NOT NULL,
  qty DECIMAL(12,2) NOT NULL DEFAULT 1,
  unit VARCHAR(20) NULL,
  unit_price DECIMAL(14,2) NOT NULL DEFAULT 0,
  tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
  line_total DECIMAL(14,2) NOT NULL DEFAULT 0,
  KEY idx_qi_parent (parent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS projects (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_no VARCHAR(20) NULL,
  name VARCHAR(180) NOT NULL,
  customer_id INT UNSIGNED NULL,
  quote_id INT UNSIGNED NULL,
  system_size_kw DECIMAL(8,2) NULL,
  system_type VARCHAR(20) NULL,
  contract_value DECIMAL(14,2) NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'Planning',
  manager_id INT UNSIGNED NULL,
  installer_id INT UNSIGNED NULL,
  start_date DATE NULL,
  target_date DATE NULL,
  completion_date DATE NULL,
  address VARCHAR(255) NULL,
  city VARCHAR(80) NULL,
  panel_details VARCHAR(180) NULL,
  panel_count INT NULL,
  inverter_details VARCHAR(180) NULL,
  battery_details VARCHAR(180) NULL,
  structure_details VARCHAR(180) NULL,
  notes TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_proj_cust (customer_id), KEY idx_proj_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS project_milestones (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  status VARCHAR(20) NOT NULL DEFAULT 'Pending',
  due_date DATE NULL,
  done_date DATE NULL,
  KEY idx_ms_project (project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS applications (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id INT UNSIGNED NULL,
  customer_id INT UNSIGNED NULL,
  app_type VARCHAR(40) NOT NULL,
  application_no VARCHAR(80) NULL,
  authority VARCHAR(150) NULL,
  applied_date DATE NULL,
  approval_date DATE NULL,
  amount DECIMAL(14,2) NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'To Apply',
  notes TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_app_project (project_id), KEY idx_app_cust (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoices (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_no VARCHAR(20) NULL,
  title VARCHAR(180) NOT NULL,
  customer_id INT UNSIGNED NULL,
  project_id INT UNSIGNED NULL,
  invoice_date DATE NULL,
  due_date DATE NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'Draft',
  subtotal DECIMAL(14,2) NOT NULL DEFAULT 0,
  discount DECIMAL(14,2) NOT NULL DEFAULT 0,
  tax_total DECIMAL(14,2) NOT NULL DEFAULT 0,
  total DECIMAL(14,2) NOT NULL DEFAULT 0,
  amount_paid DECIMAL(14,2) NOT NULL DEFAULT 0,
  terms TEXT NULL,
  notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_inv_cust (customer_id), KEY idx_inv_project (project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoice_items (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  parent_id INT UNSIGNED NOT NULL,
  product_id INT UNSIGNED NULL,
  description VARCHAR(255) NOT NULL,
  qty DECIMAL(12,2) NOT NULL DEFAULT 1,
  unit VARCHAR(20) NULL,
  unit_price DECIMAL(14,2) NOT NULL DEFAULT 0,
  tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
  line_total DECIMAL(14,2) NOT NULL DEFAULT 0,
  KEY idx_ii_parent (parent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS payments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  receipt_no VARCHAR(20) NULL,
  invoice_id INT UNSIGNED NULL,
  customer_id INT UNSIGNED NULL,
  payment_date DATE NULL,
  amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  method VARCHAR(30) NULL,
  reference VARCHAR(100) NULL,
  notes TEXT NULL,
  received_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pay_invoice (invoice_id), KEY idx_pay_cust (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS expenses (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  expense_date DATE NULL,
  category VARCHAR(40) NULL,
  description VARCHAR(255) NOT NULL,
  project_id INT UNSIGNED NULL,
  supplier_id INT UNSIGNED NULL,
  amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  method VARCHAR(30) NULL,
  reference VARCHAR(100) NULL,
  notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_exp_project (project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tickets (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_no VARCHAR(20) NULL,
  subject VARCHAR(200) NOT NULL,
  customer_id INT UNSIGNED NULL,
  project_id INT UNSIGNED NULL,
  category VARCHAR(40) NULL,
  priority VARCHAR(10) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'Open',
  assigned_to INT UNSIGNED NULL,
  opened_date DATE NULL,
  visit_date DATE NULL,
  resolved_date DATE NULL,
  description TEXT NULL,
  resolution TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_tk_cust (customer_id), KEY idx_tk_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS amc_contracts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  contract_no VARCHAR(20) NULL,
  customer_id INT UNSIGNED NULL,
  project_id INT UNSIGNED NULL,
  plan_name VARCHAR(120) NOT NULL,
  start_date DATE NULL,
  end_date DATE NULL,
  amount DECIMAL(14,2) NULL,
  visits_per_year INT NULL,
  next_visit_date DATE NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'Active',
  notes TEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_amc_cust (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tasks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(200) NOT NULL,
  related_type VARCHAR(30) NULL,
  related_id INT UNSIGNED NULL,
  due_date DATE NULL,
  priority VARCHAR(10) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'Open',
  assigned_to INT UNSIGNED NULL,
  notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_task_rel (related_type, related_id), KEY idx_task_assigned (assigned_to)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS interactions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  entity_type VARCHAR(30) NOT NULL,
  entity_id INT UNSIGNED NOT NULL,
  itype VARCHAR(20) NOT NULL DEFAULT 'Note',
  body TEXT NOT NULL,
  user_id INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_int_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  entity_type VARCHAR(30) NOT NULL,
  entity_id INT UNSIGNED NOT NULL,
  title VARCHAR(180) NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  stored_name VARCHAR(255) NOT NULL,
  file_size INT UNSIGNED NOT NULL DEFAULT 0,
  uploaded_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_doc_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity_logs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  action VARCHAR(120) NOT NULL,
  entity_type VARCHAR(30) NULL,
  entity_id INT UNSIGNED NULL,
  details VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_log_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ---------- Built-in roles (their permissions are filled in by the app on first sign-in) ----------
INSERT IGNORE INTO roles (id, name, description, is_system) VALUES
(1, 'Administrator', 'Full access to everything. This role cannot be changed.', 1),
(2, 'Manager', 'Runs sales and operations. Sees every record and can delete.', 0),
(3, 'Sales', 'Works their own leads, surveys and quotations.', 0),
(4, 'Technician', 'Surveys, installations and service work assigned to them.', 0),
(5, 'Accounts', 'Invoices, payments, expenses and inventory.', 0);

-- ---------- Default administrator (password: Admin@123) ----------
INSERT INTO users (name, email, password_hash, role_id, is_active)
SELECT 'Administrator', 'admin@solarcrm.com', '$2y$10$HZCRjGosK1nBngzwUwMF9.lfryISZkMgAcHHHxWXVYgJ98T5UCOOy', 1, 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM users);

-- ---------- Default settings ----------
INSERT IGNORE INTO settings (skey, svalue) VALUES
('company_name', 'Your Solar Company'),
('company_address', 'Street address, City, State - PIN'),
('company_phone', ''),
('company_email', ''),
('company_website', ''),
('company_tax_no', ''),
('bank_details', ''),
('currency', '₹'),
('default_tax_rate', '12'),
('tariff_per_unit', '8'),
('units_per_kw_day', '4'),
('cost_per_kw', '55000'),
('sqft_per_kw', '100'),
('panel_watt', '540'),
('quote_terms', '1. Prices are valid until the date mentioned on this quotation.\n2. Payment: 40% advance, 50% before material dispatch, 10% after commissioning.\n3. Installation within 3-4 weeks from the date of advance payment.\n4. Net metering and subsidy approvals are subject to utility / government processing times.\n5. Warranty as per manufacturer terms.'),
('invoice_terms', 'Payment is due by the due date mentioned above. Please quote the invoice number with your payment.');

-- ---------- Starter product catalogue (edit or delete freely) ----------
INSERT INTO products (sku, name, category, brand, unit, capacity_w, purchase_price, sale_price, tax_rate, warranty_years, stock_qty, reorder_level)
SELECT * FROM (
  SELECT 'PNL-540-MONO' a, 'Mono PERC Solar Panel 540W' b, 'Solar Panel' c, 'Generic' d, 'Nos' e, 540 f, 11500 g, 13500 h, 12 i, 25 j, 0 k, 20 l UNION ALL
  SELECT 'PNL-550-TOPCON', 'TOPCon Bifacial Solar Panel 550W', 'Solar Panel', 'Generic', 'Nos', 550, 13000, 15500, 12, 30, 0, 20 UNION ALL
  SELECT 'INV-3K-ONGRID', 'On-Grid String Inverter 3kW', 'Inverter', 'Generic', 'Nos', 3000, 22000, 27000, 12, 8, 0, 3 UNION ALL
  SELECT 'INV-5K-ONGRID', 'On-Grid String Inverter 5kW', 'Inverter', 'Generic', 'Nos', 5000, 34000, 41000, 12, 8, 0, 3 UNION ALL
  SELECT 'INV-5K-HYBRID', 'Hybrid Inverter 5kW', 'Inverter', 'Generic', 'Nos', 5000, 62000, 74000, 12, 5, 0, 2 UNION ALL
  SELECT 'BAT-LFP-5KWH', 'Lithium (LFP) Battery 5kWh', 'Battery', 'Generic', 'Nos', NULL, 95000, 115000, 18, 10, 0, 2 UNION ALL
  SELECT 'STR-GI-KW', 'GI Mounting Structure (per kW)', 'Mounting Structure', 'Generic', 'kW', NULL, 3800, 5000, 18, 5, 0, 10 UNION ALL
  SELECT 'CBL-DC-4SQ', 'DC Solar Cable 4 sq mm', 'Cables', 'Generic', 'Mtr', NULL, 42, 60, 18, 1, 0, 200 UNION ALL
  SELECT 'ACDB-1PH', 'ACDB Single Phase', 'Balance of System', 'Generic', 'Nos', NULL, 1800, 2600, 18, 1, 0, 5 UNION ALL
  SELECT 'DCDB-1IN1OUT', 'DCDB 1-in 1-out with SPD', 'Balance of System', 'Generic', 'Nos', NULL, 2200, 3200, 18, 1, 0, 5 UNION ALL
  SELECT 'EARTH-KIT', 'Earthing Kit with Lightning Arrestor', 'Balance of System', 'Generic', 'Set', NULL, 4500, 6500, 18, 1, 0, 5 UNION ALL
  SELECT 'SRV-INSTALL-KW', 'Installation and Commissioning (per kW)', 'Service', NULL, 'kW', NULL, 2500, 5000, 18, NULL, 0, 0 UNION ALL
  SELECT 'SRV-NETMETER', 'Net Metering Liaison and Documentation', 'Service', NULL, 'Job', NULL, 3000, 8000, 18, NULL, 0, 0
) seed WHERE NOT EXISTS (SELECT 1 FROM products);
