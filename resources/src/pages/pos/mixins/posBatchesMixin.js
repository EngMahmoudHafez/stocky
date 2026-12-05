/**
 * PosPage.vue — Batch / expiry allocation on cart lines and its validation.
 * Moved verbatim out of PosPage.vue (Options API mixin, so `this` is the POS
 * page exactly as before). Keep behaviour changes out of moves.
 */
import axios from "../../../pos-compat/axios";

export default {
  methods: {
    //----------------------------------------- Batch handling -------------------------\\
    fetch_batches_for_detail(detail) {
      if (!detail) return;
      // Make sure all batch-related fields exist reactively on the cart line.
      if (!("batches_loading" in detail)) this.$set(detail, "batches_loading", false);
      if (!("available_batches" in detail)) this.$set(detail, "available_batches", []);
      if (!Array.isArray(detail.batches)) this.$set(detail, "batches", []);

      if (!detail.is_batch_tracked) {
        this.$set(detail, "batches_loading", false);
        return;
      }
      // Offline: skip live fetch — backend will auto-FEFO at submit time.
      if (this.isOnline === false) {
        this.$set(detail, "batches_loading", false);
        return;
      }
      const wid = this.sale && this.sale.warehouse_id;
      const productId = detail.product_id || detail.id;
      if (!wid || !productId) {
        this.$set(detail, "batches_loading", false);
        return;
      }
      const variantSeg = (detail.product_variant_id != null && detail.product_variant_id !== "")
        ? detail.product_variant_id
        : 0;
      this.$set(detail, "batches_loading", true);
      axios
        .get(`batches_for_sale/${productId}/${wid}/${variantSeg}`, { timeout: 15000 })
        .then(response => {
          const list = (response && response.data && Array.isArray(response.data.batches))
            ? response.data.batches
            : [];
          this.$set(detail, "available_batches", list);
          if (!Array.isArray(detail.batches)) this.$set(detail, "batches", []);
          // Auto-seed the first batch row with the full line qty so the cashier only has
          // to pick a batch — keeps the strict-validation flow fast on the happy path.
          if (detail.batches.length === 0 && list.length > 0) {
            this.add_batch_to_detail(detail);
          }
        })
        .catch(() => {
          this.$set(detail, "available_batches", []);
        })
        .then(() => {
          this.$set(detail, "batches_loading", false);
        });
    },

    add_batch_to_detail(detail) {
      if (!Array.isArray(detail.batches)) this.$set(detail, "batches", []);
      detail.batches.push({
        product_batch_id: null,
        batch_no: "",
        expiry_date: null,
        qty_available: 0,
        qty: detail.batches.length === 0 ? (Number(detail.quantity) || 0) : 0,
      });
    },

    remove_batch_from_detail(detail, idx) {
      if (!Array.isArray(detail.batches)) return;
      detail.batches.splice(idx, 1);
    },

    on_batch_select(detail, idx, batchId) {
      const list = Array.isArray(detail.available_batches) ? detail.available_batches : [];
      const row = detail.batches[idx];
      if (!row) return;
      const ab = list.find(x => x.id === batchId);
      this.$set(row, "product_batch_id", ab ? ab.id : null);
      this.$set(row, "batch_no", ab ? ab.batch_no : "");
      this.$set(row, "expiry_date", ab ? ab.expiry_date : null);
      this.$set(row, "qty_available", ab ? Number(ab.qty_available) || 0 : 0);
    },

    on_batch_qty_input(b, val) {
      const num = parseFloat(String(val).replace(",", "."));
      this.$set(b, "qty", Number.isFinite(num) ? num : 0);
    },

    batch_total_qty(detail) {
      if (!detail || !Array.isArray(detail.batches)) return 0;
      return detail.batches.reduce((sum, b) => sum + (Number(b.qty) || 0), 0);
    },

    batch_qty_mismatch(detail) {
      if (!detail || !detail.is_batch_tracked) return false;
      if (!Array.isArray(detail.batches) || detail.batches.length === 0) return false;
      const total = this.batch_total_qty(detail);
      const target = Number(detail.quantity) || 0;
      return Math.abs(total - target) > 0.0001;
    },

    batch_line_error(detail) {
      // Returns null if the line is OK, or a translated error string otherwise.
      if (!detail || !detail.is_batch_tracked) return null;
      // Still loading — skip validation; user can't act yet.
      if (detail.batches_loading) return null;
      const available = Array.isArray(detail.available_batches) ? detail.available_batches : [];
      // No availability in this warehouse — block the sale (cashier must change warehouse / restock).
      if (available.length === 0) {
        return this.$t('No_Batches_Available') || 'No available batches for this product in the selected warehouse';
      }
      const batches = Array.isArray(detail.batches) ? detail.batches : [];
      if (batches.length === 0) {
        return this.$t('Choose_Batch') || 'Choose a batch';
      }
      for (const b of batches) {
        if (!b.product_batch_id) {
          return this.$t('Choose_Batch') || 'Choose a batch';
        }
        const qty = Number(b.qty);
        if (!Number.isFinite(qty) || qty <= 0) {
          return this.$t('Quantity_Required') || 'Quantity is required';
        }
        if (qty > (Number(b.qty_available) || 0) + 0.0001) {
          return this.$t('Batch_Qty_Exceeds_Available') || 'Quantity exceeds available stock';
        }
      }
      const seen = new Set();
      for (const b of batches) {
        if (seen.has(b.product_batch_id)) {
          return this.$t('Duplicate_Batch_Selected') || 'The same batch is selected twice';
        }
        seen.add(b.product_batch_id);
      }
      if (this.batch_qty_mismatch(detail)) {
        return this.$t('Total_batch_qty_mismatch') || 'Total batch quantity does not match the line quantity';
      }
      return null;
    },

    has_batch_validation_errors() {
      if (!Array.isArray(this.details)) return false;
      for (const d of this.details) {
        if (this.batch_line_error(d)) return true;
      }
      return false;
    },

    // Serial / IMEI: true when a serialized line's selected serial count != quantity.
    serialCountMismatch(detail) {
      if (!detail || !detail.is_imei) return false;
      const count = Array.isArray(detail.serial_numbers) ? detail.serial_numbers.length : 0;
      return count !== Math.round(Number(detail.quantity) || 0);
    },

    first_batch_error_message() {
      if (!Array.isArray(this.details)) return null;
      for (const d of this.details) {
        const err = this.batch_line_error(d);
        if (err) {
          const name = d && d.name ? d.name : '';
          return name ? `${name}: ${err}` : err;
        }
      }
      return null;
    },

    expiry_pill_style(dateStr) {
      const base = {
        display: "inline-block",
        padding: "1px 6px",
        fontSize: "10px",
        fontWeight: "600",
        borderRadius: "8px",
      };
      if (!dateStr) return Object.assign({}, base, { background: "#f3f4f6", color: "#6b7280" });
      const today = new Date();
      today.setHours(0, 0, 0, 0);
      const exp = new Date(dateStr);
      if (isNaN(exp.getTime())) return Object.assign({}, base, { background: "#f3f4f6", color: "#6b7280" });
      exp.setHours(0, 0, 0, 0);
      const diffDays = Math.round((exp - today) / (1000 * 60 * 60 * 24));
      if (diffDays < 0) return Object.assign({}, base, { background: "#fee2e2", color: "#991b1b" });
      if (diffDays <= 30) return Object.assign({}, base, { background: "#fef3c7", color: "#92400e" });
      return Object.assign({}, base, { background: "#dcfce7", color: "#166534" });
    },
  },
};
