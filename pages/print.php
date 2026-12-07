<?php
/* Printable quotation / invoice. Included from index.php with $p (quotes|invoices), $mod and $id. */
$doc = row("SELECT * FROM `{$mod['table']}` WHERE id = ? AND " . scope_sql($p), [$id]);
if (!$doc) {
    http_response_code(404);
    exit('Document not found.');
}
send_security_headers();
audit('Printed / exported ' . strtolower($mod['singular']), $mod['singular'], $id, $doc[$mod['auto'][0]] ?? '', null, 'data');
$isInvoice = $p === 'invoices';
$items = rows("SELECT * FROM `{$mod['items']}` WHERE parent_id = ? ORDER BY id", [$id]);
$cust = $doc['customer_id'] ? row('SELECT * FROM customers WHERE id = ?', [$doc['customer_id']]) : null;
if (!$cust && !$isInvoice && $doc['lead_id']) {
    $cust = row('SELECT * FROM leads WHERE id = ?', [$doc['lead_id']]);
}
$number = $isInvoice ? $doc['invoice_no'] : $doc['quote_no'];
$date = $isInvoice ? $doc['invoice_date'] : $doc['quote_date'];
$preparedBy = $doc['created_by'] ? row('SELECT name, phone, email FROM users WHERE id = ?', [$doc['created_by']]) : null;
$balance = $isInvoice ? (float)$doc['total'] - (float)$doc['amount_paid'] : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(($isInvoice ? 'Invoice ' : 'Quotation ') . $number) ?></title>
    <link rel="stylesheet" href="assets/style.css?v=<?= APP_VERSION ?>">
</head>
<body class="print-body">
<div class="print-bar no-print">
    <a class="btn" href="<?= e(url($p, ['a' => 'view', 'id' => $id])) ?>">← Back</a>
    <button class="btn btn-primary" type="button" data-print>Print / Save as PDF</button>
</div>
<div class="sheet">
    <header class="sheet-head">
        <div>
            <h1><?= e(setting('company_name', APP_NAME)) ?></h1>
            <p><?= nl2br(e(setting('company_address'))) ?></p>
            <p><?= e(implode(' · ', array_filter([setting('company_phone'), setting('company_email'), setting('company_website')]))) ?></p>
            <?php if (setting('company_tax_no')): ?><p>GSTIN / Tax no: <?= e(setting('company_tax_no')) ?></p><?php endif; ?>
        </div>
        <div class="sheet-meta">
            <h2><?= $isInvoice ? 'TAX INVOICE' : 'QUOTATION' ?></h2>
            <table>
                <tr><td>Number</td><td><b><?= e($number) ?></b></td></tr>
                <tr><td>Date</td><td><?= e(fdate($date)) ?></td></tr>
                <?php if ($isInvoice): ?>
                    <tr><td>Due date</td><td><?= e(fdate($doc['due_date'])) ?></td></tr>
                <?php else: ?>
                    <tr><td>Valid until</td><td><?= e(fdate($doc['valid_until'])) ?></td></tr>
                <?php endif; ?>
            </table>
        </div>
    </header>

    <section class="sheet-parties">
        <div>
            <h4><?= $isInvoice ? 'Bill to' : 'Prepared for' ?></h4>
            <?php if ($cust): ?>
                <p><b><?= e($cust['name']) ?></b><?= !empty($cust['company']) ? '<br>' . e($cust['company']) : '' ?></p>
                <p><?= e(implode(', ', array_filter([$cust['address'] ?? '', $cust['city'] ?? '', $cust['state'] ?? '', $cust['pincode'] ?? '']))) ?></p>
                <p><?= e(implode(' · ', array_filter([$cust['phone'] ?? '', $cust['email'] ?? '']))) ?></p>
                <?php if (!empty($cust['tax_no'])): ?><p>GSTIN / Tax no: <?= e(dec($cust['tax_no'])) ?></p><?php endif; ?>
            <?php endif; ?>
        </div>
        <div>
            <h4>Subject</h4>
            <p><b><?= e($doc['title']) ?></b></p>
            <?php if (!$isInvoice && $doc['system_size_kw']): ?><p>System: <?= e(num($doc['system_size_kw'])) ?> kW <?= e($doc['system_type']) ?></p><?php endif; ?>
        </div>
    </section>

    <table class="sheet-items">
        <thead><tr><th>#</th><th>Description</th><th class="num">Qty</th><th>Unit</th><th class="num">Rate</th><th class="num">Tax %</th><th class="num">Amount</th></tr></thead>
        <tbody>
        <?php foreach ($items as $i => $it): ?>
            <tr><td><?= $i + 1 ?></td><td><?= e($it['description']) ?></td><td class="num"><?= e(num($it['qty'])) ?></td><td><?= e($it['unit']) ?></td>
                <td class="num"><?= e(money($it['unit_price'], 2)) ?></td><td class="num"><?= e(num($it['tax_rate']) ?: '0') ?></td><td class="num"><?= e(money($it['line_total'], 2)) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <section class="sheet-bottom">
        <div class="sheet-notes">
            <?php if (!empty($doc['terms'])): ?><h4><?= $isInvoice ? 'Terms' : 'Terms and conditions' ?></h4><p><?= nl2br(e($doc['terms'])) ?></p><?php endif; ?>
            <?php if ($isInvoice && setting('bank_details')): ?><h4>Bank details</h4><p><?= nl2br(e(setting('bank_details'))) ?></p><?php endif; ?>
        </div>
        <table class="sheet-totals">
            <tr><td>Subtotal</td><td class="num"><?= e(money($doc['subtotal'], 2)) ?></td></tr>
            <?php if ((float)$doc['discount'] > 0): ?><tr><td>Discount</td><td class="num">− <?= e(money($doc['discount'], 2)) ?></td></tr><?php endif; ?>
            <tr><td>Tax</td><td class="num"><?= e(money($doc['tax_total'], 2)) ?></td></tr>
            <tr class="grand"><td>Total</td><td class="num"><?= e(money($doc['total'], 2)) ?></td></tr>
            <?php if ($isInvoice): ?>
                <tr><td>Amount paid</td><td class="num"><?= e(money($doc['amount_paid'], 2)) ?></td></tr>
                <tr class="grand"><td>Balance due</td><td class="num"><?= e(money($balance, 2)) ?></td></tr>
            <?php elseif ((float)$doc['subsidy_amount'] > 0): ?>
                <tr><td>Expected subsidy*</td><td class="num">− <?= e(money($doc['subsidy_amount'], 2)) ?></td></tr>
                <tr class="grand"><td>Net cost to you</td><td class="num"><?= e(money((float)$doc['total'] - (float)$doc['subsidy_amount'], 2)) ?></td></tr>
            <?php endif; ?>
        </table>
    </section>
    <?php if (!$isInvoice && (float)$doc['subsidy_amount'] > 0): ?>
        <p class="sheet-small">* Subsidy is paid by the government directly to the customer after commissioning, subject to approval. The full total is payable to us.</p>
    <?php endif; ?>

    <footer class="sheet-foot">
        <div>
            <?php if ($preparedBy): ?><p>Prepared by: <b><?= e($preparedBy['name']) ?></b><?= $preparedBy['phone'] ? ' · ' . e($preparedBy['phone']) : '' ?></p><?php endif; ?>
            <?php if (!$isInvoice): ?><p class="sign">Customer acceptance (signature and date)</p><?php endif; ?>
        </div>
        <div><p class="sign">For <?= e(setting('company_name', APP_NAME)) ?><br>Authorised signatory</p></div>
    </footer>
</div>
<script src="assets/app.js?v=<?= APP_VERSION ?>"></script>
</body>
</html>
