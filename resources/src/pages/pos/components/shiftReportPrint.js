/**
 * X / Z shift report as an 80 mm receipt, printed through a hidden iframe
 * (same approach as the POS receipt's mobile print in PosPage.vue, which has
 * no reusable helper). Shared by PosShiftDrawer.vue and CashierTreasury.vue.
 *
 * `report` is the payload of GET cash-registers/{id}/report.
 * `tr(key, fallback)` translates; `money(value)` formats an amount.
 */

const escapeHtml = value => String(value ?? '')
  .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
  .replace(/"/g, '&quot;').replace(/'/g, '&#39;');

export function methodName(row, tr) {
  return row.name || (row.is_cash ? tr('Shift_Cash', 'Cash') : tr('Shift_Other_Method', 'Other'));
}

export function movementReason(row, tr) {
  return row.kind === 'opening_count' ? tr('Shift_Opening_Gap', 'Opening count difference') : row.reason;
}

export function buildShiftReportHtml(report, { tr, money, rtl = false }) {
  const r = report.register;
  const c = report.cash;
  const line = (label, value, strong = false) =>
    `<div class="row${strong ? ' strong' : ''}"><span>${escapeHtml(label)}</span><span class="num">${escapeHtml(value)}</span></div>`;
  const amount = value => money(value || 0);
  const signed = value => (value > 0 ? '+' : value < 0 ? '−' : '') + money(Math.abs(value || 0));
  const section = title => `<div class="section">${escapeHtml(title)}</div>`;
  const methods = rows => (rows.length
    ? rows.map(row => line(`${methodName(row, tr)} (${row.count})`, amount(row.total))).join('')
    : `<div class="muted">${escapeHtml(tr('Shift_None', 'None'))}</div>`);

  const title = report.type === 'Z' ? tr('Shift_Z_Report', 'Z report (end of shift)') : tr('Shift_X_Report', 'X report (mid-shift)');
  const parts = [
    report.company ? `<div class="center strong big">${escapeHtml(report.company)}</div>` : '',
    `<div class="center strong">${escapeHtml(title)}</div>`,
    `<div class="center muted">#${escapeHtml(r.id)}</div>`,
    '<hr>',
    line(tr('Shift_Cashier', 'Cashier'), r.cashier?.name || ''),
    line(tr('Shift_Branch', 'Branch'), r.warehouse?.name || ''),
    line(tr('Shift_Opened_At', 'Opened'), r.opened_at || ''),
    r.closed_at ? line(tr('Shift_Closed_At', 'Closed'), r.closed_at) : '',
    line(tr('Shift_Printed_At', 'Printed'), report.generated_at || ''),
    '<hr>',
    section(tr('Shift_Sales', 'Sales')),
    line(tr('Shift_Invoices', 'Invoices'), report.sales.count),
    line(tr('Shift_Total', 'Total'), amount(report.sales.total)),
    line(tr('Shift_Due', 'Due'), amount(report.sales.due)),
    `<div class="sub">${escapeHtml(tr('Shift_By_Method', 'By payment method'))}</div>`,
    methods(report.sales.by_method),
    section(tr('Shift_Returns', 'Returns')),
    line(tr('Shift_Invoices', 'Invoices'), report.returns.count),
    line(tr('Shift_Total', 'Total'), amount(report.returns.total)),
    `<div class="sub">${escapeHtml(tr('Shift_Refunds_By_Method', 'Refunds by method'))}</div>`,
    methods(report.returns.by_method),
    section(tr('Shift_Movements', 'Drawer movements')),
    report.movements.length
      ? report.movements.map(row => line(`${row.type === 'in' ? '+' : '−'} ${movementReason(row, tr)}${row.note ? ' · ' + row.note : ''}`, amount(row.amount))).join('')
      : `<div class="muted">${escapeHtml(tr('Shift_None', 'None'))}</div>`,
    report.handovers.length ? section(tr('Shift_Handovers', 'Handed to treasury')) : '',
    report.handovers.map(row => line(`HT-${row.id} · ${row.receiver_name || ''}`, amount(row.amount))).join(''),
    '<hr>',
    section(tr('Shift_Cash_Drawer', 'Cash in drawer')),
    line(tr('Shift_Opening', 'Opening float'), amount(c.opening)),
    c.opening_count_gap ? line(tr('Shift_Opening_Gap', 'Opening count difference'), signed(c.opening_count_gap)) : '',
    line(tr('Shift_Cash_Sales', 'Cash sales'), '+' + amount(c.cash_sales)),
    line(tr('Shift_Cash_Refunds', 'Cash refunds'), '−' + amount(c.cash_refunds)),
    line(tr('Shift_Paid_In', 'Paid in'), '+' + amount(c.paid_in)),
    line(tr('Shift_Paid_Out', 'Paid out'), '−' + amount(c.paid_out)),
    line(tr('Shift_Handovers', 'Handed to treasury'), '−' + amount(c.handovers)),
    c.other_in || c.other_out ? line(tr('Shift_Other', 'Older entries'), signed((c.other_in || 0) - (c.other_out || 0))) : '',
    line(tr('Shift_Expected', 'Expected in drawer'), amount(c.expected), true),
    c.counted !== null && c.counted !== undefined ? line(tr('Shift_Counted', 'Counted cash'), amount(c.counted), true) : '',
    c.difference !== null && c.difference !== undefined ? line(tr('Shift_Difference', 'Difference'), signed(c.difference), true) : '',
    '<hr>',
    `<div class="sign">${escapeHtml(tr('Shift_Signature', 'Cashier signature'))}: ..................</div>`,
  ];

  return `<!doctype html><html lang="${rtl ? 'ar' : 'en'}" dir="${rtl ? 'rtl' : 'ltr'}"><head><meta charset="utf-8">
<title>${escapeHtml(title)}</title>
<style>
@page { size: 80mm auto; margin: 3mm; }
* { box-sizing: border-box; }
body { width: 74mm; margin: 0 auto; font: 12px/1.45 Tahoma, 'Segoe UI', Arial, sans-serif; color: #000; }
.row { display: flex; justify-content: space-between; gap: 6px; }
.row span:first-child { overflow-wrap: anywhere; }
.num { white-space: nowrap; font-variant-numeric: tabular-nums; direction: ltr; unicode-bidi: isolate; }
.strong { font-weight: 700; }
.big { font-size: 14px; }
.center { text-align: center; }
.muted { color: #555; }
.section { font-weight: 700; margin-top: 6px; border-bottom: 1px dashed #000; }
.sub { font-size: 11px; color: #444; margin-top: 2px; }
.sign { margin-top: 12px; }
hr { border: 0; border-top: 1px dashed #000; margin: 6px 0; }
</style></head><body>${parts.join('')}</body></html>`;
}

export function printHtml(html) {
  const iframe = document.createElement('iframe');
  iframe.setAttribute('aria-hidden', 'true');
  Object.assign(iframe.style, { position: 'fixed', right: '0', bottom: '0', width: '0', height: '0', border: '0' });
  document.body.appendChild(iframe);
  const doc = iframe.contentWindow?.document || iframe.contentDocument;
  if (!doc) { iframe.remove(); return; }
  doc.open();
  doc.write(html);
  doc.close();
  setTimeout(() => {
    try { iframe.contentWindow.focus(); iframe.contentWindow.print(); } catch (e) { /* print dialog refused */ }
    setTimeout(() => iframe.remove(), 1500);
  }, 150);
}
