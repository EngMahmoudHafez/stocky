/**
 * PosPage.vue — Offline mode: online/offline detection, queued offline sales and their sync.
 * Moved verbatim out of PosPage.vue (Options API mixin, so `this` is the POS
 * page exactly as before). Keep behaviour changes out of moves.
 */
import axios from "../../../pos-compat/axios";
import Util from "../../../pos-compat/util";

export default {
  methods: {
    // ---------- Offline & sync helpers ----------
    initOfflineStatus() {
      // If the admin disabled offline sync in System Settings, force the POS
      // to always report online so the offline UI / sale queueing is skipped.
      if (!this.offlineSyncEnabled) {
        this.isOnline = true;
        this.offlineSyncInProgress = false;
        this.offlineLastSyncError = null;
        this.offlineSalesCount = 0;
        return;
      }
      if (typeof window === 'undefined') {
        this.isOnline = true;
        this.offlineSyncInProgress = false;
        this.offlineLastSyncError = null;
        this.refreshOfflineSalesCount();
        return;
      }
      try {
        this.isOnline = window.navigator ? window.navigator.onLine !== false : true;
      } catch (e) {
        this.isOnline = true;
      }
      try {
        window.addEventListener('online', this.handleOnline);
        window.addEventListener('offline', this.handleOffline);
      } catch (e) {}
      // Some environments don't reliably dispatch online/offline events.
      // Poll navigator.onLine and trigger the same handlers on state changes.
      try {
        if (!this._posOnlineSignalPollTimer) {
          this._posOnlineSignalPollTimer = setInterval(() => {
            try {
              const browserOnline = !window.navigator || window.navigator.onLine !== false;
              if (browserOnline && !this.isOnline) {
                this.isOnline = true;
                // Ensure reconnect flow runs (ping + modal/sync gating).
                try { this.handleOnline(); } catch (e) {}
              } else if (!browserOnline && this.isOnline) {
                try { this.handleOffline(); } catch (e) { this.isOnline = false; }
              }
            } catch (e) {}
          }, 3000);
        }
      } catch (e) {}
      this.refreshOfflineSalesCount();
    },
    async handleOnline() {
      // When the browser reports that we're back online, check if there is an
      // active checkout. If so, we'll offer the user a non-blocking choice to
      // reload now or after completing the sale.
      const hadActiveCart = this.details && this.details.length > 0;

      // Keep UI "online" driven by the browser signal (fast UX), but confirm
      // backend reachability before showing the "Internet restored" modal or
      // performing reconnect actions (reload / sync triggers).
      this.isOnline = true;

      if (this._posOnlineProbeInProgress) return;
      this._posOnlineProbeInProgress = true;
      let confirmedOnline = true;
      try {
        confirmedOnline = await this.pingBackend();
      } catch (e) {
        confirmedOnline = false;
      } finally {
        this._posOnlineProbeInProgress = false;
      }

      if (!confirmedOnline) {
        return;
      }
      // When the cart is empty, we auto-sync offline sales in the background and
      // then reload the page afterwards (even if there were no pending sales).
      // We still let the global offline sync handler perform the actual API work.
      if (!hadActiveCart) {
        try {
          if (Util && Util.offlinePos && Util.offlinePos.getOfflineSales) {
            const queue = Util.offlinePos.getOfflineSales() || [];
            const pendingCount = queue.filter(
              s => s && (s.status === 'pending' || s.status === 'syncing')
            ).length;
            if (pendingCount > 0) {
              const msg = pendingCount === 1 
                ? (this.$t ? this.$t('pos.Syncing_offline_sales') : 'Syncing offline sales')
                : (this.$t ? `${this.$t('pos.Syncing_offline_sales')} (${pendingCount})` : `Syncing ${pendingCount} offline sales...`);
              this.makeToast && this.makeToast('info', msg, this.$t ? this.$t('Notice') : 'Notice');
              // Ask POS to reload after global offline sync completes successfully.
              this.reloadAfterOfflineSync = true;
            } else {
              // No pending offline sales: nothing to sync, so reload immediately.
              this.reloadAfterOfflineSync = false;
              if (typeof window !== 'undefined' && window.location && typeof window.location.reload === 'function') {
                try { window.location.reload(); } catch (e) {}
              }
            }
          }
        } catch (e) {}
      }
      // If there is an active checkout when the connection is restored, show a
      // non-blocking confirmation modal offering to reload now or after
      // completing the current sale.
      if (hadActiveCart) {
        this.onlineReloadModalVisible = true;
        this.onlineReloadAfterSale = false;
      }
      // Do NOT call this.trySyncOfflineSales() here; globalOfflineSync will run
      // the sync once per online event, which prevents duplicate submissions.
    },
    handleOffline() {
      // Respect the System Settings → Offline Sync toggle: when disabled, keep
      // the POS in online mode so the offline UI / queue is bypassed and any
      // sale attempt will surface the network error directly.
      if (!this.offlineSyncEnabled) {
        this.isOnline = true;
        return;
      }
      this.isOnline = false;
      // Reset reachability so the next successful ping can trigger reconnect UX.
      this.backendReachable = false;
      try {
        const msg = this.$t ? this.$t('pos.Offline_Mode') : 'Offline mode enabled';
        this.makeToast && this.makeToast('warning', msg, this.$t ? this.$t('Warning') : 'Warning');
      } catch (e) {}
      // Any time we go offline, reset the online reload modal state.
      this.onlineReloadModalVisible = false;
      this.onlineReloadAfterSale = false;
      this.reloadAfterOfflineSync = false;
    },
    refreshOfflineSalesCount() {
      try {
        if (!Util || !Util.offlinePos || !Util.offlinePos.getOfflineSales) {
          this.offlineSalesCount = 0;
          return;
        }
        const list = Util.offlinePos.getOfflineSales() || [];
        // Only count sales that are still pending or actively syncing.
        this.offlineSalesCount = list.filter(s => s && (s.status === 'pending' || s.status === 'syncing')).length;
        // If there are no pending/syncing offline sales, clear any residual shadow stock
        if (this.offlineSalesCount === 0) {
          try {
            if (Util && Util.shadowStock && Util.shadowStock.clearAll) {
              Util.shadowStock.clearAll();
            }
          } catch (e2) {}
        }
      } catch (e) {
        this.offlineSalesCount = 0;
      }
    },
    // Handle result of auto/offline sync (both global auto-sync and local POS sync
    // call this so the feedback is consistent with clicking the offline sync button).
    handleAutoOfflineSyncResult(payload) {
      try {
        // Always refresh badge/count after any sync attempt
        this.refreshOfflineSalesCount();
      } catch (e) {}

      if (!payload || typeof this.makeToast !== 'function') return;
      const syncedCount = Number(payload.syncedCount || 0);
      const lastError = payload.lastError || null;

      if (syncedCount > 0) {
        const successMsg = syncedCount === 1
          ? '1 offline sale synced successfully'
          : `${syncedCount} offline sales synced successfully`;
        this.makeToast(
          'success',
          successMsg,
          this.$t ? this.$t('Success') : 'Success'
        );
        // If we are online again and there is an active cart, show the same
        // reload confirmation modal as on connection restore. This covers cases
        // where the browser `online` event is missed but sync succeeded.
        try {
          const hadActiveCart = this.details && this.details.length > 0;
          if (hadActiveCart && this.isOnline && !this.onlineReloadModalVisible) {
            this.onlineReloadAfterSale = false;
            this.onlineReloadModalVisible = true;
          }
        } catch (e) {}
        // If we came back online with an empty cart and requested an
        // auto-reload after offline sync, perform it now.
        if (this.reloadAfterOfflineSync && this.details && this.details.length === 0) {
          this.reloadAfterOfflineSync = false;
          if (typeof window !== 'undefined' && window.location && typeof window.location.reload === 'function') {
            try { window.location.reload(); } catch (e) {}
          }
        } else {
          // Offline sales that just flushed to the server decremented stock
          // on the backend. Proactively pull a delta so the grid reflects
          // those changes immediately (the periodic timer would eventually
          // catch up, but waiting ~30s is unnecessary here).
          try { this.syncProductsDelta(); } catch (e) {}
        }
      } else if (lastError) {
        const errDetail = String(lastError || '');
        // Some old/invalid offline records may produce low‑level validation
        // messages (e.g. "validation.required"). These are not actionable for
        // the cashier and the records are marked as "failed" and skipped on
        // future syncs, so we silently ignore them to avoid noisy toasts.
        const lower = errDetail.toLowerCase();
        const looksLikeValidationKey =
          lower.includes('validation.') ||
          lower.includes('validation_required') ||
          lower === 'validation.required';
        if (looksLikeValidationKey) {
          return;
        }

        const short = errDetail.slice(0, 200);
        const baseMsg = 'Failed to sync offline sales';
        const fullMsg = short ? `${baseMsg}: ${short}` : baseMsg;
        this.makeToast(
          'danger',
          fullMsg,
          this.$t ? this.$t('Failed') : 'Failed'
        );
      }
    },
    async trySyncOfflineSales() {
      if (this.offlineSyncInProgress) return;
      // Check online status defensively
      if (typeof window !== 'undefined') {
        try {
          if (window.navigator && window.navigator.onLine === false) {
            if (this.offlineSyncEnabled) this.isOnline = false;
            return;
          }
        } catch (e) {}
      }

      // Confirm backend reachability before attempting any sync.
      // This prevents DevTools/flaky "online" events from triggering sync while
      // still effectively offline.
      try {
        const ok = await this.pingBackend();
        if (!ok) {
          return;
        }
      } catch (e) {
        return;
      }

      this.offlineSyncInProgress = true;
      // Notify UI (via global event bus) that POS offline sync has started
      try {
        if (typeof window !== 'undefined' && window.Fire && window.Fire.$emit) {
          window.Fire.$emit('offline-sync:start');
        }
      } catch (e) {}
      this.offlineLastSyncError = null;
      let syncedCount = 0;
      try {
        if (!Util || !Util.offlinePos || !Util.offlinePos.getOfflineSales) {
          return;
        }
        const queue = Util.offlinePos.getOfflineSales() || [];
        for (let i = 0; i < queue.length; i++) {
          const sale = queue[i];
          // Skip already-synced, failed or in-progress records
          if (!sale || !sale.payload || sale.status === 'synced' || sale.status === 'syncing' || sale.status === 'failed') continue;
          try {
            // Mark this sale as "syncing" in the shared offline queue so that
            // other sync workers (global/offline, other tabs) do not submit it
            // concurrently.
            try {
              if (Util && Util.offlinePos && Util.offlinePos.markSaleAsSyncing) {
                Util.offlinePos.markSaleAsSyncing(sale.id);
              }
            } catch (e) {}

            // Normalize payload to ensure required keys such as sale_unit_id exist
            const basePayload = sale.payload || {};
            const normalizedDetails = Array.isArray(basePayload.details)
              ? basePayload.details.map(d => ({
                  ...d,
                  sale_unit_id:
                    d && Object.prototype.hasOwnProperty.call(d, 'sale_unit_id')
                      ? d.sale_unit_id
                      : (d && d.sale_unit_id) || null,
                }))
              : basePayload.details;
            const payload = {
              ...basePayload,
              // Include offline_id so backend can optionally enforce idempotency
              offline_id: sale.id,
              // When the sale was rung up: the server dates the invoice with it
              // (if within the last 7 days) instead of the sync time.
              offline_created_at: basePayload.offline_created_at || sale.createdAt || null,
              details: normalizedDetails,
            };

            // Use absolute API path to avoid hitting SPA routes (e.g. /app/pos/create_pos)
            const response = await axios.post('/pos/create_pos', payload);
            if (response && response.data && response.data.success === true) {
              Util.offlinePos.markSaleAsSynced(sale.id, response.data.id);
              syncedCount++;
              // On success, clear shadow stock deductions for this sale so we don't double-subtract
              try {
                if (Util && Util.shadowStock && Util.shadowStock.revertDeductions) {
                  Util.shadowStock.revertDeductions(sale.id);
                }
              } catch (e) {}
            } else {
              Util.offlinePos.markSaleAsFailed(
                sale.id,
                'Invalid response from server',
                response && response.status
              );
              // Restore shadow stock for this failed sale
              try {
                if (Util && Util.shadowStock && Util.shadowStock.revertDeductions) {
                  Util.shadowStock.revertDeductions(sale.id);
                }
              } catch (e) {}
            }
          } catch (error) {
            const isNetworkError = !error.response || error.message === 'Network Error';
            if (typeof window !== 'undefined') {
              try {
                if (window.navigator && window.navigator.onLine === false) {
                  if (this.offlineSyncEnabled) this.isOnline = false;
                }
              } catch (e) {}
            }
            if (isNetworkError && !this.isOnline) {
              // Still offline, stop and retry later
              break;
            }
            const msg =
              (error.response &&
                (error.response.data &&
                  (error.response.data.message || error.response.data.error))) ||
              error.message ||
              'Unknown error';
            Util.offlinePos.markSaleAsFailed(
              sale.id,
              msg,
              error.response && error.response.status
            );
            this.offlineLastSyncError = msg;
            // For non-network errors, rollback local shadow stock to keep UI consistent
            if (!isNetworkError) {
              try {
                if (Util && Util.shadowStock && Util.shadowStock.revertDeductions) {
                  Util.shadowStock.revertDeductions(sale.id);
                }
              } catch (e) {}
            }
          }
        }
      } finally {
        this.offlineSyncInProgress = false;
        this.refreshOfflineSalesCount();
        // Notify UI that POS offline sync has finished
        try {
          if (typeof window !== 'undefined' && window.Fire && window.Fire.$emit) {
            window.Fire.$emit('offline-sync:end', { syncedCount, lastError: this.offlineLastSyncError });
          }
        } catch (e) {}
        // Show same feedback as auto-sync handler
        this.handleAutoOfflineSyncResult({ syncedCount, lastError: this.offlineLastSyncError });
      }
    },
    syncOfflineSales() {
      if (!this.isOnline) {
        const msg = this.$t ? this.$t('pos.Offline_Mode') : 'You are currently offline';
        this.makeToast && this.makeToast('warning', msg, this.$t ? this.$t('Warning') : 'Warning');
        return;
      }
      this.trySyncOfflineSales();
    },
  },
};
