<?php
layout_header('Solar Calculator', 'calculator');
$cur = setting('currency', '₹');
?>
<div class="page-head">
    <div>
        <h1>Solar savings calculator</h1>
        <p class="muted">Size a system from the customer's electricity bill and show savings and payback. Defaults come from Settings.</p>
    </div>
</div>
<div class="grid-2 calc" id="calc" data-currency="<?= e($cur) ?>">
    <div class="card form-card">
        <h3 class="card-title">Inputs</h3>
        <div class="form-grid">
            <div class="field"><label>Average monthly bill (<?= e($cur) ?>)</label><input type="number" id="c-bill" value="5000" min="0" step="any"></div>
            <div class="field"><label>Tariff per unit / kWh (<?= e($cur) ?>)</label><input type="number" id="c-tariff" value="<?= e(setting('tariff_per_unit', '8')) ?>" min="0" step="any"></div>
            <div class="field"><label>Generation per kW per day (kWh)</label><input type="number" id="c-gen" value="<?= e(setting('units_per_kw_day', '4')) ?>" min="0" step="any"></div>
            <div class="field"><label>Bill offset target (%)</label><input type="number" id="c-offset" value="90" min="1" max="100" step="1"></div>
            <div class="field"><label>Installed cost per kW (<?= e($cur) ?>)</label><input type="number" id="c-cost" value="<?= e(setting('cost_per_kw', '55000')) ?>" min="0" step="any"></div>
            <div class="field"><label>Subsidy amount (<?= e($cur) ?>)</label><input type="number" id="c-subsidy" value="0" min="0" step="any"></div>
            <div class="field"><label>Panel wattage (W)</label><input type="number" id="c-panel" value="<?= e(setting('panel_watt', '540')) ?>" min="1" step="any"></div>
            <div class="field"><label>Roof area needed per kW (sq ft)</label><input type="number" id="c-area" value="<?= e(setting('sqft_per_kw', '100')) ?>" min="0" step="any"></div>
            <div class="field"><label>Annual tariff increase (%)</label><input type="number" id="c-esc" value="3" min="0" step="any"></div>
            <div class="field"><label>Override system size (kW, optional)</label><input type="number" id="c-kw" value="" min="0" step="any" placeholder="auto"></div>
        </div>
    </div>
    <div>
        <div class="card">
            <h3 class="card-title">Recommended system</h3>
            <div class="calc-hero"><b id="r-kw">–</b><span>kW rooftop solar system</span></div>
            <dl class="details">
                <div><dt>Monthly consumption</dt><dd id="r-units">–</dd></div>
                <div><dt>Number of panels</dt><dd id="r-panels">–</dd></div>
                <div><dt>Shadow-free roof area</dt><dd id="r-area">–</dd></div>
                <div><dt>Annual generation</dt><dd id="r-gen">–</dd></div>
            </dl>
        </div>
        <div class="card">
            <h3 class="card-title">Investment and returns</h3>
            <dl class="details">
                <div><dt>System cost</dt><dd id="r-cost">–</dd></div>
                <div><dt>Net cost after subsidy</dt><dd id="r-net">–</dd></div>
                <div><dt>Monthly savings</dt><dd id="r-msave">–</dd></div>
                <div><dt>First-year savings</dt><dd id="r-ysave">–</dd></div>
                <div><dt>Payback period</dt><dd id="r-payback">–</dd></div>
                <div><dt>25-year savings</dt><dd id="r-life">–</dd></div>
                <div><dt>CO₂ avoided per year</dt><dd id="r-co2">–</dd></div>
                <div><dt>Equivalent trees planted</dt><dd id="r-trees">–</dd></div>
            </dl>
            <p class="muted pad">Estimates only. Actual generation depends on location, orientation, shading and equipment. Panel output is assumed to degrade 0.5% a year.</p>
            <?php if (can('leads')): ?>
                <div class="form-actions">
                    <a class="btn btn-primary" id="c-lead" href="<?= e(url('leads', ['a' => 'new'])) ?>">Create lead with these numbers</a>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php layout_footer(); ?>
