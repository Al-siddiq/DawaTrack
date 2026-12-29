import fs from 'node:fs';
import assert from 'node:assert/strict';

const root = new URL('../../', import.meta.url);
const read = path => fs.readFileSync(new URL(path, root), 'utf8');
const panel = read('resources/js/components/sales-report-panel.js');
const history = read('resources/js/components/sale-history-panel.js');
const registry = read('resources/js/shared/workspace-registry.js');
const css = read('resources/css/app.scss');
const template = read('resources/js/shop/template.html');

for (const phrase of [
    'Sales summary',
    'Sales before returns',
    'Returns and cancelled sales',
    'Sales after returns',
    'Cash received',
    'Cash refunded',
    'Transfer received',
    'Transfer refunded',
    'Credit added to customer bills',
    'Money left after product costs',
    'Last updated:',
]) assert.ok(panel.includes(phrase), 'Missing plain-language report text: ' + phrase);

// Keep the original wording checks above and verify the panel actually mounted today.
const activePanel = read('resources/js/components/sales-reports-panel.js');
assert.ok(history.includes("import { SalesReportsPanel } from './sales-reports-panel.js'"));
assert.ok(history.includes('h(SalesReportsPanel, { permissions: props.permissions })'));
assert.equal(activePanel, read('public/assets/js/components/sales-reports-panel.js'));
for (const phrase of ['Money from sales after returns', 'Cash after refunds', 'Bank transfers after refunds',
    'Money customers can pay later', 'Money left after paying for goods', 'Last updated:']) {
    assert.ok(activePanel.includes(phrase), 'Missing current report text: ' + phrase);
}
assert.ok(activePanel.includes("props.permissions.includes('sale.profit.view') && report.value.gross_profit"));
assert.ok(!activePanel.includes('Net profit'));
assert.ok(registry.includes('view_sales_workspace'), 'Sales menu follows server capability');
assert.ok(template.includes("context.capabilities.view_sales_workspace"), 'Sales workspace mounts for report-only staff');
assert.ok(css.includes('.sales-report-period-card'), 'Responsive report styles are present');
assert.ok(!panel.includes('Net profit'), 'UI does not label Gross Profit as Net Profit');

console.log('PASS: static WP1 Sales report UI and wording assertions.');
