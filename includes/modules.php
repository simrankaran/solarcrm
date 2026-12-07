<?php
/**
 * Module definitions. Every list / form / detail screen is generated from this file.
 * To add a field: add the column in MySQL (phpMyAdmin) and add one line here.
 *
 * Field: F(label, type, extra)
 *   types: text, email, tel, number, money, date, select, textarea, fk, password
 *   extra: req (required), opts (select options), fk [table, label SQL, module], full (full-width),
 *          def (default), hide (not editable in the form), help
 */
function F(string $label, string $type = 'text', array $extra = []): array
{
    return ['label' => $label, 'type' => $type] + $extra;
}
/** Linked-record targets: module => [table, SQL expression used as its label]. */
function fk_map(): array
{
    return [
        'users' => ['users', 'name'],
        'roles' => ['roles', 'name'],
        'leads' => ['leads', "CONCAT(name, IF(lead_no IS NULL, '', CONCAT(' · ', lead_no)))"],
        'customers' => ['customers', "CONCAT(name, IF(company IS NULL OR company = '', '', CONCAT(' · ', company)))"],
        'projects' => ['projects', "CONCAT(COALESCE(project_no, ''), ' · ', name)"],
        'products' => ['products', "CONCAT(name, IF(sku IS NULL OR sku = '', '', CONCAT(' [', sku, ']')))"],
        'suppliers' => ['suppliers', 'name'],
        'quotes' => ['quotes', "CONCAT(COALESCE(quote_no, ''), ' · ', title)"],
        'invoices' => ['invoices', "CONCAT(COALESCE(invoice_no, ''), ' · ', title)"],
    ];
}
function FK(string $label, string $module, array $extra = []): array
{
    $m = fk_map()[$module];
    return ['label' => $label, 'type' => 'fk', 'fk' => [$m[0], $m[1], $module]] + $extra;
}

const LEAD_STATUSES = ['New', 'Contacted', 'Qualified', 'Site Survey', 'Proposal Sent', 'Negotiation', 'Won', 'Lost'];
const PROJECT_STATUSES = ['Planning', 'Design', 'Permitting', 'Procurement', 'Installation', 'Inspection', 'Net Metering', 'Commissioned', 'Completed', 'On Hold', 'Cancelled'];
const DEFAULT_MILESTONES = [
    'Site survey and feasibility', 'System design and engineering', 'Agreement signed and advance received',
    'Utility / net-metering application', 'Material procurement', 'Mounting structure installation',
    'Panel and inverter installation', 'Electrical wiring and earthing', 'Testing and inspection',
    'Net meter installation', 'Commissioning and handover', 'Subsidy claim submitted',
];
const CUSTOMER_TYPES = ['Residential', 'Commercial', 'Industrial', 'Agricultural', 'Institutional', 'Housing Society'];
const SYSTEM_TYPES = ['On-Grid', 'Off-Grid', 'Hybrid'];
const ROOF_TYPES = ['RCC Flat', 'Metal Sheet', 'Tiled / Sloped', 'Asbestos', 'Ground Mount', 'Carport', 'Other'];
const PRIORITIES = ['Low', 'Medium', 'High', 'Urgent'];
const PAY_METHODS = ['Bank Transfer', 'UPI', 'Cash', 'Cheque', 'Card', 'Loan / Finance', 'Other'];
/** Document types, chosen when a file is uploaded (used for checklists and AI document checks). */
const DOC_TYPES = [
    'Electricity bill', 'ID / KYC proof', 'Property / ownership proof', 'Site photos', 'Site survey report', 'Signed agreement',
    'Quotation / proposal', 'Net-metering application', 'Subsidy application', 'Load sanction / feasibility', 'Inspection certificate',
    'Commissioning report', 'Warranty certificate', 'Handover / completion certificate', 'Invoice / receipt', 'Purchase bill', 'Other',
];
/** Project document checklist: document type => project stage from which it is required. */
const PROJECT_DOC_RULES = [
    'Electricity bill' => 'Design',
    'ID / KYC proof' => 'Design',
    'Site survey report' => 'Design',
    'Signed agreement' => 'Permitting',
    'Net-metering application' => 'Installation',
    'Inspection certificate' => 'Net Metering',
    'Commissioning report' => 'Commissioned',
    'Warranty certificate' => 'Completed',
];

function modules(): array
{
    static $m = null;
    if ($m !== null) return $m;

    $address = [
        'address' => F('Address', 'text', ['full' => 1]),
        'city' => F('City'),
        'state' => F('State'),
        'pincode' => F('PIN / ZIP code'),
    ];

    $m = [
        /* ======================= SALES ======================= */
        'leads' => [
            'title' => 'Leads', 'singular' => 'Lead', 'table' => 'leads', 'icon' => 'target', 'group' => 'Sales',
            'owner' => ['assigned_to', 'created_by'], 'auto' => ['lead_no', 'LD'], 'name' => 'name', 'timeline' => 1,
            'search' => ['name', 'company', 'phone', 'email', 'city', 'lead_no'],
            'filters' => ['status', 'source', 'customer_type', 'assigned_to'],
            'list' => ['lead_no', 'name', 'phone', 'city', 'system_size_kw', 'estimated_value', 'status', 'assigned_to', 'next_follow_up'],
            'stamp' => 'created_by',
            'fields' => [
                'lead_no' => F('Lead #', 'text', ['hide' => 1]),
                'name' => F('Contact name', 'text', ['req' => 1]),
                'company' => F('Company / organisation'),
                'phone' => F('Phone', 'tel'),
                'alt_phone' => F('Alternate phone', 'tel'),
                'email' => F('Email', 'email'),
                'customer_type' => F('Customer type', 'select', ['opts' => CUSTOMER_TYPES, 'def' => 'Residential']),
            ] + $address + [
                'source' => F('Lead source', 'select', ['opts' => ['Website', 'Referral', 'Walk-in', 'Phone Call', 'Facebook / Instagram', 'Google Ads', 'WhatsApp', 'Channel Partner', 'Exhibition', 'Cold Call', 'Other']]),
                'status' => F('Stage', 'select', ['opts' => LEAD_STATUSES, 'req' => 1, 'def' => 'New']),
                'priority' => F('Lead temperature', 'select', ['opts' => ['Hot', 'Warm', 'Cold']]),
                'assigned_to' => FK('Assigned to', 'users'),
                'next_follow_up' => F('Next follow-up', 'date'),
                'monthly_bill' => F('Avg. monthly electricity bill', 'money'),
                'sanctioned_load_kw' => F('Sanctioned load (kW)', 'number'),
                'roof_type' => F('Roof type', 'select', ['opts' => ROOF_TYPES]),
                'roof_area_sqft' => F('Roof area (sq ft)', 'number'),
                'system_size_kw' => F('Proposed system size (kW)', 'number'),
                'system_type' => F('System type', 'select', ['opts' => SYSTEM_TYPES]),
                'estimated_value' => F('Estimated deal value', 'money'),
                'expected_close' => F('Expected close date', 'date', ['help' => 'Used for the weighted sales forecast.']),
                'closed_at' => F('Closed on', 'text', ['hide' => 1]),
                'lost_reason' => F('Lost reason (if lost)', 'text', ['full' => 1]),
                'customer_id' => FK('Converted customer', 'customers', ['hide' => 1]),
                'notes' => F('Notes', 'textarea'),
            ],
            'related' => [['surveys', 'lead_id', 'Site surveys'], ['quotes', 'lead_id', 'Quotations']],
        ],
        'customers' => [
            'title' => 'Customers', 'singular' => 'Customer', 'table' => 'customers', 'icon' => 'users', 'group' => 'Sales',
            'auto' => ['customer_no', 'CU'], 'name' => 'name', 'timeline' => 1,
            'search' => ['name', 'company', 'phone', 'email', 'city', 'customer_no'],
            'filters' => ['customer_type'],
            'list' => ['customer_no', 'name', 'company', 'phone', 'city', 'customer_type'],
            'fields' => [
                'customer_no' => F('Customer #', 'text', ['hide' => 1]),
                'name' => F('Customer name', 'text', ['req' => 1]),
                'company' => F('Company / organisation'),
                'phone' => F('Phone', 'tel'),
                'alt_phone' => F('Alternate phone', 'tel'),
                'email' => F('Email', 'email'),
                'customer_type' => F('Customer type', 'select', ['opts' => CUSTOMER_TYPES, 'def' => 'Residential']),
            ] + $address + [
                'tax_no' => F('GSTIN / Tax number', 'text', ['encrypt' => 1]),
                'consumer_no' => F('Electricity consumer number', 'text', ['encrypt' => 1]),
                'utility_company' => F('Utility / DISCOM'),
                'lead_id' => FK('Source lead', 'leads', ['hide' => 1]),
                'notes' => F('Notes', 'textarea'),
            ],
            'related' => [
                ['projects', 'customer_id', 'Projects'], ['quotes', 'customer_id', 'Quotations'], ['invoices', 'customer_id', 'Invoices'],
                ['payments', 'customer_id', 'Payments'], ['tickets', 'customer_id', 'Service tickets'], ['amc', 'customer_id', 'AMC contracts'],
                ['surveys', 'customer_id', 'Site surveys'], ['applications', 'customer_id', 'Permits and subsidy'],
            ],
        ],
        'surveys' => [
            'title' => 'Site Surveys', 'singular' => 'Site Survey', 'table' => 'site_surveys', 'icon' => 'clipboard', 'group' => 'Sales',
            'owner' => ['surveyor_id'], 'auto' => ['survey_no', 'SV'], 'name' => 'survey_no', 'timeline' => 1,
            'search' => ['survey_no', 'site_address'],
            'filters' => ['status', 'surveyor_id'],
            'list' => ['survey_no', 'lead_id', 'customer_id', 'survey_date', 'surveyor_id', 'recommended_kw', 'status'],
            'fields' => [
                'survey_no' => F('Survey #', 'text', ['hide' => 1]),
                'lead_id' => FK('Lead', 'leads'),
                'customer_id' => FK('Customer', 'customers'),
                'survey_date' => F('Survey date', 'date', ['def' => 'today']),
                'surveyor_id' => FK('Surveyor', 'users'),
                'status' => F('Status', 'select', ['opts' => ['Scheduled', 'Completed', 'Cancelled'], 'req' => 1, 'def' => 'Scheduled']),
                'site_address' => F('Site address', 'text', ['full' => 1]),
                'roof_type' => F('Roof type', 'select', ['opts' => ROOF_TYPES]),
                'structure_type' => F('Recommended structure', 'select', ['opts' => ['Standard (low height)', 'Elevated', 'Ballasted', 'Tin-shed clamp', 'Ground mount', 'Custom']]),
                'roof_area_sqft' => F('Total roof area (sq ft)', 'number'),
                'shadow_free_area_sqft' => F('Shadow-free area (sq ft)', 'number'),
                'orientation' => F('Roof orientation', 'select', ['opts' => ['South', 'South-East', 'South-West', 'East', 'West', 'East-West', 'North']]),
                'tilt_deg' => F('Tilt angle (degrees)', 'number'),
                'shading' => F('Shading', 'select', ['opts' => ['None', 'Minor', 'Moderate', 'Heavy']]),
                'floors' => F('Number of floors', 'number'),
                'sanctioned_load_kw' => F('Sanctioned load (kW)', 'number'),
                'phase' => F('Connection phase', 'select', ['opts' => ['Single Phase', 'Three Phase']]),
                'meter_type' => F('Existing meter type', 'select', ['opts' => ['Conventional', 'Smart', 'Prepaid', 'Net Meter']]),
                'avg_monthly_units' => F('Avg. monthly consumption (kWh)', 'number'),
                'avg_monthly_bill' => F('Avg. monthly bill', 'money'),
                'recommended_kw' => F('Recommended system size (kW)', 'number'),
                'latitude' => F('Latitude'),
                'longitude' => F('Longitude'),
                'notes' => F('Observations / notes', 'textarea'),
            ],
        ],
        'quotes' => [
            'title' => 'Quotations', 'singular' => 'Quotation', 'table' => 'quotes', 'icon' => 'file', 'group' => 'Sales',
            'owner' => ['created_by'], 'auto' => ['quote_no', 'QT'], 'name' => 'quote_no', 'timeline' => 1,
            'items' => 'quote_items', 'stamp' => 'created_by',
            'search' => ['quote_no', 'title'],
            'filters' => ['status', 'customer_id'],
            'list' => ['quote_no', 'title', 'customer_id', 'lead_id', 'quote_date', 'system_size_kw', 'total', 'status'],
            'fields' => [
                'quote_no' => F('Quotation #', 'text', ['hide' => 1]),
                'title' => F('Title', 'text', ['req' => 1, 'full' => 1, 'help' => 'e.g. 5 kW On-Grid Rooftop Solar System']),
                'customer_id' => FK('Customer', 'customers'),
                'lead_id' => FK('Lead', 'leads'),
                'quote_date' => F('Quotation date', 'date', ['def' => 'today']),
                'valid_until' => F('Valid until', 'date', ['def' => '+15 days']),
                'system_size_kw' => F('System size (kW)', 'number'),
                'system_type' => F('System type', 'select', ['opts' => SYSTEM_TYPES]),
                'status' => F('Status', 'select', ['opts' => ['Draft', 'Sent', 'Accepted', 'Declined', 'Expired'], 'req' => 1, 'def' => 'Draft']),
                'subsidy_amount' => F('Expected subsidy (shown on quote)', 'money'),
                'subtotal' => F('Subtotal', 'money', ['hide' => 1]),
                'discount' => F('Discount', 'money', ['hide' => 1]),
                'tax_total' => F('Tax', 'money', ['hide' => 1]),
                'total' => F('Grand total', 'money', ['hide' => 1]),
                'terms' => F('Terms and conditions', 'textarea', ['def' => 'setting:quote_terms']),
                'notes' => F('Internal notes', 'textarea'),
            ],
        ],

        /* ======================= OPERATIONS ======================= */
        'projects' => [
            'title' => 'Projects', 'singular' => 'Project', 'table' => 'projects', 'icon' => 'sun', 'group' => 'Operations',
            'owner' => ['manager_id', 'installer_id'], 'auto' => ['project_no', 'PR'], 'name' => 'name', 'timeline' => 1,
            'search' => ['project_no', 'name', 'address', 'city'],
            'filters' => ['status', 'system_type', 'manager_id'],
            'list' => ['project_no', 'name', 'customer_id', 'system_size_kw', 'contract_value', 'status', 'target_date'],
            'fields' => [
                'project_no' => F('Project #', 'text', ['hide' => 1]),
                'name' => F('Project name', 'text', ['req' => 1, 'full' => 1]),
                'customer_id' => FK('Customer', 'customers', ['req' => 1]),
                'quote_id' => FK('Quotation', 'quotes'),
                'status' => F('Project stage', 'select', ['opts' => PROJECT_STATUSES, 'req' => 1, 'def' => 'Planning']),
                'system_size_kw' => F('System size (kW)', 'number'),
                'system_type' => F('System type', 'select', ['opts' => SYSTEM_TYPES]),
                'contract_value' => F('Contract value', 'money'),
                'manager_id' => FK('Project manager', 'users'),
                'installer_id' => FK('Installation lead', 'users'),
                'start_date' => F('Start date', 'date'),
                'target_date' => F('Target completion', 'date'),
                'completion_date' => F('Commissioned on', 'date'),
                'address' => F('Installation address', 'text', ['full' => 1]),
                'city' => F('City'),
                'panel_details' => F('Panels (brand / model / wattage)'),
                'panel_count' => F('Number of panels', 'number'),
                'inverter_details' => F('Inverter (brand / model)'),
                'battery_details' => F('Battery (if any)'),
                'structure_details' => F('Mounting structure'),
                'notes' => F('Notes', 'textarea'),
            ],
            'related' => [
                ['applications', 'project_id', 'Permits, net metering and subsidy'], ['stock', 'project_id', 'Material issued'],
                ['invoices', 'project_id', 'Invoices'], ['expenses', 'project_id', 'Expenses'], ['tickets', 'project_id', 'Service tickets'],
            ],
        ],
        'applications' => [
            'title' => 'Permits & Subsidy', 'singular' => 'Application', 'table' => 'applications', 'icon' => 'stamp', 'group' => 'Operations',
            'name' => 'app_type', 'timeline' => 1,
            'search' => ['application_no', 'authority'],
            'filters' => ['app_type', 'status'],
            'list' => ['app_type', 'project_id', 'customer_id', 'application_no', 'applied_date', 'amount', 'status'],
            'fields' => [
                'app_type' => F('Application type', 'select', ['req' => 1, 'opts' => ['Net Metering', 'Government Subsidy', 'Utility Feasibility / Load Sanction', 'Electrical Inspector Approval', 'Building Permit', 'Bank Loan / Finance', 'Other']]),
                'status' => F('Status', 'select', ['req' => 1, 'def' => 'To Apply', 'opts' => ['To Apply', 'Submitted', 'Under Review', 'Query Raised', 'Approved', 'Rejected', 'Disbursed']]),
                'project_id' => FK('Project', 'projects'),
                'customer_id' => FK('Customer', 'customers'),
                'application_no' => F('Application / reference number'),
                'authority' => F('Authority / utility / bank'),
                'applied_date' => F('Applied on', 'date'),
                'approval_date' => F('Approved on', 'date'),
                'amount' => F('Amount (subsidy / loan / fee)', 'money'),
                'notes' => F('Notes', 'textarea'),
            ],
        ],
        'tasks' => [
            'title' => 'Tasks', 'singular' => 'Task', 'table' => 'tasks', 'icon' => 'check', 'group' => 'Operations',
            'owner' => ['assigned_to', 'created_by'], 'name' => 'title', 'stamp' => 'created_by',
            'search' => ['title'],
            'filters' => ['status', 'priority', 'assigned_to'],
            'list' => ['title', 'related_type', 'due_date', 'priority', 'assigned_to', 'status'],
            'fields' => [
                'title' => F('Task', 'text', ['req' => 1, 'full' => 1]),
                'due_date' => F('Due date', 'date'),
                'priority' => F('Priority', 'select', ['opts' => PRIORITIES, 'def' => 'Medium']),
                'status' => F('Status', 'select', ['opts' => ['Open', 'In Progress', 'Completed'], 'req' => 1, 'def' => 'Open']),
                'assigned_to' => FK('Assigned to', 'users', ['def' => 'me']),
                'related_type' => F('Related to', 'select', ['opts' => ['Lead', 'Customer', 'Site Survey', 'Quotation', 'Project', 'Application', 'Invoice', 'Ticket', 'AMC Contract']]),
                'related_id' => F('Related record ID', 'number', ['help' => 'Filled automatically when a task is added from a record page.']),
                'notes' => F('Notes', 'textarea'),
            ],
        ],

        /* ======================= INVENTORY ======================= */
        'products' => [
            'title' => 'Products', 'singular' => 'Product', 'table' => 'products', 'icon' => 'box', 'group' => 'Inventory',
            'name' => 'name',
            'search' => ['name', 'sku', 'brand', 'model'],
            'filters' => ['category', 'is_active'],
            'list' => ['sku', 'name', 'category', 'brand', 'sale_price', 'stock_qty', 'reorder_level', 'is_active'],
            'fields' => [
                'name' => F('Product / service name', 'text', ['req' => 1, 'full' => 1]),
                'sku' => F('SKU / item code'),
                'category' => F('Category', 'select', ['opts' => ['Solar Panel', 'Inverter', 'Battery', 'Mounting Structure', 'Cables', 'Balance of System', 'Monitoring', 'Solar Water Heater', 'Solar Pump', 'Service', 'Other']]),
                'brand' => F('Brand'),
                'model' => F('Model'),
                'unit' => F('Unit', 'select', ['opts' => ['Nos', 'kW', 'Wp', 'Mtr', 'Set', 'Kg', 'Job', 'Ltr'], 'def' => 'Nos']),
                'capacity_w' => F('Capacity (W)', 'number'),
                'purchase_price' => F('Purchase price', 'money', ['perm' => 'costs']),
                'sale_price' => F('Selling price', 'money'),
                'tax_rate' => F('Tax rate (%)', 'number', ['def' => 'setting:default_tax_rate']),
                'hsn_code' => F('HSN / SAC code'),
                'warranty_years' => F('Warranty (years)', 'number'),
                'stock_qty' => F('Stock in hand', 'number', ['hide' => 1]),
                'reorder_level' => F('Reorder level', 'number'),
                'supplier_id' => FK('Preferred supplier', 'suppliers'),
                'is_active' => F('Active', 'select', ['opts' => ['Yes', 'No'], 'def' => 'Yes', 'req' => 1]),
                'description' => F('Description', 'textarea'),
            ],
            'related' => [['stock', 'product_id', 'Stock movements']],
        ],
        'stock' => [
            'title' => 'Stock Movements', 'singular' => 'Stock Movement', 'table' => 'stock_movements', 'icon' => 'swap', 'group' => 'Inventory',
            'owner' => ['user_id'], 'name' => 'reference', 'noedit' => 1, 'stamp' => 'user_id',
            'search' => ['reference'],
            'filters' => ['movement_type', 'product_id'],
            'list' => ['movement_date', 'product_id', 'movement_type', 'qty', 'project_id', 'supplier_id', 'reference'],
            'fields' => [
                'product_id' => FK('Product', 'products', ['req' => 1]),
                'movement_type' => F('Movement', 'select', ['req' => 1, 'opts' => ['In', 'Out', 'Adjustment'], 'help' => 'In = purchase / return. Out = issued to a project. Adjustment = set a +/- correction.']),
                'qty' => F('Quantity', 'number', ['req' => 1, 'signed' => 1, 'help' => 'For an Adjustment use a negative number to reduce stock.']),
                'movement_date' => F('Date', 'date', ['def' => 'today']),
                'supplier_id' => FK('Supplier (for stock in)', 'suppliers'),
                'project_id' => FK('Project (for stock out)', 'projects'),
                'unit_cost' => F('Unit cost', 'money', ['perm' => 'costs']),
                'reference' => F('Reference (PO / bill / challan no.)'),
                'notes' => F('Notes', 'textarea'),
            ],
        ],
        'suppliers' => [
            'title' => 'Suppliers', 'singular' => 'Supplier', 'table' => 'suppliers', 'icon' => 'truck', 'group' => 'Inventory',
            'name' => 'name',
            'search' => ['name', 'contact_person', 'phone', 'email', 'city', 'supplies'],
            'list' => ['name', 'contact_person', 'phone', 'email', 'city', 'supplies'],
            'fields' => [
                'name' => F('Supplier name', 'text', ['req' => 1]),
                'contact_person' => F('Contact person'),
                'phone' => F('Phone', 'tel'),
                'email' => F('Email', 'email'),
                'address' => F('Address', 'text', ['full' => 1]),
                'city' => F('City'),
                'tax_no' => F('GSTIN / Tax number', 'text', ['encrypt' => 1]),
                'supplies' => F('Supplies (panels, inverters...)'),
                'notes' => F('Notes', 'textarea'),
            ],
            'related' => [['stock', 'supplier_id', 'Stock received'], ['expenses', 'supplier_id', 'Expenses']],
        ],

        /* ======================= FINANCE ======================= */
        'invoices' => [
            'title' => 'Invoices', 'singular' => 'Invoice', 'table' => 'invoices', 'icon' => 'receipt', 'group' => 'Finance',
            'owner' => ['created_by'], 'auto' => ['invoice_no', 'INV'], 'name' => 'invoice_no', 'timeline' => 1,
            'items' => 'invoice_items', 'stamp' => 'created_by',
            'search' => ['invoice_no', 'title'],
            'filters' => ['status', 'customer_id'],
            'list' => ['invoice_no', 'title', 'customer_id', 'invoice_date', 'due_date', 'total', 'amount_paid', 'status'],
            'fields' => [
                'invoice_no' => F('Invoice #', 'text', ['hide' => 1]),
                'title' => F('Title', 'text', ['req' => 1, 'full' => 1, 'help' => 'e.g. Advance for 5 kW rooftop system']),
                'customer_id' => FK('Customer', 'customers', ['req' => 1]),
                'project_id' => FK('Project', 'projects'),
                'invoice_date' => F('Invoice date', 'date', ['def' => 'today']),
                'due_date' => F('Due date', 'date', ['def' => '+7 days']),
                'status' => F('Status', 'select', ['opts' => ['Draft', 'Sent', 'Partially Paid', 'Paid', 'Cancelled'], 'req' => 1, 'def' => 'Draft', 'help' => 'Paid / Partially Paid is set automatically when payments are recorded.']),
                'subtotal' => F('Subtotal', 'money', ['hide' => 1]),
                'discount' => F('Discount', 'money', ['hide' => 1]),
                'tax_total' => F('Tax', 'money', ['hide' => 1]),
                'total' => F('Grand total', 'money', ['hide' => 1]),
                'amount_paid' => F('Amount paid', 'money', ['hide' => 1]),
                'terms' => F('Terms / payment instructions', 'textarea', ['def' => 'setting:invoice_terms']),
                'notes' => F('Internal notes', 'textarea'),
            ],
            'related' => [['payments', 'invoice_id', 'Payments received']],
        ],
        'payments' => [
            'title' => 'Payments', 'singular' => 'Payment', 'table' => 'payments', 'icon' => 'cash', 'group' => 'Finance',
            'owner' => ['received_by'], 'auto' => ['receipt_no', 'RC'], 'name' => 'receipt_no', 'stamp' => 'received_by',
            'search' => ['receipt_no'],
            'filters' => ['method', 'customer_id'],
            'list' => ['receipt_no', 'payment_date', 'customer_id', 'invoice_id', 'amount', 'method', 'reference'],
            'fields' => [
                'receipt_no' => F('Receipt #', 'text', ['hide' => 1]),
                'invoice_id' => FK('Invoice', 'invoices', ['help' => 'The invoice balance and status update automatically.']),
                'customer_id' => FK('Customer', 'customers', ['help' => 'Leave empty to use the customer on the invoice.']),
                'payment_date' => F('Payment date', 'date', ['def' => 'today', 'req' => 1]),
                'amount' => F('Amount received', 'money', ['req' => 1]),
                'method' => F('Payment method', 'select', ['opts' => PAY_METHODS]),
                'reference' => F('Reference / transaction no.', 'text', ['encrypt' => 1]),
                'notes' => F('Notes', 'textarea'),
            ],
        ],
        'expenses' => [
            'title' => 'Expenses', 'singular' => 'Expense', 'table' => 'expenses', 'icon' => 'wallet', 'group' => 'Finance',
            'owner' => ['created_by'], 'name' => 'description', 'stamp' => 'created_by',
            'search' => ['description', 'reference'],
            'filters' => ['category', 'project_id'],
            'list' => ['expense_date', 'description', 'category', 'project_id', 'supplier_id', 'amount', 'method'],
            'fields' => [
                'description' => F('Description', 'text', ['req' => 1, 'full' => 1]),
                'expense_date' => F('Date', 'date', ['def' => 'today', 'req' => 1]),
                'category' => F('Category', 'select', ['opts' => ['Material Purchase', 'Labour', 'Transport', 'Permits and Fees', 'Subcontractor', 'Marketing', 'Salaries', 'Rent and Utilities', 'Tools and Equipment', 'Travel', 'Office', 'Other']]),
                'amount' => F('Amount', 'money', ['req' => 1]),
                'project_id' => FK('Project', 'projects'),
                'supplier_id' => FK('Supplier / vendor', 'suppliers'),
                'method' => F('Paid by', 'select', ['opts' => PAY_METHODS]),
                'reference' => F('Bill / reference no.'),
                'notes' => F('Notes', 'textarea'),
            ],
        ],

        /* ======================= SERVICE ======================= */
        'tickets' => [
            'title' => 'Service Tickets', 'singular' => 'Ticket', 'table' => 'tickets', 'icon' => 'wrench', 'group' => 'Service',
            'owner' => ['assigned_to'], 'auto' => ['ticket_no', 'TK'], 'name' => 'subject', 'timeline' => 1,
            'search' => ['ticket_no', 'subject'],
            'filters' => ['status', 'priority', 'category', 'assigned_to'],
            'list' => ['ticket_no', 'subject', 'customer_id', 'category', 'priority', 'assigned_to', 'opened_date', 'status'],
            'fields' => [
                'ticket_no' => F('Ticket #', 'text', ['hide' => 1]),
                'subject' => F('Subject', 'text', ['req' => 1, 'full' => 1]),
                'customer_id' => FK('Customer', 'customers', ['req' => 1]),
                'project_id' => FK('Project / system', 'projects'),
                'category' => F('Category', 'select', ['opts' => ['Low Generation', 'Inverter Fault', 'Panel Damage', 'Panel Cleaning', 'Wiring / Electrical', 'Net Meter Issue', 'Monitoring / App', 'Battery Issue', 'Warranty Claim', 'Scheduled Maintenance', 'Other']]),
                'priority' => F('Priority', 'select', ['opts' => PRIORITIES, 'def' => 'Medium']),
                'status' => F('Status', 'select', ['opts' => ['Open', 'In Progress', 'On Hold', 'Resolved', 'Closed'], 'req' => 1, 'def' => 'Open']),
                'assigned_to' => FK('Assigned technician', 'users'),
                'opened_date' => F('Opened on', 'date', ['def' => 'today']),
                'visit_date' => F('Site visit date', 'date'),
                'resolved_date' => F('Resolved on', 'date'),
                'description' => F('Problem description', 'textarea'),
                'resolution' => F('Resolution / work done', 'textarea'),
            ],
        ],
        'amc' => [
            'title' => 'AMC Contracts', 'singular' => 'AMC Contract', 'table' => 'amc_contracts', 'icon' => 'shield', 'group' => 'Service',
            'auto' => ['contract_no', 'AMC'], 'name' => 'plan_name', 'timeline' => 1,
            'search' => ['contract_no', 'plan_name'],
            'filters' => ['status'],
            'list' => ['contract_no', 'plan_name', 'customer_id', 'start_date', 'end_date', 'next_visit_date', 'amount', 'status'],
            'fields' => [
                'contract_no' => F('Contract #', 'text', ['hide' => 1]),
                'plan_name' => F('Plan name', 'text', ['req' => 1, 'help' => 'e.g. Annual Maintenance - 4 cleaning visits']),
                'customer_id' => FK('Customer', 'customers', ['req' => 1]),
                'project_id' => FK('Project / system', 'projects'),
                'start_date' => F('Start date', 'date', ['def' => 'today']),
                'end_date' => F('End date', 'date', ['def' => '+1 year']),
                'amount' => F('Contract amount', 'money'),
                'visits_per_year' => F('Visits per year', 'number'),
                'next_visit_date' => F('Next visit date', 'date'),
                'status' => F('Status', 'select', ['opts' => ['Active', 'Expired', 'Cancelled'], 'req' => 1, 'def' => 'Active']),
                'notes' => F('Notes', 'textarea'),
            ],
        ],

        /* ======================= ADMIN ======================= */
        'users' => [
            'title' => 'Users', 'singular' => 'User', 'table' => 'users', 'icon' => 'user', 'group' => 'Admin',
            'name' => 'name',
            'search' => ['name', 'email', 'phone'],
            'filters' => ['role_id', 'is_active'],
            'list' => ['name', 'email', 'phone', 'role_id', 'reports_to', 'is_active', 'last_login'],
            'fields' => [
                'name' => F('Full name', 'text', ['req' => 1]),
                'email' => F('Email (login)', 'email', ['req' => 1]),
                'phone' => F('Phone', 'tel'),
                'role_id' => FK('Role', 'roles', ['req' => 1, 'help' => 'Decides what this person can see and do. Set up roles under Admin → Roles & Permissions.']),
                'reports_to' => FK('Reports to', 'users', ['help' => 'Their manager. A role with "Own + team" access sees the records of everyone who reports to that person.']),
                'is_active' => F('Can sign in', 'select', ['req' => 1, 'def' => '1', 'opts' => ['1', '0'], 'optlabels' => ['1' => 'Yes', '0' => 'No']]),
                'password_hash' => F('Password', 'password', ['help' => 'Minimum 8 characters. Leave empty to keep the current password.']),
                'last_login' => F('Last sign-in', 'text', ['hide' => 1]),
            ],
            'related' => [['users', 'reports_to', 'Direct reports']],
        ],
    ];
    return $m;
}

/**
 * Extra pages (not table modules): key => [title, icon, group, permission].
 * permission: null = everyone; otherwise the permission key that grants it (its own key, or a module's).
 */
function pages(): array
{
    return [
        'dashboard' => ['Dashboard', 'home', 'Workspace', null],
        'calendar' => ['Calendar', 'calendar', 'Workspace', null],
        'pipeline' => ['Sales Pipeline', 'columns', 'Sales', 'leads'],
        'calculator' => ['Solar Calculator', 'calc', 'Sales', 'calculator'],
        'reports' => ['Reports', 'chart', 'Insights', 'reports'],
        'ai' => ['AI Assistant', 'sparkle', 'Insights', 'ai'],
        'ai_insights' => ['AI Insights', 'radar', 'Insights', 'ai_insights'],
        'notifications' => ['Notifications', 'bell', 'Workspace', null],
        'help' => ['Help & Guide', 'book', 'Workspace', null],
        'automations' => ['Automations', 'bolt', 'Admin', 'automations'],
        'integrations' => ['API & Integrations', 'plug', 'Admin', 'integrations'],
        'backups' => ['Backup & Restore', 'database', 'Admin', 'backups'],
        'activity' => ['Audit Log', 'log', 'Admin', 'activity'],
        'roles' => ['Roles & Permissions', 'lock', 'Admin', 'roles'],
        'settings' => ['Settings', 'gear', 'Admin', 'settings'],
    ];
}

/** Module key that owns a "singular" entity label, e.g. "Lead" => "leads". */
function module_by_singular(string $singular): ?string
{
    foreach (modules() as $key => $mod) {
        if ($mod['singular'] === $singular) return $key;
    }
    return null;
}
