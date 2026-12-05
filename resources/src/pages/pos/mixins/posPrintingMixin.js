/**
 * PosPage.vue — Receipt rendering, QR codes and printing (browser, mobile and network printers).
 * Moved verbatim out of PosPage.vue (Options API mixin, so `this` is the POS
 * page exactly as before). Keep behaviour changes out of moves.
 */
import axios from "../../../pos-compat/axios";
import Util from "../../../pos-compat/util";
import { whenPrintFontsReady } from "../../../lib/receiptFont";

export default {
  methods: {
    // ==================== INVOICE & PRINT METHODS ====================
    // opts.forcePrint: print even when is_printable (auto-print) is off —
    // used by the explicit "print last receipt" action.
    Invoice_POS(id, opts = {}) {
      // Determine preferred invoice format from settings; default to thermal
      let format = 'thermal';
      try {
        // Prefer explicit invoice_format cached from POS bootstrap
        if (typeof this.invoice_format === 'string' && ['thermal', 'a4'].includes(this.invoice_format)) {
          format = this.invoice_format;
        } else {
          const s = this.invoice_pos && this.invoice_pos.setting ? this.invoice_pos.setting : null;
          if (s && typeof s.invoice_format === 'string' && ['thermal', 'a4'].includes(s.invoice_format)) {
            format = s.invoice_format;
          }
        }
      } catch (e) {}

      // If A4 is selected, print using the existing A4 PDF endpoint (`/api/sale_pdf/{id}`)
      // but keep the UX similar to the thermal POS invoice:
      // - open a print popup window
      // - show the PDF inside it
      // - trigger print
      // - reload after Print/Cancel when "After this sale" is selected
      if (format === 'a4') {
        // Same auto-print switch as the thermal receipt: when it is off, the
        // A4 invoice prints only on an explicit request (F9 / print last).
        const rawA4Printable = (this.pos_settings && this.pos_settings.is_printable !== undefined)
          ? this.pos_settings.is_printable : 1;
        const a4AutoPrint = rawA4Printable === true || rawA4Printable === 1 || rawA4Printable === '1';
        if (!a4AutoPrint && !(opts && opts.forcePrint)) {
          return;
        }
        if (typeof window !== 'undefined') {
          const vm = this;
          const reloadAfterSale = !!vm.onlineReloadAfterSale;

          // Create (or refresh) a same-origin hook so the popup can request a reload immediately
          // after Print/Cancel without relying on the POS window focus changing.
          try {
            window.__posReloadAfterA4Print = () => {
              try {
                if (vm.onlineReloadAfterSale && window.location && typeof window.location.reload === 'function') {
                  vm.onlineReloadAfterSale = false;
                  vm.onlineReloadModalVisible = false;
                  try { window.location.reload(); } catch (e) {}
                }
              } catch (e) {}
            };
          } catch (e) {}

          // Open the popup immediately (before async axios resolves) so it is not blocked,
          // and so the user always sees the print window (like the thermal POS invoice).
          let sw = 1200, sh = 800;
          try {
            sw = (window.screen && window.screen.availWidth) ? window.screen.availWidth : sw;
            sh = (window.screen && window.screen.availHeight) ? window.screen.availHeight : sh;
          } catch (e) {}
          const width = Math.max(700, Math.min(1200, Math.floor(sw * 0.9)));
          const height = Math.max(600, Math.min(900, Math.floor(sh * 0.9)));
          const left = Math.max(0, Math.floor((sw - width) / 2));
          const top = Math.max(0, Math.floor((sh - height) / 2));
          const features = `height=${height},width=${width},left=${left},top=${top},toolbar=0,location=0,menubar=0,status=0,scrollbars=1,resizable=1`;
          const win = window.open('', 'A4Invoice', features);
          if (!win) {
            // Opened after the sale was saved, so a slow save can get the
            // popup blocked. F9 is a fresh click, which browsers allow.
            this.notifyPrintBlocked();
            return;
          }

          // Bootstrap the popup with a loading screen and print/reload wiring.
          try {
            win.document.open();
            win.document.write('<!doctype html><html><head><title>Print</title>');
            win.document.write('<meta name="viewport" content="width=device-width, initial-scale=1.0">');
            win.document.write('<style>html,body{margin:0;padding:0;height:100%;overflow:hidden;background:#fff;}');
            win.document.write('#loading{height:100%;display:flex;align-items:center;justify-content:center;font-family:Arial;color:#444;}');
            win.document.write('embed,object,iframe{width:100%;height:100%;border:0;display:none;}</style>');
            win.document.write('</head><body>');
            win.document.write('<div id="loading">Loading invoice…</div>');
            win.document.write('<object id="pdfObject" type="application/pdf"></object>');
            win.document.write('<embed id="pdfEmbed" type="application/pdf" />');
            win.document.write('<iframe id="pdfFrame"></iframe>');
            win.document.write('<script>(function(){');
            win.document.write('var reloadAfterSale=' + (reloadAfterSale ? 'true' : 'false') + ';');
            win.document.write('var printed=false;');
            win.document.write('function done(){try{if(window.opener){try{if(reloadAfterSale){try{window.opener.__posReloadAfterA4Print && window.opener.__posReloadAfterA4Print();}catch(e){}}}catch(e){}}}catch(e){} try{window.close();}catch(e){} }');
            win.document.write('window.onafterprint=function(){done();};');
            // Do NOT close on initial focus; only after printing was initiated.
            win.document.write('window.addEventListener("focus", function(){try{if(printed){setTimeout(done, 150);}}catch(e){}});');
            win.document.write('function doPrint(){ if(printed) return; printed=true; try{window.focus();}catch(e){} try{window.print();}catch(e){} }');
            win.document.write('window.__setPdf=function(src){');
            win.document.write('try{document.getElementById("loading").style.display="none";}catch(e){}');
            // Prefer object (native viewer). If it fails, embed/iframe can still show.
            win.document.write('try{var o=document.getElementById("pdfObject"); if(o){o.data=src; o.style.display="block";}}catch(e){}');
            win.document.write('try{var e=document.getElementById("pdfEmbed"); if(e){e.src=src;}}catch(e){}');
            win.document.write('try{var f=document.getElementById("pdfFrame"); if(f){f.src=src; f.onload=function(){setTimeout(doPrint,300);};}}catch(e){}');
            // Timed fallbacks: PDFs can take time to render before print dialog appears.
            win.document.write('setTimeout(doPrint, 900); setTimeout(doPrint, 1800); setTimeout(doPrint, 2800);');
            win.document.write('};');
            win.document.write('window.__setError=function(msg){try{document.getElementById("loading").innerText=msg||"Failed to load invoice";}catch(e){}};');
            win.document.write('})();<\/script>');
            win.document.write('</body></html>');
            win.document.close();
          } catch (e) {}

          // Fetch the existing A4 layout as HTML using the current Bearer token (axios default header),
          // then inject it into the already-open popup so we can call window.print() reliably
          // (same pattern as the POS thermal invoice).
          axios.get(`sale_print_html/${id}`, {
            responseType: 'text',
            headers: { 'Content-Type': 'application/json' },
          }).then(response => {
            try {
              const html = typeof response.data === 'string'
                ? response.data
                : (response.request && typeof response.request.responseText === 'string'
                    ? response.request.responseText
                    : '');
              if (!html) {
                try { win.__setError && win.__setError('Empty invoice HTML'); } catch (_) {}
                return;
              }
              // Replace popup content with the A4 HTML and trigger print (mirrors index_sale.print_it)
              try {
                win.document.open();
                win.document.write(html);
                win.document.close();
              } catch (e) {
                try { win.__setError && win.__setError('Failed to render invoice'); } catch (_) {}
                return;
              }
              // Ensure the popup preview (screen) and print dialog use the same A4 sizing.
              // We do NOT modify the template content; we only inject extra CSS rules.
              try {
                const style = win.document.createElement('style');
                style.type = 'text/css';
                style.innerHTML =
                  '@media screen {' +
                  '  body { width: 210mm; margin: 0 auto; }' +
                  '}' +
                  '@media print {' +
                  '  @page { size: A4; margin: 10mm 15mm; }' +
                  '  body { width: auto; margin: 0; }' +
                  '}';
                (win.document.head || win.document.getElementsByTagName("head")[0]).appendChild(style);
              } catch (e) {}

              // Close/hide the preview popup after the user clicks Print or Cancel
              // (mirroring the thermal invoice flow).
              let closed = false;
              const closePreview = () => {
                if (closed) return;
                closed = true;
                try { win.close(); } catch (_) {}
              };
              // Browsers do not expose a reliable "print job finished" event.
              // `afterprint` fires when the print dialog closes (Print OR Cancel).
              // Heuristic:
              // - If the dialog closes almost immediately (< 800ms) we treat it as Cancel and close at once.
              // - Otherwise we assume "Print" and keep the preview a bit longer (2s) before closing.
              const CANCEL_THRESHOLD_MS = 800;
              const PRINT_CLOSE_DELAY_MS = 2000;
              // Track whether we actually initiated printing, and whether the popup lost focus
              // (print dialog typically causes a blur). This prevents premature closing.
              let printInitiated = false;
              let blurredAfterPrint = false;
              let printStartAt = 0;
              try {
                win.onafterprint = () => {
                  const elapsed = printStartAt ? (Date.now() - printStartAt) : 0;
                  const delay = elapsed > CANCEL_THRESHOLD_MS ? PRINT_CLOSE_DELAY_MS : 0;
                  setTimeout(() => {
                    try {
                      if (reloadAfterSale && window.__posReloadAfterA4Print) {
                        window.__posReloadAfterA4Print();
                      }
                    } catch (e) {}
                    closePreview();
                  }, delay);
                };
              } catch (e) {}
              // Fallback: some browsers don't fire afterprint; close only after a blur->focus cycle
              // that happens AFTER print() was called (i.e. after Print/Cancel dialog closes).
              try {
                const onBlur = () => {
                  try {
                    if (printInitiated) blurredAfterPrint = true;
                  } catch (e) {}
                };
                const onFocus = () => {
                  try {
                    if (!printInitiated || !blurredAfterPrint) return;
                  } catch (e) { return; }
                  const elapsed = printStartAt ? (Date.now() - printStartAt) : 0;
                  const delay = elapsed > CANCEL_THRESHOLD_MS ? PRINT_CLOSE_DELAY_MS : 0;
                  setTimeout(() => {
                    try {
                      if (reloadAfterSale && window.__posReloadAfterA4Print) {
                        window.__posReloadAfterA4Print();
                      }
                    } catch (e) {}
                    closePreview();
                  }, delay);
                };
                win.addEventListener && win.addEventListener('blur', onBlur);
                win.addEventListener && win.addEventListener('focus', onFocus);
              } catch (e) {}

              // Give browser a moment to render, then show system print dialog
              setTimeout(() => {
                try { win.focus(); } catch (_) {}
                try {
                  printInitiated = true;
                  printStartAt = Date.now();
                } catch (e) {}
                try { win.print(); } catch (_) {}
              }, 700);
            } catch (e) {
              try { win.__setError && win.__setError('Failed to load invoice'); } catch (_) {}
            }
          }).catch(() => {
            try { win.__setError && win.__setError('Failed to load invoice'); } catch (_) {}
          });
        }
        return;
      }

      // Default: thermal POS invoice (existing behavior)
      axios.get(`sales_print_invoice/${id}`).then(response => {
        this.invoice_pos.sale = response.data.sale || {};
        // Backward compatibility: ensure discount_Method defaults to '2' (fixed) if not present
        if (this.invoice_pos.sale && !this.invoice_pos.sale.discount_Method) {
          this.invoice_pos.sale.discount_Method = '2';
        }
        this.invoice_pos.details = response.data.details;
        this.invoice_pos.exchange = response.data.exchange || null;
        this.invoice_pos.setting = response.data.setting;
        this.invoice_pos.symbol = response.data.symbol;
        this.invoice_pos.zatca_qr = response.data.zatca_qr;
        this.public_invoice_url = response.data.public_invoice_url || '';
        this.payments = response.data.payments;
        if (response.data.pos_settings) {
          // Merge with existing pos_settings to preserve defaults
          this.pos_settings = {
            ...this.pos_settings,
            ...response.data.pos_settings
          };
          // Convert integer values to boolean for proper condition checking
          if (typeof this.pos_settings.quick_add_customer === 'number') {
            this.pos_settings.quick_add_customer = this.pos_settings.quick_add_customer === 1;
          }
        }
        // Print directly with no modal — same UX as the next/sales receipt:
        // render the hidden #invoice-POS, wait for QR canvas → <img>
        // conversion (canvas pixels don't survive the innerHTML clone),
        // then open the print popup/iframe.
        let autoPrintable = false;
        try {
          const rawPrintable = (this.pos_settings && this.pos_settings.is_printable !== undefined)
            ? this.pos_settings.is_printable
            : (response.data.pos_settings && response.data.pos_settings.is_printable !== undefined
                ? response.data.pos_settings.is_printable
                : 1);
          autoPrintable = (rawPrintable === true || rawPrintable === 1 || rawPrintable === '1');
        } catch (e) {}

        this.$nextTick(() => {
          const qrReady = this.awaitQrReady();
          if (autoPrintable || (opts && opts.forcePrint)) {
            qrReady.then(() => {
              // Always go through print_pos so Direct Network Printing
              // is honored on mobile too. print_pos itself falls back to
              // print_pos_mobile when DNP is disabled / not applicable.
              try { this.print_pos(); } catch(_) {}
            });
          }
        });
      });
    },

    // Loads the qrcodejs library exactly once across all callers.
    // Returns a Promise that resolves when window.QRCode is available
    // (or all sources have been exhausted). Cached on the instance so
    // overlapping render calls share one in-flight script load.
    // Sanity-check window.QRCode by encoding a non-trivial string and
    // verifying the canvas actually has dark pixels. Detects the broken
    // minimal build previously shipped at /vendor/qrcode/qrcode.min.js
    // (its mapData was missing bit-index increments → all-white canvas).
    _qrLibIsWorking() {
      try {
        if (!window.QRCode) return false;
        if (this._qrLibVerified) return true; // memoized per instance
        const probe = document.createElement('div');
        probe.style.cssText = 'position:absolute;left:-9999px;top:-9999px;';
        document.body.appendChild(probe);
        try {
          new window.QRCode(probe, {
            text: 'https://example.com/test/abcdefghij',
            width: 32, height: 32,
            correctLevel: window.QRCode.CorrectLevel ? window.QRCode.CorrectLevel.L : 1
          });
          const cv = probe.querySelector('canvas');
          if (!cv) return false;
          const data = cv.getContext('2d').getImageData(0, 0, cv.width, cv.height).data;
          let darkPixels = 0;
          for (let i = 0; i < data.length; i += 4) {
            if (data[i] < 128 && data[i + 1] < 128 && data[i + 2] < 128) {
              if (++darkPixels > 16) break;
            }
          }
          this._qrLibVerified = darkPixels > 16;
          return this._qrLibVerified;
        } finally {
          try { document.body.removeChild(probe); } catch (e) {}
        }
      } catch (e) { return false; }
    },

    loadQRCodeLib() {
      if (window.QRCode && this._qrLibIsWorking()) return Promise.resolve();
      // window.QRCode may be the old broken local lib cached from a
      // previous page visit — discard it so a known-good source replaces it.
      if (window.QRCode) {
        try { delete window.QRCode; } catch (e) { window.QRCode = undefined; }
        this._qrLibVerified = false;
      }
      if (this._qrLoaderPromise) return this._qrLoaderPromise;
      const tryLoad = (src, next) => {
        const s = document.createElement('script');
        s.src = src;
        s.onload = () => { if (window.QRCode) next(true); else next(false); };
        s.onerror = () => next(false);
        document.head.appendChild(s);
      };
      // The local /vendor/qrcode/qrcode.min.js previously shipped a broken
      // minimal build (missing bit-index increments in mapData → blank
      // canvas). We replaced it with the full davidshimjs/qrcodejs
      // library. The cache-buster forces mobile browsers to fetch the new
      // version instead of the cached broken one.
      const localQrUrl = '/vendor/qrcode/qrcode.min.js?v=full-3';
      // After each load attempt, validate the library actually produces QR
      // pixels — otherwise fall through to the next source. Catches a
      // corrupted CDN response or any future broken minimal build.
      const validateOrFalse = () => {
        if (!window.QRCode) return false;
        this._qrLibVerified = false;
        return this._qrLibIsWorking();
      };
      const discardBroken = () => {
        try { delete window.QRCode; } catch (e) { window.QRCode = undefined; }
        this._qrLibVerified = false;
      };
      this._qrLoaderPromise = new Promise((resolve) => {
        tryLoad('https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js', (ok) => {
          if (ok && validateOrFalse()) return resolve();
          if (window.QRCode) discardBroken();
          tryLoad(localQrUrl, (ok2) => {
            if (ok2 && validateOrFalse()) return resolve();
            if (window.QRCode) discardBroken();
            tryLoad('/assets_setup/js/qrcode.js', () => resolve());
          });
        });
      }).then(() => {
        // Allow a future retry if no working library was ever obtained.
        if (!window.QRCode) { this._qrLoaderPromise = null; return; }
        // Runtime-patch QRCode.prototype.makeImage to remove the legacy
        // Android version guard. The original davidshimjs/qrcodejs (same
        // copy ships on the cdnjs CDN) skips makeImage() when its UA regex
        // `Android (\d\.\d)` does not match — Android 7+ reports e.g.
        // `Android 13` (no decimal), so `_android` stays the boolean `true`,
        // `true >= 3` coerces to `1 >= 3` which is false, and the receipt
        // <img> is never given a data-URL src. Result: blank QR on every
        // modern Android browser. We always emit the <img>; data URIs are
        // universally supported on every browser this app runs on.
        try {
          if (window.QRCode && window.QRCode.prototype) {
            window.QRCode.prototype.makeImage = function () {
              if (this._oDrawing && typeof this._oDrawing.makeImage === 'function') {
                this._oDrawing.makeImage();
              }
            };
          }
        } catch (e) {}
      });
      return this._qrLoaderPromise;
    },

    // Returns a Promise that resolves when the invoice QR <img> is in the DOM
    // (or when there is nothing to render). Callers that intend to clone
    // #invoice-POS via innerHTML for printing must await this — canvas pixel
    // data is lost on innerHTML clone, only the <img> data URL survives.
    renderInvoiceUrlQr() {
      return new Promise((resolve) => {
        try {
          if (this.pos_settings && Number(this.pos_settings.show_barcode) === 0) return resolve();
          if (!this.invoice_pos || !this.invoice_pos.sale || !this.invoice_pos.sale.Ref) return resolve();
          if (!this.$refs.invoiceUrlQr) return resolve();
          const text = String(this.invoiceBarcodeUrl || this.invoice_pos.sale.Ref || '');
          if (!text) return resolve();

          // Per-mount render token: each call wins, older pending draws bail.
          this._invoiceQrToken = (this._invoiceQrToken || 0) + 1;
          const myToken = this._invoiceQrToken;

          this.loadQRCodeLib().then(() => {
            if (myToken !== this._invoiceQrToken) return resolve();
            if (!window.QRCode) return resolve();
            const m = this.$refs.invoiceUrlQr;
            if (!m) return resolve();
            m.innerHTML = '';
            try { m.setAttribute('title', text); } catch (e) {}
            try {
              new window.QRCode(m, {
                text,
                width: 140,
                height: 140,
                colorDark: '#000000',
                colorLight: '#ffffff',
                correctLevel: window.QRCode.CorrectLevel ? window.QRCode.CorrectLevel.L : undefined
              });
            } catch (e1) {
              try { new window.QRCode(m, text); } catch (e2) {}
            }
            setTimeout(() => {
              if (myToken !== this._invoiceQrToken) return resolve();
              try { this.ensureQrImg(m); } catch (e) {}
              resolve();
            }, 150);
          }).catch(() => resolve());
        } catch (e) { resolve(); }
      });
    },

    // Ensure the QR mount contains an <img> (data URL) — qrcode.js' CDN build
    // emits one already, but the local minimal build only emits a <canvas>,
    // and a <canvas>'s pixel data is lost when the receipt is cloned via
    // innerHTML into the print popup. The <img> survives that clone.
    ensureQrImg(mount) {
      if (!mount) return;
      let img = null;
      let canvas = null;
      try { img = mount.querySelector('img'); } catch (e) {}
      try { canvas = mount.querySelector('canvas'); } catch (e) {}
      // Always derive the <img> src from the canvas synchronously. qrcode.js'
      // CDN build sets img.src asynchronously after Image().onload, which on
      // slower mobile devices can leave the <img> with an empty src when the
      // print iframe snapshots #invoice-POS via innerHTML — producing a blank
      // QR on the printed receipt while the on-screen modal eventually shows
      // it correctly.
      let dataUrl = '';
      if (canvas) {
        try { dataUrl = canvas.toDataURL('image/png'); } catch (e) {}
      }
      if (!img && dataUrl) {
        try {
          img = document.createElement('img');
          img.alt = 'QR';
          mount.appendChild(img);
        } catch (e) {}
      }
      if (img) {
        try {
          if (dataUrl) img.setAttribute('src', dataUrl);
          img.style.display = 'block';
          img.style.marginLeft = 'auto';
          img.style.marginRight = 'auto';
        } catch (e) {}
      }
    },

    // Returns a Promise — see renderInvoiceUrlQr for why callers must await
    // this before snapshotting #invoice-POS for the print iframe.
    renderZatcaQrPos() {
      return new Promise((resolve) => {
        try {
          if (!this.invoice_pos || !this.invoice_pos.setting || !this.invoice_pos.setting.zatca_enabled || !this.invoice_pos.zatca_qr) return resolve();
          if (!this.$refs.zatcaQrcodePos) return resolve();
          const text = String(this.invoice_pos.zatca_qr || '');
          if (!text) return resolve();

          this._zatcaQrToken = (this._zatcaQrToken || 0) + 1;
          const myToken = this._zatcaQrToken;

          this.loadQRCodeLib().then(() => {
            if (myToken !== this._zatcaQrToken) return resolve();
            if (!window.QRCode) return resolve();
            const m = this.$refs.zatcaQrcodePos;
            if (!m) return resolve();
            m.innerHTML = '';
            try { m.setAttribute('title', text); } catch (e) {}
            try {
              new window.QRCode(m, {
                text,
                width: 180,
                height: 180,
                colorDark: '#000000',
                colorLight: '#ffffff',
                correctLevel: window.QRCode.CorrectLevel ? window.QRCode.CorrectLevel.L : undefined
              });
            } catch (e1) {
              try { new window.QRCode(m, text); } catch (e2) {}
            }
            this.zatcaRenderedPos = true;
            setTimeout(() => {
              if (myToken !== this._zatcaQrToken) return resolve();
              if (m && !m.childNodes.length && window.QRCode) {
                try { new window.QRCode(m, text); } catch (e) {}
              }
              try { this.ensureQrImg(m); } catch (e) {}
              resolve();
            }, 150);
          }).catch(() => resolve());
        } catch (e) { resolve(); }
      });
    },

    // Resolve once both QR mounts (Invoice URL + ZATCA) have an <img> in the
    // DOM. Used to gate auto-print on mobile so the iframe snapshot is not
    // taken before canvas → <img> conversion completes.
    awaitQrReady() {
      const a = (() => { try { return this.renderInvoiceUrlQr(); } catch (e) { return Promise.resolve(); } })();
      const b = (() => { try { return this.renderZatcaQrPos(); } catch (e) { return Promise.resolve(); } })();
      return Promise.all([
        Promise.resolve(a).catch(() => {}),
        Promise.resolve(b).catch(() => {})
      ]);
    },

    // Try Direct Network Printing (RAW/port 9100) when enabled in settings.
    // Returns a Promise resolving to:
    //   { ok: true }                       — receipt dispatched to printer
    //   { ok: false, configured: false }   — DNP off or IP/saleId missing (fall back to browser print)
    //   { ok: false, configured: true, message } — DNP attempt failed (do NOT fall back; surface error)
    tryDirectNetworkPrint() {
      try {
        const ps = this.pos_settings || {};
        const enabled = ps.direct_network_printing === true || ps.direct_network_printing === 1 || ps.direct_network_printing === '1';
        const ip = (ps.network_printer_ip || '').toString().trim();
        const saleId = (this.invoice_pos && this.invoice_pos.sale && this.invoice_pos.sale.id) || null;

        if (!enabled || !ip || !saleId) return Promise.resolve({ ok: false, configured: false });

        return axios.post('direct_network_print/' + saleId)
          .then((response) => {
            if (response && response.data && response.data.success) {
              try {
                this.makeToast && this.makeToast(
                  'success',
                  this.$t ? this.$t('Sent_to_network_printer') || 'Sent to network printer' : 'Sent to network printer',
                  this.$t ? this.$t('Success') : 'Success'
                );
              } catch (_) {}
              return { ok: true };
            }
            const message = (response && response.data && response.data.message) || 'Network printer error';
            return { ok: false, configured: true, message };
          })
          .catch((err) => {
            const message = (err && err.response && err.response.data && err.response.data.message) || (err && err.message) || 'Network printer unreachable';
            return { ok: false, configured: true, message };
          });
      } catch (e) {
        return Promise.resolve({ ok: false, configured: false });
      }
    },
    print_pos(opts = {}) {
      // Direct Network Printing: when enabled, ALWAYS go through the network
      // printer and never fall back to the browser print popup. On failure
      // we surface a toast so the user knows printing didn't reach the
      // device. Only when DNP is disabled do we use the browser flow.
      const ps = this.pos_settings || {};
      const dnpEnabled = ps.direct_network_printing === true || ps.direct_network_printing === 1 || ps.direct_network_printing === '1';
      if (dnpEnabled && !opts.__skipDirectNetwork) {
        this.tryDirectNetworkPrint().then((result) => {
          if (result && result.ok) {
            if (this.onlineReloadAfterSale && typeof window !== 'undefined' && window.location && typeof window.location.reload === 'function') {
              this.onlineReloadAfterSale = false;
              this.onlineReloadModalVisible = false;
              try { window.location.reload(); } catch (e) {}
            }
            return;
          }
          if (result && result.configured) {
            try {
              this.makeToast && this.makeToast(
                'danger',
                (this.$t ? this.$t('Network_print_failed') || 'Network print failed' : 'Network print failed') + ': ' + (result.message || ''),
                this.$t ? this.$t('Failed') : 'Failed'
              );
            } catch (_) {}
            // Honor post-print reload even when print failed, to match prior UX.
            if (this.onlineReloadAfterSale && typeof window !== 'undefined' && window.location && typeof window.location.reload === 'function') {
              this.onlineReloadAfterSale = false;
              this.onlineReloadModalVisible = false;
              try { window.location.reload(); } catch (e) {}
            }
            return;
          }
          // DNP not actually configured (no IP / no saleId): fall back to browser.
          this.print_pos({ ...opts, __skipDirectNetwork: true });
        });
        return;
      }

      if (typeof window !== 'undefined' && (window.innerWidth <= 768 || window.matchMedia('(max-width: 768px)').matches)) {
        return this.print_pos_mobile();
      }
      // Try to grab existing DOM markup; if not present, we will not print here.
      var el = document.getElementById('invoice-POS');
      if (!el) { return; }
      // Gate the browser-print snapshot on QR readiness: canvas pixel data
      // is lost on innerHTML clone; only the data-URL <img> survives.
      this.awaitQrReady().then(() => {
        this._writePrintWindow(el);
      });
    },

    _writePrintWindow(el) {
      var divContents = el.innerHTML;
      var a = window.open('', '', 'height=600,width=480');
      // Auto-print runs after the sale request, outside the cashier's click,
      // so the popup blocker may refuse it — print through a hidden iframe
      // instead (no popup needed) rather than silently printing nothing.
      if (!a) { return this._print_pos_mobile_impl(); }
      const bodyClass = this.currentReceiptPaperSizeClass || '';
      a.document.write('<html><head><link rel="stylesheet" href="/css/pos_print.css">' + this.receiptFontCssTag + '</head><body class="' + bodyClass + '">');
      // Wrap in #invoice-POS so print CSS applies correctly and centers content
      a.document.write('<div id="invoice-POS">');
      a.document.write(divContents);
      a.document.write('</div></body></html>');
      a.document.close();
      const vm = this;
      const afterPrint = () => {
        try { window.removeEventListener('focus', afterPrint); } catch(e) {}
        try { a.close(); } catch(e) {}
        // If user chose to reload after this sale, do it once printing is done.
        if (vm.onlineReloadAfterSale && typeof window !== 'undefined' && window.location && typeof window.location.reload === 'function') {
          vm.onlineReloadAfterSale = false;
          vm.onlineReloadModalVisible = false;
          try { window.location.reload(); } catch (e) {}
        }
      };
      try { window.addEventListener('focus', afterPrint); } catch(e) {}
      try { a.onafterprint = afterPrint; } catch(e) {}
      // Wait for the custom receipt webfont (if any) before snapshotting.
      whenPrintFontsReady(a, () => {
        try { a.focus(); } catch(e) {}
        try { a.print(); } catch(e) { afterPrint(); }
      });
    },

    // Mobile-friendly print via hidden iframe (avoids popup blockers).
    // Gated on awaitQrReady() — the iframe receives a clone of #invoice-POS
    // via innerHTML, and a <canvas>'s pixel data does not survive that
    // clone. Only the data-URL <img> created by ensureQrImg() does, so we
    // must wait for that conversion before snapshotting.
    print_pos_mobile() {
      this.awaitQrReady().then(() => this._print_pos_mobile_impl());
    },

    _print_pos_mobile_impl() {
      try {
        const el = document.getElementById('invoice-POS');
        if (!el) { return; }
        const bodyClass = this.currentReceiptPaperSizeClass || '';
        // Inline QR styles as a safety net: if /css/pos_print.css is delayed
        // on mobile, these rules still hide the (blank, post-clone) <canvas>
        // and force the data-URL <img> to render at the correct size — so the
        // QR is never invisible just because the external stylesheet hasn't
        // arrived by the time print() fires.
        const inlineQrStyles = `
          #invoice-POS .receipt-qr-row{display:flex;flex-direction:row;flex-wrap:nowrap;justify-content:center;align-items:flex-start;gap:10px;width:100%;margin-top:8px;}
          #invoice-POS .receipt-qr-block{display:flex;flex-direction:column;align-items:center;flex:0 0 auto;width:100px;margin:0;}
          #invoice-POS .receipt-qr-title{font-weight:700;font-size:10px;letter-spacing:1px;text-transform:uppercase;text-align:center;margin:0 0 4px;line-height:1.2;display:block;width:100%;}
          #invoice-POS .receipt-qr-canvas{display:flex;justify-content:center;align-items:center;width:100px;height:100px;margin:0 auto;}
          #invoice-POS .receipt-qr-canvas img{display:block !important;margin:0 auto !important;width:100px !important;height:100px !important;max-width:100px !important;}
          #invoice-POS .receipt-qr-canvas canvas,#invoice-POS .receipt-qr-canvas table{display:none !important;}
        `;
        const html = `<!doctype html><html><head>
          <meta name="viewport" content="width=device-width, initial-scale=1.0">
          <link rel="stylesheet" href="/css/pos_print.css" id="pos-print-css">
          <style>${inlineQrStyles}</style>
          ${this.receiptFontCssTag}
        </head><body class="${bodyClass}"><div id="invoice-POS">${el.innerHTML}</div></body></html>`;

        const iframe = document.createElement('iframe');
        iframe.style.position = 'fixed';
        iframe.style.right = '0';
        iframe.style.bottom = '0';
        iframe.style.width = '0';
        iframe.style.height = '0';
        iframe.style.border = '0';
        document.body.appendChild(iframe);

        const doc = iframe.contentWindow ? iframe.contentWindow.document : (iframe.contentDocument || null);
        if (!doc) { return; }
        doc.open();
        doc.write(html);
        doc.close();

        const vm = this;
        let printed = false;
        const doPrint = () => {
          if (printed) return;
          printed = true;
          try { (iframe.contentWindow || iframe).focus(); } catch(e) {}
          try { (iframe.contentWindow || iframe).print(); } catch(e) {}
          setTimeout(() => {
            try { document.body.removeChild(iframe); } catch(_) {}
            // If user chose to reload after this sale, do it once mobile printing is done.
            if (vm.onlineReloadAfterSale && typeof window !== 'undefined' && window.location && typeof window.location.reload === 'function') {
              vm.onlineReloadAfterSale = false;
              vm.onlineReloadModalVisible = false;
              try { window.location.reload(); } catch (e) {}
            }
          }, 1500);
        };

        // Wait for the external stylesheet AND every <img> in the iframe (the
        // QR data-URL imgs and the logo) to be ready before printing. A flat
        // setTimeout fires before slow mobile networks finish loading the CSS,
        // which leaves the QR styled by browser defaults (and qrcode.js' CDN
        // <img> with `display:none`) — i.e. invisible on the printed page.
        const waitForReady = () => {
          const win = iframe.contentWindow;
          const idoc = win ? win.document : null;
          if (!idoc) { return doPrint(); }

          const cssReady = new Promise((resolve) => {
            const link = idoc.getElementById('pos-print-css');
            if (!link) return resolve();
            // Already loaded (cached): sheet is accessible.
            try { if (link.sheet) return resolve(); } catch (e) {}
            link.addEventListener('load', () => resolve(), { once: true });
            link.addEventListener('error', () => resolve(), { once: true });
          });

          const imgsReady = new Promise((resolve) => {
            const imgs = idoc.querySelectorAll('img');
            if (!imgs || !imgs.length) return resolve();
            let pending = 0;
            imgs.forEach((im) => {
              if (im.complete && im.naturalWidth > 0) return;
              pending++;
              const done = () => {
                pending--;
                if (pending <= 0) resolve();
              };
              im.addEventListener('load', done, { once: true });
              im.addEventListener('error', done, { once: true });
            });
            if (pending === 0) resolve();
          });

          // Hard ceiling so we always print, even if something hangs.
          const safety = new Promise((resolve) => setTimeout(resolve, 1500));

          Promise.race([
            Promise.all([cssReady, imgsReady]),
            safety
          ]).then(doPrint);
        };

        // Give the iframe a tick to commit the written document, then gate.
        setTimeout(waitForReady, 50);
      } catch(e) {}
    },
    // Print without relying on the modal being shown
    printInvoiceFromData(data) {
      try {
        const s = (data && data.sale) ? data.sale : {};
        const set = (data && data.setting) ? data.setting : {};
        const ps = (data && data.pos_settings) ? data.pos_settings : null;
        const symbol = (data && data.symbol) ? data.symbol : '';
        const details = Array.isArray(data && data.details) ? data.details : [];
        const payments = Array.isArray(data && data.payments) ? data.payments : [];
        const zatca_qr = (data && data.zatca_qr) ? data.zatca_qr : '';

        // Company setting fallback (needed so Address/Email/Phone show in offline receipts)
        let cachedSetting = null;
        try {
          cachedSetting = (Util && Util.offlinePos && Util.offlinePos.getCachedBootstrap)
            ? (Util.offlinePos.getCachedBootstrap() || {}).setting
            : null;
        } catch (e) {}
        if (!cachedSetting) {
          try {
            const raw = localStorage.getItem('pos_receipt_company_setting');
            if (raw) cachedSetting = JSON.parse(raw);
          } catch (e) {}
        }
        const normalizedSetting = { ...(cachedSetting || {}), ...(set || {}) };

        // Keep receipt behavior consistent: use the same modal/template for both online and offline.
        try {
          if (ps && typeof ps === 'object') {
            this.pos_settings = { ...(this.pos_settings || {}), ...ps };
          }
        } catch (e) {}

        try { 
          this.invoice_pos.sale = s || {};
          // Backward compatibility: ensure discount_Method defaults to '2' (fixed) if not present
          if (this.invoice_pos.sale && !this.invoice_pos.sale.discount_Method) {
            this.invoice_pos.sale.discount_Method = '2';
          }
        } catch (e) {}
        try { this.invoice_pos.details = details; } catch (e) {}
        try { this.invoice_pos.setting = normalizedSetting || {}; } catch (e) {}
        try { this.$set(this.invoice_pos, 'symbol', symbol); } catch (e) { try { this.invoice_pos.symbol = symbol; } catch(_) {} }
        try { this.invoice_pos.zatca_qr = zatca_qr; } catch (e) {}
        try { this.public_invoice_url = (data && data.public_invoice_url) ? data.public_invoice_url : ''; } catch (e) {}
        try { this.payments = payments; } catch (e) {}

        // Respect "Print Invoice automatically" POS setting for offline / data-driven printing.
        // If auto-print is disabled, just show the invoice modal and let the user print manually.
        let autoPrintable = true;
        try {
          const rawPrintable =
            (this.pos_settings && this.pos_settings.is_printable !== undefined)
              ? this.pos_settings.is_printable
              : (ps && ps.is_printable !== undefined
                  ? ps.is_printable
                  : 1); // default enabled
          autoPrintable = (rawPrintable === true || rawPrintable === 1 || rawPrintable === '1');
        } catch (e) {
          autoPrintable = true;
        }

        const doPrint = () => {
          try { this.print_pos({ reloadAfterPrint: false }); } catch (e) {}
        };

        // Auto-print disabled → nothing to do: the receipt DOM stays hidden
        // (no modal is shown anymore) and the user can reprint via F9.
        if (autoPrintable) {
          // Wait for Vue to render invoice values into the always-mounted
          // hidden #invoice-POS, then for QR canvas → <img> conversion to
          // finish, before printing. The print iframe snapshots innerHTML,
          // and a <canvas>'s pixel data does not survive that clone — only
          // the data-URL <img> does.
          try {
            this.$nextTick(() => {
              this.awaitQrReady().then(doPrint);
            });
          } catch (e) {
            doPrint();
          }
        }
      } catch(e) {
        // In offline mode, do not reload the main page; just ignore print failures.
      }
    },

    // ==================== DATA INITIALIZATION ====================
    GetElementsPos() {
      axios
        .get("pos/data_create_pos")
        .then(response => {
          this.clients = response.data.clients;
          this.accounts = response.data.accounts;
          this.warehouses = response.data.warehouses;
          this.categories = response.data.categories;
          this.brands = response.data.brands;
          this.payment_methods = response.data.payment_methods;
          this.default_account_id = response.data.default_account_id ?? null;
          this.default_payment_method_id = response.data.default_payment_method_id ?? null;
          this.sale.warehouse_id = response.data.defaultWarehouse;
          this.selectedClientId = response.data.defaultClient;
          this.default_client_id = response.data.defaultClient || '';
          this.client_name = response.data.default_client_name;
          this.clientIsEligible = response.data.default_client_eligible === true || response.data.default_client_eligible === 1;
          this.selectedClientPoints = this.clientIsEligible ? parseFloat(response.data.default_client_points) : 0;
          this.point_to_amount_rate = response.data.point_to_amount_rate;
          
          // Set default tax from settings
          if (response.data.default_tax !== undefined && response.data.default_tax !== null) {
            this.sale.tax_rate = parseFloat(response.data.default_tax) || 0;
            this.default_tax   = parseFloat(response.data.default_tax) || 0;
            this.CalculTotal();
          }

          this.product_perPage = response.data.products_per_page;
          this.languages_available = response.data.languages_available;

          // Hydrate company/receipt header info (also used for offline printing)
          try {
            if (response.data && response.data.setting) {
              const merged = { ...(this.invoice_pos && this.invoice_pos.setting ? this.invoice_pos.setting : {}), ...response.data.setting };
              this.invoice_pos.setting = merged;
              // Cache preferred invoice format for POS printing
              if (merged && typeof merged.invoice_format === 'string' && ['thermal', 'a4'].includes(merged.invoice_format)) {
                this.invoice_format = merged.invoice_format;
              } else {
                this.invoice_format = 'thermal';
              }
              // Offline sync toggle (System Settings → System tab). When the admin
              // disables it, the POS always behaves as online and skips the
              // offline UI/queue.
              if (typeof merged.offline_sync_enabled !== 'undefined') {
                this.offlineSyncEnabled = merged.offline_sync_enabled === true
                  || merged.offline_sync_enabled === 1
                  || merged.offline_sync_enabled === '1';
              }
              if (!this.offlineSyncEnabled) {
                this.isOnline = true;
              }
              // Cache for offline usage even if the page later goes offline
              try { localStorage.setItem('pos_receipt_company_setting', JSON.stringify(merged)); } catch (e) {}
            }
          } catch (e) {}

          // Ensure we always have a currency symbol fallback for receipts
          try {
            const sym = (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : '';
            if (!this.invoice_pos.symbol) {
              try { this.$set(this.invoice_pos, 'symbol', sym); } catch (e) { this.invoice_pos.symbol = sym; }
            }
          } catch (e) {}

          // Load POS settings if available
          if (response.data.pos_settings) {
            this.pos_settings = response.data.pos_settings;
            // Convert integer values (0/1) to boolean for proper condition checking
            if (typeof this.pos_settings.quick_add_customer === 'number') {
              this.pos_settings.quick_add_customer = this.pos_settings.quick_add_customer === 1;
            }
            if (typeof this.pos_settings.barcode_scanning_sound === 'number') {
              this.pos_settings.barcode_scanning_sound = this.pos_settings.barcode_scanning_sound === 1;
            }
            if (typeof this.pos_settings.show_product_images === 'number') {
              this.pos_settings.show_product_images = this.pos_settings.show_product_images === 1;
            }
            if (typeof this.pos_settings.show_stock_quantity === 'number') {
              this.pos_settings.show_stock_quantity = this.pos_settings.show_stock_quantity === 1;
            }
            if (typeof this.pos_settings.enable_hold_sales === 'number') {
              this.pos_settings.enable_hold_sales = this.pos_settings.enable_hold_sales === 1;
            }
            if (typeof this.pos_settings.enable_customer_points === 'number') {
              this.pos_settings.enable_customer_points = this.pos_settings.enable_customer_points === 1;
            }
            if (typeof this.pos_settings.show_categories === 'number') {
              this.pos_settings.show_categories = this.pos_settings.show_categories === 1;
            }
            if (typeof this.pos_settings.show_brands === 'number') {
              this.pos_settings.show_brands = this.pos_settings.show_brands === 1;
            }
          }
          this.getProducts();
          this.paginate_Brands(this.brand_perPage, 0);
          this.paginate_Category(this.category_perPage, 0);
          this.stripe_key = response.data.stripe_key;
          // Cache bootstrap payload for offline usage
          try {
            if (Util && Util.offlinePos && Util.offlinePos.cacheBootstrap) {
              Util.offlinePos.cacheBootstrap(response.data);
            }
          } catch (e) {}
          this.isLoading = false;
        })
        .catch(() => {
          // Offline/failed bootstrap: hydrate from cached data where possible
          try {
            const cached = Util && Util.offlinePos && Util.offlinePos.getCachedBootstrap
              ? Util.offlinePos.getCachedBootstrap()
              : null;

            if (cached) {
              this.clients = cached.clients || [];
              this.accounts = cached.accounts || [];
              this.warehouses = cached.warehouses || [];
              this.categories = cached.categories || [];
              this.brands = cached.brands || [];
              this.payment_methods = cached.payment_methods || [];
              this.default_account_id = cached.default_account_id ?? null;
              this.default_payment_method_id = cached.default_payment_method_id ?? null;

              if (!this.sale.warehouse_id && cached.defaultWarehouse) {
                this.sale.warehouse_id = cached.defaultWarehouse;
              }
              if (!this.selectedClientId && cached.defaultClient) {
                this.selectedClientId = cached.defaultClient;
              }
              this.default_client_id = cached.defaultClient || '';
              if (!this.client_name && cached.default_client_name) {
                this.client_name = cached.default_client_name;
              }

              this.clientIsEligible = cached.default_client_eligible === true || cached.default_client_eligible === 1;
              this.selectedClientPoints = this.clientIsEligible
                ? parseFloat(cached.default_client_points || 0)
                : 0;
              this.point_to_amount_rate = cached.point_to_amount_rate || this.point_to_amount_rate;

              if (cached.default_tax !== undefined && cached.default_tax !== null) {
                this.sale.tax_rate = parseFloat(cached.default_tax) || 0;
                this.default_tax = parseFloat(cached.default_tax) || 0;
                this.CalculTotal();
              }

              if (cached.products_per_page) {
                this.product_perPage = cached.products_per_page;
              }
              if (Array.isArray(cached.languages_available)) {
                this.languages_available = cached.languages_available;
              }
              if (cached.stripe_key) {
                this.stripe_key = cached.stripe_key;
              }

              // Hydrate cached company/receipt header info for offline receipts
              try {
                const cachedSetting = cached.setting || null;
                let setting = cachedSetting;
                if (!setting) {
                  try {
                    const raw = localStorage.getItem('pos_receipt_company_setting');
                    if (raw) setting = JSON.parse(raw);
                  } catch (e) {}
                }
                if (setting) {
                  this.invoice_pos.setting = { ...(this.invoice_pos && this.invoice_pos.setting ? this.invoice_pos.setting : {}), ...setting };
                  if (typeof setting.offline_sync_enabled !== 'undefined') {
                    this.offlineSyncEnabled = setting.offline_sync_enabled === true
                      || setting.offline_sync_enabled === 1
                      || setting.offline_sync_enabled === '1';
                  }
                }
              } catch (e) {}

              // Ensure receipt symbol exists offline too
              try {
                const sym = (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : '';
                if (!this.invoice_pos.symbol) {
                  try { this.$set(this.invoice_pos, 'symbol', sym); } catch (e) { this.invoice_pos.symbol = sym; }
                }
              } catch (e) {}

              this.paginate_Brands(this.brand_perPage, 0);
              this.paginate_Category(this.category_perPage, 0);

              if (this.sale.warehouse_id) {
                // This call will fall back to cached snapshots in offline mode
                this.getProducts();
              } else {
                this.productsReady = true;
              }
            } else {
              this.productsReady = true;
            }
          } catch (e) {
            this.productsReady = true;
          }
          this.isLoading = false;
        });
    },
    // ModernPaymentModal fetches sales_print_invoice itself and then prints
    // the parent's hidden #invoice-POS — so the parent must patch the fresh
    // invoice data into invoice_pos BEFORE that print grabs the DOM.
    onModalInvoiceReady(payload) {
      try {
        const data = (payload && payload.invoice) ? payload.invoice : {};
        this.invoice_pos.sale = data.sale || {};
        if (this.invoice_pos.sale && !this.invoice_pos.sale.discount_Method) {
          this.invoice_pos.sale.discount_Method = '2';
        }
        this.invoice_pos.details = data.details || [];
        this.invoice_pos.setting = data.setting || {};
        this.invoice_pos.symbol = data.symbol || '';
        this.invoice_pos.zatca_qr = data.zatca_qr || null;
        this.public_invoice_url = data.public_invoice_url || '';
        this.payments = data.payments || [];
        if (data.pos_settings) {
          this.pos_settings = { ...this.pos_settings, ...data.pos_settings };
        }
        // Kick off QR canvas → <img> conversion so the modal's print (300ms
        // later) snapshots data-URL images instead of blank canvases.
        this.$nextTick(() => { try { this.awaitQrReady(); } catch (e) {} });
      } catch (e) {}
    },
  },
};
