<template>
  <div class="pos-scope" :class="{ 'pos-dark': posUi.dark }" :style="posThemeStyle">
  <div class="pos-codecanyon" style="display: flex; flex-direction: column; height: 100vh; height: 100dvh; background: var(--pos-bg); color: var(--pos-text); font-family: 'Inter', 'Cairo', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; -webkit-font-smoothing: antialiased; overflow: hidden;">

    <!-- ============================================================
         TOP TOOLBAR (desktop / tablet)
         ============================================================ -->
    <nav v-if="productsReady" class="pos-shell-header" style="display: flex; align-items: center; gap: 8px; padding: 0 16px; flex-shrink: 0; flex-grow: 0; border-bottom: 1px solid var(--pos-border-soft); background: var(--pos-surface); box-shadow: var(--pos-shadow); position: relative; z-index: 6;">

      <!-- Brand block (28x28 logo only on mobile; register info follows as a sibling) -->
      <div class="pos-shell-brand-block" style="display: flex; align-items: center; gap: 10px; padding-inline-end: 14px; border-inline-end: 1px solid var(--pos-border-soft); height: 36px;">
        <div class="pos-brand-logo" :class="{ 'is-fallback': !(currentUser && currentUser.logo) }" style="width: 36px; height: 36px; border-radius: 10px; display: grid; place-items: center; font-weight: 700; font-size: 15px; overflow: hidden; flex-shrink: 0;">
          <img v-if="currentUser && currentUser.logo" :src="'/images/'+currentUser.logo" alt="logo" style="width: 100%; height: 100%; object-fit: contain;" />
          <span v-else>{{ (currentUser && currentUser.company) ? (currentUser.company[0] || 'P') : 'P' }}</span>
        </div>
      </div>

      <!-- Register status (text + OPEN/CLOSED pill) — sibling so it can wrap on its own row on mobile -->
      <div v-if="registerEnabled" class="pos-shell-register-status" style="display: inline-flex; align-items: center; gap: 10px;">
        <div style="font-size: 13px; font-weight: 600; color: var(--pos-text); white-space: nowrap;">
          {{ $i18n.locale === 'ar' ? 'الوردية' : 'Register' }}<span v-if="currentRegister && currentRegister.id"> #{{ currentRegister.id }}</span>
        </div>
        <button
          v-if="isOnline"
          type="button"
          @click="shiftDrawerOpen = true"
          :title="(currentRegister && currentRegister.status === 'open') ? $t('Close Register') : $t('Open Register')"
          class="pos-shift-chip"
          style="display: inline-flex; align-items: center; gap: 6px; height: 26px; padding: 0 10px; border-radius: 99px; font-size: 12px; font-weight: 600; font-family: inherit; cursor: pointer; border: 1px solid transparent;"
          :style="{ background: (currentRegister && currentRegister.status === 'open') ? 'var(--pos-success-soft)' : 'var(--pos-danger-soft)', color: (currentRegister && currentRegister.status === 'open') ? 'var(--pos-success-strong)' : 'var(--pos-danger-strong)', borderColor: (currentRegister && currentRegister.status === 'open') ? 'rgba(var(--pos-success-rgb), 0.28)' : 'var(--pos-danger-border)' }">
          <span style="width: 7px; height: 7px; border-radius: 99px; background: currentColor; box-shadow: 0 0 0 3px rgba(255,255,255,0.6);"></span>
          <span v-if="currentRegister && currentRegister.status === 'open'">{{ $i18n.locale === 'ar' ? 'مفتوحة' : 'Open' }}</span>
          <span v-else>{{ $i18n.locale === 'ar' ? 'مقفولة' : 'Closed' }}</span>
        </button>
      </div>

      <!-- Selectors -->
      <div
        role="button"
        tabindex="0"
        class="pos-wh-trigger"
        :class="{ 'is-active': sale.warehouse_id }"
        :title="$t('Select_Warehouse')"
        @click="whDrawerOpen = true"
        @keydown.enter.prevent="whDrawerOpen = true"
        @keydown.space.prevent="whDrawerOpen = true"
      >
        <span class="pos-wh-trigger-icon">
          <lucide-icon name="warehouse" />
          <span class="pos-wh-trigger-icon-pulse" v-if="sale.warehouse_id"></span>
        </span>
        <span class="pos-wh-trigger-body">
          <span class="pos-wh-trigger-eyebrow">{{ $i18n.locale === 'ar' ? 'الفرع أو المخزن' : 'Warehouse' }}</span>
          <span class="pos-wh-trigger-label">{{ selectedWarehouseLabel }}</span>
        </span>
        <lucide-icon name="chevron-down" class="pos-wh-trigger-caret" />
      </div>
      <div
        v-if="pos_settings.show_categories && isOnline"
        role="button"
        tabindex="0"
        class="pos-cat-trigger"
        :class="{ 'is-active': category_id }"
        :title="$t('pos.All_Categories')"
        @click="catDrawerOpen = true"
        @keydown.enter.prevent="catDrawerOpen = true"
        @keydown.space.prevent="catDrawerOpen = true"
      >
        <span class="pos-cat-trigger-icon">
          <lucide-icon name="folder" />
        </span>
        <span class="pos-cat-trigger-label">{{ selectedCategoryLabel }}</span>
        <span
          v-if="category_id"
          class="pos-cat-trigger-clear"
          role="button"
          tabindex="0"
          :title="$t('Clear')"
          @click.stop="selectCategory(null)"
          @keydown.enter.stop.prevent="selectCategory(null)"
          @keydown.space.stop.prevent="selectCategory(null)"
        >
          <lucide-icon name="x" />
        </span>
        <lucide-icon v-else name="chevron-down" class="pos-cat-trigger-caret" />
      </div>
      <div
        v-if="pos_settings.show_brands && isOnline"
        role="button"
        tabindex="0"
        class="pos-cat-trigger pos-brand-trigger"
        :class="{ 'is-active': brand_id }"
        :title="$t('pos.All_Brands')"
        @click="brandDrawerOpen = true"
        @keydown.enter.prevent="brandDrawerOpen = true"
        @keydown.space.prevent="brandDrawerOpen = true"
      >
        <span class="pos-cat-trigger-icon">
          <lucide-icon name="tag" />
        </span>
        <span class="pos-cat-trigger-label">{{ selectedBrandLabel }}</span>
        <span
          v-if="brand_id"
          class="pos-cat-trigger-clear"
          role="button"
          tabindex="0"
          :title="$t('Clear')"
          @click.stop="selectBrand(null)"
          @keydown.enter.stop.prevent="selectBrand(null)"
          @keydown.space.stop.prevent="selectBrand(null)"
        >
          <lucide-icon name="x" />
        </span>
        <lucide-icon v-else name="chevron-down" class="pos-cat-trigger-caret" />
      </div>
      <!-- Spacer pushes everything that follows to the right side (matches POS.html) -->
      <div style="flex: 1;"></div>

      <!-- Customer select (right side, like POS.html "Walk-in customer") -->
      <div
        role="button"
        tabindex="0"
        class="pos-cust-trigger"
        :class="{ 'is-active': selectedClientId }"
        :title="$t('Select_Customer')"
        @click="custDrawerOpen = true"
        @keydown.enter.prevent="custDrawerOpen = true"
        @keydown.space.prevent="custDrawerOpen = true"
      >
        <span class="pos-cust-trigger-avatar" :style="selectedClientId ? { background: catColor(selectedClientId) } : {}">
          <span v-if="selectedClientId">{{ catInitial(selectedCustomerLabel) }}</span>
          <lucide-icon v-else name="user" />
        </span>
        <span class="pos-cust-trigger-body">
          <span class="pos-cust-trigger-eyebrow">{{ $t('Customer') || 'Customer' }}</span>
          <span class="pos-cust-trigger-label">{{ selectedCustomerLabel }}</span>
        </span>
        <lucide-icon name="chevron-down" class="pos-cust-trigger-caret" />
      </div>

      <!-- Quick add customer -->
      <button
        v-if="isQuickAddCustomerEnabled && isOnline"
        @click="Quick_Add_Client"
        :title="$t('Quick_Add_Customer')"
        class="pos-shell-icon-btn pos-shell-quickadd-btn"
        style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-primary-soft-2); background: var(--pos-primary-soft); color: var(--pos-primary); display: inline-flex; align-items: center; justify-content: center; padding: 0; cursor: pointer; transition: all 120ms ease;">
        <lucide-icon name="user-plus" style="font-size: 15px;" />
      </button>

      <!-- Vertical divider (matches POS.html separator before icon cluster) -->
      <div style="width: 1px; height: 24px; background: var(--pos-border); margin: 0 4px;"></div>

      <!-- Today's sales -->
      <button
        v-if="isOnline"
        @click="get_today_sales"
        :title="$t('Today_Sales')"
        class="pos-shell-icon-btn pos-shell-today-btn"
        style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); display: inline-flex; align-items: center; justify-content: center; padding: 0; cursor: pointer; transition: all 120ms ease;">
        <lucide-icon name="receipt" style="font-size: 15px;" />
      </button>

      <!-- Phase 7: recent sales (reprint / return / exchange) -->
      <button
        v-if="isOnline"
        @click="recentSalesOpen = true"
        :title="$t('Pos_recent_sales')"
        class="pos-shell-icon-btn pos-shell-recent-btn"
        style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); display: inline-flex; align-items: center; justify-content: center; padding: 0; cursor: pointer; transition: all 120ms ease;">
        <lucide-icon name="history" style="font-size: 15px;" />
      </button>

      <!-- Phase 7: price check / stock in every branch (F10) -->
      <button
        v-if="isOnline"
        @click="priceCheckOpen = true"
        :title="$t('Pos_price_check') + ' (F10)'"
        class="pos-shell-icon-btn pos-shell-pricecheck-btn"
        style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); display: inline-flex; align-items: center; justify-content: center; padding: 0; cursor: pointer; transition: all 120ms ease;">
        <lucide-icon name="tag" style="font-size: 15px;" />
      </button>

      <!-- Product return -->
      <button
        v-if="isOnline && currentUserPermissions && currentUserPermissions.includes('Sale_Returns_add')"
        @click="openReturnModal"
        :title="$t('POS_Return') || 'Product Return'"
        class="pos-shell-icon-btn pos-shell-return-btn"
        style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); display: inline-flex; align-items: center; justify-content: center; padding: 0; cursor: pointer; transition: all 120ms ease;">
        <lucide-icon name="undo" style="font-size: 15px;" />
      </button>

      <!-- Phase 4 – W2-A: exchange (استبدال) -->
      <button
        v-if="isOnline && currentUserPermissions && currentUserPermissions.includes('Sale_Returns_add')"
        @click="openExchangeModal"
        :title="$t('POS_Exchange') || 'Exchange'"
        class="pos-shell-icon-btn pos-shell-exchange-btn"
        :style="{ width: '32px', height: '32px', borderRadius: '8px', border: '1px solid ' + (exchange ? 'var(--pos-primary)' : 'var(--pos-border)'), background: exchange ? 'var(--pos-primary-soft)' : 'var(--pos-surface)', color: exchange ? 'var(--pos-primary)' : 'var(--pos-text-2)', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', padding: 0, cursor: 'pointer' }">
        <lucide-icon name="repeat" style="font-size: 15px;" />
      </button>

      <!-- Offline / sync -->
      <button
        v-if="!isOnline || offlineSalesCount > 0"
        @click="syncOfflineSales"
        :title="offlineStatusTitle"
        class="pos-shell-icon-btn pos-shell-sync-btn"
        :style="{ width: '32px', height: '32px', borderRadius: '8px', border: '1px solid ' + (!isOnline ? 'var(--pos-danger-border)' : 'var(--pos-border)'), background: !isOnline ? 'var(--pos-danger-soft)' : 'var(--pos-surface)', color: !isOnline ? 'var(--pos-danger-strong)' : 'var(--pos-text-2)', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', padding: 0, cursor: 'pointer', position: 'relative' }">
        <lucide-icon name="cloud" style="font-size: 15px;" />
        <span v-if="offlineSalesCount > 0" style="position: absolute; top: -4px; right: -4px; min-width: 16px; height: 16px; padding: 0 4px; background: var(--pos-danger); color: #fff; font-size: 10px; font-weight: 700; border-radius: 99px; display: inline-flex; align-items: center; justify-content: center; font-family: var(--pos-font-num);">{{ offlineSalesCount }}</span>
      </button>

      <!-- POS settings -->
      <button
        v-if="currentUserPermissions && currentUserPermissions.includes('pos_settings') && isOnline"
        type="button"
        :title="$t('Pos_Settings')"
        class="pos-shell-icon-btn pos-shell-settings-btn"
        style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); display: inline-flex; align-items: center; justify-content: center; padding: 0;"
        @click="open_pos_settings_modal">
        <lucide-icon name="settings" style="font-size: 15px;" />
      </button>

      <!-- Languages -->
      <b-dropdown
        v-if="show_language && isOnline"
        id="lang-dd"
        right offset="8" boundary="window"
        toggle-class="dropdown-toggle-no-caret p-0 bg-transparent border-0"
        menu-class="pos-shell-dropdown-menu"
        no-caret variant="link">
        <template #button-content>
          <span class="pos-shell-dd-icon" :title="$t('Languages') || 'Languages'" style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); display: inline-flex; align-items: center; justify-content: center;">
            <lucide-icon name="globe" style="font-size: 15px;" />
          </span>
        </template>
        <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 4px; padding: 8px; min-width: 220px;">
          <button v-for="lang in languages_available" :key="lang.locale" @click="SetLocal(lang.locale)" style="display: flex; align-items: center; gap: 8px; padding: 6px 8px; background: transparent; border: 0; border-radius: 6px; cursor: pointer; color: var(--pos-text); font-size: 13px; text-align: start;">
            <img :src="`/flags/${lang.flag}`" :alt="lang.name" style="width: 18px; height: 18px; border-radius: 99px; object-fit: cover;" />
            <span>{{ lang.name }}</span>
          </button>
        </div>
      </b-dropdown>

      <!-- Display screen dropdown -->
      <b-dropdown
        id="display-screen-dd"
        right offset="8" boundary="window"
        toggle-class="dropdown-toggle-no-caret p-0 bg-transparent border-0"
        menu-class="pos-shell-dropdown-menu"
        no-caret variant="link">
        <template #button-content>
          <span class="pos-shell-dd-icon" :title="$t('Display')" style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); display: inline-flex; align-items: center; justify-content: center;">
            <lucide-icon name="monitor" style="font-size: 15px;" />
          </span>
        </template>
        <div style="padding: 6px; min-width: 160px;">
          <button
            v-for="opt in customerDisplayScreenOptions"
            :key="opt.value"
            type="button"
            @click="onCustomerDisplayScreenChange(opt.value)"
            :style="{ display: 'block', width: '100%', textAlign: 'start', padding: '8px 10px', fontSize: '13px', borderRadius: '8px', background: customer_display_screen_id === opt.value ? 'var(--pos-primary-soft)' : 'transparent', color: customer_display_screen_id === opt.value ? 'var(--pos-primary)' : 'var(--pos-text)', border: 0, cursor: 'pointer' }">
            {{ opt.label }}
          </button>
        </div>
      </b-dropdown>

      <!-- Calculator -->
      <button
        @click="openCalculator"
        :title="$t('Calculator') || 'Calculator'"
        class="pos-shell-icon-btn pos-shell-calc-btn"
        style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); display: inline-flex; align-items: center; justify-content: center; padding: 0; cursor: pointer; transition: all 120ms ease;">
        <lucide-icon name="calculator" style="font-size: 15px;" />
      </button>

      <!-- Fullscreen -->
      <button
        @click="handleFullScreen"
        :title="$t('Fullscreen')"
        class="pos-shell-icon-btn pos-shell-fullscreen-btn"
        style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); display: inline-flex; align-items: center; justify-content: center; padding: 0; cursor: pointer;">
        <lucide-icon name="maximize" style="font-size: 15px;" />
      </button>

      <!-- Vertical divider -->
      <div style="width: 1px; height: 24px; background: var(--pos-border); margin: 0 4px;"></div>

      <!-- User dropdown -->
      <div class="pos-shell-user-dd-wrapper" style="display: inline-flex;">
        <b-dropdown id="user-dd" right toggle-class="dropdown-toggle-no-caret p-0 bg-transparent border-0" no-caret variant="link">
          <template #button-content>
            <img v-if="currentUser && currentUser.avatar" :src="'/images/avatar/'+currentUser.avatar" alt="avatar" style="width: 32px; height: 32px; border-radius: 99px; object-fit: cover; display: block;" />
            <div v-else style="width: 32px; height: 32px; border-radius: 99px; background: linear-gradient(135deg, var(--pos-primary), var(--pos-accent)); color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 600;">{{ currentUser && currentUser.name ? currentUser.name.charAt(0).toUpperCase() : 'U' }}</div>
          </template>
          <div style="padding: 6px; min-width: 200px;">
            <div style="padding: 8px 10px; font-size: 12px; color: var(--pos-text-3); display: flex; align-items: center; gap: 6px;">
              <lucide-icon name="lock" />
              <span>{{ currentUser && (currentUser.username || currentUser.name) }}</span>
            </div>
            <router-link to="/profile" style="display: block; padding: 8px 10px; font-size: 13px; color: var(--pos-text); border-radius: 6px; text-decoration: none;">{{$t('profil')}}</router-link>
            <router-link
              v-if="currentUserPermissions && currentUserPermissions.includes('setting_system')"
              to="/settings/system"
              style="display: block; padding: 8px 10px; font-size: 13px; color: var(--pos-text); border-radius: 6px; text-decoration: none;">{{$t('Settings')}}</router-link>
            <a href="#" @click.prevent="logoutUser" style="display: block; padding: 8px 10px; font-size: 13px; color: var(--pos-danger); border-radius: 6px; text-decoration: none;">{{$t('logout')}}</a>
          </div>
        </b-dropdown>
      </div>
    </nav>

    <!-- ============================================================
         GATE LOADER
         ============================================================ -->
    <div v-else style="flex: 1; display: grid; place-items: center; background: var(--pos-bg);">
      <div style="text-align: center;">
        <div class="spinner lg spinner-primary"></div>
        <div style="margin-top: 8px; color: var(--pos-text-2); font-size: 13px;">{{ $t('Loading') }}...</div>
      </div>
    </div>

    <!-- ============================================================
         MAIN GRID  (cart left | products right)
         ============================================================ -->
    <div v-if="productsReady" class="pos-shell-main" style="flex: 1 1 auto; display: flex; flex-direction: row; align-items: stretch; min-height: 0; overflow: hidden;">

      <!-- ============ CART (LEFT) ============ -->
      <aside class="pos-shell-cart-aside" style="display: grid; grid-template-rows: 1fr auto; border-inline-end: 1px solid var(--pos-border-soft); background: var(--pos-surface); min-height: 0; overflow: hidden;">

        <!-- Mobile-only cart header (visual label, matches mockup) -->
        <div class="pos-shell-mobile-cart-header">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 16px; height: 16px; color: var(--pos-primary);">
            <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"/>
          </svg>
          <span class="pos-shell-mobile-cart-title">{{ $t('pos.Cart') || 'Cart' }} ({{ details.length }} {{ $t('pos.items') || 'items' }})</span>
        </div>

        <!-- Cart items (scrolls when content exceeds available space) -->
        <div class="pos-shell-cart-scroll" style="overflow-y: auto; overflow-x: hidden; padding: 8px; min-height: 0; height: 100%;">

          <!-- Sticky header: title + count on the left, total + clear on the right -->
          <div class="pos-cart-header">
            <div class="pos-cart-header-left">
              <span class="pos-cart-header-icon">
                <lucide-icon name="shopping-cart" />
              </span>
              <div class="pos-cart-header-text">
                <div class="pos-cart-header-title">{{ $t('Current_Cart') || 'Current Cart' }}</div>
                <div class="pos-cart-header-sub">
                  {{ details.length }} {{ details.length === 1 ? ($t('item') || 'item') : ($t('items') || 'items') }}
                </div>
              </div>
            </div>
            <div class="pos-cart-header-right">
              <div class="pos-cart-header-total">
                <span class="pos-cart-header-total-label">{{ $t('Total') || 'Total' }}</span>
                <span class="pos-cart-header-total-value">
                  {{ formatPriceWithCurrentCurrency(GrandTotal || 0, 2) }}
                </span>
              </div>
              <button
                type="button"
                class="pos-cart-header-clear-btn"
                :class="{ 'is-disabled': !details.length }"
                :disabled="!details.length"
                :title="$t('pos.Clear_all_items') || 'Clear cart'"
                @click="Reset_Pos"
              >
                <lucide-icon name="trash-2" />
              </button>
            </div>
          </div>

          <!-- Phase 7: customer balance / credit / tier + salesperson -->
          <customer-info-strip
            :client="customerStripClient"
            :sales-agents="salesAgents"
            v-model:sales-agent-id="salesAgentId"
            :currency="currentUser.currency"
            :show-salesperson="isOnline"
          />

          <!-- Phase 4 – W2-A: exchange in progress -->
          <div v-if="exchange" class="pos-exchange-banner" style="margin: 6px 0 10px; padding: 12px 14px; border: 1px solid var(--pos-accent); background: var(--pos-accent-soft); border-radius: var(--pos-radius); font-size: 13px; color: var(--pos-text);">
            <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
              <strong>{{ $t('Exchange_banner') }} {{ exchange.sale_ref }}</strong>
              <button type="button" @click="cancelExchange" style="height: 28px; padding: 0 10px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text); border-radius: 8px; font-size: 12px; font-weight: 600; cursor: pointer;">{{ $t('Exchange_cancel') }}</button>
            </div>
            <div style="color: var(--pos-text-2); margin-top: 4px;">
              <span v-for="(r, ri) in exchange.returned_names" :key="'exn-' + ri">{{ r.name }} × {{ r.quantity }}<span v-if="ri < exchange.returned_names.length - 1">، </span></span>
            </div>
            <div style="display: flex; justify-content: space-between; margin-top: 4px;">
              <span>{{ $t('Exchange_returned_value') }}</span>
              <span style="font-family: var(--pos-font-num);">−{{ formatPriceWithCurrentCurrency(exchange.return_total, 2) }}</span>
            </div>
            <div style="display: flex; justify-content: space-between; font-weight: 700;">
              <span>{{ exchangeDifference > 0 ? $t('Exchange_customer_pays') : (exchangeDifference < 0 ? $t('Exchange_shop_refunds') : $t('Exchange_even')) }}</span>
              <span style="font-family: var(--pos-font-num);">{{ formatPriceWithCurrentCurrency(Math.abs(exchangeDifference), 2) }}</span>
            </div>
          </div>

          <!-- Empty state — cart icon + 2-line copy (matches POS.html) -->
          <div v-if="details.length === 0" class="pos-empty-state" style="padding: 48px 16px; text-align: center; color: var(--pos-text-3);">
            <span class="pos-empty-state-icon">
              <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="width: 28px; height: 28px;">
                <path d="M3 4h2l2 9h9l1.5-6H6"/><circle cx="8" cy="16.5" r="1"/><circle cx="15" cy="16.5" r="1"/>
              </svg>
            </span>
            <div style="font-size: 14px; font-weight: 600; margin-bottom: 4px; color: var(--pos-text);">{{ $t('pos.No_items_added') || 'Cart is empty' }}</div>
            <div style="font-size: 12px; color: var(--pos-text-3);">{{ $t('pos.Select_products_from_right_panel') || 'Scan or click a product to begin' }}</div>
          </div>

          <!-- Cart items list — 3-col grid: thumb | details | actions/total -->
          <div v-else style="display: flex; flex-direction: column;">
            <div
              v-for="(item, index) in details"
              :key="item.detail_id != null ? 'd' + item.detail_id : 'i' + index"
              class="pos-shell-cart-row"
              style="display: grid; transition: background 120ms ease, border-color 120ms ease;">

              <!-- Thumb: product image when available + setting on, else initials swatch.
                   Mirrors the product-card behaviour at the grid above so the
                   cart row reuses the same image source / fallback rules. -->
              <div
                class="pos-cart-thumb"
                style="align-self: center; display: grid; place-items: center; font-weight: 700; color: rgba(var(--pos-ink-rgb), 0.55); letter-spacing: 0.02em; text-transform: uppercase;"
                :style="{
                  background: (pos_settings.show_product_images && item.image)
                    ? '#ffffff'
                    : 'var(--pos-primary-soft)',
                  backgroundImage: (pos_settings.show_product_images && item.image)
                    ? 'url(' + resolveProductImage(item.image) + ')'
                    : null,
                  backgroundRepeat: 'no-repeat',
                  backgroundPosition: 'center',
                  backgroundSize: 'contain',
                  border: (pos_settings.show_product_images && item.image) ? '1px solid var(--pos-border)' : '0'
                }">
                <span v-if="!(pos_settings.show_product_images && item.image)">
                  {{ (String(item.name || '').replace(/^\[[^\]]*\]\s*/, '') || 'P').split(/[ ·]/).filter(Boolean).slice(0,2).map(w => w[0]).join('') }}
                </span>
              </div>

              <!-- Details: name (title) → SKU (subtitle) → qty + unit price + price-type.
                   SKU was previously inline with name (flex-end), which left it
                   floating awkwardly next to the right column's subtotal and
                   created blank space between name and SKU when names were
                   short. Promoted to its own subtitle line so the middle
                   column reads top-to-bottom as title / subtitle / controls. -->
              <div style="min-width: 0; display: flex; flex-direction: column; justify-content: center; gap: 2px;">
                <!-- Name -->
                <div class="pos-cart-name" :title="item.name">{{ item.name }}</div>

                <!-- SKU subtitle -->
                <div v-if="item.code" class="pos-cart-sku">SKU · {{ item.code }}</div>

                <!-- Phase 7: line note (edit via the line's edit modal) -->
                <div v-if="item.note" class="pos-cart-note" :title="item.note">✎ {{ item.note }}</div>

                <!-- Controls row: qty stepper + unit price + price-type -->
                <div class="pos-cart-controls" style="display: flex; align-items: center; gap: 8px; margin-top: 4px;">
                  <!-- qty stepper -->
                  <div class="pos-qty-stepper">
                    <button class="pos-qty-btn" @click="decrement(item, item.detail_id)" :title="$t('pos.Decrease')" :aria-label="$t('pos.Decrease')">−</button>
                    <input class="pos-qty-input" v-model.number="item.quantity" type="text" inputmode="decimal" @focus="$event.target.select()" @change="Verified_Qty(item, item.detail_id)" @keydown.enter.prevent="$event.target.blur(); focusCatalogSearch()" />
                    <button class="pos-qty-btn" @click="increment(item.detail_id)" :title="$t('pos.Increase')" :aria-label="$t('pos.Increase')">+</button>
                  </div>
                  <!-- × unit price (darker + larger so the per-unit math reads at a glance) -->
                  <span class="pos-cart-unit">× {{ formatPriceWithCurrentCurrency(item.Total_price, 2) }}</span>
                  <!-- Price type (sized to match qty stepper, dark text instead of muted) -->
                  <select class="pos-cart-select" v-model="item.price_type" @change="onChangePriceType(item)">
                    <option value="retail">{{ $t('Retail Price') }}</option>
                    <option value="wholesale">{{ $t('Wholesale Price') }}</option>
                  </select>
                  <!-- Multi-Pack Selling: per-line pack picker (only when packs exist) -->
                  <select class="pos-cart-select" v-if="item.packs && item.packs.length" v-model="item.product_pack_id" @change="onChangePack(item)" :title="$t('Pack')">
                    <option v-for="pack in item.packs" :key="'pk-'+item.detail_id+'-'+pack.id" :value="pack.id" :disabled="!isOversellingAllowed && item.product_type !== 'is_service' && Number(pack.multiplier) > 1 && Number(pack.multiplier) > Number(item.current)">{{ pack.name }} (×{{ pack.multiplier }})<template v-if="!isOversellingAllowed && item.product_type !== 'is_service' && Number(pack.multiplier) > 1 && Number(pack.multiplier) > Number(item.current)"> — {{ $t('Out_of_Stock') || 'out of stock' }}</template></option>
                  </select>
                </div>
              </div>

              <!-- Right column: edit/remove top, line total bottom -->
              <div style="display: flex; flex-direction: column; align-items: flex-end; justify-content: space-between; gap: 4px;">
                <div style="display: inline-flex; gap: 2px;">
                  <button
                    v-if="currentUserPermissions && currentUserPermissions.includes('edit_product_sale')"
                    type="button"
                    @mousedown.prevent
                    @click="Modal_Updat_Detail(item)"
                    :title="$t('pos.Edit')"
                    class="pos-cart-icon-btn">
                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="width: 15px; height: 15px;">
                      <path d="M14 3l3 3-9 9H5v-3z"/>
                    </svg>
                  </button>
                  <button
                    type="button"
                    @mousedown.prevent
                    @click="delete_Product_Detail(item.detail_id)"
                    :title="$t('pos.Remove')"
                    class="pos-cart-icon-btn is-danger">
                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" style="width: 15px; height: 15px;">
                      <path d="m5 5 10 10M15 5 5 15"/>
                    </svg>
                  </button>
                </div>
                <div class="pos-cart-line-total">{{ formatPriceWithCurrentCurrency(item.subtotal, 2) }}</div>
              </div>

              <!-- Batches panel (full-width, only for tracked items) -->
              <div v-if="item.is_batch_tracked" style="grid-column: 1 / -1; margin-top: 8px; padding: 10px; background: var(--pos-surface-2); border-radius: var(--pos-radius-sm);">
                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
                  <div style="font-size: 11px; font-weight: 600; color: var(--pos-text-2); display: inline-flex; align-items: center; gap: 4px;">
                    <svg viewBox="0 0 24 24" width="13" height="13" fill="currentColor">
                      <path d="M12 2L2 7v10l10 5 10-5V7L12 2zm0 2.24L19.53 8 12 11.76 4.47 8 12 4.24zM4 9.51l7 3.5V20l-7-3.5V9.51zm16 0V16.5L13 20v-7l7-3.49z"/>
                    </svg>
                    <span>{{ $t('Batches') || 'Batches' }}</span>
                    <span style="font-size: 10px; color: var(--pos-text-3); font-family: var(--pos-font-num); font-weight: 400; margin-left: 4px;">
                      {{ (item.batches || []).length }} {{ $t('items') || 'items' }}
                      <template v-if="(item.batches || []).length">· {{ formatNumber(batch_total_qty(item), 2) }} / {{ formatNumber(Number(item.quantity) || 0, 2) }}</template>
                    </span>
                  </div>
                  <button type="button" @click="add_batch_to_detail(item)" style="height: 24px; padding: 0 8px; background: var(--pos-primary-soft); color: var(--pos-primary); border: 0; border-radius: 5px; font-size: 11px; font-weight: 600; cursor: pointer;">+ {{ $t('Add') || 'Add' }}</button>
                </div>
                <div v-if="item.batches_loading" style="font-size: 11px; color: var(--pos-text-3); padding: 4px 0;">{{ $t('Loading') || 'Loading...' }}</div>
                <div v-else-if="!(item.available_batches && item.available_batches.length)" style="font-size: 11px; color: var(--pos-danger); padding: 4px 0;">{{ $t('No_Batches_Available') || 'No available batches for this product in the selected warehouse' }}</div>
                <div v-else-if="!item.batches || item.batches.length === 0" style="font-size: 11px; color: var(--pos-danger); padding: 4px 0;">{{ $t('Choose_Batch') || 'Choose a batch' }}</div>
                <div v-else style="display: flex; flex-direction: column; gap: 6px;">
                  <div v-for="(b, bIdx) in item.batches" :key="'pb-' + item.detail_id + '-' + bIdx" style="display: grid; grid-template-columns: 1fr 80px 24px; gap: 6px; align-items: center;">
                    <v-select
                      :value="b.product_batch_id"
                      :options="item.available_batches.map(ab => ({ label: ab.batch_no + (ab.expiry_date ? ' · ' + ($t('Exp') || 'Exp') + ' ' + ab.expiry_date : '') + ' · ' + ab.qty_available, value: ab.id }))"
                      :reduce="opt => opt.value"
                      :placeholder="$t('Choose_Batch') || 'Choose batch'"
                      :append-to-body="true"
                      @input="val => on_batch_select(item, bIdx, val)"
                    />
                    <input
                      type="text"
                      inputmode="decimal"
                      :value="b.qty"
                      @input="evt => on_batch_qty_input(b, evt.target.value)"
                      :placeholder="$t('Quantity')"
                      style="height: 32px; padding: 0 8px; border-radius: 6px; background: var(--pos-surface); font-size: 12px; font-family: var(--pos-font-num); color: var(--pos-text); outline: none; width: 100%;"
                      :style="{ border: '1px solid ' + ((Number(b.qty) > (Number(b.qty_available) || 0)) ? '#fca5a5' : 'var(--pos-border)') }"
                    />
                    <button type="button" @click="remove_batch_from_detail(item, bIdx)" :title="$t('pos.Remove')" style="width: 24px; height: 24px; background: transparent; border: 0; color: var(--pos-text-3); cursor: pointer; padding: 0; border-radius: 5px; display: inline-flex; align-items: center; justify-content: center; font-size: 16px;">×</button>
                  </div>
                </div>
                <div v-if="!item.batches_loading && batch_line_error(item)" style="margin-top: 6px; font-size: 11px; color: var(--pos-danger);">{{ batch_line_error(item) }}</div>
              </div>

              <!-- Serial / IMEI panel (full-width, only for serialized items) -->
              <div v-if="item.is_imei" style="grid-column: 1 / -1; margin-top: 8px; padding: 10px; background: var(--pos-surface-2); border-radius: var(--pos-radius-sm);">
                <serial-numbers-field
                  mode="select"
                  v-model="item.serial_numbers"
                  :required-count="item.quantity"
                  :product-id="item.product_id"
                  :product-variant-id="item.product_variant_id"
                  :warehouse-id="sale.warehouse_id"
                />
              </div>
            </div>
          </div>
        </div>

        <!-- Totals / charges -->
        <div class="pos-shell-totals" style="border-top: 1px solid var(--pos-border-soft); padding: 12px 16px; background: var(--pos-surface);">

          <!-- Charges row — matches POS.html FieldNum (no uppercase, prefix/suffix inside box without borders) -->
          <details v-if="details.length && currentUserPermissions?.includes('edit_tax_discount_shipping_sale')" class="pos-sale-options">
            <summary>{{ $i18n.locale === 'ar' ? 'الخصم والضريبة والشحن' : 'Discount, tax and shipping' }}</summary>
          <div class="pos-shell-charges-row" style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 6px; margin-bottom: 8px;">
            <label style="display: block;">
              <div class="pos-field-label">{{ $t('pos.Tax') }} %</div>
              <div class="pos-field-box" style="display: flex; align-items: center;">
                <input v-model.number="sale.tax_rate" type="text" placeholder="0" @keyup="keyup_OrderTax" style="width: 100%; border: 0; padding: 0 8px; background: transparent; font-size: 12px; font-family: var(--pos-font-num); color: var(--pos-text); outline: none; min-width: 0;" />
                <span style="padding-right: 8px; color: var(--pos-text-3); font-size: 12px; font-family: var(--pos-font-num);">%</span>
              </div>
            </label>
            <label style="display: block;">
              <div class="pos-field-label">{{ $t('Discount') }}</div>
              <div class="pos-field-box" style="display: flex; align-items: center;">
                <button type="button" @click="toggleDiscountType" :title="sale.discount_Method === '1' ? $t('Switch_to_Fixed') : $t('Switch_to_Percentage')" style="padding-left: 8px; padding-right: 0; background: transparent; border: 0; color: var(--pos-text-3); font-size: 12px; cursor: pointer; font-family: var(--pos-font-num);">{{ sale.discount_Method === '1' ? '%' : currentUser.currency }}</button>
                <input v-model.number="sale.discount" type="text" placeholder="0" @keyup="keyup_Discount" style="width: 100%; border: 0; padding: 0 8px; background: transparent; font-size: 12px; font-family: var(--pos-font-num); color: var(--pos-text); outline: none; min-width: 0;" />
              </div>
            </label>
            <label style="display: block;">
              <div class="pos-field-label">{{ $t('Shipping') }}</div>
              <div class="pos-field-box" style="display: flex; align-items: center;">
                <span style="padding-left: 8px; color: var(--pos-text-3); font-size: 12px; font-family: var(--pos-font-num);">{{ currentUser.currency }}</span>
                <input v-model.number="sale.shipping" type="text" placeholder="0" @keyup="keyup_Shipping" style="width: 100%; border: 0; padding: 0 8px; background: transparent; font-size: 12px; font-family: var(--pos-font-num); color: var(--pos-text); outline: none; min-width: 0;" />
              </div>
            </label>
          </div>

          </details>

          <!-- Points convert row -->
          <div
            v-if="isOnline && pos_settings.enable_customer_points && clientIsEligible && currentUserPermissions && currentUserPermissions.includes('edit_tax_discount_shipping_sale')"
            :style="{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '10px', padding: '10px', background: pointsConverted ? 'var(--pos-success-soft)' : 'var(--pos-primary-soft)', borderRadius: '8px', marginBottom: '10px' }">
            <div style="min-width: 0;">
              <div style="display: inline-flex; align-items: center; gap: 6px; font-size: 11px; color: var(--pos-text-2);">
                <lucide-icon name="check" v-if="pointsConverted" />
                <span>{{ $t('Available_Points') }}</span>
                <span style="font-size: 14px; font-weight: 700; color: var(--pos-primary); font-family: var(--pos-font-num); margin-left: 4px;">{{ selectedClientPoints }}</span>
              </div>
              <div v-if="discount_from_points > 0" style="font-size: 10px; color: var(--pos-success-strong); margin-top: 2px;">✅ {{ $t('Discount') }} {{ discount_from_points }} {{ currentUser.currency }} {{ $t('pos.will_be_applied') }}</div>
            </div>
            <div style="display: inline-flex; align-items: center; gap: 6px;">
              <input
                v-model.number="points_to_convert"
                @input="onPointsToConvertInput"
                type="text"
                min="0"
                :max="selectedClientPoints"
                step="1"
                :disabled="selectedClientPoints === 0 || pointsConverted"
                inputmode="numeric"
                pattern="[0-9]*"
                placeholder="0"
                style="width: 60px; height: 28px; padding: 0 8px; border: 1px solid var(--pos-border); border-radius: 6px; background: var(--pos-surface); font-size: 12px; font-family: var(--pos-font-num); color: var(--pos-text); outline: none; text-align: center;"
              />
              <button
                :disabled="selectedClientPoints === 0"
                @click="convertPointsToDiscount"
                :style="{ height: '28px', padding: '0 10px', background: pointsConverted ? 'var(--pos-success)' : 'var(--pos-primary)', color: '#fff', border: 0, borderRadius: '6px', fontSize: '11px', fontWeight: 600, cursor: 'pointer', display: 'inline-flex', alignItems: 'center', gap: '4px' }">
                <template v-if="!pointsConverted"><lucide-icon name="banknote" /> {{ $t('Convert') }}</template>
                <template v-else><lucide-icon name="check" /> {{ $t('Unconverted') }}</template>
              </button>
              <button
                @click="openPosRewards"
                :style="{ height: '28px', padding: '0 10px', background: 'var(--pos-surface)', color: 'var(--pos-primary)', border: '1px solid var(--pos-primary)', borderRadius: '6px', fontSize: '11px', fontWeight: 600, cursor: 'pointer', display: 'inline-flex', alignItems: 'center', gap: '4px' }">
                <lucide-icon name="gift" /> {{ $t('Redeem_Reward') }}
              </button>
            </div>
          </div>

          <!-- Totals — Subtotal + Tax always, Discount + Shipping only when > 0 (matches POS.html) -->
          <div class="pos-totals-rows">
            <div style="display: flex; justify-content: space-between; padding: 4px 0; font-size: 12px;">
              <span style="color: var(--pos-text-2);">{{ $t('pos.Subtotal') }}</span>
              <span style="color: var(--pos-text); font-family: var(--pos-font-num); font-weight: 500;">{{ formatPriceWithCurrentCurrency(total, 2) }}</span>
            </div>
            <div style="display: flex; justify-content: space-between; padding: 4px 0; font-size: 12px;">
              <span style="color: var(--pos-text-3);">{{ $t('pos.Tax') }}</span>
              <span style="color: var(--pos-text-2); font-family: var(--pos-font-num); font-weight: 500;">{{ formatPriceWithCurrentCurrency(sale.TaxNet, 2) }}</span>
            </div>
            <div v-if="getCurrentSaleDiscountAmount() > 0" style="display: flex; justify-content: space-between; padding: 4px 0; font-size: 12px;">
              <span style="color: var(--pos-text-2);">{{ $t('pos.Discount') }}</span>
              <span style="color: var(--pos-danger); font-family: var(--pos-font-num); font-weight: 500;">−{{ formatPriceWithCurrentCurrency(getCurrentSaleDiscountAmount(), 2) }}</span>
            </div>
            <div v-if="Number(promotionDiscount) > 0" style="display: flex; justify-content: space-between; padding: 4px 0; font-size: 12px;">
              <span style="color: var(--pos-text-2);">{{ $t('Promotions') }}<span v-if="appliedPromotions.length" style="color: var(--pos-text-3); font-weight: 400;"> ({{ appliedPromotions.map(p => p.name).join(', ') }})</span></span>
              <span style="color: var(--pos-danger); font-family: var(--pos-font-num); font-weight: 500;">−{{ formatPriceWithCurrentCurrency(promotionDiscount, 2) }}</span>
            </div>
            <div v-if="Number(sale.shipping) > 0" style="display: flex; justify-content: space-between; padding: 4px 0; font-size: 12px;">
              <span style="color: var(--pos-text-3);">{{ $t('pos.Shipping') }}</span>
              <span style="color: var(--pos-text-2); font-family: var(--pos-font-num); font-weight: 500;">{{ formatPriceWithCurrentCurrency(sale.shipping, 2) }}</span>
            </div>
          </div>

          <!-- Promo code input -->
          <details v-if="details.length" class="pos-sale-options">
            <summary>{{ $i18n.locale === 'ar' ? 'كود الخصم' : 'Promo code' }}</summary>
            <div style="display: flex; gap: 6px; align-items: center;">
              <input
                v-model="promotionCode"
                type="text"
                :placeholder="$i18n.locale === 'ar' ? 'اكتب الكود' : 'Enter code'"
                @keyup.enter="Apply_Promotion_Code"
                class="pos-field-input"
                style="flex: 1; min-width: 0;"
              />
              <button
                type="button"
                @click="Apply_Promotion_Code"
                style="height: 36px; padding: 0 14px; background: var(--pos-primary); color: #fff; border: 0; border-radius: var(--pos-radius-sm); font-size: 13px; font-weight: 600; cursor: pointer;"
              >{{ $t('Apply') }}</button>
              <button
                v-if="promotionCode"
                type="button"
                @click="Clear_Promotion_Code"
                style="height: 36px; width: 36px; padding: 0; background: transparent; color: var(--pos-text-3); border: 1px solid var(--pos-border); border-radius: var(--pos-radius-sm); font-size: 16px; cursor: pointer;"
              >×</button>
            </div>
            <div v-if="promotionCodeStatus" :style="{ marginTop: '4px', fontSize: '10px', color: promotionCodeStatus === 'ok' ? 'var(--pos-success-strong)' : 'var(--pos-danger)' }">
              {{ promotionCodeMessage }}
            </div>
          </details>

          <!-- Grand total -->
          <div class="pos-grand-total">
            <span class="pos-grand-total-label">{{ $t('pos.Total_Payable') }}</span>
            <span class="pos-grand-total-value">{{ formatPriceWithCurrentCurrency(GrandTotal || 0, 2) }}</span>
          </div>

          <!-- Pay Now — lives in the cart on every breakpoint (the bottom bar keeps the secondary actions) -->
          <button
            class="pos-shell-mobile-pay-btn"
            @click="openModernPaymentModal"
            :disabled="paymentProcessing || details.length === 0 || payNowBatchGate.blocked"
            :title="payNowBatchGate.blocked ? payNowBatchGate.reason : $t('pos.Complete_and_process_payment')">
            <svg viewBox="0 0 24 24" fill="currentColor" style="width: 18px; height: 18px;">
              <path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/>
            </svg>
            <span class="pos-shell-mobile-pay-btn-label">{{ paymentProcessing ? $t('pos.Processing') : $t('pos.Pay_Now') }}</span>
            <span class="pos-shell-mobile-pay-btn-amount">{{ formatPriceWithCurrentCurrency(GrandTotal, 2) }}</span>
          </button>
        </div>
      </aside>

      <!-- ============ PRODUCTS (RIGHT) ============ -->
      <section class="pos-shell-section" style="flex: 1 1 auto; min-width: 0; display: grid; grid-template-rows: auto 1fr auto; min-height: 0; background: var(--pos-bg); overflow: hidden;">

        <!-- Search row (search input + Scanner button) -->
        <div class="pos-shell-search-row" style="padding: 14px 16px 12px; display: flex; gap: 8px; align-items: center;">
          <div class="pos-shell-search-wrap" style="flex: 1; position: relative;">
            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" style="position: absolute; inset-inline-start: 14px; top: 50%; transform: translateY(-50%); width: 18px; height: 18px; color: var(--pos-primary); pointer-events: none;">
              <path d="M3 7V4h3M14 4h3v3M17 13v3h-3M6 16H3v-3"/><path d="M5 10h10"/>
            </svg>
            <input
              type="text"
              :placeholder="$t('Scan_Search_Product_by_Code_Name')"
              ref="catalogSearch"
              v-model="search_input"
              :aria-label="$t('Scan_Search_Product_by_Code_Name')"
              autocomplete="off"
              @input="search()"
              @keydown.enter.prevent="search(true)"
              @keydown.esc.stop="clearCatalogSearch"
              class="pos-shell-search-input"
              style="width: 100%; height: 44px; padding-block: 0; padding-inline: 42px 12px; background: var(--pos-surface); border: 1px solid var(--pos-border); border-radius: 12px; font-size: 14px; color: var(--pos-text); outline: none; font-family: inherit; box-shadow: var(--pos-shadow); transition: border-color 120ms ease, box-shadow 120ms ease;"
            />
            <button v-if="search_input" type="button" class="pos-search-clear"
              :aria-label="$t('Clear')" @click="clearCatalogSearch">
              <lucide-icon name="x" />
            </button>
            <ul v-if="product_filter.length" class="pos-search-results">
              <li v-for="product in product_filter.slice(0, 50)" :key="product.id + ':' + product.code">
                <button type="button" @click="SearchProduct(product)" class="pos-shell-autocomplete-item">
                  {{ getResultValue(product) }}
                </button>
              </li>
            </ul>
            <div v-else-if="catalogSearchComplete && search_input.trim().length >= 2" class="pos-search-results pos-search-empty" role="status">
              {{ $i18n.locale === 'ar' ? 'مفيش منتج متاح مطابق للبحث' : 'No matching in-stock product' }}
            </div>
          </div>
          <!-- Scanner button (matches POS.html ghost lg button) -->
          <button @click="showModal" :title="$t('Scan')" class="pos-shell-action-btn" style="height: 44px; padding: 0 14px; background: var(--pos-surface); color: var(--pos-text); border: 1px solid var(--pos-border); border-radius: 12px; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; cursor: pointer; transition: all 120ms ease; box-shadow: var(--pos-shadow);">
            <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" style="width: 16px; height: 16px;">
              <path d="M3 7V4h3M14 4h3v3M17 13v3h-3M6 16H3v-3"/><path d="M5 10h10"/>
            </svg>
            <span>{{ $t('Scan') }}</span>
          </button>
          <!-- Vehicle Fitment button (feature-flagged) -->
          <button
            v-if="vehicle_fitment_enabled"
            @click="openVehicleModal"
            :title="tf('SelectYourVehicle', 'Select Vehicle')"
            class="pos-shell-action-btn"
            :style="{ height: '44px', padding: '0 14px', background: pos_vehicle ? 'var(--pos-primary-soft)' : 'var(--pos-surface)', color: pos_vehicle ? 'var(--pos-primary)' : 'var(--pos-text)', border: '1px solid ' + (pos_vehicle ? 'var(--pos-primary)' : 'var(--pos-border)'), borderRadius: '12px', fontSize: '13px', fontWeight: 500, display: 'inline-flex', alignItems: 'center', gap: '6px', cursor: 'pointer', transition: 'all 120ms ease', maxWidth: '230px' }">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="width: 16px; height: 16px; flex-shrink: 0;">
              <path d="M5 11l1.5-4.5A2 2 0 0 1 8.4 5h7.2a2 2 0 0 1 1.9 1.5L19 11"/><path d="M4 16v-3a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v3"/><circle cx="7.5" cy="16" r="1.5"/><circle cx="16.5" cy="16" r="1.5"/>
            </svg>
            <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ pos_vehicle ? pos_vehicle.label : tf('SelectYourVehicle', 'Select Vehicle') }}</span>
            <span
              v-if="pos_vehicle"
              @click.stop="clearPosVehicle"
              :title="tf('ClearVehicle', 'Clear vehicle')"
              style="margin-inline-start: 2px; font-weight: 700; line-height: 1; padding: 2px 4px; border-radius: 4px;">&times;</span>
          </button>
        </div>



        <!-- Products grid -->
        <div
          class="pos-shell-products-scroll"
          :style="{ overflowY: 'auto', overflowX: 'hidden', padding: '0 16px 16px', minHeight: 0, height: '100%', position: 'relative', opacity: productsLoading ? 0.6 : 1 }"
          @touchstart.passive="onProductsTouchStart"
          @touchmove.passive="onProductsTouchMove"
          @touchend="onProductsTouchEnd"
          @touchcancel="onProductsTouchEnd">
          <!-- Empty state -->
          <div v-if="paginated_Products.length === 0" class="pos-empty-state" style="padding: 64px 16px; text-align: center; color: var(--pos-text-3);">
            <span class="pos-empty-state-icon">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="width: 28px; height: 28px;">
                <circle cx="11" cy="11" r="8"></circle>
                <path d="m21 21-4.35-4.35"></path>
              </svg>
            </span>
            <div style="font-size: 14px; font-weight: 600; color: var(--pos-text-2);">{{ $t('pos.No_products_found') }}</div>
          </div>

          <div v-else class="pos-shell-products-grid">
            <button
              v-for="product in paginated_Products"
              :key="product.product_variant_id ? (product.id + '-' + product.product_variant_id) : product.id"
              type="button"
              class="pos-shell-product-card"
              @click="handleProductClick(product)"
              :class="{ 'is-out': !isOversellingAllowed && product.product_type !== 'is_service' && product.qte_sale <= 0 }"
              style="background: var(--pos-surface); border: 1px solid var(--pos-border-soft); border-radius: 14px; padding: 10px; text-align: start; cursor: pointer; position: relative; transition: all 120ms ease; font-family: inherit;">

              <div v-if="uiLoadingProductId === (product.product_variant_id ? (product.id + '-' + product.product_variant_id) : product.id)" style="position: absolute; inset: 0; background: rgba(255,255,255,0.7); border-radius: 14px; display: grid; place-items: center; z-index: 2;">
                <div class="spinner sm spinner-primary"></div>
              </div>

              <!-- Image / swatch area (matches POS.html ProductSwatch) -->
              <div style="margin: -10px -10px 8px; position: relative;">
                <div
                  class="pos-card-media"
                  :style="{
                    width: '100%',
                    borderRadius: '14px 14px 0 0',
                    overflow: 'hidden',
                    position: 'relative',
                    background: (pos_settings.show_product_images && product.image)
                      ? '#ffffff'
                      : 'linear-gradient(135deg, var(--pos-primary-soft) 0%, var(--pos-accent-soft) 100%)',
                    backgroundImage: (pos_settings.show_product_images && product.image)
                      ? 'url(' + resolveProductImage(product.image) + ')'
                      : null,
                    backgroundRepeat: 'no-repeat',
                    backgroundPosition: 'center',
                    backgroundSize: 'contain'
                  }">
                  <span v-if="!(pos_settings.show_product_images && product.image)" style="position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 22px; color: var(--pos-primary); opacity: 0.55; letter-spacing: 0.02em; text-transform: uppercase;">
                    {{ (product.name || 'P').split(/[ ·]/).filter(Boolean).slice(0,2).map(w => w[0]).join('') }}
                  </span>
                </div>
                <!-- Discount % badge (top-left) -->
                <div v-if="product.discount" class="pos-card-discount">-{{ product.discount }}%</div>
                <!-- Phase 7: size x colour grid for products with variants -->
                <span
                  v-if="product.product_variant_id && isOnline"
                  class="pos-card-matrix"
                  role="button"
                  tabindex="-1"
                  :title="$t('Pos_matrix_title')"
                  @click.stop="openVariantMatrix(product)">
                  <lucide-icon name="columns-3" style="font-size: 14px;" />
                </span>
              </div>

              <!-- Name (2 lines) -->
              <div class="pos-card-name" :title="product.name">{{ product.name }}</div>

              <!-- SKU + stock badge -->
              <div class="pos-card-meta">
                <span v-if="product.code" class="pos-card-sku">{{ product.code }}</span>
                <span
                  v-if="product.product_type !== 'is_service' && pos_settings.show_stock_quantity"
                  class="pos-shell-card-stock"
                  :class="{ 'is-low': product.qte_sale <= 0 }">{{ formatNumber(product.qte_sale, 2) }} {{ product.unitSale }}</span>
              </div>

              <!-- Price + plus button row -->
              <div class="pos-card-foot">
                <div class="pos-card-price">{{ formatPriceWithCurrentCurrency(product.Net_price, 2) }}</div>
                <span
                  class="pos-shell-add-btn"
                  :style="{ opacity: (!isOversellingAllowed && product.product_type !== 'is_service' && product.qte_sale <= 0) ? 0.4 : 1 }">
                  <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" style="width: 16px; height: 16px;">
                    <path d="M10 4v12M4 10h12"/>
                  </svg>
                </span>
              </div>
            </button>
          </div>
        </div>

        <!-- Mobile-only pagination dots (matches mockup) -->
        <div v-if="paginated_Products.length > 0 && product_lastPage > 1" class="pos-shell-mobile-pagination-dots">
          <button
            v-for="page in product_lastPage"
            :key="'pdot-' + page"
            type="button"
            class="pos-shell-mobile-page-dot"
            :class="{ 'pos-shell-mobile-page-dot-active': page === product_currentPage }"
            :aria-label="($t('pos.Page') || 'Page') + ' ' + page"
            @click="Product_onPageChanged(page)"></button>
        </div>

        <!-- Pagination -->
        <div v-if="paginated_Products.length > 0" class="pos-shell-pagination" style="padding: 8px 16px; border-top: 1px solid var(--pos-border-soft); background: var(--pos-surface); display: flex; align-items: center; justify-content: space-between; gap: 8px; font-size: 12px; color: var(--pos-text-3); min-height: 48px;">
          <button
            @click="Product_onPageChanged(product_currentPage - 1)"
            :disabled="product_currentPage === 1"
            :title="$t('pos.Previous_Page')"
            class="pos-page-arrow" style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); cursor: pointer; display: inline-flex; align-items: center; justify-content: center; padding: 0;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width: 14px; height: 14px;"><polyline points="15 18 9 12 15 6"></polyline></svg>
          </button>
          <div style="display: inline-flex; flex-direction: column; align-items: center; font-size: 11px; color: var(--pos-text-3);">
            <span style="font-weight: 600; color: var(--pos-text-2);">{{ $t('pos.Page') }} {{ product_currentPage }}</span>
            <span>{{ product_totalRows }} {{ $t('pos.products') }}</span>
          </div>
          <div style="display: inline-flex; gap: 4px;">
            <button
              v-for="(item, idx) in product_visiblePageItems"
              :key="`pp-${idx}-${item}`"
              :disabled="item === '…'"
              @click="onProductPageItemClick(item)"
              :title="item === '…' ? '' : `${$t('pos.Go_to_page')} ${item}`"
              :style="{ minWidth: '32px', height: '32px', borderRadius: '8px', border: item === '…' ? 0 : '1px solid ' + (item === product_currentPage ? 'var(--pos-primary)' : 'var(--pos-border)'), background: item === product_currentPage ? 'var(--pos-primary)' : (item === '…' ? 'transparent' : 'var(--pos-surface)'), color: item === product_currentPage ? '#fff' : 'var(--pos-text-2)', fontSize: '13px', cursor: item === '…' ? 'default' : 'pointer', fontWeight: item === product_currentPage ? 600 : 400, display: 'inline-flex', alignItems: 'center', justifyContent: 'center', padding: '0 6px', fontVariantNumeric: 'tabular-nums' }">
              {{ item }}
            </button>
          </div>
          <button
            @click="Product_onPageChanged(product_currentPage + 1)"
            :disabled="product_currentPage === product_lastPage"
            :title="$t('pos.Next_Page')"
            class="pos-page-arrow" style="width: 32px; height: 32px; border-radius: 8px; border: 1px solid var(--pos-border); background: var(--pos-surface); color: var(--pos-text-2); cursor: pointer; display: inline-flex; align-items: center; justify-content: center; padding: 0;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width: 14px; height: 14px;"><polyline points="9 18 15 12 9 6"></polyline></svg>
          </button>
        </div>
      </section>
    </div>

    <!-- ============================================================
         BOTTOM PAY BAR
         ============================================================ -->
    <div v-if="productsReady" class="pos-shell-pay-bar" style="display: flex; background: var(--pos-surface); align-items: center; gap: 8px; padding: 8px 16px; flex-shrink: 0; flex-grow: 0; border-top: 1px solid var(--pos-border-soft);">

      <!-- Online indicator -->
      <div :style="{ display: 'inline-flex', alignItems: 'center', gap: '6px', fontSize: '12px', fontWeight: 500, color: isOnline ? 'var(--pos-success-strong)' : 'var(--pos-danger-strong)' }" :title="offlineStatusTitle">
        <span :style="{ width: '6px', height: '6px', borderRadius: '99px', background: isOnline ? 'var(--pos-success)' : 'var(--pos-danger)' }"></span>
        <span v-if="isOnline">{{ $t('Online') || 'Online' }} <span v-if="lastProductsSyncAt" style="opacity: 0.7;">· {{ $t('pos.Synced') || 'synced' }}</span></span>
        <span v-else>{{ $t('pos.Offline_Mode') }}<span v-if="offlineSalesCount > 0" style="opacity: 0.7;"> · {{ offlineSalesCount }} {{ $t('pos.Pending') || 'pending' }}</span></span>
      </div>

      <div style="width: 1px; height: 24px; background: var(--pos-border); margin: 0 8px;"></div>

      <!-- Action buttons -->
      <router-link v-if="isOnline" to="/dashboard" :title="$t('pos.Home')" class="pos-shell-action-btn" style="height: 36px; padding: 0 14px; background: transparent; color: var(--pos-text); border: 1px solid var(--pos-border); border-radius: 8px; font-size: 13px; font-weight: 500; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; text-decoration: none; transition: all 120ms ease;">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width: 16px; height: 16px;">
          <path d="M3 11l9-8 9 8"></path>
          <path d="M5 12v7a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-7"></path>
        </svg>
        <span>{{ $t('pos.Home') }}</span>
      </router-link>

      <button v-if="isOnline" @click="Reset_Pos" :title="$t('pos.Clear_all_items')" class="pos-shell-action-btn" style="height: 36px; padding: 0 14px; background: transparent; color: var(--pos-text); border: 1px solid var(--pos-border); border-radius: 8px; font-size: 13px; font-weight: 500; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; transition: all 120ms ease;">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width: 16px; height: 16px;">
          <path d="M1 4v6h6"></path>
          <path d="M23 20v-6h-6"></path>
          <path d="M20.49 9A9 9 0 0 0 5.64 5.64"></path>
          <path d="M3.51 15A9 9 0 0 0 18.36 18.36"></path>
        </svg>
        <span>{{ $t('pos.Reset') }}</span>
      </button>

      <button v-if="isOnline" @click="Show_Draft_Sales" :title="$t('pos.Drafts_list')" class="pos-shell-action-btn" style="height: 36px; padding: 0 14px; background: transparent; color: var(--pos-text); border: 1px solid var(--pos-border); border-radius: 8px; font-size: 13px; font-weight: 500; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; transition: all 120ms ease;">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width: 16px; height: 16px;">
          <rect x="3" y="4" width="18" height="14" rx="2" ry="2"></rect>
          <path d="M7 8h10M7 12h8"></path>
        </svg>
        <span>{{ $t('pos.Recent_Drafts') }}</span>
        <span v-if="totalRows_draft_sales > 0" style="background: var(--pos-primary-soft); color: var(--pos-primary-text); padding: 1px 8px; border-radius: 99px; font-size: 11px; font-weight: 700; font-variant-numeric: tabular-nums;">{{ totalRows_draft_sales }}</span>
      </button>

      <button
        v-if="pos_settings.enable_hold_sales && isOnline"
        @click="Submit_Draft"
        :disabled="DraftProcessing"
        :title="$t('pos.Hold_this_sale')"
        class="pos-shell-action-btn"
        style="height: 36px; padding: 0 14px; background: transparent; color: var(--pos-text); border: 1px solid var(--pos-border); border-radius: 8px; font-size: 13px; font-weight: 500; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; transition: all 120ms ease;">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width: 16px; height: 16px;">
          <circle cx="12" cy="12" r="10"></circle>
          <path d="M10 9v6"></path>
          <path d="M14 9v6"></path>
        </svg>
        <span>{{ DraftProcessing ? $t('pos.Saving') : $t('pos.Hold') }}</span>
      </button>

      <div style="flex: 1;"></div>

      <!-- Total payable -->
      <div class="pos-shell-pay-total" style="display: flex; flex-direction: column; align-items: flex-end; text-align: right; margin-right: 12px;">
        <span style="font-size: 10px; color: var(--pos-text-3); font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase;">{{ $t('pos.Total_Payable') }}</span>
        <span style="font-size: 20px; font-weight: 700; font-family: var(--pos-font-num); color: var(--pos-text); letter-spacing: -0.01em;">{{ formatPriceWithCurrentCurrency(GrandTotal, 2) }}</span>
      </div>

      <!-- Pay now -->
      <button
        @click="openModernPaymentModal"
        :disabled="paymentProcessing || details.length === 0 || payNowBatchGate.blocked"
        :title="payNowBatchGate.blocked ? payNowBatchGate.reason : $t('pos.Complete_and_process_payment')"
        class="pos-shell-pay-btn"
        :style="{ height: '48px', padding: '0 28px', background: 'var(--pos-primary)', color: '#fff', border: 0, borderRadius: '10px', fontSize: '15px', fontWeight: 600, display: 'inline-flex', alignItems: 'center', gap: '10px', cursor: (paymentProcessing || details.length === 0 || payNowBatchGate.blocked) ? 'not-allowed' : 'pointer', opacity: (paymentProcessing || details.length === 0 || payNowBatchGate.blocked) ? 0.5 : 1, boxShadow: '0 4px 14px rgba(var(--pos-primary-rgb), 0.32)', transition: 'all 120ms ease' }">
        <svg viewBox="0 0 24 24" fill="currentColor" style="width: 18px; height: 18px;">
          <path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"></path>
        </svg>
        <span>{{ paymentProcessing ? $t('pos.Processing') : $t('pos.Pay_Now') }}</span>
      </button>
    </div>

    <!-- ============================================================
         MOBILE BOTTOM TAB BAR (matches mockup)
         ============================================================ -->
    <nav v-if="productsReady" class="pos-shell-mobile-tabbar">
      <button
        type="button"
        class="pos-shell-mobile-tab"
        :class="{ 'pos-shell-mobile-tab-active': mobileActiveTab === 'home' }"
        @click="goToMobileTab('home')">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 22px; height: 22px;">
          <path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>
        </svg>
        <span>{{ $t('pos.Home') || 'Home' }}</span>
      </button>
      <button
        type="button"
        class="pos-shell-mobile-tab"
        :class="{ 'pos-shell-mobile-tab-active': mobileActiveTab === 'cart' }"
        @click="goToMobileTab('cart')">
        <span class="pos-shell-mobile-tab-icon-wrap">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 22px; height: 22px;">
            <circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"/>
          </svg>
          <span v-if="details.length > 0" class="pos-shell-mobile-tab-badge">{{ details.length }}</span>
        </span>
        <span>{{ $t('pos.Cart') || 'Cart' }}</span>
      </button>
      <button
        v-if="pos_settings.enable_hold_sales && isOnline"
        type="button"
        class="pos-shell-mobile-tab"
        :class="{ 'pos-shell-mobile-tab-active': mobileActiveTab === 'hold' }"
        :disabled="DraftProcessing || details.length === 0"
        @click="mobileActiveTab = 'hold'; Submit_Draft();">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 22px; height: 22px;">
          <circle cx="12" cy="12" r="10"/><path d="M10 9v6"/><path d="M14 9v6"/>
        </svg>
        <span>{{ $t('pos.Hold') || 'Hold' }}</span>
      </button>
      <button
        v-if="isOnline"
        type="button"
        class="pos-shell-mobile-tab"
        :class="{ 'pos-shell-mobile-tab-active': mobileActiveTab === 'recent' }"
        @click="mobileActiveTab = 'recent'; Show_Draft_Sales();">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 22px; height: 22px;">
          <rect x="3" y="4" width="18" height="14" rx="2" ry="2"/><path d="M7 8h10M7 12h8"/>
        </svg>
        <span>{{ $t('pos.Recent') || 'Recent' }}</span>
      </button>
      <b-dropdown
        dropup right no-caret variant="link"
        toggle-class="pos-shell-mobile-tab-toggle"
        menu-class="pos-shell-mobile-tab-menu">
        <template #button-content>
          <span class="pos-shell-mobile-tab" :class="{ 'pos-shell-mobile-tab-active': mobileActiveTab === 'more' }">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width: 22px; height: 22px;">
              <line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/>
            </svg>
            <span>{{ $t('pos.More') || 'More' }}</span>
          </span>
        </template>
        <router-link to="/dashboard" class="dropdown-item">{{ $t('pos.Home') || 'Home' }}</router-link>
        <button type="button" class="dropdown-item" @click="Reset_Pos">{{ $t('pos.Reset') || 'Reset' }}</button>
        <button type="button" class="dropdown-item" @click="handleFullScreen">{{ $t('Fullscreen') || 'Fullscreen' }}</button>
        <a href="#" class="dropdown-item" @click.prevent="logoutUser">{{ $t('logout') || 'Logout' }}</a>
      </b-dropdown>
    </nav>

    <!-- ============================================================
         MODALS (preserved verbatim from original; teleport to body)
         ============================================================ -->
  <!-- Calculator -->
  <b-modal id="pos_calculator" hide-footer size="sm" :title="$t('Calculator') || 'Calculator'">
    <div class="pos-calc">
      <div class="pos-calc-display">
        <div class="pos-calc-expr">{{ calc.expression || '\u00a0' }}</div>
        <div class="pos-calc-result">{{ calc.display }}</div>
      </div>
      <div class="pos-calc-grid">
        <button type="button" class="pos-calc-key pos-calc-key-fn" @click="calcClear">C</button>
        <button type="button" class="pos-calc-key pos-calc-key-fn" @click="calcBackspace">&#9003;</button>
        <button type="button" class="pos-calc-key pos-calc-key-fn" @click="calcPercent">%</button>
        <button type="button" class="pos-calc-key pos-calc-key-op" @click="calcOperator('/')">&divide;</button>

        <button type="button" class="pos-calc-key" @click="calcDigit('7')">7</button>
        <button type="button" class="pos-calc-key" @click="calcDigit('8')">8</button>
        <button type="button" class="pos-calc-key" @click="calcDigit('9')">9</button>
        <button type="button" class="pos-calc-key pos-calc-key-op" @click="calcOperator('*')">&times;</button>

        <button type="button" class="pos-calc-key" @click="calcDigit('4')">4</button>
        <button type="button" class="pos-calc-key" @click="calcDigit('5')">5</button>
        <button type="button" class="pos-calc-key" @click="calcDigit('6')">6</button>
        <button type="button" class="pos-calc-key pos-calc-key-op" @click="calcOperator('-')">&minus;</button>

        <button type="button" class="pos-calc-key" @click="calcDigit('1')">1</button>
        <button type="button" class="pos-calc-key" @click="calcDigit('2')">2</button>
        <button type="button" class="pos-calc-key" @click="calcDigit('3')">3</button>
        <button type="button" class="pos-calc-key pos-calc-key-op" @click="calcOperator('+')">+</button>

        <button type="button" class="pos-calc-key pos-calc-key-zero" @click="calcDigit('0')">0</button>
        <button type="button" class="pos-calc-key" @click="calcDot">.</button>
        <button type="button" class="pos-calc-key pos-calc-key-eq" @click="calcEquals">=</button>
      </div>
    </div>
  </b-modal>

  <b-modal id="open_scan" hide-footer :title="$t('Scan')">
    <qrcode-scanner
      :qrbox="250"
      :fps="10"
      style="width: 100%; height: calc(100vh - 56px);"
      @result="onScan"
    />
    <div class="text-center mt-2">
      <b-button variant="primary" @click="$bvModal.hide('open_scan')">{{ $t('Close') }}</b-button>
    </div>
  </b-modal>

  <!-- Vehicle Fitment: pick the customer's vehicle; the grid then only shows
       compatible (or universal) parts and incompatible ones cannot be added. -->
  <b-modal id="pos_vehicle_modal" hide-footer :title="tf('SelectYourVehicle', 'Select Your Vehicle')">
    <div style="display: grid; gap: 10px;">
      <div>
        <label style="display: block; font-size: 12px; color: var(--pos-text-2); margin-bottom: 4px;">{{ tf('Make', 'Make') }}</label>
        <select v-model="vehicle_form.make_id" @change="vehicle_form.model_id = ''"
                style="width: 100%; height: 36px; border: 1px solid var(--pos-border); border-radius: 8px; padding: 0 10px; font-size: 13px; background: var(--pos-surface); color: var(--pos-text);">
          <option value="">—</option>
          <option v-for="m in vehicle_makes" :key="'vm-' + m.id" :value="m.id">{{ m.name }}</option>
        </select>
      </div>
      <div>
        <label style="display: block; font-size: 12px; color: var(--pos-text-2); margin-bottom: 4px;">{{ tf('Model', 'Model') }}</label>
        <select v-model="vehicle_form.model_id" :disabled="!vehicle_form.make_id"
                style="width: 100%; height: 36px; border: 1px solid var(--pos-border); border-radius: 8px; padding: 0 10px; font-size: 13px; background: var(--pos-surface); color: var(--pos-text);">
          <option value="">—</option>
          <option v-for="m in vehicleModelsForMake" :key="'vmo-' + m.id" :value="m.id">{{ m.name }}</option>
        </select>
      </div>
      <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
        <div>
          <label style="display: block; font-size: 12px; color: var(--pos-text-2); margin-bottom: 4px;">{{ tf('Year', 'Year') }}</label>
          <select v-model="vehicle_form.year"
                  style="width: 100%; height: 36px; border: 1px solid var(--pos-border); border-radius: 8px; padding: 0 10px; font-size: 13px; background: var(--pos-surface); color: var(--pos-text);">
            <option value="">—</option>
            <option v-for="y in vehicleYearOptions" :key="'vy-' + y" :value="y">{{ y }}</option>
          </select>
        </div>
        <div>
          <label style="display: block; font-size: 12px; color: var(--pos-text-2); margin-bottom: 4px;">{{ tf('EngineOptional', 'Engine (optional)') }}</label>
          <input v-model="vehicle_form.engine" type="text" maxlength="100" placeholder="1.6L"
                 style="width: 100%; height: 36px; border: 1px solid var(--pos-border); border-radius: 8px; padding: 0 10px; font-size: 13px; background: var(--pos-surface); color: var(--pos-text);" />
        </div>
      </div>
      <div style="display: flex; gap: 8px; justify-content: flex-end; margin-top: 4px;">
        <b-button variant="outline-secondary" @click="$bvModal.hide('pos_vehicle_modal')">{{ $t('Cancel') }}</b-button>
        <b-button
          variant="primary"
          :disabled="!vehicle_form.make_id || !vehicle_form.model_id || vehicle_busy"
          @click="applyPosVehicle">
          {{ tf('Apply', 'Apply') }}
        </b-button>
      </div>
    </div>
  </b-modal>

  <!-- Loyalty: redeem a reward for the selected customer -->
  <b-modal id="PosRewardsModal" hide-footer :title="$t('Redeem_Reward')">
    <div v-if="posRewardsLoading" class="text-center py-3"><span class="spinner spinner-primary"></span></div>
    <template v-else>
      <div class="mb-2 small text-muted">{{ $t('Available_Points') }}: <strong>{{ selectedClientPoints }}</strong></div>
      <div v-if="!posRewards.length" class="text-center text-muted py-3">{{ $t('No_Loyalty_Items') }}</div>
      <div v-for="r in posRewards" :key="r.id" class="d-flex justify-content-between align-items-center border rounded p-2 mb-2">
        <div>
          <strong>{{ r.name }}</strong>
          <div class="small text-muted">{{ r.points_cost }} {{ $t('Points') }}<span v-if="r.type !== 'product'"> · {{ r.value }}</span></div>
        </div>
        <b-button size="sm" variant="primary" :disabled="selectedClientPoints < r.points_cost || posRedeeming" @click="redeemPosReward(r)">{{ $t('Redeem') }}</b-button>
      </div>
    </template>
  </b-modal>



  <!-- Modern Payment Modal Alternative -->
  <modern-payment-modal 
    ref="modernPaymentModal"
    :payment-methods="payment_methods"
    :accounts="accounts"
    :default-account-id="default_account_id"
    :cash-account-id="currentRegister && currentRegister.account_id"
    :default-payment-method-id="default_payment_method_id"
    :currency="currentUser.currency"
    :client-id="selectedClientId"
    :warehouse-id="sale.warehouse_id"
    :sale="sale"
    :details="details"
    :grand-total="GrandTotal"
    :stripe-key="stripe_key"
    :discount-from-points="discount_from_points"
    :used-points="used_points"
    :promotion-code="(promotionCode || '').trim() || null"
    :draft-sale-id="draft_sale_id"
    :client-credit-limit="selectedClientCreditLimit"
    :client-net-balance="selectedClientNetBalance"
    :is-online="isOnline"
    :create-pos-url="exchange ? 'pos/exchange' : 'pos/create_pos'"
    :extra-payload="exchange ? exchangeRequestFields() : { sales_agent_id: salesAgentId || null }"
    :online-only="!!exchange"
    :discount-guard="discountGuard"
    @payment-success="onModernPaymentSuccess"
    @invoice-ready="onModalInvoiceReady"
  />

  <!-- POS Product Return Modal -->
  <pos-return-modal
    ref="posReturnModal"
    :warehouse-id="sale.warehouse_id"
    :payment-methods="payment_methods"
    :currency="currentUser.currency"
    @return-success="onReturnSuccess"
  />

  <!-- Phase 4 – W2-A: POS exchange modal -->
  <pos-exchange-modal
    ref="posExchangeModal"
    :warehouse-id="sale.warehouse_id"
    :payment-methods="payment_methods"
    :currency="currentUser.currency"
    @start="onExchangeStart"
    @done="onExchangeDone"
  />

  <!-- Phase 7: shift drawer (paid-in/out, X/Z, close) -->
  <pos-shift-drawer
    v-if="registerEnabled"
    v-model:open="shiftDrawerOpen"
    :user-id="currentUser && currentUser.id"
    :warehouse-id="sale.warehouse_id"
    :get-container="posContainer"
    @changed="refreshCurrentRegister"
  />

  <!-- Phase 7: recent sales -->
  <recent-sales-drawer
    v-model:open="recentSalesOpen"
    :get-container="posContainer"
    :warehouse-id="sale.warehouse_id"
    :currency="currentUser.currency"
    @reprint="onRecentReprint"
    @return="onRecentReturn"
    @exchange="onRecentExchange"
  />

  <!-- Phase 7: size x colour grid -->
  <variant-matrix-modal
    v-model:open="matrixOpen"
    :product-id="matrixProductId"
    :warehouse-id="sale.warehouse_id"
    :client-id="selectedClientId"
    :currency="currentUser.currency"
    :get-container="posContainer"
    @add="onMatrixAdd"
  />

  <!-- Phase 7: price check -->
  <price-check-modal
    v-model:open="priceCheckOpen"
    :currency="currentUser.currency"
    :get-container="posContainer"
  />

  <!-- POS receipt DOM: always mounted but never displayed. print_pos() clones
       #invoice-POS innerHTML into a print popup/iframe styled by
       /css/pos_print.css — same direct-print UX as the next/sales receipt,
       no modal. (The b-modal shim renders nothing while hidden, so the
       receipt must live outside a modal for modal-less printing.) -->
  <div style="display:none" aria-hidden="true">
        <div id="invoice-POS">
          <div style="max-width:400px;margin:0px auto" :style="receiptFontInline">
            <!-- Layout 1 - Standard (existing layout) -->
            <div v-if="currentReceiptLayout === 1">
              <div class="info">
                <div class="invoice_logo text-center mb-2">
                  <img v-show="pos_settings.show_logo !== 0" :src="'/images/'+invoice_pos.setting.logo" alt :width="pos_settings.logo_size || 60" :height="pos_settings.logo_size || 60">
                </div>
                <p>
                  <span v-show="pos_settings.show_store_name !== 0"><strong>{{invoice_pos.setting.CompanyName}}</strong><br></span>
                  <span v-if="invoice_pos.sale && invoice_pos.sale.Ref && pos_settings.show_reference !== 0">{{$t('Reference')}} : {{invoice_pos.sale.Ref}} <br></span>
                  <span v-show="pos_settings.show_date !== 0">{{$t('date')}} : {{formatReceiptDate(invoice_pos.sale.date)}} <br></span>
                  <span v-show="pos_settings.show_seller !== 0">{{$t('Seller')}} : {{invoice_pos.sale.seller_name}} <br></span>
                  <span v-show="pos_settings.show_address">{{$t('Adress')}} : {{invoice_pos.setting.CompanyAdress}} <br></span>
                  <span v-show="pos_settings.show_email">{{$t('Email')}} : {{invoice_pos.setting.email}} <br></span>
                  <span v-show="pos_settings.show_phone">{{$t('Phone')}} : {{invoice_pos.setting.CompanyPhone}} <br></span>
                  <span v-show="pos_settings.show_customer">{{$t('Customer')}} : {{invoice_pos.sale.client_name}} <br></span>
                  <span v-show="pos_settings.show_Warehouse">{{$t('warehouse')}} : {{invoice_pos.sale.warehouse_name}} <br></span>
                </p>
              </div>

              <table class="table_data" style=" width: 100%; ">
                <tbody>
                  <tr v-for="detail_invoice in invoice_pos.details">
                    <td colspan="3">
                      {{detail_invoice.name}}
                      <br v-show="detail_invoice.is_imei && detail_invoice.imei_number !==null">
                      <span v-show="detail_invoice.is_imei && detail_invoice.imei_number !==null ">{{$t('IMEI_SN')}} : {{detail_invoice.imei_number}}</span>
                      <br v-if="detail_invoice.note"><span v-if="detail_invoice.note" class="pos-receipt-line-note">{{detail_invoice.note}}</span>
                      <br>
                      <span>{{formatNumber(detail_invoice.quantity,2)}} {{ packLineUnit(detail_invoice) }} x {{ formatPriceDisplay(detail_invoice.total/detail_invoice.quantity,2) }}</span>
                      <br v-if="detail_invoice.pack_name && Number(detail_invoice.pack_multiplier) > 1">
                      <small v-if="detail_invoice.pack_name && Number(detail_invoice.pack_multiplier) > 1" style="color:#666;">(×{{ detail_invoice.pack_multiplier }}) = {{ formatNumber(detail_invoice.quantity * detail_invoice.pack_multiplier, 2) }} {{ detail_invoice.unit_sale || ($t('Pcs') || 'pcs') }}</small>
                      <br v-if="pos_settings.show_product_discount !== 0 && Number(detail_invoice.DiscountNet || 0) > 0">
                      <small v-if="pos_settings.show_product_discount !== 0 && Number(detail_invoice.DiscountNet || 0) > 0" style="color:#888;font-style:italic;">{{$t('Discount')}}: -{{ formatPriceDisplay(Number(detail_invoice.DiscountNet) * Number(detail_invoice.quantity), 2) }}</small>
                    </td>
                    <td style="text-align:right;vertical-align:bottom">
                      {{ formatPriceDisplay(detail_invoice.total,2) }}
                    </td>
                  </tr>

                  <!-- Subtotal (before tax/discount/shipping) -->
                  <tr style="margin-top:10px">
                    <td colspan="3" class="total">{{$t('pos.Subtotal')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, pos_settings.show_items_tax != 0 ? (invoiceSubtotal - invoiceDetailsTaxTotal) : invoiceSubtotal, 2) }}
                    </td>
                  </tr>

                  <tr style="margin-top:10px" v-show="pos_settings.show_items_tax != 0 && Number(invoiceDetailsTaxTotal) > 0">
                    <td colspan="3" class="total">{{$t('TotalProductTax')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoiceDetailsTaxTotal, 2) }} ({{ formatNumber(invoiceProductTaxRate, 2) }} %)
                    </td>
                  </tr>

                  <tr style="margin-top:10px" v-show="pos_settings.show_tax">
                    <td colspan="3" class="total">{{$t('OrderTax')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.taxe ,2) }} ({{formatNumber(invoice_pos.sale.tax_rate,2)}} %)
                    </td>
                  </tr>

                  <tr style="margin-top:10px" v-show="pos_settings.show_discount">
                    <td colspan="3" class="total">{{$t('Discount')}}</td>
                    <td style="text-align:right;" class="total">
                      <!-- If percentage: show percent value AND discount amount; else amount only -->
                      <template v-if="String(invoice_pos.sale.discount_Method || '2') === '1'">
                        {{ formatNumber(invoice_pos.sale.discount, 2) }}% ({{ formatPriceWithSymbol(invoice_pos.symbol, calculatedManualDiscountAmount ,2) }})
                      </template>
                      <template v-else>
                        {{ formatPriceWithSymbol(invoice_pos.symbol, calculatedManualDiscountAmount ,2) }}
                      </template>
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_discount && invoice_pos.sale.discount_from_points && Number(invoice_pos.sale.discount_from_points) > 0">
                    <td colspan="3" class="total">{{$t('Discount_from_Points')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.discount_from_points ,2) }}
                    </td>
                  </tr>
                  <template v-if="invoicePromotions.length > 0">
                    <tr v-for="(promo, idx) in invoicePromotions" :key="'promo-a-' + idx + '-' + promo.id">
                      <td colspan="3" class="total">{{$t('Promotions')}} — {{ promo.name }}<span v-if="promo.code"> ({{ promo.code }})</span></td>
                      <td style="text-align:right;" class="total">−{{ formatPriceWithSymbol(invoice_pos.symbol, promo.amount, 2) }}</td>
                    </tr>
                  </template>
                  <tr v-else-if="Number(invoice_pos.sale.promotion_discount || 0) > 0">
                    <td colspan="3" class="total">{{$t('Promotions')}}<span v-if="invoice_pos.sale.promotion_code"> ({{ invoice_pos.sale.promotion_code }})</span></td>
                    <td style="text-align:right;" class="total">−{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.promotion_discount, 2) }}</td>
                  </tr>

                  <tr style="margin-top:10px" v-show="pos_settings.show_shipping">
                    <td colspan="3" class="total">{{$t('Shipping')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.shipping ,2) }}
                    </td>
                  </tr>

                  <tr style="margin-top:10px">
                    <td colspan="3" class="total">{{$t('Total')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.GrandTotal ,2) }}
                    </td>
                  </tr>

                  <tr v-show="pos_settings.show_paid !== 0">
                    <td colspan="3" class="total">{{$t('Paid')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.paid_amount ,2) }}
                    </td>
                  </tr>

                  <tr v-show="pos_settings.show_due !== 0">
                    <td colspan="3" class="total">{{$t('Due')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, (invoice_pos.sale.GrandTotal - invoice_pos.sale.paid_amount), 2) }}
                    </td>
                  </tr>

                  <tr v-if="Number(invoice_pos.sale.previous_dues) > 0">
                    <td colspan="3" class="total">{{$t('Previous_Dues')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.previous_dues, 2) }}
                    </td>
                  </tr>

                  <tr v-if="Number(invoice_pos.sale.previous_dues) > 0">
                    <td colspan="3" class="total">{{$t('Net_Balance')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, Number(invoice_pos.sale.previous_dues) + (invoice_pos.sale.GrandTotal - invoice_pos.sale.paid_amount), 2) }}
                    </td>
                  </tr>
                </tbody>
              </table>

              <table
                class="change mt-3"
                style=" font-size: 10px;width: 100%;"
                v-show="pos_settings.show_payments !== 0 && invoice_pos.sale.paid_amount > 0"
              >
                <thead>
                  <tr style="background: #eee; ">
                    <th style="text-align: left;" colspan="1">{{$t('PayeBy')}}:</th>
                    <th style="text-align: center;" colspan="2">{{$t('Amount')}}:</th>
                    <th style="text-align: right;" colspan="1">{{$t('Change')}}:</th>
                  </tr>
                </thead>

                <tbody>
                  <template v-for="payment_pos in payments" :key="'pay-' + payment_pos.id">
                    <tr>
                      <td style="text-align: left;" colspan="1">{{payment_pos.payment_method?payment_pos.payment_method.name:'---'}}</td>
                      <td style="text-align: center;" colspan="2">
                        {{ formatPriceDisplay(payment_pos.montant ,2) }}
                      </td>
                      <td style="text-align: right;" colspan="1">
                        {{ formatPriceDisplay(payment_pos.change ,2) }}
                      </td>
                    </tr>
                    <tr v-if="payment_pos.notes" :key="'pay-note-' + payment_pos.id">
                      <td colspan="4" style="font-size:9px;font-style:italic;padding-bottom:4px;white-space:pre-line;">
                        {{$t('Payment_note')}}: {{payment_pos.notes}}
                      </td>
                    </tr>
                  </template>
                </tbody>
              </table>

              <div id="legalcopy" class="ml-2">
                <!-- Phase 4 – W2-A: exchange receipt (what came back + the difference) -->
                <div v-if="invoice_pos.exchange" class="receipt-exchange" style="border-top:1px dashed #000;margin:6px 0 4px;padding-top:4px;font-size:10px;">
                  <div style="font-weight:700;">{{ $t('Exchange_receipt_title') }} {{ invoice_pos.exchange.original_ref }}</div>
                  <table style="width:100%;font-size:10px;">
                    <tbody>
                      <tr v-for="(ex, exi) in invoice_pos.exchange.returned" :key="'exr-' + exi">
                        <td>{{ ex.name }} × {{ formatNumber(ex.quantity, 2) }}</td>
                        <td style="text-align:right">−{{ formatPriceDisplay(ex.total, 2) }}</td>
                      </tr>
                      <tr>
                        <td>{{ $t('Exchange_returned_value') }}</td>
                        <td style="text-align:right">−{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.exchange.return_total, 2) }}</td>
                      </tr>
                      <tr>
                        <td>{{ $t('Exchange_new_items_value') }}</td>
                        <td style="text-align:right">{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.exchange.sale_total, 2) }}</td>
                      </tr>
                      <tr style="font-weight:700;">
                        <td>{{ Number(invoice_pos.exchange.difference) > 0 ? $t('Exchange_customer_paid') : (Number(invoice_pos.exchange.difference) < 0 ? (invoice_pos.exchange.settlement === 'credit' ? $t('Exchange_credit_left') : $t('Exchange_refunded')) : $t('Exchange_even')) }}</td>
                        <td style="text-align:right">{{ formatPriceWithSymbol(invoice_pos.symbol, Math.abs(Number(invoice_pos.exchange.difference)), 2) }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                <p v-if="invoice_pos.sale && invoice_pos.sale.notes" style="font-size:9px;font-style:italic;padding-bottom:4px;white-space:pre-line;margin:0;">
                  {{$t('sale_note')}}: {{invoice_pos.sale.notes}}
                </p>
                <p class="legal" v-show="pos_settings.show_note" style="white-space:pre-line;">
                  <strong>{{pos_settings.note_customer}}</strong>
                </p>
                <!-- Receipt QR codes (ZATCA + Invoice URL) -->
                <div v-if="(invoice_pos.setting && invoice_pos.setting.zatca_enabled && invoice_pos.zatca_qr && pos_settings.show_zatca_qr !== 0) || (pos_settings.show_barcode !== 0 && invoice_pos.sale && invoice_pos.sale.Ref)" class="receipt-qr-row mt-2">
                  <div v-if="invoice_pos.setting && invoice_pos.setting.zatca_enabled && invoice_pos.zatca_qr && pos_settings.show_zatca_qr !== 0" class="receipt-qr-block">
                    <div class="receipt-qr-title">ZATCA QR</div>
                    <div class="receipt-qr-canvas" ref="zatcaQrcodePos"></div>
                  </div>
                  <div v-if="pos_settings.show_barcode !== 0 && invoice_pos.sale && invoice_pos.sale.Ref" class="receipt-qr-block">
                    <div class="receipt-qr-title">Invoice QR</div>
                    <div class="receipt-qr-canvas" ref="invoiceUrlQr"></div>
                  </div>
                </div>
              </div>
            </div>

            <!-- Layout 2 - Compact -->
            <div v-else-if="currentReceiptLayout === 2">
              <div class="info text-center">
                <div class="invoice_logo mb-1">
                  <img v-show="pos_settings.show_logo !== 0" :src="'/images/'+invoice_pos.setting.logo" alt :width="pos_settings.logo_size || 60" :height="pos_settings.logo_size || 60">
                </div>
                <div>
                  <div v-show="pos_settings.show_store_name !== 0">{{invoice_pos.setting.CompanyName}}</div>
                  <div v-show="pos_settings.show_address">{{invoice_pos.setting.CompanyAdress}}</div>
                  <div v-show="pos_settings.show_phone">{{invoice_pos.setting.CompanyPhone}}</div>
                  <div v-show="pos_settings.show_email">{{invoice_pos.setting.email}}</div>
                </div>
                <div class="mt-1">
                  <small
                    v-if="invoice_pos.sale && invoice_pos.sale.Ref && pos_settings.show_reference !== 0"
                  >
                    {{$t('Reference')}} : {{invoice_pos.sale.Ref}}
                  </small>
                  <br v-if="invoice_pos.sale && invoice_pos.sale.Ref && pos_settings.show_reference !== 0">
                  <small v-show="pos_settings.show_date !== 0">
                    {{$t('date')}} : {{formatReceiptDate(invoice_pos.sale.date)}}
                  </small><br>
                  <small v-show="pos_settings.show_seller !== 0">
                    {{$t('Seller')}} : {{invoice_pos.sale.seller_name}}
                  </small><br>
                  <small v-show="pos_settings.show_customer">
                    {{$t('Customer')}} : {{invoice_pos.sale.client_name}}
                  </small><br>
                  <small v-show="pos_settings.show_Warehouse">
                    {{$t('warehouse')}} : {{invoice_pos.sale.warehouse_name}}
                  </small>
                </div>
              </div>

              <table class="table_data mt-2" style="width:100%; font-size:11px;">
                <thead>
                  <tr>
                    <th style="text-align:left">{{$t('ProductName')}}</th>
                    <th style="text-align:center">{{$t('Quantity')}}</th>
                    <th style="text-align:right">{{$t('Price')}}</th>
                    <th style="text-align:right">{{$t('Total')}}</th>
                  </tr>
                </thead>
                <tbody>
                  <template v-for="(detail_invoice, di) in invoice_pos.details" :key="'inv-' + di">
                    <tr>
                      <td>
                        {{detail_invoice.name}}
                        <br v-show="detail_invoice.is_imei && detail_invoice.imei_number !==null">
                        <small v-show="detail_invoice.is_imei && detail_invoice.imei_number !==null ">{{$t('IMEI_SN')}} : {{detail_invoice.imei_number}}</small>
                        <br v-if="detail_invoice.note"><small v-if="detail_invoice.note" class="pos-receipt-line-note">{{detail_invoice.note}}</small>
                        <br v-if="detail_invoice.pack_name && Number(detail_invoice.pack_multiplier) > 1">
                        <small v-if="detail_invoice.pack_name && Number(detail_invoice.pack_multiplier) > 1" style="color:#666;">(×{{ detail_invoice.pack_multiplier }}) = {{ formatNumber(detail_invoice.quantity * detail_invoice.pack_multiplier, 2) }} {{ detail_invoice.unit_sale || ($t('Pcs') || 'pcs') }}</small>
                      </td>
                      <td style="text-align:center">
                        {{formatNumber(detail_invoice.quantity,2)}} {{ packLineUnit(detail_invoice) }}
                      </td>
                      <td style="text-align:right">
                        {{formatNumber(detail_invoice.total/detail_invoice.quantity,2)}}
                      </td>
                      <td style="text-align:right">
                        {{formatNumber(detail_invoice.total,2)}}
                      </td>
                    </tr>
                    <tr
                      v-if="pos_settings.show_product_discount !== 0 && Number(detail_invoice.DiscountNet || 0) > 0"
                      :key="'l2-disc-' + detail_invoice.detail_id"
                    >
                      <td colspan="4" style="color:#888;font-style:italic;font-size:10px;padding-left:8px;">
                        {{$t('Discount')}}: -{{ formatPriceDisplay(Number(detail_invoice.DiscountNet) * Number(detail_invoice.quantity), 2) }}
                      </td>
                    </tr>
                  </template>
                </tbody>
              </table>

              <table class="table_data mt-2" style="width:100%; font-size:11px;">
                <tbody>
                  <tr>
                    <td class="total">{{$t('pos.Subtotal')}}</td>
                    <td style="text-align:right" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, pos_settings.show_items_tax != 0 ? (invoiceSubtotal - invoiceDetailsTaxTotal) : invoiceSubtotal, 2) }}
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_items_tax != 0 && Number(invoiceDetailsTaxTotal) > 0">
                    <td class="total">{{$t('TotalProductTax')}}</td>
                    <td style="text-align:right" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoiceDetailsTaxTotal, 2) }} ({{ formatNumber(invoiceProductTaxRate, 2) }} %)
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_tax">
                    <td class="total">{{$t('OrderTax')}}</td>
                    <td style="text-align:right" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.taxe ,2) }} ({{formatNumber(invoice_pos.sale.tax_rate,2)}} %)
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_discount">
                    <td class="total">{{$t('Discount')}}</td>
                    <td style="text-align:right" class="total">
                      <!-- If percentage: show percent value AND discount amount; else amount only -->
                      <template v-if="String(invoice_pos.sale.discount_Method || '2') === '1'">
                        {{ formatNumber(invoice_pos.sale.discount, 2) }}% ({{ formatPriceWithSymbol(invoice_pos.symbol, calculatedManualDiscountAmount ,2) }})
                      </template>
                      <template v-else>
                        {{ formatPriceWithSymbol(invoice_pos.symbol, calculatedManualDiscountAmount ,2) }}
                      </template>
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_discount && invoice_pos.sale.discount_from_points && Number(invoice_pos.sale.discount_from_points) > 0">
                    <td class="total">{{$t('Discount_from_Points')}}</td>
                    <td style="text-align:right" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.discount_from_points ,2) }}
                    </td>
                  </tr>
                  <template v-if="invoicePromotions.length > 0">
                    <tr v-for="(promo, idx) in invoicePromotions" :key="'promo-b-' + idx + '-' + promo.id">
                      <td class="total">{{$t('Promotions')}} — {{ promo.name }}<span v-if="promo.code"> ({{ promo.code }})</span></td>
                      <td style="text-align:right" class="total">−{{ formatPriceWithSymbol(invoice_pos.symbol, promo.amount, 2) }}</td>
                    </tr>
                  </template>
                  <tr v-else-if="Number(invoice_pos.sale.promotion_discount || 0) > 0">
                    <td class="total">{{$t('Promotions')}}<span v-if="invoice_pos.sale.promotion_code"> ({{ invoice_pos.sale.promotion_code }})</span></td>
                    <td style="text-align:right" class="total">−{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.promotion_discount, 2) }}</td>
                  </tr>
                  <tr v-show="pos_settings.show_shipping">
                    <td class="total">{{$t('Shipping')}}</td>
                    <td style="text-align:right" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.shipping ,2) }}
                    </td>
                  </tr>
                  <tr>
                    <td class="total">{{$t('Total')}}</td>
                    <td style="text-align:right" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.GrandTotal ,2) }}
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_paid !== 0">
                    <td class="total">{{$t('Paid')}}</td>
                    <td style="text-align:right" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.paid_amount ,2) }}
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_due !== 0">
                    <td class="total">{{$t('Due')}}</td>
                    <td style="text-align:right" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, (invoice_pos.sale.GrandTotal - invoice_pos.sale.paid_amount), 2) }}
                    </td>
                  </tr>
                  <tr v-if="Number(invoice_pos.sale.previous_dues) > 0">
                    <td class="total">{{$t('Previous_Dues')}}</td>
                    <td style="text-align:right" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.previous_dues, 2) }}
                    </td>
                  </tr>
                  <tr v-if="Number(invoice_pos.sale.previous_dues) > 0">
                    <td class="total">{{$t('Net_Balance')}}</td>
                    <td style="text-align:right" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, Number(invoice_pos.sale.previous_dues) + (invoice_pos.sale.GrandTotal - invoice_pos.sale.paid_amount), 2) }}
                    </td>
                  </tr>
                </tbody>
              </table>

              <table
                class="change mt-2"
                style=" font-size: 10px;width: 100%;"
                v-show="pos_settings.show_payments !== 0 && invoice_pos.sale.paid_amount > 0"
              >
                <thead>
                  <tr style="background: #eee; ">
                    <th style="text-align: left;" colspan="1">{{$t('PayeBy')}}:</th>
                    <th style="text-align: center;" colspan="2">{{$t('Amount')}}:</th>
                    <th style="text-align: right;" colspan="1">{{$t('Change')}}:</th>
                  </tr>
                </thead>
                <tbody>
                  <template v-for="payment_pos in payments" :key="'pay-' + payment_pos.id">
                    <tr>
                      <td style="text-align: left;" colspan="1">{{payment_pos.payment_method?payment_pos.payment_method.name:'---'}}</td>
                      <td style="text-align: center;" colspan="2">
                        {{formatNumber(payment_pos.montant ,2)}}
                      </td>
                      <td style="text-align: right;" colspan="1">
                        {{formatNumber(payment_pos.change ,2)}}
                      </td>
                    </tr>
                    <tr v-if="payment_pos.notes" :key="'pay2-note-' + payment_pos.id">
                      <td colspan="4" style="font-size:9px;font-style:italic;padding-bottom:4px;white-space:pre-line;">
                        {{$t('Payment_note')}}: {{payment_pos.notes}}
                      </td>
                    </tr>
                  </template>
                </tbody>
              </table>

              <div id="legalcopy" class="ml-2">
                <!-- Phase 4 – W2-A: exchange receipt (what came back + the difference) -->
                <div v-if="invoice_pos.exchange" class="receipt-exchange" style="border-top:1px dashed #000;margin:6px 0 4px;padding-top:4px;font-size:10px;">
                  <div style="font-weight:700;">{{ $t('Exchange_receipt_title') }} {{ invoice_pos.exchange.original_ref }}</div>
                  <table style="width:100%;font-size:10px;">
                    <tbody>
                      <tr v-for="(ex, exi) in invoice_pos.exchange.returned" :key="'exr-' + exi">
                        <td>{{ ex.name }} × {{ formatNumber(ex.quantity, 2) }}</td>
                        <td style="text-align:right">−{{ formatPriceDisplay(ex.total, 2) }}</td>
                      </tr>
                      <tr>
                        <td>{{ $t('Exchange_returned_value') }}</td>
                        <td style="text-align:right">−{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.exchange.return_total, 2) }}</td>
                      </tr>
                      <tr>
                        <td>{{ $t('Exchange_new_items_value') }}</td>
                        <td style="text-align:right">{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.exchange.sale_total, 2) }}</td>
                      </tr>
                      <tr style="font-weight:700;">
                        <td>{{ Number(invoice_pos.exchange.difference) > 0 ? $t('Exchange_customer_paid') : (Number(invoice_pos.exchange.difference) < 0 ? (invoice_pos.exchange.settlement === 'credit' ? $t('Exchange_credit_left') : $t('Exchange_refunded')) : $t('Exchange_even')) }}</td>
                        <td style="text-align:right">{{ formatPriceWithSymbol(invoice_pos.symbol, Math.abs(Number(invoice_pos.exchange.difference)), 2) }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                <p v-if="invoice_pos.sale && invoice_pos.sale.notes" style="font-size:9px;font-style:italic;padding-bottom:4px;white-space:pre-line;margin:0;">
                  {{$t('sale_note')}}: {{invoice_pos.sale.notes}}
                </p>
                <p class="legal" v-show="pos_settings.show_note" style="white-space:pre-line;">
                  <strong>{{pos_settings.note_customer}}</strong>
                </p>
                <!-- Receipt QR codes (ZATCA + Invoice URL) -->
                <div v-if="(invoice_pos.setting && invoice_pos.setting.zatca_enabled && invoice_pos.zatca_qr && pos_settings.show_zatca_qr !== 0) || (pos_settings.show_barcode !== 0 && invoice_pos.sale && invoice_pos.sale.Ref)" class="receipt-qr-row mt-2">
                  <div v-if="invoice_pos.setting && invoice_pos.setting.zatca_enabled && invoice_pos.zatca_qr && pos_settings.show_zatca_qr !== 0" class="receipt-qr-block">
                    <div class="receipt-qr-title">ZATCA QR</div>
                    <div class="receipt-qr-canvas" ref="zatcaQrcodePos"></div>
                  </div>
                  <div v-if="pos_settings.show_barcode !== 0 && invoice_pos.sale && invoice_pos.sale.Ref" class="receipt-qr-block">
                    <div class="receipt-qr-title">Invoice QR</div>
                    <div class="receipt-qr-canvas" ref="invoiceUrlQr"></div>
                  </div>
                </div>
              </div>
            </div>

            <!-- Layout 3 - Detailed -->
            <div v-else-if="currentReceiptLayout === 3">
              <div class="info mb-2">
                <div class="d-flex justify-content-between">
                  <div>
                    <strong v-show="pos_settings.show_store_name !== 0">{{invoice_pos.setting.CompanyName}}</strong><br>
                    <span v-show="pos_settings.show_address">{{invoice_pos.setting.CompanyAdress}}</span><br v-show="pos_settings.show_address">
                    <span v-show="pos_settings.show_phone">{{invoice_pos.setting.CompanyPhone}}</span><br v-show="pos_settings.show_phone">
                    <span v-show="pos_settings.show_email">{{invoice_pos.setting.email}}</span>
                  </div>
                  <div class="invoice_logo text-center mb-2" v-show="pos_settings.show_logo !== 0">
                    <img :src="'/images/'+invoice_pos.setting.logo" alt :width="pos_settings.logo_size || 60" :height="pos_settings.logo_size || 60">
                  </div>
                </div>
                <div class="mt-2" style="font-size:11px;">
                  <div
                    v-if="invoice_pos.sale && invoice_pos.sale.Ref && pos_settings.show_reference !== 0"
                  >
                    {{$t('Reference')}} : {{invoice_pos.sale.Ref}}
                  </div>
                  <div v-show="pos_settings.show_date !== 0">
                    {{$t('date')}} : {{formatReceiptDate(invoice_pos.sale.date)}}
                  </div>
                  <div v-show="pos_settings.show_seller !== 0">
                    {{$t('Seller')}} : {{invoice_pos.sale.seller_name}}
                  </div>
                  <div v-show="pos_settings.show_customer">
                    {{$t('Customer')}} : {{invoice_pos.sale.client_name}}
                  </div>
                  <div v-show="pos_settings.show_Warehouse">
                    {{$t('warehouse')}} : {{invoice_pos.sale.warehouse_name}}
                  </div>
                </div>
              </div>

              <table class="table_data w-100 mb-2" style="font-size:11px;">
                <tbody>
                  <tr v-for="detail_invoice in invoice_pos.details">
                    <td colspan="2">
                      <strong>{{detail_invoice.name}}</strong>
                      <br v-show="detail_invoice.is_imei && detail_invoice.imei_number !==null">
                      <span v-show="detail_invoice.is_imei && detail_invoice.imei_number !==null ">{{$t('IMEI_SN')}} : {{detail_invoice.imei_number}}</span>
                      <br v-if="detail_invoice.note"><span v-if="detail_invoice.note" class="pos-receipt-line-note">{{detail_invoice.note}}</span>
                      <br>
                      <small>{{formatNumber(detail_invoice.quantity,2)}} {{ packLineUnit(detail_invoice) }} x {{ formatPriceDisplay(detail_invoice.total/detail_invoice.quantity,2) }}</small>
                      <br v-if="detail_invoice.pack_name && Number(detail_invoice.pack_multiplier) > 1">
                      <small v-if="detail_invoice.pack_name && Number(detail_invoice.pack_multiplier) > 1" style="color:#666;">(×{{ detail_invoice.pack_multiplier }}) = {{ formatNumber(detail_invoice.quantity * detail_invoice.pack_multiplier, 2) }} {{ detail_invoice.unit_sale || ($t('Pcs') || 'pcs') }}</small>
                      <br v-if="pos_settings.show_product_discount !== 0 && Number(detail_invoice.DiscountNet || 0) > 0">
                      <small v-if="pos_settings.show_product_discount !== 0 && Number(detail_invoice.DiscountNet || 0) > 0" style="color:#888;font-style:italic;">{{$t('Discount')}}: -{{ formatPriceDisplay(Number(detail_invoice.DiscountNet) * Number(detail_invoice.quantity), 2) }}</small>
                    </td>
                    <td style="text-align:right;vertical-align:bottom">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, detail_invoice.total, 2) }}
                    </td>
                  </tr>
                </tbody>
              </table>

              <table class="table_data w-100 mt-2" style="font-size:11px;">
                <tbody>
                  <tr>
                    <td class="total">{{$t('pos.Subtotal')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, pos_settings.show_items_tax != 0 ? (invoiceSubtotal - invoiceDetailsTaxTotal) : invoiceSubtotal, 2) }}
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_items_tax != 0 && Number(invoiceDetailsTaxTotal) > 0">
                    <td class="total">{{$t('TotalProductTax')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoiceDetailsTaxTotal, 2) }} ({{ formatNumber(invoiceProductTaxRate, 2) }} %)
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_tax">
                    <td class="total">{{$t('OrderTax')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.taxe ,2) }} ({{formatNumber(invoice_pos.sale.tax_rate,2)}} %)
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_discount">
                    <td class="total">{{$t('Discount')}}</td>
                    <td style="text-align:right;" class="total">
                      <!-- If percentage: show percent value AND discount amount; else amount only -->
                      <template v-if="String(invoice_pos.sale.discount_Method || '2') === '1'">
                        {{ formatNumber(invoice_pos.sale.discount, 2) }}% ({{ formatPriceWithSymbol(invoice_pos.symbol, calculatedManualDiscountAmount ,2) }})
                      </template>
                      <template v-else>
                        {{ formatPriceWithSymbol(invoice_pos.symbol, calculatedManualDiscountAmount ,2) }}
                      </template>
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_discount && invoice_pos.sale.discount_from_points && Number(invoice_pos.sale.discount_from_points) > 0">
                    <td class="total">{{$t('Discount_from_Points')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.discount_from_points ,2) }}
                    </td>
                  </tr>
                  <template v-if="invoicePromotions.length > 0">
                    <tr v-for="(promo, idx) in invoicePromotions" :key="'promo-c-' + idx + '-' + promo.id">
                      <td class="total">{{$t('Promotions')}} — {{ promo.name }}<span v-if="promo.code"> ({{ promo.code }})</span></td>
                      <td style="text-align:right;" class="total">−{{ formatPriceWithSymbol(invoice_pos.symbol, promo.amount, 2) }}</td>
                    </tr>
                  </template>
                  <tr v-else-if="Number(invoice_pos.sale.promotion_discount || 0) > 0">
                    <td class="total">{{$t('Promotions')}}<span v-if="invoice_pos.sale.promotion_code"> ({{ invoice_pos.sale.promotion_code }})</span></td>
                    <td style="text-align:right;" class="total">−{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.promotion_discount, 2) }}</td>
                  </tr>
                  <tr v-show="pos_settings.show_shipping">
                    <td class="total">{{$t('Shipping')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.shipping ,2) }}
                    </td>
                  </tr>
                  <tr>
                    <td class="total">{{$t('Total')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.GrandTotal ,2) }}
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_paid !== 0">
                    <td class="total">{{$t('Paid')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.paid_amount ,2) }}
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_due !== 0">
                    <td class="total">{{$t('Due')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, (invoice_pos.sale.GrandTotal - invoice_pos.sale.paid_amount), 2) }}
                    </td>
                  </tr>
                  <tr v-if="Number(invoice_pos.sale.previous_dues) > 0">
                    <td class="total">{{$t('Previous_Dues')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.previous_dues, 2) }}
                    </td>
                  </tr>
                  <tr v-if="Number(invoice_pos.sale.previous_dues) > 0">
                    <td class="total">{{$t('Net_Balance')}}</td>
                    <td style="text-align:right;" class="total">
                      {{ formatPriceWithSymbol(invoice_pos.symbol, Number(invoice_pos.sale.previous_dues) + (invoice_pos.sale.GrandTotal - invoice_pos.sale.paid_amount), 2) }}
                    </td>
                  </tr>
                </tbody>
              </table>

              <table
                class="change mt-3"
                style=" font-size: 10px;width: 100%;"
                v-show="pos_settings.show_payments !== 0 && invoice_pos.sale.paid_amount > 0"
              >
                <thead>
                  <tr style="background: #eee; ">
                    <th style="text-align: left;" colspan="1">{{$t('PayeBy')}}:</th>
                    <th style="text-align: center;" colspan="2">{{$t('Amount')}}:</th>
                    <th style="text-align: right;" colspan="1">{{$t('Change')}}:</th>
                  </tr>
                </thead>

                <tbody>
                  <template v-for="payment_pos in payments" :key="'pay-' + payment_pos.id">
                    <tr>
                      <td style="text-align: left;" colspan="1">{{payment_pos.payment_method?payment_pos.payment_method.name:'---'}}</td>
                      <td style="text-align: center;" colspan="2">
                        {{formatNumber(payment_pos.montant ,2)}}
                      </td>
                      <td style="text-align: right;" colspan="1">
                        {{formatNumber(payment_pos.change ,2)}}
                      </td>
                    </tr>
                    <tr v-if="payment_pos.notes" :key="'pay3-note-' + payment_pos.id">
                      <td colspan="4" style="font-size:9px;font-style:italic;padding-bottom:4px;white-space:pre-line;">
                        {{$t('Payment_note')}}: {{payment_pos.notes}}
                      </td>
                    </tr>
                  </template>
                </tbody>
              </table>

              <div id="legalcopy" class="ml-2">
                <!-- Phase 4 – W2-A: exchange receipt (what came back + the difference) -->
                <div v-if="invoice_pos.exchange" class="receipt-exchange" style="border-top:1px dashed #000;margin:6px 0 4px;padding-top:4px;font-size:10px;">
                  <div style="font-weight:700;">{{ $t('Exchange_receipt_title') }} {{ invoice_pos.exchange.original_ref }}</div>
                  <table style="width:100%;font-size:10px;">
                    <tbody>
                      <tr v-for="(ex, exi) in invoice_pos.exchange.returned" :key="'exr-' + exi">
                        <td>{{ ex.name }} × {{ formatNumber(ex.quantity, 2) }}</td>
                        <td style="text-align:right">−{{ formatPriceDisplay(ex.total, 2) }}</td>
                      </tr>
                      <tr>
                        <td>{{ $t('Exchange_returned_value') }}</td>
                        <td style="text-align:right">−{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.exchange.return_total, 2) }}</td>
                      </tr>
                      <tr>
                        <td>{{ $t('Exchange_new_items_value') }}</td>
                        <td style="text-align:right">{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.exchange.sale_total, 2) }}</td>
                      </tr>
                      <tr style="font-weight:700;">
                        <td>{{ Number(invoice_pos.exchange.difference) > 0 ? $t('Exchange_customer_paid') : (Number(invoice_pos.exchange.difference) < 0 ? (invoice_pos.exchange.settlement === 'credit' ? $t('Exchange_credit_left') : $t('Exchange_refunded')) : $t('Exchange_even')) }}</td>
                        <td style="text-align:right">{{ formatPriceWithSymbol(invoice_pos.symbol, Math.abs(Number(invoice_pos.exchange.difference)), 2) }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                <p v-if="invoice_pos.sale && invoice_pos.sale.notes" style="font-size:9px;font-style:italic;padding-bottom:4px;white-space:pre-line;margin:0;">
                  {{$t('sale_note')}}: {{invoice_pos.sale.notes}}
                </p>
                <p class="legal" v-show="pos_settings.show_note" style="white-space:pre-line;">
                  <strong>{{pos_settings.note_customer}}</strong>
                </p>
                <!-- Receipt QR codes (ZATCA + Invoice URL) -->
                <div v-if="(invoice_pos.setting && invoice_pos.setting.zatca_enabled && invoice_pos.zatca_qr && pos_settings.show_zatca_qr !== 0) || (pos_settings.show_barcode !== 0 && invoice_pos.sale && invoice_pos.sale.Ref)" class="receipt-qr-row mt-2">
                  <div v-if="invoice_pos.setting && invoice_pos.setting.zatca_enabled && invoice_pos.zatca_qr && pos_settings.show_zatca_qr !== 0" class="receipt-qr-block">
                    <div class="receipt-qr-title">ZATCA QR</div>
                    <div class="receipt-qr-canvas" ref="zatcaQrcodePos"></div>
                  </div>
                  <div v-if="pos_settings.show_barcode !== 0 && invoice_pos.sale && invoice_pos.sale.Ref" class="receipt-qr-block">
                    <div class="receipt-qr-title">Invoice QR</div>
                    <div class="receipt-qr-canvas" ref="invoiceUrlQr"></div>
                  </div>
                </div>
              </div>
            </div>

            <!-- Layout 4 - Bilingual (Arabic + English) -->
            <div v-else-if="currentReceiptLayout === 4" class="receipt-layout-4">
              <div class="info text-center">
                <div class="invoice_logo mb-2" v-show="pos_settings.show_logo !== 0">
                  <img :src="'/images/'+invoice_pos.setting.logo" alt :width="pos_settings.logo_size || 60" :height="pos_settings.logo_size || 60">
                </div>
                <div>
                  <strong style="font-size:13px;">{{invoice_pos.setting.company_name_ar}}</strong><br>
                  <strong style="font-size:12px;">{{invoice_pos.setting.CompanyName}}</strong>
                </div>
                <div v-if="invoice_pos.setting.CompanyAdress" style="font-size:10px;margin-top:2px;">{{invoice_pos.setting.CompanyAdress}}</div>
                <div v-if="invoice_pos.setting.CompanyPhone" style="font-size:10px;">{{invoice_pos.setting.CompanyPhone}}</div>
                <div v-if="invoice_pos.setting.email" v-show="pos_settings.show_email" style="font-size:10px;">{{invoice_pos.setting.email}}</div>
                <div v-if="invoice_pos.setting.vat_number" style="font-size:11px;font-weight:bold;margin-top:4px;">
                  الرقم الضريبي / TRN : {{invoice_pos.setting.vat_number}}
                </div>
                <div class="mt-2 mb-2" style="border-top:1px dashed #000;border-bottom:1px dashed #000;padding:4px 0;">
                  <strong>فاتورة ضريبية مبسطة</strong><br>
                  <strong>Simplified Tax Invoice</strong>
                </div>
              </div>

              <div style="font-size:10px;">
                <div v-if="invoice_pos.sale && invoice_pos.sale.Ref && pos_settings.show_reference !== 0" style="display:flex;justify-content:space-between;">
                  <span>Invoice No</span>
                  <span>{{invoice_pos.sale.Ref}}</span>
                  <span>رقم الفاتورة</span>
                </div>
                <div v-show="pos_settings.show_date !== 0" style="display:flex;justify-content:space-between;">
                  <span>Date</span>
                  <span>{{formatReceiptDate(invoice_pos.sale.date)}}</span>
                  <span>تاريخ</span>
                </div>
                <div v-show="pos_settings.show_seller !== 0" style="display:flex;justify-content:space-between;">
                  <span>Seller</span>
                  <span>{{invoice_pos.sale.seller_name}}</span>
                  <span>البائع</span>
                </div>
                <div v-show="pos_settings.show_customer" style="display:flex;justify-content:space-between;">
                  <span>Customer</span>
                  <span>{{invoice_pos.sale.client_name}}</span>
                  <span>العميل</span>
                </div>
                <div v-show="pos_settings.show_Warehouse" style="display:flex;justify-content:space-between;">
                  <span>Warehouse</span>
                  <span>{{invoice_pos.sale.warehouse_name}}</span>
                  <span>المستودع</span>
                </div>
              </div>

              <table style="width:100%;margin-top:8px;font-size:10px;border-top:1px dashed #000;">
                <thead>
                  <tr>
                    <th style="text-align:left;padding:4px 0;">Product<br>المنتج</th>
                    <th style="text-align:center;padding:4px 0;">Qty<br>كمية</th>
                    <th style="text-align:center;padding:4px 0;">Rate<br>معدل</th>
                    <th style="text-align:right;padding:4px 0;">Amount<br>مجموع</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="detail_invoice in invoice_pos.details" style="border-bottom:1px dashed #eee;">
                    <td>
                      {{detail_invoice.name}}
                      <br v-if="Number(detail_invoice.tax_percent || detail_invoice.tax_rate || 0) > 0">
                      <small v-if="Number(detail_invoice.tax_percent || detail_invoice.tax_rate || 0) > 0">VAT @ {{ formatNumber(Number(detail_invoice.tax_percent || detail_invoice.tax_rate || 0),2) }}% ({{ formatPriceDisplay(detail_invoice.total * Number(detail_invoice.tax_percent || detail_invoice.tax_rate || 0) / 100, 2) }})</small>
                      <br v-if="pos_settings.show_product_discount !== 0 && Number(detail_invoice.DiscountNet || 0) > 0">
                      <small v-if="pos_settings.show_product_discount !== 0 && Number(detail_invoice.DiscountNet || 0) > 0" style="color:#666;font-style:italic;">Discount / تخفيض: -{{ formatPriceDisplay(Number(detail_invoice.DiscountNet) * Number(detail_invoice.quantity), 2) }}</small>
                      <br v-show="detail_invoice.is_imei && detail_invoice.imei_number !==null">
                      <span v-show="detail_invoice.is_imei && detail_invoice.imei_number !==null ">IMEI/SN الرقم التسلسلي : {{detail_invoice.imei_number}}</span>
                      <br v-if="detail_invoice.note"><span v-if="detail_invoice.note" class="pos-receipt-line-note">{{detail_invoice.note}}</span>
                      <br v-if="detail_invoice.pack_name && Number(detail_invoice.pack_multiplier) > 1">
                      <small v-if="detail_invoice.pack_name && Number(detail_invoice.pack_multiplier) > 1" style="color:#666;">(×{{ detail_invoice.pack_multiplier }}) = {{ formatNumber(detail_invoice.quantity * detail_invoice.pack_multiplier, 2) }} {{ detail_invoice.unit_sale || ($t('Pcs') || 'pcs') }}</small>
                    </td>
                    <td style="text-align:center">{{formatNumber(detail_invoice.quantity,2)}} {{ packLineUnit(detail_invoice) }}</td>
                    <td style="text-align:center">{{ formatPriceDisplay(detail_invoice.total/detail_invoice.quantity,2) }}</td>
                    <td style="text-align:right">{{ formatPriceDisplay(detail_invoice.total,2) }}</td>
                  </tr>
                </tbody>
              </table>

              <table style="width:100%;font-size:10px;border-top:1px dashed #000;margin-top:4px;">
                <colgroup><col style="width:35%"><col style="width:5%"><col style="width:25%"><col style="width:35%"></colgroup>
                <tbody>
                  <tr>
                    <td style="text-align:left" class="total">Sub Total</td>
                    <td class="total">:</td>
                    <td style="text-align:center" class="total">{{ formatPriceWithSymbol(invoice_pos.symbol, pos_settings.show_items_tax != 0 ? (invoiceSubtotal - invoiceDetailsTaxTotal) : invoiceSubtotal, 2) }}</td>
                    <td style="text-align:right" class="total">المجموع الفرعي</td>
                  </tr>
                  <tr v-show="pos_settings.show_items_tax != 0 && Number(invoiceDetailsTaxTotal) > 0">
                    <td style="text-align:left" class="total">Total Items Tax</td>
                    <td class="total">:</td>
                    <td style="text-align:center" class="total">{{ formatPriceWithSymbol(invoice_pos.symbol, invoiceDetailsTaxTotal, 2) }}</td>
                    <td style="text-align:right" class="total">إجمالي ضريبة العناصر</td>
                  </tr>
                  <tr v-show="pos_settings.show_discount">
                    <td style="text-align:left" class="total">Discount</td>
                    <td class="total">:</td>
                    <td style="text-align:center" class="total">
                      <template v-if="String(invoice_pos.sale.discount_Method || '2') === '1'">
                        {{ formatNumber(invoice_pos.sale.discount, 2) }}% ({{ formatPriceWithSymbol(invoice_pos.symbol, calculatedManualDiscountAmount ,2) }})
                      </template>
                      <template v-else>
                        {{ formatPriceWithSymbol(invoice_pos.symbol, calculatedManualDiscountAmount ,2) }}
                      </template>
                    </td>
                    <td style="text-align:right" class="total">تخفيض</td>
                  </tr>
                  <tr v-show="pos_settings.show_discount && invoice_pos.sale.discount_from_points && Number(invoice_pos.sale.discount_from_points) > 0">
                    <td style="text-align:left" class="total">Discount from Points</td>
                    <td class="total">:</td>
                    <td style="text-align:center" class="total">{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.discount_from_points ,2) }}</td>
                    <td style="text-align:right" class="total">خصم من النقاط</td>
                  </tr>
                  <template v-if="invoicePromotions.length > 0">
                    <tr v-for="(promo, idx) in invoicePromotions" :key="'promo-d-' + idx + '-' + promo.id">
                      <td style="text-align:left" class="total">Promotion — {{ promo.name }}<span v-if="promo.code"> ({{ promo.code }})</span></td>
                      <td class="total">:</td>
                      <td style="text-align:center" class="total">−{{ formatPriceWithSymbol(invoice_pos.symbol, promo.amount, 2) }}</td>
                      <td style="text-align:right" class="total">العروض</td>
                    </tr>
                  </template>
                  <tr v-else-if="Number(invoice_pos.sale.promotion_discount || 0) > 0">
                    <td style="text-align:left" class="total">Promotion<span v-if="invoice_pos.sale.promotion_code"> ({{ invoice_pos.sale.promotion_code }})</span></td>
                    <td class="total">:</td>
                    <td style="text-align:center" class="total">−{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.promotion_discount, 2) }}</td>
                    <td style="text-align:right" class="total">العروض</td>
                  </tr>
                  <tr v-show="pos_settings.show_tax && Number(invoice_pos.sale.taxe || 0) > 0">
                    <td style="text-align:left" class="total">VAT @ Total</td>
                    <td class="total">:</td>
                    <td style="text-align:center" class="total">{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.taxe ,2) }}</td>
                    <td style="text-align:right" class="total">قيمة الضريبة</td>
                  </tr>
                  <tr v-show="pos_settings.show_shipping">
                    <td style="text-align:left" class="total">Shipping</td>
                    <td class="total">:</td>
                    <td style="text-align:center" class="total">{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.shipping ,2) }}</td>
                    <td style="text-align:right" class="total">الشحن</td>
                  </tr>
                </tbody>
              </table>

              <table style="width:100%;font-size:10px;font-weight:bold;border-top:1px dashed #000;border-bottom:1px dashed #000;margin-top:4px;padding:4px 0;">
                <colgroup><col style="width:35%"><col style="width:5%"><col style="width:25%"><col style="width:35%"></colgroup>
                <tbody>
                  <tr>
                    <td style="text-align:left">Grand Total</td>
                    <td>:</td>
                    <td style="text-align:center">{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.GrandTotal ,2) }}</td>
                    <td style="text-align:right">المبلغ الإجمالي</td>
                  </tr>
                </tbody>
              </table>

              <table style="width:100%;font-size:10px;margin-top:4px;">
                <colgroup><col style="width:35%"><col style="width:5%"><col style="width:25%"><col style="width:35%"></colgroup>
                <tbody>
                  <tr v-show="pos_settings.show_paid !== 0">
                    <td style="text-align:left"><strong>Paid Amount</strong></td>
                    <td><strong>:</strong></td>
                    <td style="text-align:center">{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.paid_amount ,2) }}</td>
                    <td style="text-align:right"><strong>المبلغ المدفوع</strong></td>
                  </tr>
                  <tr v-show="pos_settings.show_due !== 0">
                    <td style="text-align:left"><strong>Balance</strong></td>
                    <td><strong>:</strong></td>
                    <td style="text-align:center">{{ formatPriceWithSymbol(invoice_pos.symbol, (invoice_pos.sale.GrandTotal - invoice_pos.sale.paid_amount), 2) }}</td>
                    <td style="text-align:right"><strong>الرصيد</strong></td>
                  </tr>
                  <tr v-if="Number(invoice_pos.sale.previous_dues) > 0">
                    <td style="text-align:left"><strong>Previous Dues</strong></td>
                    <td><strong>:</strong></td>
                    <td style="text-align:center">{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.previous_dues, 2) }}</td>
                    <td style="text-align:right"><strong>المستحقات السابقة</strong></td>
                  </tr>
                  <tr v-if="Number(invoice_pos.sale.previous_dues) > 0">
                    <td style="text-align:left"><strong>Net Balance</strong></td>
                    <td><strong>:</strong></td>
                    <td style="text-align:center">{{ formatPriceWithSymbol(invoice_pos.symbol, Number(invoice_pos.sale.previous_dues) + (invoice_pos.sale.GrandTotal - invoice_pos.sale.paid_amount), 2) }}</td>
                    <td style="text-align:right"><strong>الرصيد الصافي</strong></td>
                  </tr>
                </tbody>
              </table>

              <table class="change mt-3" style="font-size:10px;width:100%;" v-show="pos_settings.show_payments !== 0 && invoice_pos.sale.paid_amount > 0">
                <thead>
                  <tr style="background:#eee;">
                    <th style="text-align:left;" colspan="1">Paid By / طريقة الدفع:</th>
                    <th style="text-align:center;" colspan="2">Amount / المبلغ:</th>
                    <th style="text-align:right;" colspan="1">Change / الباقي:</th>
                  </tr>
                </thead>
                <tbody>
                  <template v-for="payment_pos in payments" :key="'pay-' + payment_pos.id">
                    <tr>
                      <td style="text-align:left;" colspan="1">{{payment_pos.payment_method?payment_pos.payment_method.name:'---'}}</td>
                      <td style="text-align:center;" colspan="2">{{ formatPriceDisplay(payment_pos.montant ,2) }}</td>
                      <td style="text-align:right;" colspan="1">{{ formatPriceDisplay(payment_pos.change ,2) }}</td>
                    </tr>
                    <tr v-if="payment_pos.notes" :key="'pay4-note-' + payment_pos.id">
                      <td colspan="4" style="font-size:9px;font-style:italic;padding-bottom:4px;white-space:pre-line;">
                        {{$t('Payment_note')}} / ملاحظة الدفع: {{payment_pos.notes}}
                      </td>
                    </tr>
                  </template>
                </tbody>
              </table>

              <div id="legalcopy" class="ml-2">
                <!-- Phase 4 – W2-A: exchange receipt (what came back + the difference) -->
                <div v-if="invoice_pos.exchange" class="receipt-exchange" style="border-top:1px dashed #000;margin:6px 0 4px;padding-top:4px;font-size:10px;">
                  <div style="font-weight:700;">{{ $t('Exchange_receipt_title') }} {{ invoice_pos.exchange.original_ref }}</div>
                  <table style="width:100%;font-size:10px;">
                    <tbody>
                      <tr v-for="(ex, exi) in invoice_pos.exchange.returned" :key="'exr-' + exi">
                        <td>{{ ex.name }} × {{ formatNumber(ex.quantity, 2) }}</td>
                        <td style="text-align:right">−{{ formatPriceDisplay(ex.total, 2) }}</td>
                      </tr>
                      <tr>
                        <td>{{ $t('Exchange_returned_value') }}</td>
                        <td style="text-align:right">−{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.exchange.return_total, 2) }}</td>
                      </tr>
                      <tr>
                        <td>{{ $t('Exchange_new_items_value') }}</td>
                        <td style="text-align:right">{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.exchange.sale_total, 2) }}</td>
                      </tr>
                      <tr style="font-weight:700;">
                        <td>{{ Number(invoice_pos.exchange.difference) > 0 ? $t('Exchange_customer_paid') : (Number(invoice_pos.exchange.difference) < 0 ? (invoice_pos.exchange.settlement === 'credit' ? $t('Exchange_credit_left') : $t('Exchange_refunded')) : $t('Exchange_even')) }}</td>
                        <td style="text-align:right">{{ formatPriceWithSymbol(invoice_pos.symbol, Math.abs(Number(invoice_pos.exchange.difference)), 2) }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
                <div v-if="invoice_pos.sale && invoice_pos.sale.notes" style="font-size:9px;font-style:italic;padding-bottom:4px;white-space:pre-line;">
                  {{$t('sale_note')}} / ملاحظة البيع: {{invoice_pos.sale.notes}}
                </div>
                <div v-show="pos_settings.show_note && pos_settings.note_customer" class="mt-3" style="border-top:1px dashed #000;padding-top:6px;font-size:9px;line-height:1.5;text-align:center;white-space:pre-line;">
                  <strong>{{pos_settings.note_customer}}</strong>
                </div>
                <!-- Receipt QR codes (ZATCA + Invoice URL) -->
                <div v-if="(invoice_pos.setting && invoice_pos.setting.zatca_enabled && invoice_pos.zatca_qr && pos_settings.show_zatca_qr !== 0) || (pos_settings.show_barcode !== 0 && invoice_pos.sale && invoice_pos.sale.Ref)" class="receipt-qr-row mt-2">
                  <div v-if="invoice_pos.setting && invoice_pos.setting.zatca_enabled && invoice_pos.zatca_qr && pos_settings.show_zatca_qr !== 0" class="receipt-qr-block">
                    <div class="receipt-qr-title">ZATCA QR</div>
                    <div class="receipt-qr-canvas" ref="zatcaQrcodePos"></div>
                  </div>
                  <div v-if="pos_settings.show_barcode !== 0 && invoice_pos.sale && invoice_pos.sale.Ref" class="receipt-qr-block">
                    <div class="receipt-qr-title">Invoice QR</div>
                    <div class="receipt-qr-canvas" ref="invoiceUrlQr"></div>
                  </div>
                </div>
              </div>
            </div>

            <!-- Layout 5 - Minimal -->
            <div v-else-if="currentReceiptLayout === 5" class="receipt-layout-5">
              <div class="info text-center mb-2">
                <div class="invoice_logo mb-2" v-show="pos_settings.show_logo !== 0">
                  <img :src="'/images/'+invoice_pos.setting.logo" alt :width="pos_settings.logo_size || 60" :height="pos_settings.logo_size || 60">
                </div>
                <div class="minimal-store-name" v-show="pos_settings.show_store_name !== 0">{{invoice_pos.setting.CompanyName}}</div>
                <div class="minimal-contact" v-if="invoice_pos.setting.CompanyAdress || invoice_pos.setting.CompanyPhone">
                  <span v-show="pos_settings.show_address">{{invoice_pos.setting.CompanyAdress}}</span>
                  <span v-show="pos_settings.show_address && pos_settings.show_phone"> &middot; </span>
                  <span v-show="pos_settings.show_phone">{{invoice_pos.setting.CompanyPhone}}</span>
                </div>
                <div class="minimal-contact" v-show="pos_settings.show_email" v-if="invoice_pos.setting.email">{{invoice_pos.setting.email}}</div>
              </div>

              <div class="minimal-divider"></div>

              <div class="minimal-meta">
                <div v-if="invoice_pos.sale && invoice_pos.sale.Ref && pos_settings.show_reference !== 0" class="minimal-meta-row">
                  <span>{{$t('Reference')}}</span><span>{{invoice_pos.sale.Ref}}</span>
                </div>
                <div v-show="pos_settings.show_date !== 0" class="minimal-meta-row">
                  <span>{{$t('date')}}</span><span>{{formatReceiptDate(invoice_pos.sale.date)}}</span>
                </div>
                <div v-show="pos_settings.show_seller !== 0" class="minimal-meta-row">
                  <span>{{$t('Seller')}}</span><span>{{invoice_pos.sale.seller_name}}</span>
                </div>
                <div v-show="pos_settings.show_customer" class="minimal-meta-row">
                  <span>{{$t('Customer')}}</span><span>{{invoice_pos.sale.client_name}}</span>
                </div>
                <div v-show="pos_settings.show_Warehouse" class="minimal-meta-row">
                  <span>{{$t('warehouse')}}</span><span>{{invoice_pos.sale.warehouse_name}}</span>
                </div>
              </div>

              <div class="minimal-divider"></div>

              <table class="minimal-items">
                <tbody>
                  <tr v-for="detail_invoice in invoice_pos.details" :key="'min-item-' + detail_invoice.id">
                    <td>
                      <div class="minimal-item-name">{{detail_invoice.name}}</div>
                      <div class="minimal-item-qty">{{formatNumber(detail_invoice.quantity,2)}} {{ packLineUnit(detail_invoice) }} &times; {{ formatPriceDisplay(detail_invoice.total/detail_invoice.quantity,2) }}</div>
                      <div class="minimal-item-qty" v-if="detail_invoice.pack_name && Number(detail_invoice.pack_multiplier) > 1">(×{{ detail_invoice.pack_multiplier }}) = {{ formatNumber(detail_invoice.quantity * detail_invoice.pack_multiplier, 2) }} {{ detail_invoice.unit_sale || ($t('Pcs') || 'pcs') }}</div>
                      <div class="minimal-item-discount" v-if="pos_settings.show_product_discount !== 0 && Number(detail_invoice.DiscountNet || 0) > 0">{{$t('Discount')}} &minus;{{ formatPriceDisplay(Number(detail_invoice.DiscountNet) * Number(detail_invoice.quantity), 2) }}</div>
                      <div class="minimal-item-qty" v-show="detail_invoice.is_imei && detail_invoice.imei_number !== null">IMEI/SN: {{detail_invoice.imei_number}}</div>
                      <div class="minimal-item-qty" v-if="detail_invoice.note">{{detail_invoice.note}}</div>
                    </td>
                    <td class="minimal-item-total">{{ formatPriceDisplay(detail_invoice.total,2) }}</td>
                  </tr>
                </tbody>
              </table>

              <div class="minimal-divider"></div>

              <table class="minimal-totals">
                <tbody>
                  <tr>
                    <td>{{$t('Subtotal')}}</td>
                    <td>{{ formatPriceWithSymbol(invoice_pos.symbol, pos_settings.show_items_tax != 0 ? (invoiceSubtotal - invoiceDetailsTaxTotal) : invoiceSubtotal, 2) }}</td>
                  </tr>
                  <tr v-show="pos_settings.show_items_tax != 0 && Number(invoiceDetailsTaxTotal) > 0">
                    <td>{{$t('TotalItemsTax')}}</td>
                    <td>{{ formatPriceWithSymbol(invoice_pos.symbol, invoiceDetailsTaxTotal, 2) }} ({{ formatNumber(invoiceProductTaxRate, 2) }} %)</td>
                  </tr>
                  <tr v-show="pos_settings.show_tax && Number(invoice_pos.sale.taxe || 0) > 0">
                    <td>{{$t('Tax')}}</td>
                    <td>{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.taxe, 2) }}</td>
                  </tr>
                  <tr v-show="pos_settings.show_discount">
                    <td>{{$t('Discount')}}</td>
                    <td>
                      <template v-if="String(invoice_pos.sale.discount_Method || '2') === '1'">
                        {{ formatNumber(invoice_pos.sale.discount, 2) }}%
                      </template>
                      <template v-else>
                        {{ formatPriceWithSymbol(invoice_pos.symbol, calculatedManualDiscountAmount, 2) }}
                      </template>
                    </td>
                  </tr>
                  <tr v-show="pos_settings.show_discount && invoice_pos.sale.discount_from_points && Number(invoice_pos.sale.discount_from_points) > 0">
                    <td>{{$t('Discount_from_Points')}}</td>
                    <td>{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.discount_from_points, 2) }}</td>
                  </tr>
                  <template v-if="invoicePromotions.length > 0">
                    <tr v-for="(promo, idx) in invoicePromotions" :key="'promo-e-' + idx + '-' + promo.id">
                      <td>{{$t('Promotions')}} — {{ promo.name }}<span v-if="promo.code"> ({{ promo.code }})</span></td>
                      <td>−{{ formatPriceWithSymbol(invoice_pos.symbol, promo.amount, 2) }}</td>
                    </tr>
                  </template>
                  <tr v-else-if="Number(invoice_pos.sale.promotion_discount || 0) > 0">
                    <td>{{$t('Promotions')}}<span v-if="invoice_pos.sale.promotion_code"> ({{ invoice_pos.sale.promotion_code }})</span></td>
                    <td>−{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.promotion_discount, 2) }}</td>
                  </tr>
                  <tr v-show="pos_settings.show_shipping">
                    <td>{{$t('Shipping')}}</td>
                    <td>{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.shipping, 2) }}</td>
                  </tr>
                  <tr class="minimal-grand">
                    <td>{{$t('Total')}}</td>
                    <td>{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.GrandTotal, 2) }}</td>
                  </tr>
                  <tr v-show="pos_settings.show_paid !== 0">
                    <td>{{$t('Paid')}}</td>
                    <td>{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.paid_amount, 2) }}</td>
                  </tr>
                  <tr v-show="pos_settings.show_due !== 0">
                    <td>{{$t('Due')}}</td>
                    <td>{{ formatPriceWithSymbol(invoice_pos.symbol, (invoice_pos.sale.GrandTotal - invoice_pos.sale.paid_amount), 2) }}</td>
                  </tr>
                  <tr v-if="Number(invoice_pos.sale.previous_dues) > 0">
                    <td>{{$t('Previous_Dues')}}</td>
                    <td>{{ formatPriceWithSymbol(invoice_pos.symbol, invoice_pos.sale.previous_dues, 2) }}</td>
                  </tr>
                  <tr v-if="Number(invoice_pos.sale.previous_dues) > 0">
                    <td>{{$t('Net_Balance')}}</td>
                    <td>{{ formatPriceWithSymbol(invoice_pos.symbol, Number(invoice_pos.sale.previous_dues) + (invoice_pos.sale.GrandTotal - invoice_pos.sale.paid_amount), 2) }}</td>
                  </tr>
                </tbody>
              </table>

              <table class="minimal-payments" v-show="pos_settings.show_payments !== 0 && invoice_pos.sale.paid_amount > 0">
                <thead>
                  <tr>
                    <th>{{$t('PayeBy')}}</th>
                    <th>{{$t('Amount')}}</th>
                    <th>{{$t('Change')}}</th>
                  </tr>
                </thead>
                <tbody>
                  <template v-for="payment_pos in payments" :key="'pay-' + payment_pos.id">
                    <tr>
                      <td>{{payment_pos.payment_method?payment_pos.payment_method.name:'---'}}</td>
                      <td>{{ formatPriceDisplay(payment_pos.montant, 2) }}</td>
                      <td>{{ formatPriceDisplay(payment_pos.change, 2) }}</td>
                    </tr>
                  </template>
                </tbody>
              </table>

              <p class="minimal-note" v-show="pos_settings.show_note && pos_settings.note_customer" style="white-space:pre-line;">
                {{pos_settings.note_customer}}
              </p>

              <div v-if="(invoice_pos.setting && invoice_pos.setting.zatca_enabled && invoice_pos.zatca_qr && pos_settings.show_zatca_qr !== 0) || (pos_settings.show_barcode !== 0 && invoice_pos.sale && invoice_pos.sale.Ref)" class="receipt-qr-row mt-2">
                <div v-if="invoice_pos.setting && invoice_pos.setting.zatca_enabled && invoice_pos.zatca_qr && pos_settings.show_zatca_qr !== 0" class="receipt-qr-block">
                  <div class="receipt-qr-title">ZATCA QR</div>
                  <div class="receipt-qr-canvas" ref="zatcaQrcodePos"></div>
                </div>
                <div v-if="pos_settings.show_barcode !== 0 && invoice_pos.sale && invoice_pos.sale.Ref" class="receipt-qr-block">
                  <div class="receipt-qr-title">Invoice QR</div>
                  <div class="receipt-qr-canvas" ref="invoiceUrlQr"></div>
                </div>
              </div>
            </div>

          </div>
        </div>
  </div>

  <b-modal id="show_draft_sales" size="lg" hide-footer :title="$t('Recent_Drafts')">
    <div>
      <table class="table table-sm pos-drafts-table">
        <thead>
          <tr>
            <th>{{ $t('date') }}</th>
            <th>{{ $t('Reference') }}</th>
            <th>{{ $t('Customer') }}</th>
            <th class="text-right">{{ $t('Total') }}</th>
            <th class="text-right">{{ $t('Action') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-if="draft_sales.length === 0">
            <td colspan="5" class="text-center text-muted py-3">{{ $t('NodataAvailable') }}</td>
          </tr>
          <tr v-for="d in draft_sales" :key="d.id">
            <td>{{ d.date }}</td>
            <td>{{ d.Ref }}</td>
            <td>{{ d.client_name }}</td>
            <td class="text-right">{{ formatNumber(d.GrandTotal, 2) }}</td>
            <td class="text-right">
              <b-button size="sm" variant="outline-success" class="mr-2" @click="loadDraftSale(d.id)" :disabled="openingDraftId === d.id" :title="openingDraftId === d.id ? $t('Loading') : $t('Open')">
                <template v-if="openingDraftId === d.id">
                  <span class="spinner sm spinner-primary"></span>
                </template>
                <template v-else>
                  <lucide-icon name="arrow-right" />
                </template>
              </b-button>
              <b-button size="sm" variant="outline-danger" @click="Remove_Draft_Sale(d.id)" :title="$t('Delete')">
                <lucide-icon name="trash-2" />
              </b-button>
            </td>
          </tr>
        </tbody>
      </table>
      
      <!-- Pagination -->
      <div class="d-flex justify-content-between align-items-center mt-3" v-if="totalRows_draft_sales > limit">
        <div class="text-muted">
          {{ $t('Showing') }} {{ draft_sales.length }} {{ $t('of') }} {{ totalRows_draft_sales }} {{ $t('entries') }}
        </div>
        <b-pagination
          v-model="draft_sales_page"
          :total-rows="totalRows_draft_sales"
          :per-page="parseInt(limit)"
          @change="onPageChangeDraftSales"
          align="right"
          size="sm"
        ></b-pagination>
      </div>
    </div>
  </b-modal>

  <validation-observer ref="Update_Detail">
    <b-modal hide-footer size="lg" id="form_Update_Detail" :title="detail.name">
    <b-form @submit.prevent="submit_Update_Detail">
        <b-row>
          <!-- Unit Price + Price Type -->
          <b-col lg="12" class="mb-2" v-if="detailLoading">
            <div class="text-center py-3">
              <div class="spinner sm spinner-primary"></div>
            </div>
          </b-col>
          <b-col lg="6" md="6" sm="12" v-show="!detailLoading">
            <validation-provider
              name="Product Price"
              :rules="{ required: true , regex: /^\d*\.?\d*$/}"
              v-slot="validationContext"
            >
              <b-form-group :label="$t('ProductPrice') + ' ' + '*'" id="Price-input">
                <div class="d-flex align-items-center">
                  <b-form-input
                    label="Product Price"
                    v-model="detail.Unit_price"
                    :state="getValidationState(validationContext)"
                    aria-describedby="Price-feedback"
                    class="mr-2"
                  ></b-form-input>
                  <select
                    class="form-control pos-price-select"
                    v-model="detail.price_type"
                    @change="onChangePriceType(detail)"
                  >
                    <option :value="'retail'">{{$t('Retail Price')}}</option>
                    <option :value="'wholesale'">{{$t('Wholesale Price')}}</option>
                  </select>
                </div>
                <b-form-invalid-feedback id="Price-feedback">{{ validationContext.errors[0] }}</b-form-invalid-feedback>
              </b-form-group>
            </validation-provider>
          </b-col>

           <!-- Unit Sale -->
           <b-col lg="6" md="6" sm="12" v-if="detail.product_type != 'is_service'" v-show="!detailLoading">
            <validation-provider name="Unit Sale" :rules="{ required: true}" v-slot="{ valid, errors }">
              <b-form-group :label="$t('UnitSale') + ' ' + '*'"><v-select
                  :class="{'is-invalid': !!errors.length}"
                  :state="errors[0] ? false : (valid ? true : null)"
                  v-model="detail.sale_unit_id"
                  :placeholder="$t('Choose_Unit_Sale')"
                  :reduce="label => label.value"
                  :options="units.map(units => ({label: units.name, value: units.id}))"
                />
                <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
              </b-form-group>
            </validation-provider>
          </b-col>

           <!-- Tax -->
           <b-col lg="6" md="6" sm="12" v-show="!detailLoading">
            <validation-provider
              name="Tax"
              :rules="{ required: true , regex: /^\d*\.?\d*$/}"
              v-slot="validationContext"
            >
              <b-form-group :label="$t('Tax') + ' ' + '*'"><b-input-group append="%">
                  <b-form-input
                    label="Tax"
                    v-model="detail.tax_percent"
                    :state="getValidationState(validationContext)"
                    aria-describedby="Tax-feedback"
                  ></b-form-input>
                </b-input-group>
                <b-form-invalid-feedback
                  id="Tax-feedback"
                >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
      </b-form-group>
            </validation-provider>
          </b-col>

          <!-- Tax Method -->
          <b-col lg="6" md="6" sm="12" v-show="!detailLoading">
            <validation-provider name="Tax Method" :rules="{ required: true}" v-slot="{ valid, errors }">
              <b-form-group :label="$t('TaxMethod') + ' ' + '*'"><v-select
                  :class="{'is-invalid': !!errors.length}"
                  :state="errors[0] ? false : (valid ? true : null)"
                  v-model="detail.tax_method"
                  :reduce="label => label.value"
                  :placeholder="$t('Choose_Method')"
                  :options="
                 [
                  {label: $t('Exclusive'), value: 1},
                  {label: $t('Inclusive'), value: 2}
                 ]"
                ></v-select>
                <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
      </b-form-group>
            </validation-provider>
          </b-col>

           <!-- Discount Rate -->
           <b-col lg="6" md="6" sm="12" v-show="!detailLoading">
            <validation-provider
              name="Discount Rate"
              :rules="{ required: true , regex: /^\d*\.?\d*$/}"
              v-slot="validationContext"
            >
              <b-form-group :label="$t('Discount') + ' ' + '*'"><b-form-input
                  label="Discount"
                  v-model="detail.discount"
                  :state="getValidationState(validationContext)"
                  aria-describedby="Discount-feedback"
                ></b-form-input>
                <b-form-invalid-feedback
                  id="Discount-feedback"
                >{{ validationContext.errors[0] }}</b-form-invalid-feedback>
      </b-form-group>
            </validation-provider>
          </b-col>

         

          <!-- Discount Method -->
          <b-col lg="6" md="6" sm="12" v-show="!detailLoading">
            <validation-provider name="Discount Method" :rules="{ required: true}" v-slot="{ valid, errors }">
              <b-form-group :label="$t('Discount_Method') + ' ' + '*'"><v-select
                  v-model="detail.discount_Method"
                  :reduce="label => label.value"
                  :placeholder="$t('Choose_Method')"
                  :class="{'is-invalid': !!errors.length}"
                  :state="errors[0] ? false : (valid ? true : null)"
                  :options="
                    [
                      {label: $t('Percent'), value: '1'},
                      {label: $t('Fixed'), value: '2'}
                    ]"
                ></v-select>
                <b-form-invalid-feedback>{{ errors[0] }}</b-form-invalid-feedback>
      </b-form-group>
            </validation-provider>
          </b-col>

         

         

          <!-- Serial / IMEI numbers are selected inline in the cart (serial panel). -->

          <!-- Phase 7: line note (printed on the receipt) -->
          <b-col md="12">
            <b-form-group :label="$t('Pos_line_note')">
              <textarea
                v-model="detail.note"
                class="form-control"
                rows="2"
                maxlength="255"
                :placeholder="$t('Pos_line_note_placeholder')"
              ></textarea>
            </b-form-group>
          </b-col>

          <b-col md="12">
            <b-form-group>
              <b-button variant="primary" type="submit">{{$t('submit')}}</b-button>
            </b-form-group>
          </b-col>
        </b-row>
    </b-form>
  </b-modal>
  </validation-observer>

  <validation-observer ref="Create_Customer">
  <b-modal id="New_Customer" hide-footer size="lg" :title="$t('New_Customer')">
    <b-form @submit.prevent="Submit_Customer" class="new-customer-form">
      <b-row>
        <b-col md="6" sm="12">
          <b-form-group :label="$t('Name')">
            <b-form-input v-model="client.name" :placeholder="$t('Name')" required />
          </b-form-group>
        </b-col>
        <b-col md="6" sm="12">
          <b-form-group :label="$t('Email')">
            <b-form-input type="email" v-model="client.email" :placeholder="$t('Email')" />
          </b-form-group>
        </b-col>

        <b-col md="6" sm="12">
          <b-form-group :label="$t('Phone') + ' *'">
            <b-form-input v-model="client.phone" @input="onPhoneChanged" :placeholder="$t('Phone')" required />
            <b-alert
              show
              variant="warning"
              class="mt-1 py-1 px-2"
              v-if="phone_duplicate"
            >{{ $t('Phone_Already_Registered') }}</b-alert>
          </b-form-group>
        </b-col>
        <b-col md="6" sm="12">
          <b-form-group :label="$t('Tax_Number')">
            <b-form-input v-model="client.tax_number" :placeholder="$t('Tax_Number')" />
          </b-form-group>
        </b-col>

        <b-col md="6" sm="12">
          <b-form-group :label="$t('Country')">
            <b-form-input v-model="client.country" :placeholder="$t('Country')" />
          </b-form-group>
        </b-col>
        <b-col md="6" sm="12">
          <b-form-group :label="$t('City')">
            <b-form-input v-model="client.city" :placeholder="$t('City')" />
          </b-form-group>
        </b-col>

        <b-col md="12">
          <b-form-group :label="$t('Adress')">
            <b-form-input v-model="client.adresse" :placeholder="$t('Adress')" />
          </b-form-group>
        </b-col>

        <b-col md="12">
          <b-form-group>
            <div class="loyalty-eligible-row">
              <b-form-checkbox v-model="client.is_royalty_eligible" switch class="mb-0 loyalty-switch">
                {{ $t('Loyalty_Eligible') }}
              </b-form-checkbox>
              <small class="loyalty-help text-muted">{{ $t('Loyalty_Points_Help') }}</small>
            </div>
          </b-form-group>
        </b-col>

        <b-col cols="12" class="d-flex justify-content-end">
        <b-button variant="secondary" class="mr-2" @click="$bvModal.hide('New_Customer')">{{ $t('Close') }}</b-button>
        <b-button variant="primary" type="submit">{{ $t('Save') }}</b-button>
        </b-col>
      </b-row>
    </b-form>
  </b-modal>
  </validation-observer>

  <!-- Quick Add Customer Modal -->
  <validation-observer ref="Quick_Add_Customer_Form">
    <b-modal hide-footer size="lg" id="Quick_Add_Customer" :title="$t('Quick_Add_Customer')">
      <b-form @submit.prevent="Submit_Quick_Add_Customer" class="quick-add-customer-form">
        <b-row>
          <!-- Customer Name -->
          <b-col md="6" sm="12">
            <validation-provider
              name="Name Customer"
              :rules="{ required: true}"
              v-slot="validationContext"
            >
              <b-form-group :label="$t('CustomerName') + ' ' + '*'">
                <b-form-input
                  :state="getValidationState(validationContext)"
                  aria-describedby="name-feedback"
                  label="name"
                  :placeholder="$t('CustomerName')"
                  v-model="client.name"
                ></b-form-input>
                <b-form-invalid-feedback id="name-feedback">{{ validationContext.errors[0] }}</b-form-invalid-feedback>
              </b-form-group>
            </validation-provider>
          </b-col>
          
          <!-- Customer Email -->
          <b-col md="6" sm="12">
            <b-form-group :label="$t('Email')">
              <b-form-input
                label="email"
                v-model="client.email"
                :placeholder="$t('Email')"
              ></b-form-input>
            </b-form-group>
          </b-col>

          <!-- Customer Phone -->
          <b-col md="6" sm="12">
            <validation-provider
              name="Phone"
              :rules="{ required: true}"
              v-slot="validationContext"
            >
              <b-form-group :label="$t('Phone') + ' ' + '*'">
                <b-form-input
                  :state="getValidationState(validationContext)"
                  aria-describedby="phone-feedback"
                  label="Phone"
                  v-model="client.phone"
                  @input="onPhoneChanged"
                  :placeholder="$t('Phone')"
                ></b-form-input>
                <b-form-invalid-feedback id="phone-feedback">{{ validationContext.errors[0] }}</b-form-invalid-feedback>
                <b-alert
                  show
                  variant="warning"
                  class="mt-1 py-1 px-2"
                  v-if="phone_duplicate"
                >{{ $t('Phone_Already_Registered') }}</b-alert>
              </b-form-group>
            </validation-provider>
          </b-col>

          <!-- Customer Country -->
          <b-col md="6" sm="12">
            <b-form-group :label="$t('Country')">
              <b-form-input
                label="Country"
                v-model="client.country"
                :placeholder="$t('Country')"
              ></b-form-input>
            </b-form-group>
          </b-col>

          <!-- Customer City -->
          <b-col md="6" sm="12">
            <b-form-group :label="$t('City')">
              <b-form-input
                label="City"
                v-model="client.city"
                :placeholder="$t('City')"
              ></b-form-input>
            </b-form-group>
          </b-col>

          <!-- Customer Tax Number -->
          <b-col md="6" sm="12">
            <b-form-group :label="$t('Tax_Number')">
              <b-form-input
                label="Tax Number"
                v-model="client.tax_number"
                :placeholder="$t('Tax_Number')"
              ></b-form-input>
            </b-form-group>
          </b-col>

          <!-- Customer Address -->
          <b-col md="12" sm="12">
            <b-form-group :label="$t('Adress')">
              <textarea
                label="Adress"
                class="form-control"
                rows="4"
                v-model="client.adresse"
                :placeholder="$t('Adress')"
              ></textarea>
            </b-form-group>
          </b-col>

          <b-col md="6" sm="12" class="mt-4 mb-4">
            <div class="psx-form-check">
              <input type="checkbox" v-model="client.is_royalty_eligible" class="psx-checkbox psx-form-check-input" id="is_royalty_eligible">
              <label class="psx-form-check-label" for="is_royalty_eligible">
                <h5>{{ $t('Is_Royalty_Eligible') }}</h5>
              </label>
            </div>
          </b-col>

          <!-- Custom Fields (same as CreateCustomer.vue, but for quick add) -->
          <b-col md="12" sm="12" class="mt-3">
            <CustomFieldsForm
              entity-type="client"
              v-model="quickAddCustomFieldValues"
            />
          </b-col>

          <b-col md="12" class="mt-3">
            <b-button variant="secondary" class="mr-2" @click="$bvModal.hide('Quick_Add_Customer')">{{ $t('Cancel') }}</b-button>
            <b-button variant="primary" type="submit" :disabled="SubmitProcessing">{{$t('submit')}}</b-button>
            <div v-once class="typo__p" v-if="SubmitProcessing">
              <div class="spinner sm spinner-primary mt-3"></div>
            </div>
          </b-col>

        </b-row>
      </b-form>
    </b-modal>
  </validation-observer>

  <b-modal
    id="modal_today_sales"
    hide-footer
    hide-header
    size="lg"
    modal-class="ts-modal-modern"
    body-class="ts-modal-body-wrap"
    :title="$t('Today_Sales')"
  >
    <div class="ts-modal-body">
      <!-- Hero / summary -->
      <div class="ts-hero">
        <div class="ts-hero-actions">
          <button
            type="button"
            class="ts-print"
            :aria-label="$t('print')"
            :title="$t('print')"
            @click="print_today_sales"
          >
            <lucide-icon name="printer" />
          </button>
          <button
            type="button"
            class="ts-close"
            :aria-label="$t('Close')"
            @click="$bvModal.hide('modal_today_sales')"
          >
            <lucide-icon name="x" />
          </button>
        </div>

        <div class="ts-hero-top">
          <div class="ts-hero-title">
            <div class="ts-hero-eyebrow">
              <lucide-icon name="calendar" />
              <span>{{ today_sales.today || $t('Today') }}</span>
            </div>
            <div class="ts-hero-heading">{{ $t('Today_Sales') }}</div>
            <div class="ts-hero-cashier" v-if="today_sales.cashier">
              <lucide-icon name="user" />
              <span>{{ today_sales.cashier }}</span>
            </div>
          </div>
        </div>

        <div class="ts-hero-amount-wrap">
          <div class="ts-hero-label">{{ $t('Total_Sales') }}</div>
          <div class="ts-hero-amount">
            {{ formatPriceWithCurrentCurrency(today_sales.total_sales_amount || 0, 2) }}
          </div>
        </div>

        <div class="ts-hero-stats">
          <div class="ts-hero-stat">
            <div class="ts-hero-stat-icon paid"><lucide-icon name="check-circle" /></div>
            <div class="ts-hero-stat-info">
              <div class="ts-hero-stat-label">{{ $t('Total_Amount_Paid') }}</div>
              <div class="ts-hero-stat-val">
                {{ formatPriceWithCurrentCurrency(today_sales.total_amount_paid || 0, 2) }}
              </div>
            </div>
          </div>
          <div class="ts-hero-divider"></div>
          <div class="ts-hero-stat">
            <div class="ts-hero-stat-icon due"><lucide-icon name="clock" /></div>
            <div class="ts-hero-stat-info">
              <div class="ts-hero-stat-label">{{ $t('Due') || 'Due' }}</div>
              <div class="ts-hero-stat-val">
                {{ formatPriceWithCurrentCurrency(Math.max(0, (Number(today_sales.total_sales_amount) || 0) - (Number(today_sales.total_amount_paid) || 0)), 2) }}
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Payment methods breakdown -->
      <div class="ts-section" v-if="(today_sales.payment_methods || []).length">
        <div class="ts-section-head">
          <div class="ts-section-title">
            <lucide-icon name="credit-card" />
            <span>{{ $t('Payment_Methods') || 'Payment Methods' }}</span>
          </div>
          <div class="ts-section-sub">
            {{ formatPriceWithCurrentCurrency(today_sales.total_amount_paid || 0, 2) }}
          </div>
        </div>

        <div class="ts-methods">
          <div
            class="ts-method"
            v-for="method in (today_sales.payment_methods || [])"
            :key="method.id"
          >
            <div class="ts-method-icon"><lucide-icon name="credit-card" /></div>
            <div class="ts-method-body">
              <div class="ts-method-row">
                <div class="ts-method-name">{{ method.name }}</div>
                <div class="ts-method-amount">
                  {{ formatPriceWithCurrentCurrency(method.total || 0, 2) }}
                </div>
              </div>
              <div class="ts-method-bar-wrap">
                <div
                  class="ts-method-bar"
                  :style="{ width: ((Number(method.total) || 0) / Math.max(1, Number(today_sales.total_amount_paid) || 0) * 100) + '%' }"
                ></div>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="ts-empty" v-else>
        <div class="ts-empty-icon"><lucide-icon name="inbox" /></div>
        <div class="ts-empty-text">{{ $t('No_Payment_Methods') || 'No payments recorded yet today' }}</div>
      </div>
    </div>
  </b-modal>

  <!-- ============ POS Settings modal ============ -->
  <b-modal
    id="modal_pos_settings"
    hide-footer
    hide-header
    size="lg"
    modal-class="ps-modal-modern"
    body-class="ps-modal-body-wrap"
    :title="$t('POS_Settings')"
  >
    <div class="ps-modal-body">
      <!-- Hero -->
      <div class="ps-hero">
        <button
          type="button"
          class="ps-close"
          :aria-label="$t('Close')"
          @click="$bvModal.hide('modal_pos_settings')"
        >
          <lucide-icon name="x" />
        </button>
        <div class="ps-hero-eyebrow">
          <lucide-icon name="settings" />
          <span>{{ $t('Settings') || 'Settings' }}</span>
        </div>
        <div class="ps-hero-heading">{{ $t('POS_Settings') }}</div>
        <div class="ps-hero-sub">
          {{ $t('Pos_Settings_Modal_Sub') || 'Configure POS behavior, display, and printing — changes apply immediately.' }}
        </div>
      </div>

      <div class="ps-loading" v-if="ps_loading">
        <div class="spinner spinner-primary"></div>
      </div>

      <validation-observer ref="Submit_Pos_Settings_Modal" v-else>
        <b-form @submit.prevent="Submit_Pos_Settings_Modal">

          <!-- Behavior section -->
          <div class="ps-section">
            <div class="ps-section-title">
              <lucide-icon name="zap" />
              <span>{{ $t('Behavior') || 'Behavior' }}</span>
            </div>
            <div class="ps-grid">
              <label class="ps-toggle">
                <div class="ps-toggle-info">
                  <div class="ps-toggle-label">{{$t('Quick_Add_Customer')}}</div>
                  <div class="ps-toggle-help">{{$t('Enable_Quick_Add_Customer_popup_in_POS')}}</div>
                </div>
                <span class="ps-switch">
                  <input type="checkbox" v-model="pos_settings.quick_add_customer">
                  <span class="ps-switch-slider"></span>
                </span>
              </label>

              <label class="ps-toggle">
                <div class="ps-toggle-info">
                  <div class="ps-toggle-label">{{$t('Barcode_Scanning_Sound')}}</div>
                  <div class="ps-toggle-help">{{$t('Enable_sound_when_scanning_barcodes_in_POS')}}</div>
                </div>
                <span class="ps-switch">
                  <input type="checkbox" v-model="pos_settings.barcode_scanning_sound">
                  <span class="ps-switch-slider"></span>
                </span>
              </label>

              <label class="ps-toggle">
                <div class="ps-toggle-info">
                  <div class="ps-toggle-label">{{$t('Enable_Hold_Sales')}}</div>
                  <div class="ps-toggle-help">{{$t('Enable_disable_Hold_Sales_feature_in_POS')}}</div>
                </div>
                <span class="ps-switch">
                  <input type="checkbox" v-model="pos_settings.enable_hold_sales">
                  <span class="ps-switch-slider"></span>
                </span>
              </label>

              <label class="ps-toggle">
                <div class="ps-toggle-info">
                  <div class="ps-toggle-label">{{$t('Enable_Customer_Points_in_POS')}}</div>
                  <div class="ps-toggle-help">{{$t('Enable_disable_customer_points_system_in_POS')}}</div>
                </div>
                <span class="ps-switch">
                  <input type="checkbox" v-model="pos_settings.enable_customer_points">
                  <span class="ps-switch-slider"></span>
                </span>
              </label>

              <label class="ps-toggle">
                <div class="ps-toggle-info">
                  <div class="ps-toggle-label">{{$t('Allow_overselling') || 'Allow Overselling'}}</div>
                  <div class="ps-toggle-help">{{$t('Allow_overselling_help') || 'Allow selling products even when stock is zero or negative.'}}</div>
                </div>
                <span class="ps-switch">
                  <input type="checkbox" v-model="pos_settings.allow_overselling">
                  <span class="ps-switch-slider"></span>
                </span>
              </label>

              <label class="ps-toggle">
                <div class="ps-toggle-info">
                  <div class="ps-toggle-label">{{$t('Enable_Print_Invoice')}}</div>
                  <div class="ps-toggle-help">{{ $t('Enable_Print_Invoice_Help') || 'Auto-print receipt after each sale.' }}</div>
                </div>
                <span class="ps-switch">
                  <input type="checkbox" v-model="pos_settings.is_printable" :true-value="1" :false-value="0">
                  <span class="ps-switch-slider"></span>
                </span>
              </label>
            </div>
          </div>

          <!-- Display section -->
          <div class="ps-section">
            <div class="ps-section-title">
              <lucide-icon name="eye" />
              <span>{{ $t('Display') || 'Display' }}</span>
            </div>
            <div class="ps-grid">
              <label class="ps-toggle">
                <div class="ps-toggle-info">
                  <div class="ps-toggle-label">{{$t('Show_Product_Images_in_POS')}}</div>
                  <div class="ps-toggle-help">{{$t('Show_hide_product_images_in_POS_product_listing')}}</div>
                </div>
                <span class="ps-switch">
                  <input type="checkbox" v-model="pos_settings.show_product_images">
                  <span class="ps-switch-slider"></span>
                </span>
              </label>

              <label class="ps-toggle">
                <div class="ps-toggle-info">
                  <div class="ps-toggle-label">{{$t('Show_Stock_Quantity_in_POS')}}</div>
                  <div class="ps-toggle-help">{{$t('Show_hide_stock_quantity_in_POS')}}</div>
                </div>
                <span class="ps-switch">
                  <input type="checkbox" v-model="pos_settings.show_stock_quantity">
                  <span class="ps-switch-slider"></span>
                </span>
              </label>

              <label class="ps-toggle">
                <div class="ps-toggle-info">
                  <div class="ps-toggle-label">{{$t('Show_Categories_in_POS')}}</div>
                  <div class="ps-toggle-help">{{$t('Show_hide_categories_in_POS')}}</div>
                </div>
                <span class="ps-switch">
                  <input type="checkbox" v-model="pos_settings.show_categories">
                  <span class="ps-switch-slider"></span>
                </span>
              </label>

              <label class="ps-toggle">
                <div class="ps-toggle-info">
                  <div class="ps-toggle-label">{{$t('Show_Brands_in_POS')}}</div>
                  <div class="ps-toggle-help">{{$t('Show_hide_brands_in_POS')}}</div>
                </div>
                <span class="ps-switch">
                  <input type="checkbox" v-model="pos_settings.show_brands">
                  <span class="ps-switch-slider"></span>
                </span>
              </label>
            </div>

            <div class="ps-field">
              <validation-provider
                name="products_per_page"
                :rules="{ required: true }"
                v-slot="validationContext"
              >
                <label class="ps-field-label">{{ $t('How_many_items_to_display_in_POS') || 'How many items do you want to display in POS' }} *</label>
                <b-form-input
                  :state="getValidationState(validationContext)"
                  v-model="pos_settings.products_per_page"
                  type="text"
                  class="ps-input"
                />
                <b-form-invalid-feedback>{{ validationContext.errors[0] }}</b-form-invalid-feedback>
              </validation-provider>
            </div>
          </div>

          <!-- Cash drawer section -->
          <div class="ps-section">
            <div class="ps-section-title">
              <lucide-icon name="banknote" />
              <span>{{ $t('Cash_Drawer_Settings') }}</span>
            </div>
            <div class="ps-help-banner">{{ $t('Cash_Drawer_Auto_Open_Help') }}</div>
            <div class="ps-grid">
              <label class="ps-toggle">
                <div class="ps-toggle-info">
                  <div class="ps-toggle-label">{{ $t('Cash_Drawer_Auto_Open') }}</div>
                </div>
                <span class="ps-switch">
                  <input type="checkbox" v-model="pos_settings.cash_drawer_auto_open" :true-value="true" :false-value="false">
                  <span class="ps-switch-slider"></span>
                </span>
              </label>
            </div>

            <div class="ps-field">
              <label class="ps-field-label">{{ $t('Cash_Drawer_Printer_Name') }}</label>
              <b-form-input
                v-model="pos_settings.cash_drawer_printer_name"
                :placeholder="$t('Leave_blank_for_default_receipt_printer')"
                maxlength="192"
                class="ps-input"
              />
              <small class="ps-field-help">{{ $t('Cash_Drawer_Printer_Name_Help') }}</small>
            </div>
          </div>

          <!-- Receipt section -->
          <div class="ps-section">
            <div class="ps-section-title">
              <lucide-icon name="receipt" />
              <span>{{ $t('Receipt') || 'Receipt' }}</span>
            </div>
            <div class="ps-field">
              <label class="ps-field-label">{{ $t('Invoice_Format') }}</label>
              <b-form-radio-group
                v-model="invoice_format"
                :options="ps_invoiceFormatOptions.map(opt => ({ value: opt.value, text: $t(opt.textKey) }))"
                buttons
                button-variant="outline-primary"
                size="sm"
              />
              <small class="ps-field-help d-block mt-1">{{ $t('Invoice_Format_help') }}</small>
            </div>
          </div>

          <!-- Footer -->
          <div class="ps-footer">
            <button
              type="button"
              class="ps-btn ps-btn-secondary"
              @click="$bvModal.hide('modal_pos_settings')"
            >
              {{ $t('Cancel') || 'Cancel' }}
            </button>
            <button
              type="submit"
              class="ps-btn ps-btn-primary"
              :disabled="ps_saving"
            >
              <lucide-icon name="check" v-if="!ps_saving" />
              <span>{{ ps_saving ? ($t('Saving') || 'Saving…') : ($t('submit') || 'Save') }}</span>
            </button>
          </div>
        </b-form>
      </validation-observer>
    </div>
  </b-modal>

    <!-- Online reload confirmation modal (non-blocking) -->
    <b-modal
      id="OnlineReloadModal"
      v-model="onlineReloadModalVisible"
      :hide-footer="true"
      :hide-header-close="true"
      :no-close-on-backdrop="true"
      :no-close-on-esc="true"
      size="md"
      centered
      :title="$t('pos.InternetRestored') || 'Internet connection restored'"
    >
      <p class="mb-3">
        {{ $t('pos.ActiveCheckoutReloadQuestion') || 'You have an active checkout. Would you like to reload the page now or after completing the sale?' }}
      </p>
      <div class="d-flex justify-content-end">
        <b-button variant="outline-primary" class="mr-2" @click="onOnlineReloadAfterSale">
          {{ $t('pos.ReloadAfterSale') || 'After this sale' }}
        </b-button>
        <b-button variant="primary" @click="onOnlineReloadNow">
          {{ $t('pos.ReloadNow') || 'Reload now' }}
        </b-button>
      </div>
    </b-modal>
    <!-- Keyboard Shortcuts Help Modal (opt-in feature, opened with Shift + ?) -->
    <b-modal
      id="pos-keyboard-shortcuts-help"
      size="lg"
      scrollable
      hide-footer
      :title="$t('Keyboard_Shortcuts') || 'Keyboard Shortcuts'"
    >
      <div class="pos-shortcuts-help">
        <p class="text-muted small mb-3">
          {{ $t('Keyboard_Shortcuts_Help_Intro') || 'Speed up checkout with these shortcuts. Enable or disable them in POS Settings.' }}
        </p>
        <table class="table table-sm table-hover">
          <thead>
            <tr>
              <th style="width: 40%">{{ $t('Shortcut') || 'Shortcut' }}</th>
              <th>{{ $t('Action') || 'Action' }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="s in posShortcutsList" :key="s.id">
              <td>
                <kbd class="pos-shortcut-key">{{ s.keys }}</kbd>
              </td>
              <td>{{ $t(s.descriptionKey) !== s.descriptionKey ? $t(s.descriptionKey) : s.descriptionFallback }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </b-modal>

    <!-- Clear-cart confirmation (opened by ESC shortcut). Two outcomes:
         "Yes, Clear It" wipes the cart, "Draft / Hold" stashes it as a
         draft instead. ESC / backdrop click cancels. -->
    <b-modal
      id="pos-confirm-clear-cart"
      hide-footer
      hide-header
      centered
      size="sm"
      modal-class="pos-confirm-clear-modal"
      body-class="pos-confirm-clear-body"
    >
      <div class="pos-confirm-clear">
        <div class="pos-confirm-clear-icon" aria-hidden="true">
          <lucide-icon name="alert-triangle" />
        </div>
        <h3 class="pos-confirm-clear-title">
          {{ $t('Confirm_Clear_Cart_Title') || 'Are you sure you want to remove all items?' }}
        </h3>
        <p class="pos-confirm-clear-msg">
          {{ $t('Confirm_Clear_Cart_Subtitle') || 'You can clear the cart, or save it as a draft to recall later.' }}
        </p>
        <div class="pos-confirm-clear-actions">
          <button
            type="button"
            class="pos-confirm-btn pos-confirm-btn-secondary"
            @click="$bvModal.hide('pos-confirm-clear-cart'); Submit_Draft();">
            <lucide-icon name="bookmark" />
            <span>{{ $t('Draft_Hold') || 'Draft / Hold' }}</span>
          </button>
          <button
            type="button"
            class="pos-confirm-btn pos-confirm-btn-danger"
            @click="$bvModal.hide('pos-confirm-clear-cart'); Reset_Pos();">
            <lucide-icon name="trash-2" />
            <span>{{ $t('Yes_Clear_It') || 'Yes, Clear It' }}</span>
          </button>
        </div>
      </div>
    </b-modal>

    <!-- ============ Categories drawer ============ -->
    <transition name="cat-drawer">
      <div
        v-if="catDrawerOpen"
        class="cat-drawer-backdrop"
        @click.self="catDrawerOpen = false"
        @keydown.esc="catDrawerOpen = false"
      >
        <aside class="cat-drawer" role="dialog" :aria-label="$t('Categories') || 'Categories'">
          <header class="cat-drawer-header">
            <div class="cat-drawer-title">
              <span class="cat-drawer-title-icon"><lucide-icon name="folder" /></span>
              <div>
                <div class="cat-drawer-title-text">{{ $t('Categories') || 'Categories' }}</div>
                <div class="cat-drawer-title-sub">{{ categories.length }} {{ ((categories.length === 1) ? ($t('category') || 'category') : ($t('categories') || 'categories')) }}</div>
              </div>
            </div>
            <button
              type="button"
              class="cat-drawer-close"
              :aria-label="$t('Close')"
              @click="catDrawerOpen = false"
            >
              <lucide-icon name="x" />
            </button>
          </header>

          <div class="cat-drawer-search">
            <lucide-icon name="search" />
            <input
              v-model="catDrawerSearch"
              type="text"
              :placeholder="$t('Search_Categories') || 'Search categories…'"
            />
            <button
              v-if="catDrawerSearch"
              type="button"
              class="cat-drawer-search-clear"
              @click="catDrawerSearch = ''"
              :aria-label="$t('Clear')"
            >
              <lucide-icon name="x" />
            </button>
          </div>

          <div class="cat-drawer-list">
            <button
              type="button"
              class="cat-drawer-item all"
              :class="{ active: !category_id }"
              @click="selectCategory(null)"
            >
              <span class="cat-drawer-item-icon all"><lucide-icon name="list" /></span>
              <span class="cat-drawer-item-name">{{ $t('pos.All_Categories') || 'All Categories' }}</span>
              <lucide-icon v-if="!category_id" name="check-circle" class="cat-drawer-item-check" />
            </button>

            <button
              type="button"
              class="cat-drawer-item"
              :class="{ active: category_id === c.id }"
              v-for="c in filteredCategories"
              :key="c.id"
              @click="selectCategory(c.id)"
            >
              <span class="cat-drawer-item-icon" :style="{ background: catColor(c.id), color: '#fff' }">{{ catInitial(c.name) }}</span>
              <span class="cat-drawer-item-name">{{ c.name }}</span>
              <lucide-icon v-if="category_id === c.id" name="check-circle" class="cat-drawer-item-check" />
            </button>

            <div class="cat-drawer-empty" v-if="!filteredCategories.length && catDrawerSearch">
              <div class="cat-drawer-empty-icon"><lucide-icon name="search" /></div>
              <div class="cat-drawer-empty-text">{{ $t('No_results') || 'No results' }}</div>
            </div>
          </div>
        </aside>
      </div>
    </transition>

    <!-- ============ Brands drawer ============ -->
    <transition name="cat-drawer">
      <div
        v-if="brandDrawerOpen"
        class="cat-drawer-backdrop"
        @click.self="brandDrawerOpen = false"
        @keydown.esc="brandDrawerOpen = false"
      >
        <aside class="cat-drawer" role="dialog" :aria-label="$t('Brands') || 'Brands'">
          <header class="cat-drawer-header">
            <div class="cat-drawer-title">
              <span class="cat-drawer-title-icon"><lucide-icon name="tag" /></span>
              <div>
                <div class="cat-drawer-title-text">{{ $t('Brands') || 'Brands' }}</div>
                <div class="cat-drawer-title-sub">{{ brands.length }} {{ ((brands.length === 1) ? ($t('brand') || 'brand') : ($t('brands') || 'brands')) }}</div>
              </div>
            </div>
            <button
              type="button"
              class="cat-drawer-close"
              :aria-label="$t('Close')"
              @click="brandDrawerOpen = false"
            >
              <lucide-icon name="x" />
            </button>
          </header>

          <div class="cat-drawer-search">
            <lucide-icon name="search" />
            <input
              v-model="brandDrawerSearch"
              type="text"
              :placeholder="$t('Search_Brands') || 'Search brands…'"
            />
            <button
              v-if="brandDrawerSearch"
              type="button"
              class="cat-drawer-search-clear"
              @click="brandDrawerSearch = ''"
              :aria-label="$t('Clear')"
            >
              <lucide-icon name="x" />
            </button>
          </div>

          <div class="cat-drawer-list">
            <button
              type="button"
              class="cat-drawer-item all"
              :class="{ active: !brand_id }"
              @click="selectBrand(null)"
            >
              <span class="cat-drawer-item-icon all"><lucide-icon name="list" /></span>
              <span class="cat-drawer-item-name">{{ $t('pos.All_Brands') || 'All Brands' }}</span>
              <lucide-icon v-if="!brand_id" name="check-circle" class="cat-drawer-item-check" />
            </button>

            <button
              type="button"
              class="cat-drawer-item"
              :class="{ active: brand_id === b.id }"
              v-for="b in filteredBrands"
              :key="b.id"
              @click="selectBrand(b.id)"
            >
              <span class="cat-drawer-item-icon" :style="{ background: catColor(b.id), color: '#fff' }">{{ catInitial(b.name) }}</span>
              <span class="cat-drawer-item-name">{{ b.name }}</span>
              <lucide-icon v-if="brand_id === b.id" name="check-circle" class="cat-drawer-item-check" />
            </button>

            <div class="cat-drawer-empty" v-if="!filteredBrands.length && brandDrawerSearch">
              <div class="cat-drawer-empty-icon"><lucide-icon name="search" /></div>
              <div class="cat-drawer-empty-text">{{ $t('No_results') || 'No results' }}</div>
            </div>
          </div>
        </aside>
      </div>
    </transition>

    <!-- ============ Warehouses drawer (right side, distinct theme) ============ -->
    <transition name="wh-drawer">
      <div
        v-if="whDrawerOpen"
        class="wh-drawer-backdrop"
        @click.self="whDrawerOpen = false"
        @keydown.esc="whDrawerOpen = false"
      >
        <aside class="wh-drawer" role="dialog" :aria-label="$t('Warehouses') || 'Warehouses'">
          <header class="wh-drawer-header">
            <button
              type="button"
              class="wh-drawer-close"
              :aria-label="$t('Close')"
              @click="whDrawerOpen = false"
            >
              <lucide-icon name="x" />
            </button>
            <div class="wh-drawer-hero-icon">
              <lucide-icon name="warehouse" />
            </div>
            <div class="wh-drawer-hero-text">
              <div class="wh-drawer-hero-eyebrow">{{ $t('Locations') || 'Locations' }}</div>
              <div class="wh-drawer-hero-title">{{ $t('Warehouses') || 'Warehouses' }}</div>
              <div class="wh-drawer-hero-sub">
                {{ warehouses.length }} {{ ((warehouses.length === 1) ? ($t('warehouse') || 'warehouse') : ($t('warehouses') || 'warehouses')) }}<span v-if="sale.warehouse_id"> · {{ $t('Currently_Active') || '1 active' }}</span>
              </div>
            </div>
          </header>

          <div class="wh-drawer-search">
            <lucide-icon name="search" />
            <input
              v-model="whDrawerSearch"
              type="text"
              :placeholder="$t('Search_Warehouses') || 'Search warehouses…'"
            />
            <button
              v-if="whDrawerSearch"
              type="button"
              class="wh-drawer-search-clear"
              @click="whDrawerSearch = ''"
              :aria-label="$t('Clear')"
            >
              <lucide-icon name="x" />
            </button>
          </div>

          <div class="wh-drawer-list">
            <button
              type="button"
              class="wh-drawer-card wh-drawer-card-clear"
              :class="{ active: !sale.warehouse_id }"
              @click="selectWarehouse(null)"
            >
              <div class="wh-drawer-card-icon clear">
                <lucide-icon name="x-circle" />
              </div>
              <div class="wh-drawer-card-body">
                <div class="wh-drawer-card-name">{{ $t('No_Warehouse') || 'No warehouse' }}</div>
                <div class="wh-drawer-card-meta">
                  <span class="wh-drawer-card-hint">{{ $t('Clear_Selection') || 'Clear selection' }}</span>
                </div>
              </div>
              <div class="wh-drawer-card-arrow">
                <lucide-icon v-if="!sale.warehouse_id" name="check-circle" />
                <lucide-icon v-else name="chevron-right" />
              </div>
            </button>

            <button
              type="button"
              class="wh-drawer-card"
              :class="{ active: sale.warehouse_id === wh.id }"
              v-for="wh in filteredWarehouses"
              :key="wh.id"
              @click="selectWarehouse(wh.id)"
            >
              <div class="wh-drawer-card-icon">
                <lucide-icon name="warehouse" />
              </div>
              <div class="wh-drawer-card-body">
                <div class="wh-drawer-card-name">{{ wh.name }}</div>
                <div class="wh-drawer-card-meta">
                  <span class="wh-drawer-card-id">#{{ wh.id }}</span>
                  <span v-if="sale.warehouse_id === wh.id" class="wh-drawer-card-active-pill">
                    <span class="wh-drawer-card-active-dot"></span>
                    {{ $t('Active') || 'Active' }}
                  </span>
                </div>
              </div>
              <div class="wh-drawer-card-arrow">
                <lucide-icon v-if="sale.warehouse_id === wh.id" name="check-circle" />
                <lucide-icon v-else name="chevron-right" />
              </div>
            </button>

            <div class="wh-drawer-empty" v-if="!filteredWarehouses.length && whDrawerSearch">
              <div class="wh-drawer-empty-icon"><lucide-icon name="search" /></div>
              <div class="wh-drawer-empty-text">{{ $t('No_results') || 'No results' }}</div>
            </div>
            <div class="wh-drawer-empty" v-else-if="!warehouses.length">
              <div class="wh-drawer-empty-icon"><lucide-icon name="warehouse" /></div>
              <div class="wh-drawer-empty-text">{{ $t('No_Warehouses') || 'No warehouses available' }}</div>
            </div>
          </div>
        </aside>
      </div>
    </transition>

    <!-- ============ Customers picker (center modal, distinct theme) ============ -->
    <transition name="cust-drawer">
      <div
        v-if="custDrawerOpen"
        class="cust-drawer-backdrop"
        @click.self="custDrawerOpen = false"
        @keydown.esc="custDrawerOpen = false"
      >
        <section class="cust-drawer" role="dialog" :aria-label="$t('Select_Customer') || 'Select customer'">
          <button
            type="button"
            class="cust-drawer-close"
            :aria-label="$t('Close')"
            @click="custDrawerOpen = false"
          >
            <lucide-icon name="x" />
          </button>

          <header class="cust-drawer-header">
            <div class="cust-drawer-hero-icon">
              <lucide-icon name="users" />
            </div>
            <div class="cust-drawer-hero-text">
              <div class="cust-drawer-hero-eyebrow">{{ $t('Customer') || 'Customer' }}</div>
              <div class="cust-drawer-hero-title">{{ $t('Select_Customer') || 'Select Customer' }}</div>
              <div class="cust-drawer-hero-sub">
                {{ filteredCustomers.length }} / {{ clients.length }}
              </div>
            </div>
            <button
              v-if="isQuickAddCustomerEnabled && isOnline"
              type="button"
              class="cust-drawer-quick-add"
              @click="custDrawerOpen = false; Quick_Add_Client()"
            >
              <lucide-icon name="user-plus" />
              <span>{{ $t('Quick_Add_Customer') || 'Quick add' }}</span>
            </button>
          </header>

          <div class="cust-drawer-search">
            <lucide-icon name="search" />
            <input
              v-model="custDrawerSearch"
              type="text"
              :placeholder="$t('Search_Customers') || 'Search by name or phone…'"
              ref="custDrawerSearchInput"
            />
            <button
              v-if="custDrawerSearch"
              type="button"
              class="cust-drawer-search-clear"
              @click="custDrawerSearch = ''"
              :aria-label="$t('Clear')"
            >
              <lucide-icon name="x" />
            </button>
          </div>

          <div class="cust-drawer-list">
            <button
              type="button"
              class="cust-drawer-card cust-drawer-card-clear"
              :class="{ active: !selectedClientId }"
              @click="selectCustomer(null)"
            >
              <span class="cust-drawer-card-avatar clear">
                <lucide-icon name="x-circle" />
              </span>
              <span class="cust-drawer-card-body">
                <span class="cust-drawer-card-name">{{ $t('No_Customer') || 'No customer' }}</span>
                <span class="cust-drawer-card-meta">
                  <span>{{ $t('Clear_Selection') || 'Clear selection' }}</span>
                </span>
              </span>
              <span v-if="!selectedClientId" class="cust-drawer-card-check">
                <lucide-icon name="check" />
              </span>
            </button>

            <button
              type="button"
              class="cust-drawer-card"
              :class="{ active: selectedClientId === c.value }"
              v-for="c in visibleCustomers"
              :key="c.value"
              @click="selectCustomer(c.value)"
            >
              <span class="cust-drawer-card-avatar" :style="{ background: catColor(c.value) }">
                {{ catInitial(c.name || c.label) }}
              </span>
              <span class="cust-drawer-card-body">
                <span class="cust-drawer-card-name">{{ c.name || c.label }}</span>
                <span class="cust-drawer-card-meta" v-if="c.phone">
                  <lucide-icon name="phone" />
                  <span>{{ c.phone }}</span>
                </span>
              </span>
              <span v-if="selectedClientId === c.value" class="cust-drawer-card-check">
                <lucide-icon name="check" />
              </span>
            </button>

            <div v-if="filteredCustomers.length > visibleCustomers.length" class="cust-drawer-more" role="status">
              {{ $t('Pos_type_to_find_more_customers', { shown: visibleCustomers.length, total: filteredCustomers.length }) }}
            </div>

            <div class="cust-drawer-empty" v-if="!filteredCustomers.length">
              <div class="cust-drawer-empty-icon"><lucide-icon name="users" /></div>
              <div class="cust-drawer-empty-text">
                {{ custDrawerSearch ? ($t('No_results') || 'No results') : ($t('No_Customers') || 'No customers') }}
              </div>
            </div>
          </div>
        </section>
      </div>
    </transition>

  </div>
  </div>
</template>

<script>
/**
 * POS — 1:1 port of legacy pos.vue (design and behavior unchanged by user
 * directive). Template and styles are copied verbatim; only plumbing is
 * swapped: axios/NProgress/vee-validate/bootstrap-vue → pos-compat shims,
 * vuex → posCompatMixin facade. Payment modal, product-return modal and
 * custom fields are stubs until their batches.
 */
import NProgress from "../../pos-compat/nprogress";
import axios from "../../pos-compat/axios";
import Util from "../../pos-compat/util";
import { formatPriceDisplay, getPriceFormatSetting, getPriceDecimals } from "../../pos-compat/priceFormat";
import { openCashDrawer } from "../../pos-compat/cashDrawerQz";
import { receiptFontHeadTags } from "../../lib/receiptFont";
import posKeyboardShortcutsMixin, { POS_SHORTCUTS } from "../../pos-compat/posKeyboardShortcuts";
import posCompatMixin from "../../pos-compat/posCompatMixin";
import posPrintingMixin from "./mixins/posPrintingMixin";
import posOfflineMixin from "./mixins/posOfflineMixin";
import posCalculatorMixin from "./mixins/posCalculatorMixin";
import posCustomersMixin from "./mixins/posCustomersMixin";
import posBatchesMixin from "./mixins/posBatchesMixin";
import { posCompatComponents } from "../../pos-compat/components";
import { ValidationObserver, ValidationProvider } from "../../pos-compat/vee";
import ModernPaymentModal from "../../pos-compat/ModernPaymentModal.vue";
import PosReturnModal from "../../pos-compat/PosReturnModal.vue";
import PosExchangeModal from "../../pos-compat/PosExchangeModal.vue";
import CustomFieldsForm from "../../pos-compat/CustomFieldsForm.vue";
import SerialNumbersField from "../../pos-compat/SerialNumbersField.vue";
import QrcodeScanner from "../../pos-compat/QrcodeScanner";
import LucideIcon from "../../pos-compat/LucideIcon.vue";
import PosShiftDrawer from "./components/PosShiftDrawer.vue";
import RecentSalesDrawer from "./components/RecentSalesDrawer.vue";
import VariantMatrixModal from "./components/VariantMatrixModal.vue";
import PriceCheckModal from "./components/PriceCheckModal.vue";
import CustomerInfoStrip from "./components/CustomerInfoStrip.vue";
import { recomputeLine } from "../../lib/lineCalc";
import { Fire } from "../../pos-compat/bv";
import "../../pos-compat/bootstrap-subset.scss";
import "vue-select/dist/vue-select.css";
import VSelect from "../../pos-compat/vselect";
import { useUiStore } from "../../stores/ui";
import { posThemeVars } from "../../pos-compat/posTheme";

const loadStripe = () => Promise.resolve(null); // Stripe processing removed upstream; keep call sites harmless.
export default {
  name: 'PosPage',
  components: {
    ...posCompatComponents,
    VSelect,
    ValidationObserver,
    ValidationProvider,
    SerialNumbersField,
    QrcodeScanner,
    LucideIcon,
    ModernPaymentModal,
    PosReturnModal,
    PosExchangeModal,
    CustomFieldsForm,
    PosShiftDrawer,
    RecentSalesDrawer,
    VariantMatrixModal,
    PriceCheckModal,
    CustomerInfoStrip,
  },
  mixins: [posCompatMixin, posKeyboardShortcutsMixin, posPrintingMixin, posOfflineMixin, posCalculatorMixin, posCustomersMixin, posBatchesMixin],
  metaInfo: {
    title: "POS"
  },
  data() {
    return {
      // ===== Mobile UI state (drives the phone layout) =====
      mobileActiveTab: 'home', // home | cart | hold | recent | more
      // ===== Phase 7 =====
      shiftDrawerOpen: false,
      recentSalesOpen: false,
      priceCheckOpen: false,
      matrixOpen: false,
      matrixProductId: null,
      salesAgentId: null,
      salesAgents: null,

      // Calculator widget state
      calc: {
        display: '0',     // current operand shown big
        expression: '',   // running expression shown small
        operator: null,   // pending operator
        operand: null,    // stored left-hand operand
        waiting: false,   // true right after an operator was pressed
      },

      sendEmail: false,
      sendSMS: false,
      stripe: {},
      stripe_key: "",
      cardElement: {},
      paymentProcessing: false,
      DraftProcessing: false,
      hasSavedPaymentMethod: false,
      useSavedPaymentMethod: false,
      selectedCard:null,
      card_id:'',
      is_new_credit_card: false,
      submit_showing_credit_card: false,

      totalRows_draft_sales: "",
      draft_sales:[],
      draft_sales_page: 1,
      limit: "10",
          draft_sale_id: '',
      openingDraftId: null,

      serverParams: {
        sort: {
          field: "id",
          type: "desc"
        },
        page: 1,
        perPage: 10
      },

      client_name:'',
      paymentLines: [
        { 
          // only the first line shows Received Amount
          amount: 0, 
          payment_method_id: '', 
        }
      ],
      globalPaymentNote: '', 
      selectedAccount: null, 
      payment_methods:[],
      SubmitProcessing: false,
      phone_duplicate: false,
      phone_check_timer: null,
      // --- Customer Display (broadcast, multi-screen) ---
      _cd_broadcast_timer: null,
      customer_display_screen_id: (() => {
        try {
          const s = localStorage.getItem('pos_customer_display_screen_id');
          if (s !== null && s !== '') return String(s);
        } catch (e) {}
        return '1';
      })(),
      search_category: '',
      search_brand: '',
      focused: false,
      timer:null,
      search_input:'',
      catalogSearchComplete: false,
      product_filter:[],
      isLoading: true,
      load_product: true,
      GrandTotal: 0,
      total: 0,
      Ref: "",
      clients: [],
      units: [],
      unitsByProductId: {},
      warehouses: [],
      payments: [],
      products: [],
      products_pos: [],
      // ---- Vehicle Fitment (feature-flagged; see System Settings → Features)
      vehicle_fitment_enabled: false,
      pos_vehicle: null, // {make_id, model_id, year, engine, label}
      vehicle_incompatible_ids: [],
      vehicle_makes: [],
      vehicle_models: [],
      vehicle_form: { make_id: '', model_id: '', year: '', engine: '' },
      vehicle_busy: false,
      details: [],
      detail: {},
      categories: [],
      brands: [],
      accounts: [],
      default_account_id: null,
      default_payment_method_id: null,
      pos_settings:{
        quick_add_customer: false,
        show_items_tax: 0,
        barcode_scanning_sound: true,
        show_product_images: true,
        show_stock_quantity: true,
        enable_hold_sales: true,
        enable_customer_points: true,
        show_categories: true,
        show_brands: true,
        allow_overselling: false,
        receipt_paper_size: 80,
        direct_network_printing: false,
        network_printer_ip: "",
        network_printer_port: 9100,
      },
      ps_loading: false,
      ps_saving: false,
      ps_invoiceFormatOptions: [
        { value: "thermal", textKey: "Invoice_Thermal" },
        { value: "a4", textKey: "Invoice_A4" },
      ],
      catDrawerOpen: false,
      catDrawerSearch: "",
      brandDrawerOpen: false,
      brandDrawerSearch: "",
      whDrawerOpen: false,
      whDrawerSearch: "",
      custDrawerOpen: false,
      custDrawerSearch: "",
      product_currentPage: 1,
      paginated_Products: [],
      product_perPage: 10,
      product_totalRows: 0,
      productsLoading: false,
      paginated_Brands: "",
      brand_currentPage: 1,
      brand_perPage: 3,
      paginated_Category: "",
      category_currentPage: 1,
      category_perPage: 3,
      barcodeFormat: "CODE128",
      today_sales:{
        total_sales_amount: "",
        total_amount_paid: "",
        today: "",
        cashier: "",
        total_cash: "",
        total_credit_card: "",
        total_cheque: "",
        payment_methods: [],
      },
      // Optional price format key for frontend display (loaded from system settings/localStorage)
      price_format_key: null,
      // Preferred invoice format for POS printing: 'thermal' (default) or 'a4'
      invoice_format: 'thermal',
      // Promotions (auto-applied at checkout based on cart context).
      promotionDiscount: 0,
      appliedPromotions: [],
      promotionCode: "",
      promotionCodeStatus: null, // 'ok' | 'error' | null
      promotionCodeMessage: "",
      _promotionRefreshTimer: null,
      CalculTotal_skipPromoRefresh: false,
      invoice_pos: {
        sale: {
          Ref: "",
          client_name: "",
          discount: "",
          taxe: "",
          date: "",
          tax_rate: "",
          shipping: "",
          GrandTotal: "",
          paid_amount: "",
          promotion_discount: "0.00",
          promotion_code: null,
          promotions: []
        },
        details: [],
        exchange: null,
        setting: {
          logo: "",
          CompanyName: "",
          CompanyAdress: "",
          email: "",
          CompanyPhone: "",
          vat_number: "",
          company_name_ar: "",
          zatca_enabled: false,
          // Preferred invoice format for POS printing: 'thermal' (default) or 'a4'
          invoice_format: "thermal"
        },
        zatca_qr: ""
      },
      selectedClientPoints: 0,
      posRewards: [],
      posRewardsLoading: false,
      posRedeeming: false,
      showPointsSection: false,
      points_to_convert: 0,
      // Most recent completed sale id — used by the F9 "print last
      // receipt" shortcut to re-open the receipt modal after the user
      // has dismissed it.
      last_sale_id: null,
      discount_from_points: 0,
      used_points: 0,
      clientIsEligible: false,
      pointsConverted: false,
      selectedClientCreditLimit: 0,
      selectedClientNetBalance: 0,
      point_to_amount_rate: 0,
      zatcaRenderedPos: false,
      public_invoice_url: '',
      sale: {
        warehouse_id: "",
        client_id: "",
        tax_rate: 0,
        shipping: 0,
        discount: 0,
        discount_Method: "2", // "1" for percentage, "2" for fixed (default)
        TaxNet: 0,
        notes:'',
      },
      client: {
        id: "",
        name: "",
        code: "",
        email: "",
        phone: "",
        country: "",
        tax_number: "",
        city: "",
        adresse: "",
        is_royalty_eligible: "",
      },
      quickAddCustomFieldValues: {},
      category_id: "",
      brand_id: "",
      default_tax: 0,
      languages_available:[],
      product: {
        id: "",
        code: "",
        product_type: "",
        current: "",
        quantity: "",
        check_qty: "",
        discount: "",
        DiscountNet: "",
        discount_Method: "",
        sale_unit_id: "",
        fix_stock: "",
        fix_price: "",
        name: "",
        unitSale: "",
        Net_price: "",
        Unit_price: "",
        Unit_price_wholesale: "",
        wholesale_Net_price: "",
        min_price: 0,
        price_type: 'retail',
        retail_unit_price: "",
        wholesale_unit_price: "",
        Total_price: "",
        subtotal: "",
        product_id: "",
        detail_id: "",
        taxe: "",
        tax_percent: "",
        tax_method: "",
        product_variant_id: "",
        is_imei: "",
        imei_number:"",
        serial_numbers: [],
        is_batch_tracked: false,
        packs: [],
        product_pack_id: null,
        pack_multiplier: 1,
        pack_name: null,
      },
      sound: "/audio/Beep.wav",
      audio: new Audio("/audio/Beep.wav"),
      // Cash Register state (optional module)
      registerEnabled: true,
      currentRegister: null,
      selectedClientId: "",
      // Walk-in customer from the settings; Reset_Pos returns to it after each sale.
      default_client_id: "",
      // Phase 4 – W2-A: exchange in progress (see PosExchangeModal), null for a normal sale.
      exchange: null,
      // Phase 4 – W2-A: { limits: { line, invoice }, can_approve } from the server (cached for offline).
      discountLimits: null,
      // Phase 4 – W2-A: the selected customer's price tier ({ id, name, price_type, discount_pct }) or null.
      clientTier: null,
      productsReady: false,
      uiLoadingProductId: null,
      detailLoading: false,
      uiLoadingDetailId: null,
      detailLoading: false,
      // --- Offline & sync state ---
      isOnline: true,
      // Whether the POS is allowed to operate without internet. When false, the
      // offline UI / sale queueing is bypassed and the POS always treats itself
      // as online. Loaded from System Settings (settings.offline_sync_enabled).
      offlineSyncEnabled: true,
      offlineSyncInProgress: false,
      offlineSalesCount: 0,
      offlineLastSyncError: null,
      // Latest backend reachability result (from /ping). This is separate from
      // browser online/offline signal and is used to gate sync/modal actions.
      backendReachable: null,
      // When we come back online with an active cart, we show a small
      // confirmation modal offering to reload now or after completing the sale.
      onlineReloadModalVisible: false,
      onlineReloadAfterSale: false,
      // When internet comes back and the cart is empty, we auto-sync offline
      // sales and then reload the page once sync succeeds.
      reloadAfterOfflineSync: false,
      // Server timestamp returned by the last full products fetch / delta
      // sync / sale. Used as the `since` value for incremental stock delta
      // polling so we avoid re-downloading the whole catalog after each sale
      // while still picking up changes made by other cashiers.
      lastProductsSyncAt: null
    };
  },
  computed: {
    // Phase 7: CustomerInfoStrip reads one object; PosPage keeps these apart.
    customerStripClient() {
      return {
        id: this.selectedClientId,
        name: this.client_name,
        netBalance: this.selectedClientNetBalance,
        credit_limit: this.selectedClientCreditLimit,
        points: this.clientIsEligible ? this.selectedClientPoints : null,
        tier: this.clientTier,
      };
    },
    // currentUser / currentUserPermissions / show_language come from posCompatMixin.

    // POS design tokens (--pos-*), bound on the root. Primary follows the
    // customizer colour + dark mode from the ui store; see pos-compat/posTheme.js.
    posUi() {
      return useUiStore();
    },
    posThemeStyle() {
      return posThemeVars(this.posUi.primaryColor, this.posUi.dark);
    },

    // Monetary precision (2 or 3) driven by the "Enable 3 Decimal Pricing" setting.
    // Reads from the Vuex store, falling back to the localStorage cache for offline POS.
    priceDecimals() {
      return getPriceDecimals({ store: this.$store });
    },

    // Vehicle Fitment: the grid list minus parts that do not fit the selected
    // vehicle (products without fitment data are universal and always shown).
    vehicleFilteredProducts() {
      const base = Array.isArray(this.products) ? this.products : [];
      if (!this.pos_vehicle || !this.vehicle_incompatible_ids.length) return base;
      const bad = new Set(this.vehicle_incompatible_ids.map(Number));
      return base.filter(p => !bad.has(Number(p.id)));
    },

    // Models belonging to the make picked in the vehicle modal.
    vehicleModelsForMake() {
      const mid = Number(this.vehicle_form.make_id || 0);
      return this.vehicle_models.filter(m => Number(m.vehicle_make_id) === mid);
    },

    // Year options for the vehicle modal (next year back to 1980).
    vehicleYearOptions() {
      const out = [];
      for (let y = new Date().getFullYear() + 1; y >= 1980; y--) out.push(y);
      return out;
    },

    // Per-promotion lines for the receipt (one row per applied promotion).
    invoicePromotions() {
      const sale = this.invoice_pos && this.invoice_pos.sale;
      if (!sale || !Array.isArray(sale.promotions)) return [];
      return sale.promotions.filter(p => Number(p && p.amount) > 0);
    },

    // Static list of POS keyboard shortcuts used by the help modal.
    posShortcutsList() {
      return POS_SHORTCUTS;
    },

    // Overselling Control: when ON, all POS stock checks are bypassed and
    // sales are allowed even with zero/negative stock. Default OFF preserves
    // the historical strict stock-check behavior for existing installs.
    isOversellingAllowed() {
      return !!(this.pos_settings && this.pos_settings.allow_overselling);
    },

    // Batch validation: when any cart line has a batch problem, Pay Now is blocked.
    // Returns { blocked: bool, reason: string | null } so the button can show a tooltip.
    // Phase 4 – W2-A: new cart total − value of the pieces coming back.
    exchangeDifference() {
      if (!this.exchange) return 0;
      const d = (Number(this.GrandTotal) || 0) - (Number(this.exchange.return_total) || 0);
      return Math.round(d * 100) / 100;
    },
    payNowBatchGate() {
      const details = Array.isArray(this.details) ? this.details : [];
      for (const d of details) {
        if (!d || !d.is_batch_tracked) continue;
        // Loading — defer; don't block, but don't pass either (button stays disabled).
        if (d.batches_loading) {
          return { blocked: true, reason: this.$t('Loading') || 'Loading...' };
        }
        const err = this.batch_line_error ? this.batch_line_error(d) : null;
        if (err) {
          const name = d.name ? d.name : '';
          return { blocked: true, reason: name ? `${name}: ${err}` : err };
        }
      }
      // Serial / IMEI: a serialized line must have exactly quantity-many serials.
      for (const d of details) {
        if (this.serialCountMismatch(d)) {
          const name = d && d.name ? d.name : '';
          const reason = this.$t('Serials_Count_Mismatch');
          return { blocked: true, reason: name ? `${name}: ${reason}` : reason };
        }
      }
      return { blocked: false, reason: null };
    },

    // Receipt subtotal (sum of invoice detail totals; before order tax/discount/shipping)
    invoiceSubtotal() {
      try {
        const details = (this.invoice_pos && Array.isArray(this.invoice_pos.details)) ? this.invoice_pos.details : [];
        return details.reduce((sum, d) => {
          const n = Number(d && d.total != null ? d.total : 0);
          return sum + (Number.isFinite(n) ? n : 0);
        }, 0);
      } catch (e) {
        return 0;
      }
    },

    // Signed public URL for barcode so scanning opens the invoice (no login required)
    invoiceBarcodeUrl() {
      return this.public_invoice_url || '';
    },

    // Sum of per-line product tax (Unit Tax × Quantity), like create_sale.
    invoiceDetailsTaxTotal() {
      const details = (this.invoice_pos && Array.isArray(this.invoice_pos.details)) ? this.invoice_pos.details : [];
      return details.reduce((sum, d) => {
        const t = (Number(d.taxe) || 0) * (Number(d.quantity) || 0);
        return sum + (Number.isFinite(t) ? t : 0);
      }, 0);
    },

    // Effective items tax rate (%) = tax / net base × 100 (net = subtotal − tax).
    invoiceProductTaxRate() {
      const sub = Number(this.invoiceSubtotal || 0);
      const tax = Number(this.invoiceDetailsTaxTotal || 0);
      const base = sub - tax;
      if (!(base > 0)) return 0;
      return (tax / base) * 100;
    },

    // Normalize POS receipt layout selection (1, 2, 3, 4, or 5)
    currentReceiptLayout() {
      const raw = this.pos_settings && this.pos_settings.receipt_layout != null
        ? this.pos_settings.receipt_layout
        : 1;
      const n = Number(raw) || 1;
      return [1, 2, 3, 4, 5].includes(n) ? n : 1;
    },

    // Normalize receipt paper size (58mm, 80mm, 88mm)
    currentReceiptPaperSize() {
      const raw = this.pos_settings && this.pos_settings.receipt_paper_size != null
        ? this.pos_settings.receipt_paper_size
        : 80;
      const n = Number(raw) || 80;
      return [58, 80, 88].includes(n) ? n : 80;
    },

    currentReceiptPaperSizeClass() {
      const size = this.currentReceiptPaperSize;
      if (size === 58) return 'receipt-58';
      if (size === 88) return 'receipt-88';
      return 'receipt-80';
    },

    // Custom receipt font (Settings → System → POS Receipt). Inline object for
    // the on-screen modal (inheritance keeps the size hierarchy readable).
    receiptFontInline() {
      const ps = this.pos_settings || {};
      const style = {};
      const family = String(ps.receipt_font_family || '').trim();
      const size = Number(ps.receipt_font_size);
      if (family) style.fontFamily = family;
      if (size >= 8 && size <= 24) style.fontSize = size + 'px';
      return style;
    },

    // <link> + <style> payload injected into print windows (shared helper —
    // forces the custom font past pos_print.css and loads Google-hosted
    // families so they render even when not installed on the machine).
    receiptFontCssTag() {
      return receiptFontHeadTags(this.pos_settings, '#invoice-POS');
    },

    // Customer options for v-select with phone search capability
    customerOptions() {
      return this.clients.map(client => ({
        label: client.name,
        value: client.id,
        phone: client.phone || '',
        name: client.name || ''
      }));
    },

    // Customer display screen options (multi-screen support)
    customerDisplayScreenOptions() {
      return [1, 2, 3, 4, 5].map(n => ({
        label: this.$t('Screen') + ' ' + n,
        value: String(n)
      }));
    },

    // Check if Quick Add Customer is enabled (handles both boolean and integer values)
    isQuickAddCustomerEnabled() {
      // The server refuses POST /clients without Customers_add, so a cashier
      // without it got a button (and F8) that could only fail.
      const perms = this.currentUserPermissions || [];
      if (!perms.includes('Customers_add')) return false;
      const value = this.pos_settings.quick_add_customer;
      // Handle both boolean and integer (0/1) values
      if (typeof value === 'number') {
        return value === 1;
      }
      return value === true || value === 'true' || value === '1';
    },

    // Label shown on the categories trigger button — falls back to "All Categories"
    selectedCategoryLabel() {
      if (!this.category_id) return this.$t('pos.All_Categories') || 'All Categories';
      const c = (this.categories || []).find(x => x.id === this.category_id);
      return c ? c.name : (this.$t('pos.All_Categories') || 'All Categories');
    },

    // Categories filtered by the drawer's search box
    filteredCategories() {
      const q = (this.catDrawerSearch || '').trim().toLowerCase();
      const list = this.categories || [];
      if (!q) return list;
      return list.filter(c => (c.name || '').toLowerCase().includes(q));
    },

    // Label shown on the brands trigger button — falls back to "All Brands"
    selectedBrandLabel() {
      if (!this.brand_id) return this.$t('pos.All_Brands') || 'All Brands';
      const b = (this.brands || []).find(x => x.id === this.brand_id);
      return b ? b.name : (this.$t('pos.All_Brands') || 'All Brands');
    },

    // Brands filtered by the drawer's search box
    filteredBrands() {
      const q = (this.brandDrawerSearch || '').trim().toLowerCase();
      const list = this.brands || [];
      if (!q) return list;
      return list.filter(b => (b.name || '').toLowerCase().includes(q));
    },

    // Label shown on the warehouse trigger
    selectedWarehouseLabel() {
      if (!this.sale.warehouse_id) return this.$t('Select_Warehouse') || 'Select warehouse';
      const wh = (this.warehouses || []).find(x => x.id === this.sale.warehouse_id);
      return wh ? wh.name : (this.$t('Select_Warehouse') || 'Select warehouse');
    },

    // Warehouses filtered by the drawer's search box
    filteredWarehouses() {
      const q = (this.whDrawerSearch || '').trim().toLowerCase();
      const list = this.warehouses || [];
      if (!q) return list;
      return list.filter(wh => (wh.name || '').toLowerCase().includes(q));
    },

    // Label shown on the customer trigger button
    selectedCustomerLabel() {
      if (!this.selectedClientId) return this.$t('Select_Customer') || 'Select customer';
      const c = (this.clients || []).find(x => x.id === this.selectedClientId);
      return c ? c.name : (this.$t('Select_Customer') || 'Select customer');
    },

    // Customers filtered by the drawer's search box (matches name OR phone)
    filteredCustomers() {
      const q = this.normalizeDigits((this.custDrawerSearch || '').trim().toLowerCase());
      const list = this.customerOptions || [];
      if (!q) return list;
      return list.filter(c => {
        const name = (c.name || c.label || '').toLowerCase();
        const phone = this.normalizeDigits(c.phone || '').toLowerCase();
        return name.includes(q) || phone.includes(q);
      });
    },

    // The drawer renders at most 100 cards (thousands of customers made it slow
    // to open); the search box reaches the rest.
    visibleCustomers() {
      return this.filteredCustomers.slice(0, 100);
    },

    // Total pages for product list
    product_lastPage() {
      // With a vehicle selected the grid paginates the client-filtered list.
      const total = this.pos_vehicle
        ? this.vehicleFilteredProducts.length
        : Number(this.product_totalRows || 0);
      const per = Number(this.product_perPage || 1);
      const pages = Math.ceil(total / per);
      return pages > 0 ? pages : 1;
    },

    // Windowed list of page items with ellipses, e.g. [1, '…', 4, 5, 6, '…', 20]
    product_visiblePageItems() {
      const current = Number(this.product_currentPage || 1);
      const last = this.product_lastPage;
      const windowSize = 1; // pages to show on each side of current
      const pages = new Set([1, last]);
      for (let p = current - windowSize; p <= current + windowSize; p++) {
        if (p >= 1 && p <= last) pages.add(p);
      }
      const sorted = Array.from(pages).sort((a, b) => a - b);
      const out = [];
      let prev = null;
      for (const p of sorted) {
        if (prev !== null && p - prev > 1) out.push('…');
        out.push(p);
        prev = p;
      }
      return out;
    },


    anyCreditCardUsed() {
      return this.paymentLines.some(p => p.payment_method_id === '1' || p.payment_method_id === 1);
    },

     // Sum of all entered payment lines
    totalPaid() {
      return this.paymentLines.reduce((sum, p) => sum + Number(p.amount || 0), 0).toFixed(this.priceDecimals);
    },
    
    // Calculate manual discount amount only (excluding points) for receipt display
    calculatedManualDiscountAmount() {
      try {
        // For invoice_pos (receipt display), use invoice_pos data
        const saleData = this.invoice_pos && this.invoice_pos.sale ? this.invoice_pos.sale : this.sale;
        const discountMethod = String(saleData.discount_Method || '2'); // Default to fixed for backward compatibility
        const discountValue = Number(saleData.discount || 0);
        const subtotal = this.invoiceSubtotal || this.total || 0;
        
        if (discountMethod === '1') {
          // Percentage discount on subtotal (manual discount only, no points)
          return parseFloat((subtotal * (discountValue / 100)).toFixed(this.priceDecimals));
        } else {
          // Fixed discount (manual discount only, no points)
          return parseFloat(Math.min(discountValue, subtotal).toFixed(this.priceDecimals));
        }
      } catch (e) {
        return 0;
      }
    },
    
    // Calculate actual discount amount for display (handles both percentage and fixed, includes points)
    calculatedDiscountAmount() {
      try {
        // For invoice_pos (receipt display), use invoice_pos data
        const saleData = this.invoice_pos && this.invoice_pos.sale ? this.invoice_pos.sale : this.sale;
        const discountMethod = String(saleData.discount_Method || '2'); // Default to fixed for backward compatibility
        const discountValue = Number(saleData.discount || 0);
        const subtotal = this.invoiceSubtotal || this.total || 0;
        
        // Get discount_from_points from invoice_pos.sale if available, otherwise use current sale's discount_from_points
        const pointsDiscount = Number(
          (saleData.discount_from_points !== undefined && saleData.discount_from_points !== null)
            ? saleData.discount_from_points
            : (this.discount_from_points || 0)
        );
        
        if (discountMethod === '1') {
          // Percentage discount on subtotal
          const percentAmount = parseFloat((subtotal * (discountValue / 100)).toFixed(this.priceDecimals));
          // Points-based discount is always a fixed amount; apply it in addition, but never exceed remaining subtotal
          const remainingAfterPercent = Math.max(subtotal - percentAmount, 0);
          const pointsAmount = parseFloat(
            Math.min(pointsDiscount, remainingAfterPercent).toFixed(this.priceDecimals)
          );
          return percentAmount + pointsAmount;
        } else {
          // Fixed discount: apply both manual discount and points discount separately
          const manualDiscount = parseFloat(Math.min(discountValue, subtotal).toFixed(this.priceDecimals));
          const remainingAfterManual = Math.max(subtotal - manualDiscount, 0);
          const pointsAmount = parseFloat(
            Math.min(pointsDiscount, remainingAfterManual).toFixed(this.priceDecimals)
          );
          return manualDiscount + pointsAmount;
        }
      } catch (e) {
        return 0;
      }
    },
    // What's still due (never negative)
    balance() {
      const b = this.GrandTotal - this.totalPaid;
      return (b > 0 ? b : 0).toFixed(this.priceDecimals);
    },
    // How much to return if over-paid
    changeReturn() {
      const c = this.totalPaid - this.GrandTotal;
      return (c > 0 ? c : 0).toFixed(this.priceDecimals);
    },

    brand_totalRows() {
      return this.brands.length;
    },

    category_totalRows() {
      return this.categories.length;
    },

    offlineStatusTitle() {
      try {
        if (!this.isOnline) {
          return this.$t ? this.$t('pos.Offline_Mode') : 'Offline mode';
        }
        if (this.offlineSalesCount > 0) {
          return this.$t ? this.$t('pos.Sync_Offline_Sales') : 'Sync offline sales';
        }
        return this.$t ? this.$t('Online') : 'Online';
      } catch (e) {
        return 'POS';
      }
    },

    displaySavedPaymentMethods() {
      if(this.hasSavedPaymentMethod){
        return true;
      }else{
        return false;
      }
    },

    displayFormNewCard() {
      if(this.useSavedPaymentMethod){
        return false;
      }else{
        return true;
      }
    },

    isSelectedCard() {
      return card => this.selectedCard === card;
    },

    columns_draft_sales() {
      return [
        {
          label: this.$t("date"),
          field: "date",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("Reference"),
          field: "Ref",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("Customer"),
          field: "client_name",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        },
        {
          label: this.$t("warehouse"),
          field: "warehouse_name",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        },
       
        {
          label: this.$t("Total"),
          field: "GrandTotal",
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        },

        {
          label: this.$t("Action"),
          field: "actions",
          html: true,
          tdClass: "text-left",
          thClass: "text-left",
          sortable: false
        }
     
      ];
    }

    

  },

  // NOTE: single watch object — this component previously declared `watch:`
  // twice, and in a JS object literal the second key silently replaced the
  // first, leaving the warehouse-change watcher dead. Merged here.
  watch: {
    // The POS shell renders once the products are in: start with the cursor in the scan box.
    productsReady(ready) {
      if (ready) this.focusCatalogSearch();
    },
    custDrawerOpen(open) {
      if (!open) return;
      try {
        if (!(window.matchMedia && window.matchMedia('(pointer: fine)').matches)) return;
        this.$nextTick(() => { const el = this.$refs.custDrawerSearchInput; if (el) el.focus(); });
      } catch (e) {}
    },
    // When the warehouse changes (including being cleared), clear the current
    // checkout so we never mix products/stock from different warehouses.
    'sale.warehouse_id'(newVal, oldVal) {
      // Promotions are warehouse-scoped, so re-evaluate on every change.
      this.Schedule_Refresh_Promotions && this.Schedule_Refresh_Promotions();

      // Opening a held sale sets its warehouse and its lines together: keep them.
      const fromDraft = this._draftWarehouseLoad != null && String(this._draftWarehouseLoad) === String(newVal);
      this._draftWarehouseLoad = null;

      // Only react when there was a previously selected warehouse and it
      // actually changed.
      if (!oldVal || String(oldVal) === String(newVal) || fromDraft) {
        return;
      }

      // Clear cart lines and totals but keep current client and general UI state.
      this.details = [];
      this.product = {};
      this.GrandTotal = 0;
      this.total = 0;

      // Notify any external listeners (dashboard widgets, etc.) that the
      // checkout has been cleared.
      try {
        this._cd_emit && this._cd_emit({
          currency: (this.currentUser && this.currentUser.currency) || '',
          details: [],
          discount: 0,
          TaxNet: 0,
          GrandTotal: 0,
        }, true);
      } catch (e) {}
    },
    // Phase 7 panels: when one closes, give the scanner back to the search box
    // (focus would otherwise stay in the panel's input while it fades out).
    matrixOpen(v) { if (!v) this.releasePanelFocus(); },
    priceCheckOpen(v) { if (!v) this.releasePanelFocus(); },
    recentSalesOpen(v) { if (!v) this.releasePanelFocus(); },
    shiftDrawerOpen(v) { if (!v) this.releasePanelFocus(); },
    // Per-customer promotion caps depend on the selected client, so re-evaluate
    // promotions when the cashier changes the customer on an active cart.
    selectedClientId() {
      if (this.details && this.details.length) {
        this.Schedule_Refresh_Promotions && this.Schedule_Refresh_Promotions();
      }
    },
    'invoice_pos.zatca_qr'(val){
      if(val){
        this.$nextTick(() => { this.renderZatcaQrPos(); this.renderInvoiceUrlQr(); });
      }
    }
  },
  mounted() {
    this.changeSidebarProperties();
    // A USB/Bluetooth scanner "types" the barcode into whatever has focus.
    // After a tap on a product tile or a button, focus is not in the search
    // box and the scan was lost. Printable keys typed outside any field (no
    // modal / drawer open) are sent to the scan box instead.
    this._scanRedirectHandler = (e) => {
      try {
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || e.isComposing) return;
        if (!e.key || e.key.length !== 1 || e.key === ' ') return;
        const t = e.target;
        const tag = ((t && t.tagName) || '').toUpperCase();
        if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (t && t.isContentEditable)) return;
        if (document.body.classList.contains('modal-open')) return;
        if (this.catDrawerOpen || this.brandDrawerOpen || this.whDrawerOpen || this.custDrawerOpen) return;
        const el = this.$refs.catalogSearch;
        if (!el || el.offsetParent === null) return;
        e.preventDefault();
        el.focus();
        this.search_input = (this.search_input || '') + e.key;
        this.search();
      } catch (err) {}
    };
    window.addEventListener('keydown', this._scanRedirectHandler);
    this.focusCatalogSearch();
    this.paginate_products(this.product_perPage, 0);
    this.loadDiscountLimits();
    this.loadVehicleLookup();
    // Marker class so the global :fullscreen rules at the bottom of this
    // file only fire while POS is the active page. Without it, clicking
    // the topnav fullscreen button on a non-POS page applies POS-only
    // overrides (hiding .main-header / .side-content-wrap and zeroing
    // .main-content-wrap padding) and the layout — including the
    // footer — shifts.
    try {
      if (typeof document !== 'undefined' && document.documentElement) {
        document.documentElement.classList.add('pos-active');
      }
    } catch (e) {}
  },
  methods: {
    // Display receipt dates as Shamsi when System Settings -> Date Format is SHAMSI.
    // Keeps the stored/server date unchanged and only changes the printed receipt.
    formatReceiptDate(value) {
      if (!value) return '';

      const raw = String(value);
      let useShamsi = false;

      try {
        const selected = String(localStorage.getItem('app_date_format') || '').trim().toUpperCase();
        useShamsi =
          selected === 'SHAMSI' ||
          selected.includes('JALALI') ||
          selected.includes('شمسی');
      } catch (e) {}

      if (!useShamsi) {
        const m = raw.match(/^(\d{4})-(\d{1,2})-(\d{1,2})(.*)$/);
        return m
          ? `${m[1]}-${String(m[2]).padStart(2,'0')}-${String(m[3]).padStart(2,'0')}${m[4] || ''}`
          : raw;
      }

      const m = raw.match(/^(\d{4})-(\d{1,2})-(\d{1,2})(.*)$/);
      if (!m) return raw;

      const gy = +m[1], gm = +m[2], gd = +m[3];
      const gdm = [31,28,31,30,31,30,31,31,30,31,30,31];
      const leap = (gy % 4 === 0 && gy % 100 !== 0) || gy % 400 === 0;

      let gdn =
        365 * (gy - 1600) +
        Math.floor((gy - 1600 + 3) / 4) -
        Math.floor((gy - 1600 + 99) / 100) +
        Math.floor((gy - 1600 + 399) / 400);

      for (let i = 0; i < gm - 1; i++) gdn += gdm[i];
      if (gm > 2 && leap) gdn++;
      gdn += gd - 1;

      let jdn = gdn - 79;
      const jnp = Math.floor(jdn / 12053);
      jdn %= 12053;

      let jy = 979 + 33 * jnp + 4 * Math.floor(jdn / 1461);
      jdn %= 1461;

      if (jdn >= 366) {
        jy += Math.floor((jdn - 1) / 365);
        jdn = (jdn - 1) % 365;
      }

      let jm, jd;
      if (jdn < 186) {
        jm = 1 + Math.floor(jdn / 31);
        jd = 1 + (jdn % 31);
      } else {
        jm = 7 + Math.floor((jdn - 186) / 30);
        jd = 1 + ((jdn - 186) % 30);
      }

      const jalaliMonths = [
        'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
        'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'
      ];

      const timeMatch = raw.match(/(?:T|\s)(\d{1,2}:\d{2})(?::\d{2})?/);
      const time = timeMatch ? ` ${timeMatch[1]}` : '';

      // Directional marks keep Persian text + Latin digits in the desired visual order.
      return `\u2066${jd} ${jalaliMonths[jm - 1]} ${jy}${time}\u2069`;
    },
    goToMobileTab(tab) {
      if (tab === 'home') {
        if (this.$route && this.$route.path !== '/') {
          this.$router.push('/').catch(() => {});
        }
        return;
      }
      this.mobileActiveTab = tab;
      this.$nextTick(() => {
        try {
          if (tab === 'cart') {
            const el = document.querySelector('.pos-shell-cart-aside');
            if (el && typeof el.scrollIntoView === 'function') {
              el.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
          }
        } catch (e) { /* ignore scroll errors */ }
      });
    },
    async pingBackend() {
      // De-dupe concurrent pings.
      if (this._posPingInFlight) return this._posPingInFlight;
      this._posPingInFlight = (async () => {
        try {
          const res = await axios.get('/ping', { timeout: 2000 });
          const ok = !!(res && res.status === 200 && res.data && res.data.ok === true);
          this.backendReachable = ok;
          return ok;
        } catch (e) {
          this.backendReachable = false;
          return false;
        } finally {
          this._posPingInFlight = null;
        }
      })();
      return this._posPingInFlight;
    },
    // Custom filter function for customer v-select to search by name and phone
    filterCustomerByPhone(option, label, search) {
      if (!search) return true;
      const searchLower = search.toLowerCase();
      const name = (option.name || '').toLowerCase();
      const phone = (option.phone || '').toLowerCase();
      return name.includes(searchLower) || phone.includes(searchLower);
    },

    async refreshCurrentRegister() {
      try {
        if (!this.currentUser) return;
        const params = {};
        if (this.sale && this.sale.warehouse_id) params.warehouse_id = this.sale.warehouse_id;
        const { data } = await axios.get(`cash-registers/current/${this.currentUser.id}`, { params });
        this.currentRegister = data.register || null;
      } catch (e) {
        this.currentRegister = null;
      }
    },
    // ---------- Customer Display helpers ----------
    _cd_emit(payload, completed = false) {
      const screenId = this.customer_display_screen_id || '1';
      // Echo whisper is best-effort only; the HTTP broadcast below must ALWAYS
      // run too — the display's polling fallback reads the cache it fills, and
      // whispers don't reach clients on public channels anyway.
      try {
        if (window.Echo && window.Echo.channel) {
          const ch = 'pos-cart.' + screenId;
          window.Echo.channel(ch).whisper('cart-updated', payload);
          if (completed) window.Echo.channel(ch).whisper('sale-completed', true);
        }
      } catch (e) { /* ignore */ }
      try {
        // If the browser is offline (or POS is in offline mode), skip broadcast
        // to avoid noisy ERR_INTERNET_DISCONNECTED spam.
        const browserOnline = (() => {
          try { return !window.navigator || window.navigator.onLine !== false; } catch (e) { return true; }
        })();
        if (!browserOnline || this.isOnline === false) return;
        // The Vue3 SPA has no window.axios global — use the imported adapter.
        axios.post('pos/customer-display/broadcast', {
          cart: payload,
          completed,
          screen_id: screenId
        }).catch(() => { /* display broadcast is best-effort */ });
      } catch (e) { /* ignore */ }
    },
    _cd_queue_broadcast() {
      if (this._cd_broadcast_timer) clearTimeout(this._cd_broadcast_timer);
      this._cd_broadcast_timer = setTimeout(() => {
        const payload = {
          currency: (this.currentUser && this.currentUser.currency) || '',
          discount: this.sale && this.sale.discount ? this.sale.discount : 0,
          TaxNet: this.sale && this.sale.TaxNet ? this.sale.TaxNet : 0,
            shipping: this.sale && this.sale.shipping ? this.sale.shipping : 0,
          GrandTotal: this.GrandTotal || 0,
          details: (this.details || []).map(d => ({
            name: d.name,
            quantity: d.quantity,
              // Back-compat: keep total, but also send unit_price and line_total explicitly
              total: (d.total != null ? d.total : (d.Net_price || 0)),
              unit_price: (d.Net_price != null ? d.Net_price : (d.Unit_price != null ? d.Unit_price : (d.price != null ? d.price : 0))),
              line_total: (d.total != null ? d.total : ((d.Net_price || 0) * (d.quantity || 0))),
          }))
        };
        this._cd_emit(payload);
      }, 200); // small debounce
    },
    resolveProductImage(imagePath) {
      if (!imagePath) return '';
      if (/^https?:\/\//i.test(imagePath)) return imagePath;
      const clean = String(imagePath).replace(/^\/+/, '');
      const encoded = clean.split('/').map(seg =>
        encodeURIComponent(seg).replace(/[()'"!*]/g, c => '%' + c.charCodeAt(0).toString(16).toUpperCase())
      ).join('/');
      return `/images/products/${encoded}`;
    },
    changeSidebarProperties() {}, changeThemeMode() {}, logout() { this.$store.dispatch("logout"); },
    // ... All methods from old_pos will be injected here
    logoutUser() {
      this.$store.dispatch("logout");
    },
    
     handleFocus() {
      this.focused = true
    },
    handleBlur() {
      this.focused = false
    },

    
    showModal() {
      this.$bvModal.show('open_scan');
      
    },

    onScan (decodedText, decodedResult) {
      const code = decodedText;
      this.search_input = code;
      this.search(true);
      this.$bvModal.hide('open_scan');
    },

    addPaymentLine() {
      this.paymentLines.push({
        amount: 0,
        payment_method_id: '',
      })
    },
    removePaymentLine(idx) {
      if (this.paymentLines.length > 1) {
        this.paymentLines.splice(idx, 1)
      }
    },

    setQuickAmount(val) {
      // assign to current active line (e.g. last)
      const line = this.paymentLines[this.paymentLines.length - 1];
      line.amount = val;
    },
    appendDigit(d) {
      // append to the last line's amount
      let line = this.paymentLines[this.paymentLines.length - 1];
      let s = String(line.amount || '');
      if (s === '0') s = d;
      else s += d;
      line.amount = parseFloat(s);
    },
    clearInput() {
      this.paymentLines[this.paymentLines.length - 1].amount = 0;
    },
    backspace() {
      let line = this.paymentLines[this.paymentLines.length - 1];
      let s = String(line.amount || '');
      s = s.slice(0, -1) || '0';
      line.amount = parseFloat(s);
    },

     async Selected_PaymentMethod(value) {
      if (value == '1' || value == 1) {
        this.savedPaymentMethods = [];
        this.submit_showing_credit_card = true;
        this.selectedCard = null
        this.card_id = '';
        // Check if the customer has saved payment methods
        await axios.get(`/retrieve-customer?customerId=${this.selectedClientId}`)
            .then(response => {
                // If the customer has saved payment methods, display them
                this.savedPaymentMethods = response.data.data;
                this.card_id = response.data.customer_default_source;
                this.hasSavedPaymentMethod = true;
                this.useSavedPaymentMethod = true;
                this.is_new_credit_card = false;
                this.submit_showing_credit_card = false;
            })
            .catch(error => {
                // If the customer does not have saved payment methods, show the card element for them to enter their payment information
                this.hasSavedPaymentMethod = false;
                this.useSavedPaymentMethod = false;
                this.is_new_credit_card = true;
                this.card_id = '';

                setTimeout(() => {
                    this.loadStripe_payment();
                }, 1000);
                this.submit_showing_credit_card = false;
            });

         
        }else{
          this.hasSavedPaymentMethod = false;
          this.useSavedPaymentMethod = false;
          this.is_new_credit_card = false;
        }

    },

    show_saved_credit_card() {
      this.hasSavedPaymentMethod = true;
      this.useSavedPaymentMethod = true;
      this.is_new_credit_card = false;
      this.Selected_PaymentMethod(1);
    },

    show_new_credit_card() {
      this.selectedCard = null;
      this.card_id = '';
      this.useSavedPaymentMethod = false;
      this.hasSavedPaymentMethod = false;
      this.is_new_credit_card = true;

      setTimeout(() => {
        this.loadStripe_payment();
      }, 500);
    },

    selectCard(card) {
      this.selectedCard = card;
      this.card_id = card.card_id;
    },

    async loadStripe_payment() {
      this.stripe = await loadStripe(`${this.stripe_key}`);
      const elements = this.stripe.elements();
      this.cardElement = elements.create("card", {
        classes: {
          base:
            "bg-gray-100 rounded border border-gray-300 focus:border-indigo-500 text-base outline-none text-gray-700 p-3 leading-8 transition-colors duration-200 ease-in-out"
        }
      });
      this.cardElement.mount("#card-element");
    },

    SetLocal(locale) {
      this.$i18n.locale = locale;
      this.$store.dispatch("setLanguage", locale);
      Fire.$emit("ChangeLanguage");
      window.location.reload();
    },


    handleFullScreen() {
      Util.toggleFullScreen();
    },
    logoutUser() {
      this.logout();
    },
    // ==================== VEHICLE FITMENT ====================
    // $t() echoes the key when a translation is missing (truthy), so a plain
    // `$t('X') || fallback` never falls back — this helper does it right.
    tf(key, fallback) {
      const out = this.$t(key);
      return out === key && fallback ? fallback : out;
    },
    loadVehicleLookup() {
      axios.get('vehicles/lookup')
        .then(({ data }) => {
          this.vehicle_fitment_enabled = !!(data && data.enabled);
          this.vehicle_makes = (data && data.makes) || [];
          this.vehicle_models = (data && data.models) || [];
        })
        .catch(() => {});
    },
    openVehicleModal() {
      const v = this.pos_vehicle;
      this.vehicle_form = {
        make_id: v ? v.make_id : '',
        model_id: v ? v.model_id : '',
        year: v && v.year ? v.year : '',
        engine: v && v.engine ? v.engine : '',
      };
      this.$bvModal.show('pos_vehicle_modal');
    },
    applyPosVehicle() {
      if (!this.vehicle_form.make_id || !this.vehicle_form.model_id) return;
      this.vehicle_busy = true;
      axios.post('vehicles/incompatible_ids', {
        make_id: this.vehicle_form.make_id,
        model_id: this.vehicle_form.model_id,
        year: this.vehicle_form.year || null,
        engine: (this.vehicle_form.engine || '').trim() || null,
      })
        .then(({ data }) => {
          this.pos_vehicle = data.vehicle;
          this.vehicle_incompatible_ids = (data.incompatible_ids || []).map(Number);
          this.$bvModal.hide('pos_vehicle_modal');
          this.product_currentPage = 1;
          this.Product_paginatePerPage();
        })
        .catch(() => {
          this.makeToast('danger', this.$t('InvalidData') || 'Invalid data', this.$t('Error'));
        })
        .finally(() => { this.vehicle_busy = false; });
    },
    clearPosVehicle() {
      this.pos_vehicle = null;
      this.vehicle_incompatible_ids = [];
      this.product_currentPage = 1;
      this.Product_paginatePerPage();
    },
    productFitsVehicle(product) {
      if (!this.pos_vehicle || !this.vehicle_incompatible_ids.length) return true;
      return !this.vehicle_incompatible_ids.includes(Number(product && product.id));
    },

    // ==================== PAGINATION METHODS (frontend only) ====================
    Product_paginatePerPage() {
      // Always paginate from the full in‑memory list; backend now returns
      // the entire filtered collection and we handle pagination here.
      // Keep the page indicator in step (it used to stay on the old page).
      this.product_currentPage = 1;
      this.paginate_products(this.product_perPage, 0);
    },
    onProductPageItemClick(item) {
      if (typeof item === 'number' && item >= 1 && item <= this.product_lastPage && item !== this.product_currentPage) {
        this.Product_onPageChanged(item);
      }
    },
    paginate_products(pageSize, pageNumber) {
      // vehicleFilteredProducts === this.products when no vehicle is selected.
      const itemsToParse = this.vehicleFilteredProducts;
      this.paginated_Products = itemsToParse.slice(
        pageNumber * pageSize,
        (pageNumber + 1) * pageSize
      );
    },
    Product_onPageChanged(page) {
      // Pure frontend pagination: just change the visible slice,
      // do not refetch since we already hold the full filtered list.
      this.product_currentPage = page;
      this.paginate_products(this.product_perPage, page - 1);
    },
    onProductsTouchStart(e) {
      // Mobile-only: enable swipe-paginate when the mobile layout is active.
      if (typeof window === 'undefined' || window.innerWidth > 768) return;
      if (!e.touches || e.touches.length !== 1) return;
      const t = e.touches[0];
      this._swipeStartX = t.clientX;
      this._swipeStartY = t.clientY;
      this._swipeActive = true;
    },
    onProductsTouchMove(e) {
      if (!this._swipeActive || !e.touches || e.touches.length !== 1) return;
      const t = e.touches[0];
      const dx = t.clientX - this._swipeStartX;
      const dy = t.clientY - this._swipeStartY;
      // Cancel if the gesture is clearly vertical — let the user scroll.
      if (Math.abs(dy) > 12 && Math.abs(dy) > Math.abs(dx)) {
        this._swipeActive = false;
      }
    },
    onProductsTouchEnd(e) {
      if (!this._swipeActive) return;
      this._swipeActive = false;
      const t = (e.changedTouches && e.changedTouches[0]);
      if (!t) return;
      const dx = t.clientX - this._swipeStartX;
      const dy = t.clientY - this._swipeStartY;
      const absX = Math.abs(dx);
      const absY = Math.abs(dy);
      // Require a clear horizontal swipe: at least 60px and dominantly horizontal.
      if (absX < 60 || absX < absY * 1.5) return;
      if (this.product_lastPage <= 1) return;
      if (dx < 0) {
        if (this.product_currentPage < this.product_lastPage) {
          this.Product_onPageChanged(this.product_currentPage + 1);
        }
      } else {
        if (this.product_currentPage > 1) {
          this.Product_onPageChanged(this.product_currentPage - 1);
        }
      }
    },
    BrandpaginatePerPage() {
      this.paginate_Brands(this.brand_perPage, 0);
    },
    paginate_Brands(pageSize, pageNumber) {
      let itemsToParse = this.brands;
      this.paginated_Brands = itemsToParse.slice(
        pageNumber * pageSize,
        (pageNumber + 1) * pageSize
      );
    },
    BrandonPageChanged(page) {
      this.paginate_Brands(this.brand_perPage, page - 1);
    },
    Category_paginatePerPage() {
      this.paginate_Category(this.category_perPage, 0);
    },
    paginate_Category(pageSize, pageNumber) {
      let itemsToParse = this.categories;
      this.paginated_Category = itemsToParse.slice(
        pageNumber * pageSize,
        (pageNumber + 1) * pageSize
      );
    },
    Category_onPageChanged(page) {
      this.paginate_Category(this.category_perPage, page - 1);
    },

    // ==================== SUBMIT & VALIDATION METHODS ====================
    Submit_Pos() {
      NProgress.start();
      NProgress.set(0.1);
      if (this.verifiedForm()) {
        Fire.$emit("pay_now");
      } else {
        NProgress.done();
      }
    },

    Submit_Draft() {
      if (this.DraftProcessing) return;
      NProgress.start();
      NProgress.set(0.1);
      if (this.verifiedForm()) {
        this.Create_Draft();
      } else {
        NProgress.done();
      }
    },

    verifiedForm() {
      if (this.selectedClientId == "" || this.selectedClientId === null) {
        this.makeToast(
          "danger",
          this.$t("Choose_Customer"),
          this.$t("Failed")
        );
        return false;
      } else if (
        this.sale.warehouse_id == "" ||
        this.sale.warehouse_id === null
      ) {
        this.makeToast(
          "danger",
          this.$t("Choose_Warehouse"),
          this.$t("Failed")
        );
        return false;
      } else if (this.details.length === 0) {
        this.makeToast(
          "danger",
          this.$t("PleaseAddProducts"),
          this.$t("Failed")
        );
        return false;
      } else if (this.has_batch_validation_errors()) {
        this.makeToast(
          "danger",
          this.$t("Total_batch_qty_mismatch") || "Batch quantities are invalid",
          this.$t("Failed")
        );
        return false;
      }
      return true;
    },

    Create_Draft(){
      NProgress.start();
      NProgress.set(0.1);
      this.DraftProcessing = true;
      axios
        .post("pos/create_draft", {
          draft_sale_id: this.draft_sale_id || undefined,
          client_id: this.selectedClientId,
          warehouse_id: this.sale.warehouse_id,
          tax_rate: this.sale.tax_rate?this.sale.tax_rate:0,
          TaxNet: this.sale.TaxNet?this.sale.TaxNet:0,
          discount: this.sale.discount?this.sale.discount:0,
          discount_Method: String(this.sale.discount_Method || '2'), // Ensure it's always a string: '1' for percentage, '2' for fixed
          shipping: this.sale.shipping?this.sale.shipping:0,
          notes: this.sale.notes,
          details: this.buildSubmitDetails(),
          GrandTotal: this.GrandTotal,
          sales_agent_id: this.salesAgentId || null,
        })
        .then(response => {
          if (response.data.success === true) {
            this.makeToast(
                "success",
                this.$t("Draft_Created_successfully"),
                this.$t("Success")
              );
            NProgress.done();
            this.DraftProcessing = false;
            this.Reset_Pos();
          }
        })
        .catch(error => {
          NProgress.done();
          this.DraftProcessing = false;
          this.makeToast("danger", this.$t("InvalidData"), this.$t("Failed"));
        });
    },

    // Payment goes through ModernPaymentModal (CreatePOS / processPayment there);
    // the legacy Submit_Payment / CreatePOS / processPayment copies were unreachable.

    // ==================== UTILITY & CALCULATION METHODS ====================
    formatNumber(number, dec) {
      const decimals = Number.isInteger(dec) ? dec : 0;
      const n = Number(number);
      const safe = Number.isFinite(n) ? n : 0;
      try {
        return safe.toLocaleString('en-US', {
          minimumFractionDigits: decimals,
          maximumFractionDigits: decimals,
        });
      } catch (e) {
        // Fallback for environments without Intl
        const fixed = safe.toFixed(decimals);
        const [intPart, fracPart] = fixed.split('.');
        const withCommas = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        return fracPart ? `${withCommas}.${fracPart}` : withCommas;
      }
    },

    // Price formatting for display only (does NOT affect calculations or stored values)
    // Uses the global/system price_format setting when available; otherwise falls back
    // to the existing formatNumber helper to preserve current behavior.
    formatPriceDisplay(number, dec) {
      try {
        // This is the money formatter, so always honour the configured price
        // precision (2 or 3) regardless of any legacy `dec` argument passed by
        // templates. Quantity/percentage formatting uses formatNumber instead.
        const decimals = this.priceDecimals;
        // Prefer cached key, otherwise read from helpers/localStorage
        const key = this.price_format_key || getPriceFormatSetting({ store: this.$store });
        if (key) {
          this.price_format_key = key;
        }
        const effectiveKey = key || null;
        return formatPriceDisplay(number, decimals, effectiveKey);
      } catch (e) {
        // Fallback: keep legacy behavior
        return this.formatNumber(number, dec);
      }
    },

    formatPriceWithCurrentCurrency(number, dec) {
      const symbol = (this.currentUser && this.currentUser.currency) ? this.currentUser.currency : '';
      const value = this.formatPriceDisplay(number, dec);
      return symbol ? `${symbol} ${value}` : value;
    },

    formatPriceWithSymbol(symbol, number, dec) {
      const safeSymbol = symbol || '';
      const value = this.formatPriceDisplay(number, dec);
      return safeSymbol ? `${safeSymbol} ${value}` : value;
    },

    makeToast(variant, msg, title) {
      this.$bvToast.toast(msg, {
        title: title,
        variant: variant,
        solid: true
      });
    },

    CalculTotal() {
      this.total = 0;
      for (var i = 0; i < this.details.length; i++) {
        // Same line maths as the server (lib/lineCalc.js): the server recomputes
        // every total and refuses the sale when ours differs by more than 0.01.
        // Lines from some paths (drafts, products without a discount method)
        // lack the method keys: default them the way the cart always showed
        // them (fixed discount, tax exclusive) so the payload carries them.
        const line = this.details[i];
        if (line.discount_Method === undefined || line.discount_Method === null || line.discount_Method === '') {
          line.discount_Method = (line.discount_method !== undefined && line.discount_method !== null && line.discount_method !== '')
            ? String(line.discount_method) : '2';
        }
        if (line.tax_method === undefined || line.tax_method === null || line.tax_method === '') {
          line.tax_method = '1';
        }
        recomputeLine(line);
        this.details[i].Total_price = parseFloat(this.details[i].Net_price + this.details[i].taxe);
        this.total = parseFloat((this.total + this.details[i].subtotal).toFixed(2));
      }
      // Calculate discount based on type (backward compatible: default to fixed if not set)
      const discountMethod = String(this.sale.discount_Method || '2');
      const discountValue = Number(this.sale.discount || 0);
      let discountAmount = 0;
      
      if (discountMethod === '1') {
        // Percentage discount on subtotal
        const percentAmount = parseFloat((this.total * (discountValue / 100)).toFixed(this.priceDecimals));
        // Points-based discount is always a fixed amount; apply it in addition, but never exceed remaining subtotal
        const remainingAfterPercent = Math.max(this.total - percentAmount, 0);
        const pointsAmount = parseFloat(
          Math.min(Number(this.discount_from_points || 0), remainingAfterPercent).toFixed(this.priceDecimals)
        );
        discountAmount = percentAmount + pointsAmount;
      } else {
        // Fixed discount: apply both manual discount and points discount separately
        const manualDiscount = parseFloat(Math.min(discountValue, this.total).toFixed(this.priceDecimals));
        const remainingAfterManual = Math.max(this.total - manualDiscount, 0);
        const pointsDiscount = parseFloat(
          Math.min(Number(this.discount_from_points || 0), remainingAfterManual).toFixed(this.priceDecimals)
        );
        discountAmount = manualDiscount + pointsDiscount;
      }
      
      // Subtract auto-applied promotions on top of the manual discount, capped to
      // the cart subtotal so the line can never go negative.
      const promoDiscount = Math.min(Number(this.promotionDiscount || 0), Math.max(this.total - discountAmount, 0));
      const total_without_discount = parseFloat(
        (this.total - discountAmount - promoDiscount).toFixed(this.priceDecimals)
      );
      this.sale.TaxNet = parseFloat(
        ((total_without_discount * (Number(this.sale.tax_rate) || 0)) / 100).toFixed(6)
      );
      this.GrandTotal = parseFloat(
        total_without_discount + this.sale.TaxNet + (Number(this.sale.shipping) || 0)
      );
    var grand_total =  this.GrandTotal.toFixed(this.priceDecimals);
    this.GrandTotal = parseFloat(grand_total);
    try { this._cd_queue_broadcast && this._cd_queue_broadcast(); } catch(e) {}
    // Re-fetch applicable promotions when the cart changes — unless this
    // CalculTotal was itself triggered by a fresh promotion result (avoids
    // an extra round-trip per user action).
    if (!this.CalculTotal_skipPromoRefresh) {
      this.Schedule_Refresh_Promotions();
    }
    },

    // ----------------- Promotions (auto-applied) -----------------

    buildPromotionProductSubtotals() {
      // Per-line subtotals so the backend can scope specific-product promotions
      // to the eligible lines instead of discounting the full cart total.
      const out = [];
      if (!this.details || !this.details.length) return out;
      for (let i = 0; i < this.details.length; i++) {
        const d = this.details[i];
        if (!d || !d.product_id) continue;
        const lineSubtotal = Number(
          d.subtotal != null
            ? d.subtotal
            : ((Number(d.Net_price) || 0) + (Number(d.taxe) || 0)) * (Number(d.quantity) || 0)
        ) || 0;
        out.push({ product_id: Number(d.product_id), subtotal: lineSubtotal });
      }
      return out;
    },

    Schedule_Refresh_Promotions() {
      if (this._promotionRefreshTimer) {
        clearTimeout(this._promotionRefreshTimer);
      }
      this._promotionRefreshTimer = setTimeout(() => {
        this.Refresh_Promotions();
      }, 250);
    },

    Refresh_Promotions() {
      // No warehouse / empty cart → nothing to evaluate.
      if (!this.sale.warehouse_id || !this.details || this.details.length === 0) {
        if (this.promotionDiscount !== 0 || this.appliedPromotions.length > 0) {
          this.promotionDiscount = 0;
          this.appliedPromotions = [];
          this.$nextTick(() => {
            this.CalculTotal_skipPromoRefresh = true;
            this.CalculTotal();
            this.CalculTotal_skipPromoRefresh = false;
          });
        }
        return;
      }

      const productIds = [];
      let itemCount = 0;
      for (let i = 0; i < this.details.length; i++) {
        const d = this.details[i];
        if (d && d.product_id) productIds.push(Number(d.product_id));
        itemCount += Number(d.quantity || 0);
      }

      const payload = {
        warehouse_id: this.sale.warehouse_id,
        subtotal: Number(this.total || 0),
        item_count: itemCount,
        product_ids: productIds,
        product_subtotals: this.buildPromotionProductSubtotals(),
        code: this.promotionCode || null,
        client_id: this.selectedClientId || null,
      };

      axios
        .post("promotions/applicable", payload)
        .then(response => {
          const data = response && response.data ? response.data : {};
          const newDiscount = Number(data.total_discount || 0);
          const newApplied = Array.isArray(data.applied) ? data.applied : [];
          // Avoid infinite recompute loops: only fire CalculTotal when the value
          // actually changed.
          const changed = newDiscount !== this.promotionDiscount
            || newApplied.length !== this.appliedPromotions.length;
          this.promotionDiscount = newDiscount;
          this.appliedPromotions = newApplied;
          if (changed) {
            this.$nextTick(() => {
              // Recompute totals without re-triggering the watcher loop.
              this.CalculTotal_skipPromoRefresh = true;
              this.CalculTotal();
              this.CalculTotal_skipPromoRefresh = false;
            });
          }
        })
        .catch(() => {
          // Silent fail: promotions are optional, the cashier can still complete the sale.
        });
    },

    Apply_Promotion_Code() {
      const code = (this.promotionCode || "").trim();
      if (!code) {
        this.promotionCodeStatus = null;
        this.promotionCodeMessage = "";
        this.Refresh_Promotions();
        return;
      }
      if (!this.sale.warehouse_id) {
        this.promotionCodeStatus = "error";
        this.promotionCodeMessage = this.$t("SelectWarehouse");
        return;
      }
      axios
        .post("promotions/validate_code", {
          code: code,
          warehouse_id: this.sale.warehouse_id,
          client_id: this.selectedClientId || null,
        })
        .then(response => {
          const data = response && response.data ? response.data : {};
          if (data.ok) {
            this.promotionCodeStatus = "ok";
            this.promotionCodeMessage = (data.promotion && data.promotion.name)
              || (this.$i18n.locale === 'en' ? "Code applied" : "تم تطبيق الكود");
            this.Refresh_Promotions();
          } else {
            // The engine's reason is English-only: show it only in English.
            this.promotionCodeStatus = "error";
            this.promotionCodeMessage = this.$i18n.locale === 'en'
              ? (data.reason || "Invalid code")
              : "كود الخصم غير صالح";
          }
        })
        .catch(() => {
          this.promotionCodeStatus = "error";
          this.promotionCodeMessage = this.$i18n.locale === 'en' ? "Invalid code" : "كود الخصم غير صالح";
        });
    },

    Clear_Promotion_Code() {
      this.promotionCode = "";
      this.promotionCodeStatus = null;
      this.promotionCodeMessage = "";
      this.Refresh_Promotions();
    },

    keyup_OrderTax() {
      if (isNaN(this.sale.tax_rate)) {
        this.sale.tax_rate = 0;
      } else if(this.sale.tax_rate == ''){
         this.sale.tax_rate = 0;
        this.CalculTotal();
      }else {
        this.CalculTotal();
      }
    },

    keyup_Discount() {
      if (isNaN(this.sale.discount)) {
        this.sale.discount = 0;
      } else if(this.sale.discount == ''){
         this.sale.discount = 0;
        this.CalculTotal();
      }else {
        this.CalculTotal();
      }
    },
    
    toggleDiscountType() {
      // Toggle between '1' (percentage) and '2' (fixed)
      this.sale.discount_Method = this.sale.discount_Method === '1' ? '2' : '1';
      this.CalculTotal();
    },
    
    // Calculate discount amount for current sale (for display purposes)
    getCurrentSaleDiscountAmount() {
      try {
        const discountMethod = String(this.sale.discount_Method || '2'); // Default to fixed for backward compatibility
        const discountValue = Number(this.sale.discount || 0);
        const subtotal = this.total || 0;
        
        if (discountMethod === '1') {
          // Percentage discount on subtotal
          const percentAmount = parseFloat((subtotal * (discountValue / 100)).toFixed(this.priceDecimals));
          // Points-based discount is always a fixed amount; add it for display
          const remainingAfterPercent = Math.max(subtotal - percentAmount, 0);
          const pointsAmount = parseFloat(
            Math.min(Number(this.discount_from_points || 0), remainingAfterPercent).toFixed(this.priceDecimals)
          );
          return percentAmount + pointsAmount;
        } else {
          // Fixed discount: apply both manual discount and points discount separately
          const manualDiscount = parseFloat(Math.min(discountValue, subtotal).toFixed(this.priceDecimals));
          const remainingAfterManual = Math.max(subtotal - manualDiscount, 0);
          const pointsDiscount = parseFloat(
            Math.min(Number(this.discount_from_points || 0), remainingAfterManual).toFixed(this.priceDecimals)
          );
          return manualDiscount + pointsDiscount;
        }
      } catch (e) {
        return Number(this.sale.discount || 0);
      }
    },

    keyup_Shipping() {
      if (isNaN(this.sale.shipping)) {
        this.sale.shipping = 0;
      } else if(this.sale.shipping == ''){
         this.sale.shipping = 0;
        this.CalculTotal();
      }else {
        this.CalculTotal();
      }
    },

    //---------------------------------Get Product Details ------------------------\\
    // Optional third argument (sourceProduct) is used primarily to avoid
    // per-click `/show_product_data` calls in ONLINE mode by reusing the
    // already-fetched backend rows from `pos/get_products_pos`. In offline
    // mode the existing cache behaviour is preserved.
    async Get_Product_Details(product_id, variant_id, sourceProduct = null) {
      const warehouseId = this.sale && this.sale.warehouse_id ? this.sale.warehouse_id : null;
      const applyDetail = (data) => {
        if (!data) return;
        this.product.discount           = data.discount;
        this.product.DiscountNet        = data.DiscountNet;
        this.product.discount_Method    = data.discount_method;
        this.product.product_id         = data.id;
        this.product.product_type       = data.product_type;
        this.product.name               = data.name;
        this.product.Net_price          = data.Net_price;
        this.product.Total_price        = data.Total_price;
        this.product.Unit_price         = data.Unit_price;
        this.product.Unit_price_wholesale = data.Unit_price_wholesale;
        this.product.wholesale_Net_price   = data.wholesale_Net_price;
        this.product.min_price             = data.min_price || 0;
        this.product.retail_unit_price     = data.Unit_price;
        this.product.wholesale_unit_price  = data.Unit_price_wholesale;
        this.product.tier_prices           = data.tier_prices || {};
        // Phase 4 – W2-A: the product's own discount is not the cashier's (role limits).
        this.product.catalogue_discount        = data.discount;
        this.product.catalogue_discount_method = data.discount_method;
        this.product.price_type            = 'retail';
        this.product.taxe               = data.tax_price;
        this.product.tax_method         = data.tax_method;
        this.product.tax_percent        = data.tax_percent;
        this.product.unitSale           = data.unitSale;
        this.product.product_variant_id = variant_id;
        this.product.code               = data.code;
        this.product.fix_price          = data.fix_price;
        this.product.sale_unit_id       = data.sale_unit_id;
        this.product.is_imei            = data.is_imei;
        this.product.imei_number        = '';
        this.product.note               = '';
        this.product.serial_numbers     = [];
        this.product.is_batch_tracked   = !!data.is_batch_tracked;
        this.product.image              = data.image;

        // Multi-Pack Selling: carry packs + pre-select the default pack so the
        // cart line (cloned from this.product) can render the pack picker.
        this.product.packs              = Array.isArray(data.packs) ? data.packs : [];
        const _defPack                  = this.product.packs.find(p => p.is_default) || null;
        this.product.product_pack_id    = _defPack ? _defPack.id : null;
        this.product.pack_multiplier    = 1;
        this.product.pack_name          = _defPack ? _defPack.name : null;
        const _scanPackId = this.product.scan_pack_id;
        delete this.product.scan_pack_id;
        const _scanPack = _scanPackId ? this.product.packs.find(p => String(p.id) === String(_scanPackId) && !p.is_default) : null;
        if (_scanPack) {
          this.product.product_pack_id = _scanPack.id;
          this.product.pack_multiplier = Number(_scanPack.multiplier) || 1;
          this.product.pack_name       = _scanPack.name;
          this.product.quantity        = 1;
        }

        // Set current stock quantity from warehouse data (already adjusted for shadow stock if applied below)
        this.product.current = data.qte_sale || 0;
        this.product.fix_stock = data.qte || 0;
        
        // Ensure a valid default quantity when adding directly from the grid
        if (this.product.product_type === 'is_service') {
          this.product.quantity = 1;
        } else if (this.product.quantity === undefined || this.product.quantity === null || this.product.quantity <= 0) {
          this.product.quantity = this.product.current < 1 ? this.product.current : 1;
        }

        this.add_product(data.code);
        this.CalculTotal();
      };

      const reallyOffline = this.offlineSyncEnabled && ((!this.isOnline) || (typeof window !== 'undefined' && window.navigator && window.navigator.onLine === false));
      // Helper: build a detail object from a sourceProduct row that came
      // directly from the backend (get_products_pos). This is used in BOTH
      // online and offline modes, but in online mode we *only* use this and
      // do not read from any offline cache.
      const buildDetailFromSource = () => {
        const p = sourceProduct;
        if (!p || typeof p !== 'object') return null;

        const detail = {
          id: p.id,
          product_type: p.product_type,
          name: p.name,
          // Pricing fields – prefer Net_price, then Unit_price/price
          Net_price: p.Net_price != null ? p.Net_price : (p.Unit_price != null ? p.Unit_price : (p.price != null ? p.price : 0)),
          Unit_price: p.Unit_price != null ? p.Unit_price : (p.Net_price != null ? p.Net_price : (p.price != null ? p.price : 0)),
          Unit_price_wholesale: p.Unit_price_wholesale != null ? p.Unit_price_wholesale : (p.Unit_price != null ? p.Unit_price : (p.Net_price != null ? p.Net_price : 0)),
          wholesale_Net_price: p.wholesale_Net_price != null ? p.wholesale_Net_price : (p.Net_price != null ? p.Net_price : 0),
          min_price: p.min_price != null ? p.min_price : 0,
          // Discount & tax
          discount: p.discount != null ? p.discount : 0,
          DiscountNet: p.DiscountNet != null ? p.DiscountNet : 0,
          discount_method: p.discount_Method != null ? p.discount_Method : '2',
          tax_price: p.tax_price != null ? p.tax_price : 0,
          tax_method: p.tax_method != null ? p.tax_method : 1,
          tax_percent: p.tax_percent != null ? p.tax_percent : 0,
          // Units & codes
          unitSale: p.unitSale,
          code: p.code,
          sale_unit_id: p.sale_unit_id,
          // Stock
          qte_sale: p.qte_sale != null ? p.qte_sale : 0,
          qte: p.qte != null ? p.qte : 0,
          // Other flags
          fix_price: p.fix_price,
          is_imei: p.is_imei,
          serial_numbers: [],
          is_batch_tracked: !!p.is_batch_tracked,
          // Image: needed by the cart-row thumb so it can render the same
          // visual as the product card (with initials fallback when missing).
          image: p.image,
          // Multi-Pack Selling: available packs + selection (defaults = base unit).
          packs: Array.isArray(p.packs) ? p.packs : [],
          product_pack_id: null,
          pack_multiplier: 1,
          pack_name: null,
          retail_unit_price: p.Unit_price != null ? p.Unit_price : (p.Net_price != null ? p.Net_price : (p.price != null ? p.price : 0)),
          tier_prices: p.tier_prices || {},
        };

        // Ensure price fields (Net_price, taxe, Total_price) are consistent,
        // using the same logic as draft loading.
        try {
          const unitPrice = Number(detail.Unit_price || 0);
          const discountVal = Number(detail.discount || 0);
          const discountMethod = String(detail.discount_method || '2'); // 1: %, 2: fixed
          const taxPercent = Number(detail.tax_percent || 0);
          const taxMethod = String(detail.tax_method || '1'); // 1: Exclusive, 2: Inclusive

          if (!detail.DiscountNet && discountVal) {
            detail.DiscountNet =
              discountMethod === '2'
                ? discountVal
                : (unitPrice * (discountVal / 100));
          } else if (detail.DiscountNet == null) {
            detail.DiscountNet = 0;
          }

          if (!detail.Net_price || !detail.Total_price) {
            if (taxMethod === '1') {
              // Tax exclusive
              const net = unitPrice - detail.DiscountNet;
              const taxe = (unitPrice - detail.DiscountNet) * (taxPercent / 100);
              detail.Net_price = parseFloat(net.toFixed(this.priceDecimals));
              detail.taxe = parseFloat(taxe.toFixed(this.priceDecimals));
              detail.Total_price = parseFloat((net + taxe).toFixed(this.priceDecimals));
            } else {
              // Tax inclusive
              const taxe = (unitPrice - detail.DiscountNet) * (taxPercent / 100);
              const net = unitPrice - taxe - detail.DiscountNet;
              detail.taxe = parseFloat(taxe.toFixed(this.priceDecimals));
              detail.Net_price = parseFloat(net.toFixed(this.priceDecimals));
              detail.Total_price = parseFloat((net + taxe).toFixed(this.priceDecimals));
            }
          }
        } catch (e2) {}

        // Multi-Pack Selling: pre-select the default pack if present.
        const _defPack = (detail.packs || []).find(pk => pk.is_default) || null;
        if (_defPack) {
          detail.product_pack_id = _defPack.id;
          detail.pack_name = _defPack.name;
        }

        return detail;
      };

      // Helper function to load from OFFLINE cache first, then fall back to
      // sourceProduct. This is used only when reallyOffline is true so that
      // existing offline behaviour remains unchanged.
      const loadFromOfflineCacheOrSource = async () => {
        try {
          if (Util && Util.offlinePos && Util.offlinePos.getProductDetail) {
            const cached = Util.offlinePos.getProductDetail(warehouseId, product_id, variant_id);
            if (cached) {
              const detail = { ...cached };
              if (reallyOffline) {
                try {
                  if (Util && Util.shadowStock && Util.shadowStock.getAvailableQuantity && warehouseId && product_id) {
                    const baseQte = detail.qte_sale || 0;
                    detail.qte_sale = await Util.shadowStock.getAvailableQuantity(warehouseId, product_id, variant_id, baseQte);
                  }
                } catch (e2) {}
              }
              applyDetail(detail);
              NProgress.done();
              return true;
            }
          }
        } catch (e) {}

        const detailFromSource = buildDetailFromSource();
        if (detailFromSource) {
          applyDetail(detailFromSource);
          NProgress.done();
          return true;
        }

        return false;
      };

      // OFFLINE MODE: keep existing behaviour – use offline cache and
      // sourceProduct, never call the backend.
      if (reallyOffline) {
        const loaded = await loadFromOfflineCacheOrSource();
        if (!loaded) {
          this.makeToast("danger", this.$t("InvalidData"), this.$t("Failed"));
          NProgress.done();
        }
        return Promise.resolve();
      }

      // ONLINE MODE: product data should come directly from the backend and
      // not from any offline cache. We therefore ignore `offlinePos` here and
      // use only:
      //   1) The preloaded backend rows (sourceProduct from get_products_pos)
      //   2) As a fallback, a direct `/show_product_data` request for this
      //      specific product.
      const fromSourceOnline = buildDetailFromSource();
      if (fromSourceOnline) {
        applyDetail(fromSourceOnline);
        NProgress.done();
        return Promise.resolve();
      }

      // Fallback: direct backend call for this product when, for some reason,
      // we did not receive a usable sourceProduct row.
      return axios
        .get("/show_product_data/" + product_id + "/" + variant_id + "/" + warehouseId)
        .then(async response => {
          const detail = response.data;
          applyDetail(detail);
          // Cache for offline usage (writing cache is fine; online paths do
          // not read from it).
          try {
            if (Util && Util.offlinePos && Util.offlinePos.cacheProductDetail) {
              Util.offlinePos.cacheProductDetail(warehouseId, product_id, variant_id, detail);
            }
          } catch (e) {}
          NProgress.done();
        })
        .catch(() => {
          this.makeToast("danger", this.$t("InvalidData"), this.$t("Failed"));
          NProgress.done();
        });
    },

    add_product(code) {
      // Play sound only if barcode scanning sound is enabled
      if (this.pos_settings.barcode_scanning_sound) {
        try { const p = this.audio.play(); if (p && p.catch) p.catch(() => {}); } catch (e) {}
      }
      // 1) If product already exists in the list (ignore price_type), merge and just increase quantity
      const hasProductIds = this.product.product_id !== undefined && this.product.product_id !== null;
      const targetVariantId = (this.product.product_variant_id === undefined || this.product.product_variant_id === null)
        ? null
        : this.product.product_variant_id;
      const targetPack = this.packKeyOf(this.product);
      const existingIndex = this.details.findIndex(d => {
        const dVariant = (d.product_variant_id === undefined || d.product_variant_id === null) ? null : d.product_variant_id;
        const rowHasId = d.product_id !== undefined && d.product_id !== null;
        // Prefer strict match by ids when both sides have ids
        // A carton line and a piece line of the same item stay separate lines.
        if (this.packKeyOf(d) !== targetPack) return false;
        if (hasProductIds && rowHasId) {
          return (d.product_id === this.product.product_id) && (dVariant === targetVariantId) && (d.sale_unit_id === this.product.sale_unit_id);
        }
        // Fallback to matching by code + unit when ids are not available
        return (d.code === this.product.code) && (d.sale_unit_id === this.product.sale_unit_id);
      });

      if (existingIndex !== -1) {
        const row = this.details[existingIndex];
        const addQty = (typeof this.product.quantity === 'number' && this.product.quantity > 0) ? this.product.quantity : 1;
        if (row.product_type !== 'is_service') {
          const desiredQty = row.quantity + addQty;
          const _mult = Number(row.pack_multiplier) || 1;
          // Stock guard skipped when overselling is allowed: cart can grow past available stock.
          // For packs the guard is in base units: desiredQty × pack_multiplier.
          if (!this.isOversellingAllowed && desiredQty * _mult > row.current) {
            this.makeToast("warning", this.$t("LowStock"), this.$t("Warning"));
            row.quantity = _mult > 1 ? Math.floor(row.current / _mult) : row.current;
          } else {
            row.quantity = desiredQty;
          }
        } else {
          row.quantity = row.quantity + addQty;
        }
        this.CalculTotal();
        this.$forceUpdate();
        setTimeout(() => { this.load_product = true; }, 300);
        return;
      }

      // 2) No existing row → create a new one
      if (this.details.length > 0) {
        this.order_detail_id();
      } else if (this.details.length === 0) {
        this.product.detail_id = 1;
      }
      // initialize price type fields before pushing
      if (!this.product.price_type) {
        this.product.price_type = 'retail';
      }
      if (!this.product.retail_unit_price) {
        this.product.retail_unit_price = this.product.Unit_price;
      }
      if (!this.product.wholesale_unit_price) {
        this.product.wholesale_unit_price = this.product.Unit_price_wholesale;
      }

      // push a cloned object to avoid accidental reference sharing
      const newItem = JSON.parse(JSON.stringify(this.product));
      if (!newItem.price_type) newItem.price_type = 'retail';
      // ensure reactivity for newly-added prop on some browsers
      this.$set(newItem, 'price_type', newItem.price_type || 'retail');
      // Apply min_price on add: ensure Net_price >= min_price by adjusting Unit_price if required
      try {
        const min = Number(newItem.min_price || 0);
        const taxMethod = String(newItem.tax_method || '1');
        const discountMethod = String(newItem.discount_Method || '2');
        const discountVal = Number(newItem.discount || 0);
        const taxRate = Number(newItem.tax_percent || 0) / 100;
        const currentNet = Number(newItem.Net_price || 0);
        if (min > 0 && currentNet < min) {
          let unitPriceCandidate = Number(newItem.Unit_price || 0);
          if (taxMethod === '1') {
            if (discountMethod === '1') {
              const denom = 1 - (discountVal / 100);
              unitPriceCandidate = denom > 0 ? (min / denom) : min;
            } else {
              unitPriceCandidate = min + discountVal;
            }
            const discountNet = (discountMethod === '1') ? (unitPriceCandidate * (discountVal / 100)) : discountVal;
            const net = unitPriceCandidate - discountNet;
            const tax = (unitPriceCandidate - discountNet) * taxRate;
            newItem.Unit_price = parseFloat(unitPriceCandidate.toFixed(this.priceDecimals));
            newItem.DiscountNet = parseFloat(discountNet.toFixed(this.priceDecimals));
            newItem.Net_price = parseFloat(net.toFixed(this.priceDecimals));
            newItem.taxe = parseFloat(tax.toFixed(this.priceDecimals));
            newItem.Total_price = parseFloat((net + tax).toFixed(this.priceDecimals));
          } else {
            if (discountMethod === '1') {
              const denom = (1 - (discountVal / 100)) * (1 - taxRate);
              unitPriceCandidate = denom > 0 ? (min / denom) : min;
            } else {
              const denom = (1 - taxRate);
              unitPriceCandidate = (denom > 0 ? (min / denom) : min) + discountVal;
            }
            const discountNet = (discountMethod === '1') ? (unitPriceCandidate * (discountVal / 100)) : discountVal;
            const taxBase = unitPriceCandidate - discountNet;
            const tax = taxBase * taxRate;
            const net = taxBase - tax;
            newItem.Unit_price = parseFloat(unitPriceCandidate.toFixed(this.priceDecimals));
            newItem.DiscountNet = parseFloat(discountNet.toFixed(this.priceDecimals));
            newItem.taxe = parseFloat(tax.toFixed(this.priceDecimals));
            newItem.Net_price = parseFloat(net.toFixed(this.priceDecimals));
            newItem.Total_price = parseFloat((net + tax).toFixed(this.priceDecimals));
          }
          if (newItem.price_type === 'wholesale') {
            newItem.wholesale_unit_price = newItem.Unit_price;
          } else {
            newItem.retail_unit_price = newItem.Unit_price;
          }
        }
      } catch(e) {}
      this.applyTierToLine(newItem); // Phase 4 – W2-A: customer price tier
      this.details.unshift(newItem);
      // Scanned box / carton: its fixed pack price and the per-pack stock guard.
      if (this.packKeyOf(newItem) !== null) this.onChangePack(this.details[0]);
      setTimeout(() => {
        this.load_product = true;
      }, 300);
      // Serial / IMEI numbers are selected inline in the cart (serial panel).
      // Pharmacy: fetch available batches for the just-added line if it's batch-tracked.
      if (newItem.is_batch_tracked) {
        const last = this.details[0];
        if (last) {
          this.fetch_batches_for_detail(last);
        }
      }
    },

    order_detail_id() {
      let id = 0;
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id > id) {
          id = this.details[i].detail_id;
        }
      }
      this.product.detail_id = id + 1;
    },

    increment_qty_scanner(code) {
      // Play sound only if barcode scanning sound is enabled
      if (this.pos_settings.barcode_scanning_sound) {
        try { const p = this.audio.play(); if (p && p.catch) p.catch(() => {}); } catch (e) {}
      }
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].code === code) {
          if (!this.isOversellingAllowed && this.details[i].product_type !== 'is_service' && (this.details[i].quantity + 1) * (Number(this.details[i].pack_multiplier) || 1) > this.details[i].current) {
            this.makeToast("warning", this.$t("LowStock"), this.$t("Warning"));
          } else {
            this.details[i].quantity++;
          }
        }
      }
      this.CalculTotal();
      this.$forceUpdate();

      NProgress.done();
      setTimeout(() => {
        this.load_product = true;
      }, 300);
    },

    increment(id) {
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id == id) {
          if (!this.isOversellingAllowed && this.details[i].product_type !== 'is_service' && (this.details[i].quantity + 1) * (Number(this.details[i].pack_multiplier) || 1) > this.details[i].current) {
            this.makeToast("warning", this.$t("LowStock"), this.$t("Warning"));
          } else {
            this.details[i].quantity++;
          }
        }
      }
      this.CalculTotal();
      this.$forceUpdate();
    },

    handleProductClick(product) {
      // Out-of-stock guard skipped when overselling is allowed.
      if (!product) return;
      if (!this.isOversellingAllowed && product.product_type !== 'is_service' && product.qte_sale <= 0) return;
      // Use composite key for variants to avoid overlay conflicting across variants
      const key = product.product_variant_id ? (product.id + '-' + product.product_variant_id) : product.id;
      this.uiLoadingProductId = key;
      this.Get_Product_Details(product.id, product.product_variant_id, product)
        .catch(() => {})
        .finally(() => {
          // Clear only if still the same key (guard against fast double clicks)
          if (this.uiLoadingProductId === key) this.uiLoadingProductId = null;
          this.focusCatalogSearch();
        });
    },

    decrement(detail, id) {
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id == id) {
          // Prevent quantity from going negative, but allow zero and fractional quantities
          if (detail.quantity - 1 < 0) {
            this.makeToast("warning", this.$t("MinimumQuantity"), this.$t("Warning"));
          } else {
            this.details[i].quantity--;
          }
        }
      }
      this.CalculTotal();
      this.$forceUpdate();
    },

    Verified_Qty(detail, id) {
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id === id) {
          const qty = parseFloat(detail.quantity);

          // If empty or not a number, fall back to 1 without warning
          if (isNaN(qty) || detail.quantity === null || detail.quantity === '') {
            this.details[i].quantity = 1;
          // Enforce only that quantity must not be negative (zero is allowed)
          } else if (qty < 0) {
            this.makeToast("warning", this.$t("MinimumQuantity"), this.$t("Warning"));
            this.details[i].quantity = 1;
          // Stock cap skipped when overselling is allowed. For packs the cap is
          // in base units: quantity × pack_multiplier must fit available stock.
          } else if (!this.isOversellingAllowed && this.details[i].product_type !== 'is_service' && qty * (Number(detail.pack_multiplier) || 1) > detail.current) {
            this.makeToast("warning", this.$t("LowStock"), this.$t("Warning"));
            const _mult = Number(detail.pack_multiplier) || 1;
            this.details[i].quantity = _mult > 1 ? Math.floor(detail.current / _mult) : detail.current;
          } else {
            this.details[i].quantity = qty;
          }
        }
      }
      this.$forceUpdate();
      this.CalculTotal();
    },

    delete_Product_Detail(id) {
      for (var i = 0; i < this.details.length; i++) {
        if (id === this.details[i].detail_id) {
          this.details.splice(i, 1);
          this.CalculTotal();
          try { this._cd_queue_broadcast && this._cd_queue_broadcast(); } catch(e) {}
        }
      }
    },

    // Line edit: Modal_Updat_Detail / submit_Update_Detail / Update_Detail live
    // further down (an older, never-used copy of the first two was removed).

    // Toggle between retail and wholesale price baselines and recompute amounts
    onChangePriceType(detail){
      // Phase 4 – W2-A: a tier-priced line changes price only with the price-edit permission.
      if (detail.tier_applied && this.clientTier) {
        if (!(this.currentUserPermissions && this.currentUserPermissions.includes('edit_product_sale'))) {
          detail.price_type = detail.tier_price_type || 'retail';
          this.applyTierToLine(detail);
          this.makeToast('warning', this.$t('Tier_price_locked'), this.$t('Warning'));
          this.CalculTotal();
          return;
        }
        detail.tier_applied = false;
      }
      // Multi-Pack Selling: a non-default pack fixes the price, ignoring retail/wholesale.
      const _selPack = this.getSelectedPack(detail);
      if (_selPack && !_selPack.is_default) {
        this.applyPackPrice(detail);
        this.$forceUpdate();
        this.CalculTotal();
        return;
      }
      const isWholesale = detail.price_type === 'wholesale';
      const wholesaleBase = detail.wholesale_unit_price;
      const retailBase = detail.retail_unit_price;

      // 1) Apply selected baseline
      if (isWholesale) {
        detail.Unit_price = (wholesaleBase !== undefined && wholesaleBase !== null && wholesaleBase !== '') ? wholesaleBase : detail.Unit_price;
      } else {
        detail.Unit_price = (retailBase !== undefined && retailBase !== null && retailBase !== '') ? retailBase : detail.Unit_price;
      }

      // 2) Recompute derived values
      if (detail.discount_Method == "2") {
        detail.DiscountNet = detail.discount;
      } else {
        detail.DiscountNet = parseFloat((detail.Unit_price * detail.discount) / 100);
      }
      if (detail.tax_method == "1") {
        detail.Net_price = parseFloat(detail.Unit_price - detail.DiscountNet);
        detail.taxe = parseFloat((detail.tax_percent * (detail.Unit_price - detail.DiscountNet)) / 100);
        detail.Total_price = parseFloat(detail.Net_price + detail.taxe);
      } else {
        detail.taxe = parseFloat((detail.Unit_price - detail.DiscountNet) * (detail.tax_percent / 100));
        detail.Net_price = parseFloat(detail.Unit_price - detail.taxe - detail.DiscountNet);
        detail.Total_price = parseFloat(detail.Net_price + detail.taxe);
      }

      // 3) Enforce min price
      if ((detail.min_price || 0) > 0 && detail.Net_price < detail.min_price) {
        this.makeToast('warning', this.$t('Price_below_min_not_allowed'), this.$t('Warning'));
        // revert to retail
        detail.price_type = 'retail';
        detail.Unit_price = (retailBase !== undefined && retailBase !== null && retailBase !== '') ? retailBase : detail.Unit_price;
        // recompute again
        if (detail.discount_Method == "2") {
          detail.DiscountNet = detail.discount;
        } else {
          detail.DiscountNet = parseFloat((detail.Unit_price * detail.discount) / 100);
        }
        if (detail.tax_method == "1") {
          detail.Net_price = parseFloat(detail.Unit_price - detail.DiscountNet);
          detail.taxe = parseFloat((detail.tax_percent * (detail.Unit_price - detail.DiscountNet)) / 100);
          detail.Total_price = parseFloat(detail.Net_price + detail.taxe);
        } else {
          detail.taxe = parseFloat((detail.Unit_price - detail.DiscountNet) * (detail.tax_percent / 100));
          detail.Net_price = parseFloat(detail.Unit_price - detail.taxe - detail.DiscountNet);
          detail.Total_price = parseFloat(detail.Net_price + detail.taxe);
        }
      }

      // 4) Update baseline for the (final) selected type
      if (detail.price_type === 'wholesale') {
        detail.wholesale_unit_price = detail.Unit_price;
      } else {
        detail.retail_unit_price = detail.Unit_price;
      }

      this.$forceUpdate();
      this.CalculTotal();
    },

    //--------------------------- Multi-Pack Selling helpers ---------------------------\\
    /** The line's pack for merging: null for the default pack (one piece). */
    packKeyOf(detail){
      const pack = this.getSelectedPack(detail);
      return pack && !pack.is_default ? String(pack.id) : null;
    },

    getSelectedPack(detail){
      if (!detail || !detail.packs || !detail.product_pack_id) return null;
      return detail.packs.find(p => String(p.id) === String(detail.product_pack_id)) || null;
    },

    // Receipt: show the pack name as the line unit when a real pack (×>1) was
    // sold; otherwise fall back to the product's base sale unit.
    packLineUnit(d){
      return (d && d.pack_name && Number(d.pack_multiplier) > 1) ? d.pack_name : (d.unit_sale || '');
    },

    // Recompute a cart line's derived amounts from its current Unit_price.
    recomputePosLine(detail){
      if (detail.discount_Method == "2") {
        detail.DiscountNet = detail.discount;
      } else {
        detail.DiscountNet = parseFloat((detail.Unit_price * detail.discount) / 100);
      }
      if (detail.tax_method == "1") {
        detail.Net_price = parseFloat(detail.Unit_price - detail.DiscountNet);
        detail.taxe = parseFloat((detail.tax_percent * (detail.Unit_price - detail.DiscountNet)) / 100);
        detail.Total_price = parseFloat(detail.Net_price + detail.taxe);
      } else {
        detail.taxe = parseFloat((detail.Unit_price - detail.DiscountNet) * (detail.tax_percent / 100));
        detail.Net_price = parseFloat(detail.Unit_price - detail.taxe - detail.DiscountNet);
        detail.Total_price = parseFloat(detail.Net_price + detail.taxe);
      }
    },

    // Default pack restores the retail baseline; other packs use their fixed price.
    applyPackPrice(detail){
      const pack = this.getSelectedPack(detail);
      if (!pack || pack.is_default) {
        detail.product_pack_id = pack ? pack.id : null;
        detail.pack_multiplier = 1;
        detail.pack_name = pack ? pack.name : null;
        const retailBase = detail.retail_unit_price;
        if (retailBase !== undefined && retailBase !== null && retailBase !== '') {
          detail.Unit_price = retailBase;
        }
        this.recomputePosLine(detail);
        return;
      }
      detail.pack_multiplier = pack.multiplier;
      detail.pack_name = pack.name;
      detail.Unit_price = parseFloat(pack.price) || 0;
      this.recomputePosLine(detail);
    },

    onChangePack(detail){
      this.applyPackPrice(detail);
      // Stock guard: a pack consumes pack_multiplier base units per pack.
      if (!this.isOversellingAllowed && detail.product_type !== 'is_service') {
        const mult = Number(detail.pack_multiplier) || 1;
        const avail = Number(detail.current) || 0;
        if (mult > 1 && mult > avail) {
          // Not enough stock for even a single pack → revert to the default pack.
          this.makeToast('warning', this.$t('Pack_Stock_Insufficient') || 'Not enough stock for this pack', this.$t('Warning'));
          const def = (detail.packs || []).find(p => p.is_default) || null;
          detail.product_pack_id = def ? def.id : null;
          this.applyPackPrice(detail);
        } else if (mult > 1 && Number(detail.quantity) * mult > avail) {
          // Clamp quantity to the whole packs that fit in stock.
          detail.quantity = Math.floor(avail / mult);
          this.makeToast('warning', this.$t('LowStock'), this.$t('Warning'));
        }
      }
      this.$forceUpdate();
      this.CalculTotal();
    },

    // Ensure each rendered item always has a default price_type for binding
    ensurePriceType(detail){
      if (!detail) return;
      if (!detail.price_type) this.$set(detail, 'price_type', 'retail');
    },

    // ==================== RESET METHOD ====================
    async Reset_Pos() {
      // Track whether a category/brand filter was active BEFORE the reset so
      // we can decide whether a full product refetch is needed. The common
      // case (no filter) stays fast; only a filtered view requires a reload
      // so the cleared filter matches what is shown.
      const hadFilter = !!(this.category_id || this.brand_id);

      this.exchange = null;
      this.details = [];
      this.product = {};
      this.draft_sale_id = '';
      this.clientTier = null; // Phase 4 – W2-A: the next sale starts with the walk-in customer (no tier)
      this.salesAgentId = null;
      this.paymentLines = [
        {
          amount: 0,
          payment_method_id: '2',
        }
      ];

      this.selectedAccount = null;
      this.globalPaymentNote = '';

      this.savedPaymentMethods= [],
      this.hasSavedPaymentMethod= false,
      this.useSavedPaymentMethod= false,
      this.selectedCard=null,
      this.card_id='',
      this.is_new_credit_card= false,
      this.submit_showing_credit_card= false,

      this.sale.tax_rate = this.default_tax;
      this.sale.TaxNet = 0;
      this.sale.shipping = 0;
      this.sale.discount = 0;
      this.sale.discount_Method = '2'; // Reset to fixed (default)
      this.sale.notes = '';
      this.GrandTotal = 0;
      this.total = 0;
      this.category_id = "";
      this.brand_id = "";
      
      this.selectedClientPoints = 0;
      this.points_to_convert = 0;
      this.used_points = 0;
      this.discount_from_points = 0;
      this.clientIsEligible = false;
      this.pointsConverted = false;

      // Clear promotion state for the next sale.
      this.promotionDiscount = 0;
      this.appliedPromotions = [];
      this.promotionCode = "";
      this.promotionCodeStatus = null;
      this.promotionCodeMessage = "";
      try { this._cd_emit && this._cd_emit({ currency: (this.currentUser && this.currentUser.currency) || '', details: [], discount: 0, TaxNet: 0, GrandTotal: 0 }, true); } catch(e) {}
      
      // Next sale: the walk-in customer from the settings (was always id 1,
      // and when id 1 was missing the previous customer stayed selected).
      // onClientSelected also resets the credit limit and loads the tier.
      const walkInId = this.default_client_id || 1;
      const walkIn = this.clients.find(c => String(c.id) === String(walkInId));
      if (walkIn) {
        await this.onClientSelected(walkIn.id);
      } else {
        await this.onClientSelected(null);
      }

      this.focusCatalogSearch();

      // NOTE: We intentionally avoid the previous blanket re-fetch of the
      // full products list here. Stock for the items just sold has already
      // been patched via applyStockUpdate() using the authoritative values
      // returned by the sale response, and the periodic delta-sync keeps
      // the rest of the catalog coherent across multiple cashiers. The
      // only case where a full refetch is still required is when a
      // category/brand filter was active — in that case we just cleared
      // those filters above and the displayed list must be re-queried
      // without a filter to match.
      if (hadFilter) {
        try { await this.getProducts(); } catch (e) {}
      }
    },

    // Put the cursor back in the scan/search box so the next barcode scan
    // lands there. Desktop (fine pointer) only, unless forced, so tablets
    // don't pop the on-screen keyboard after every tap.
    focusCatalogSearch(force = false) {
      try {
        if (!force && !(window.matchMedia && window.matchMedia('(pointer: fine)').matches)) return;
        // After a sale the payment modal is still closing: wait for it (up to ~2 s).
        const tryFocus = (left) => {
          if (document.body.classList.contains('modal-open')) {
            if (left > 0) setTimeout(() => tryFocus(left - 1), 250);
            return;
          }
          const el = this.$refs.catalogSearch;
          const active = document.activeElement;
          const busy = active && active !== el && active !== document.body
            && /^(INPUT|TEXTAREA|SELECT)$/.test(active.tagName);
          if (el && el.offsetParent !== null && active !== el && !busy) el.focus();
        };
        this.$nextTick(() => tryFocus(8));
      } catch (e) {}
    },

    // ==================== SEARCH METHODS ====================
    clearCatalogSearch() {
      this.search_input = '';
      this.search();
      this.$refs.catalogSearch?.focus();
    },

    search(submit = false) {
      clearTimeout(this.timer);
      this.catalogSearchComplete = false;
      this.product_filter = [];
      const term = this.normalizeDigits(this.search_input.trim().toLowerCase());
      if (term.length < 2) return;
      if (!this.sale.warehouse_id) {
        if (submit) this.makeToast('warning', this.$t('SelectWarehouse'), this.$t('Warning'));
        return;
      }
      if (submit) {
        this.searchCatalog(term, true);
      } else {
        this.timer = setTimeout(() => this.searchCatalog(term, false), 300);
      }
    },

    searchCatalog(term, submit) {
      const available = this.products_pos.filter(product =>
        this.productFitsVehicle(product) &&
        (product.product_type === 'is_service' || this.isOversellingAllowed || Number(product.qte_sale) > 0)
      );
      // Multi-Pack Selling: a box / carton barcode adds that pack, not one piece.
      const packHit = this.findPackByBarcode(available, term);
      if (packHit) {
        this.addScannedProduct(packHit.product, null, packHit.pack);
        return;
      }
      const matches = available.filter(product => this.catalogSearchFields(product).some(field => field.includes(term)));
      const exact = matches.filter(product => this.catalogSearchFields(product).slice(0, 2).includes(term));
      if (exact.length === 1) {
        this.addScannedProduct(exact[0]);
        return;
      }
      if (submit && matches.length === 1) {
        this.addScannedProduct(matches[0]);
        return;
      }
      if (!matches.length && /^\d{13}$/.test(term) && this.addWeightedBarcode(term, available)) return;
      this.product_filter = matches;
      this.catalogSearchComplete = true;
    },

    // Arabic-Indic / Persian digits (٠١٢ / ۰۱۲) → 0-9: an Arabic keypad on a
    // tablet types them, while codes, barcodes and phones are stored in 0-9.
    normalizeDigits(value) {
      return String(value ?? '').replace(/[\u0660-\u0669\u06F0-\u06F9]/g, ch => String((ch.charCodeAt(0) & 0xF) % 10));
    },

    catalogSearchFields(product) {
      return [product.code, product.barcode, product.name].map(field => String(field ?? '').toLowerCase());
    },

    addScannedProduct(product, weight = null, pack = null) {
      if (this.pos_settings.barcode_scanning_sound) this.audio.play().catch(() => {});
      this.Check_Product_Exist(product, product.id, weight, pack);
    },

    /** The (product, pack) whose pack barcode is exactly the scanned term. */
    findPackByBarcode(list, term) {
      for (const product of list) {
        for (const pack of (product.packs || [])) {
          if (!pack.is_default && pack.barcode && String(pack.barcode).trim().toLowerCase() === term) {
            return { product, pack };
          }
        }
      }
      return null;
    },

    addWeightedBarcode(barcode, available) {
      const product = available.find(entry => String(entry.code) === barcode.slice(0, 7));
      if (!product) return false;
      const requested = Number(barcode.slice(7, 12)) / 1000;
      const weight = this.isOversellingAllowed ? requested : Math.min(requested, Number(product.qte_sale));
      if (!(weight > 0)) return false;
      if (weight < requested) this.makeToast('warning', this.$t('LowStock'), this.$t('Warning'));
      this.addScannedProduct(product, weight);
      return true;
    },

    Check_Product_Exist(product, id, weight = null, pack = null) {
      // Vehicle Fitment purchase guard: incompatible parts cannot be added.
      if (product && !this.productFitsVehicle(product)) {
        this.makeToast(
          'warning',
          this.tf('DoesNotFitVehicle', 'This part does not fit the selected vehicle.'),
          this.$t('Warning')
        );
        return;
      }
      if(this.load_product){
        this.load_product = false;
        NProgress.start();
        NProgress.set(0.1);
        this.product = {};
        // A scanned pack barcode: the line starts on that pack (applyDetail).
        if (pack) this.product.scan_pack_id = pack.id;

        if( product.product_type == 'is_service'){
          this.product.quantity = 1;

        }else{

          this.product.current = product.qte_sale;
          this.product.fix_stock = product.qte;

          if (weight !== null) {
            this.product.quantity = weight;
          } else {
            this.product.quantity = product.qte_sale < 1 ? product.qte_sale : 1;
          }

        }
        this.Get_Product_Details(id, product.product_variant_id, product);

        NProgress.done();
        this.search_input= '';
        this.product_filter = [];

      }else{
          this.makeToast(
            "warning",
            this.$t("Please_wait_until_the_product_is_loaded"),
            this.$t("Warning")
          );
      }
    },

    Products_by_Category(id) {
      this.category_id = id;
      this.getProducts();
    },

    Products_by_Brands(id) {
      this.brand_id = id;
      this.getProducts();
    },

    getAllCategory() {
      this.category_id = "";
      this.search_category = '';
      this.getProducts();
    },

    GetAllBrands() {
      this.brand_id = "";
      this.search_brand = '';
      this.getProducts(1);
    },

    // ==================== DRAFT SALES METHODS (from old_pos) ====================
    Show_Draft_Sales() {
      if (this._draftsOpening) return;
      this._draftsOpening = true;
      this.draft_sales_page = 1;
      Promise.resolve(this.get_Draft_Sales(1))
        .catch(() => {})
        .finally(() => {
          this._draftsOpening = false;
          this.$bvModal.show("show_draft_sales");
        });
    },

    onPageChangeDraftSales(page) {
      this.draft_sales_page = page;
      this.get_Draft_Sales(page);
    },

    get_Draft_Sales(page) {
      NProgress.start();
      NProgress.set(0.1);
      return axios
        .get(
          "get_draft_sales?page=" +
            page +
            "&limit=" +
            this.limit
        )
        .then(response => {
          this.draft_sales = response.data.draft_sales;
          this.totalRows_draft_sales = response.data.totalRows;
          
          // If current page is empty but we have data and we're not on page 1, go to previous page
          if (this.draft_sales.length === 0 && this.totalRows_draft_sales > 0 && page > 1) {
            this.draft_sales_page = page - 1;
            return this.get_Draft_Sales(this.draft_sales_page);
          }
          
          NProgress.done();
        })
        .catch(() => {
          NProgress.done();
        });
    },

    // Load a draft sale into the current POS view without navigating
    loadDraftSale(id) {
      this.openingDraftId = id;
      // If this draft is already loaded, do nothing (do not update on open)
      if (this.draft_sale_id && String(this.draft_sale_id) === String(id)) {
        this.openingDraftId = null;
        return;
      }

      NProgress.start();
      NProgress.set(0.1);
      axios
        .get(`pos/data_draft_convert_sale/${id}`)
        .then(response => {
          this.draft_sale_id = id;
          const data = response.data || {};

          // Basic references (keep layout/logic unchanged; just inject data)
          if (Array.isArray(data.clients)) this.clients = data.clients;
          if (Array.isArray(data.accounts)) this.accounts = data.accounts;
          if (Array.isArray(data.warehouses)) this.warehouses = data.warehouses;
          if (Array.isArray(data.categories)) this.categories = data.categories;
          if (Array.isArray(data.brands)) this.brands = data.brands;
          if (Array.isArray(data.payment_methods)) this.payment_methods = data.payment_methods;
          if (data.default_account_id !== undefined) this.default_account_id = data.default_account_id ?? null;
          if (data.default_payment_method_id !== undefined) this.default_payment_method_id = data.default_payment_method_id ?? null;

          // Customer & loyalty
          this.selectedClientId = data.client_id || (data.sale && data.sale.client_id) || this.selectedClientId;
          this.salesAgentId = data.sales_agent_id || (data.sale && data.sale.sales_agent_id) || null;
          this.client_name = data.client_name || this.client_name;
          this.clientIsEligible = data.default_client_eligible === true || data.default_client_eligible === 1;
          this.selectedClientPoints = this.clientIsEligible ? parseFloat(data.default_client_points || 0) : 0;
          if (typeof data.point_to_amount_rate !== 'undefined') {
            this.point_to_amount_rate = data.point_to_amount_rate;
          }

          // Sale-level fields
          const saleData = data.sale || {};
          const previousWarehouse = this.sale.warehouse_id;
          const draftWarehouse = (data.warehouse_id !== undefined && data.warehouse_id !== null)
            ? data.warehouse_id
            : (saleData.warehouse_id || this.sale.warehouse_id);
          const warehouseChanged = String(draftWarehouse) !== String(previousWarehouse);
          // The warehouse watcher clears the cart on a warehouse change; it
          // runs after this handler and would wipe the draft's lines.
          this._draftWarehouseLoad = warehouseChanged ? draftWarehouse : null;
          this.sale.warehouse_id = draftWarehouse;
          this.sale.tax_rate = saleData.tax_rate || 0;
          this.sale.TaxNet = saleData.TaxNet || 0;
          this.sale.discount = saleData.discount || 0;
          // Backward compatibility: default to fixed ('2') if discount_Method is not present
          this.sale.discount_Method = saleData.discount_Method || '2';
          this.sale.shipping = saleData.shipping || 0;
          this.sale.notes = saleData.notes || '';

          // Map draft details to POS details shape (ensuring fields required by POS)
          const incoming = Array.isArray(data.details) ? data.details : [];
          const mapped = incoming.map((it, idx) => {
            const d = { ...it };
            if (d.detail_id === undefined || d.detail_id === null) d.detail_id = idx + 1;
            if (!d.price_type) d.price_type = 'retail';
            // Multi-Pack Selling: safe defaults so legacy drafts behave as base unit.
            if (!Array.isArray(d.packs)) d.packs = [];
            if (d.product_pack_id === undefined) d.product_pack_id = null;
            if (d.pack_multiplier === undefined || d.pack_multiplier === null) d.pack_multiplier = 1;
            if (d.pack_name === undefined) d.pack_name = null;
            if (d.retail_unit_price === undefined) d.retail_unit_price = d.Unit_price;
            if (d.wholesale_unit_price === undefined) d.wholesale_unit_price = (d.Unit_price_wholesale !== undefined ? d.Unit_price_wholesale : d.Unit_price);
            if (d.min_price === undefined) d.min_price = 0;
            // Phase 4 – W2-A: the saved price may already be a tier price and the
            // real retail base is unknown here, so tiers never re-price draft lines.
            d.tier_skip = true;
            if (d.current === undefined || d.current === null) d.current = (d.fix_stock !== undefined ? d.fix_stock : d.quantity);
            if (d.fix_stock === undefined || d.fix_stock === null) d.fix_stock = d.current;

            const unitPrice = Number(d.Unit_price || 0);
            const discountVal = Number(d.discount || 0);
            const discountMethod = String(d.discount_Method || '2'); // 1: %, 2: fixed
            const taxPercent = Number(d.tax_percent || 0);
            const taxMethod = String(d.tax_method || '1'); // 1: Exclusive, 2: Inclusive

            if (typeof d.DiscountNet === 'undefined') {
              d.DiscountNet = discountMethod === '2' ? discountVal : (unitPrice * (discountVal / 100));
            }

            if (taxMethod === '1') {
              d.Net_price = parseFloat((unitPrice - d.DiscountNet).toFixed(this.priceDecimals));
              d.taxe = parseFloat((((unitPrice - d.DiscountNet) * taxPercent) / 100).toFixed(this.priceDecimals));
              d.Total_price = parseFloat((d.Net_price + d.taxe).toFixed(this.priceDecimals));
            } else {
              d.taxe = parseFloat(((unitPrice - d.DiscountNet) * (taxPercent / 100)).toFixed(this.priceDecimals));
              d.Net_price = parseFloat((unitPrice - d.taxe - d.DiscountNet).toFixed(this.priceDecimals));
              d.Total_price = parseFloat((d.Net_price + d.taxe).toFixed(this.priceDecimals));
            }
            return d;
          });
          this.details = mapped;

          // Totals
          this.GrandTotal = Number(data.GrandTotal || 0);
          this.CalculTotal();

          // Phase 4 – W2-A: the draft's customer tier applies to items added from now on.
          this.clientTier = null;
          if (this.selectedClientId) {
            axios.get(`customer-tiers/client/${this.selectedClientId}`, { params: { warehouse_id: this.sale.warehouse_id || undefined } })
              .then(r => { this.clientTier = (r.data && r.data.tier) || null; })
              .catch(() => { this.clientTier = null; });
          }

          // Another warehouse: reload its catalogue (unfiltered, so scanning
          // finds every item). Same warehouse: the lists are current already
          // (sale responses and the 30s delta sync keep stock fresh).
          if (this.sale.warehouse_id && warehouseChanged) {
            this.category_id = '';
            this.brand_id = '';
            this.getProducts();
          }
          // Credit limit / balance of the draft's customer (used by the payment check).
          this.refreshClientBrief(this.selectedClientId);

          // Close draft list modal
          try { this.$bvModal.hide('show_draft_sales'); } catch (e) {}

          NProgress.done();
        })
        .catch(() => {
          NProgress.done();
        })
        .finally(() => {
          this.openingDraftId = null;
        });
    },

    Remove_Draft_Sale(id) {
      this.$swal({
        title: this.$t("Delete_Title"),
        text: this.$t("Delete_Text"),
        type: "warning",
        showCancelButton: true,
        confirmButtonColor: "#3085d6",
        cancelButtonColor: "#d33",
        cancelButtonText: this.$t("Delete_cancelButtonText"),
        confirmButtonText: this.$t("Delete_confirmButtonText")
      }).then(result => {
        if (result.value) {
          NProgress.start();
          NProgress.set(0.1);
          axios
            .delete("remove_draft_sale/" + id)
            .then(() => {
              this.$swal(
                this.$t("Delete_Deleted"),
                this.$t("Deleted_in_successfully"),
                "success"
              );
              Fire.$emit("event_delete_draft_sale");
            })
            .catch(() => {
              setTimeout(() => NProgress.done(), 500);
              this.$swal(
                this.$t("Delete_Failed"),
                this.$t("Delete_Therewassomethingwronge"),
                "warning"
              );
            });
        }
      });
    },

    updateParams(newProps) {
      this.serverParams = Object.assign({}, this.serverParams, newProps);
    },
    onPageChange({ currentPage }) {
      if (this.serverParams.page !== currentPage) {
        this.updateParams({ page: currentPage });
        this.get_Draft_Sales(currentPage);
      }
    },
    onPerPageChange({ currentPerPage }) {
      if (this.limit !== currentPerPage) {
        this.limit = currentPerPage;
        this.updateParams({ page: 1, perPage: currentPerPage });
        this.get_Draft_Sales(1);
      }
    },

    getProducts() {
      this.productsLoading = true;
      NProgress.start();
      NProgress.set(0.1);
      // The grid follows the category/brand filter, but the scan/search list
      // (products_pos) and the offline snapshot must hold the whole catalogue
      // of the warehouse: with a filter on, scanning an item of another
      // category used to say "no matching product". Only the latest response
      // of each kind is applied, so a slow earlier answer can't overwrite a
      // newer one.
      const filtered = !!(this.category_id || this.brand_id);
      const warehouseId = this.sale.warehouse_id;
      const gridSeq = this._gridReqSeq = (this._gridReqSeq || 0) + 1;
      const scanSeq = filtered ? null : (this._scanReqSeq = (this._scanReqSeq || 0) + 1);
      return axios
        .get(
          "pos/get_products_pos" +
            "?category_id=" +
            this.category_id +
            "&brand_id=" +
            this.brand_id +
            "&warehouse_id=" +
            this.sale.warehouse_id +
            "&stock=" + 1 +
            "&product_service=" + 1 +
            "&product_combo=" + 1
        )
        .then(response => {
          const rawProducts = Array.isArray(response.data.products) ? response.data.products : [];
          const sameWarehouse = String(warehouseId) === String(this.sale.warehouse_id);
          const applyGrid = gridSeq === this._gridReqSeq && sameWarehouse;
          const applyScan = scanSeq !== null && scanSeq === this._scanReqSeq && sameWarehouse;
          if (!applyGrid && !applyScan) return;
          if (applyGrid) {
            // Always show real backend stock in online mode;
            // only apply shadow stock adjustments when we are offline.
            this.products = rawProducts.map(p => ({ ...p }));
            this.product_totalRows = response.data.totalRows;
            this.Product_paginatePerPage();
          }
          if (!applyScan) {
            this.productsReady = true;
            NProgress.done();
            return;
          }
          // Use the same unified list for barcode scanning / quick search.
          this.products_pos = rawProducts.map(p => ({ ...p }));
          // Capture backend server time as the baseline for incremental delta
          // sync. If absent (older backend), fall back to null so delta sync
          // will stay disabled until the next successful call provides one.
          this.lastProductsSyncAt = response.data && response.data.server_time
            ? response.data.server_time
            : null;
          const reallyOffline = this.offlineSyncEnabled && ((!this.isOnline) || (typeof window !== 'undefined' && window.navigator && window.navigator.onLine === false));
          if (reallyOffline) {
            try {
              if (Util && Util.shadowStock && Util.shadowStock.applyToList && this.sale.warehouse_id) {
                Util.shadowStock.applyToList(this.sale.warehouse_id, this.products);
              }
            } catch (e) {}
          }
          this.productsReady = true;
          // Cache grid products for offline usage (per warehouse) using RAW server data
          try {
            if (Util && Util.offlinePos && Util.offlinePos.cacheWarehouseSnapshot && this.sale.warehouse_id) {
              Util.offlinePos.cacheWarehouseSnapshot(this.sale.warehouse_id, {
                products: rawProducts,
                products_pos: rawProducts,
                product_totalRows: rawProducts.length,
                lastLoadedPage: 1,
                category_id: '',
                brand_id: '',
                lastSyncAt: this.lastProductsSyncAt
              });
            }
          } catch (e) {}
          NProgress.done();
        })
        .catch(() => {
          // Offline/failed request: try to hydrate from cached snapshot
          try {
            if (Util && Util.offlinePos && Util.offlinePos.getWarehouseSnapshot && this.sale.warehouse_id) {
              const snap = Util.offlinePos.getWarehouseSnapshot(this.sale.warehouse_id);
              if (snap && Array.isArray(snap.products)) {
                const baseProducts = snap.products;
                this.products = baseProducts.map(p => ({ ...p }));
                // Hydrate scan/search list from cached unified products if available
                if (Array.isArray(snap.products_pos)) {
                  this.products_pos = snap.products_pos.map(p => ({ ...p }));
                } else {
                  this.products_pos = baseProducts.map(p => ({ ...p }));
                }
                this.product_totalRows = snap.product_totalRows || baseProducts.length;
                // Restore last delta-sync baseline so when we regain connectivity
                // we can resume incremental sync from where we left off instead
                // of re-fetching the whole catalog.
                this.lastProductsSyncAt = snap.lastSyncAt || null;
                this.Product_paginatePerPage();
                const reallyOffline = this.offlineSyncEnabled && ((!this.isOnline) || (typeof window !== 'undefined' && window.navigator && window.navigator.onLine === false));
                if (reallyOffline) {
                  // When truly offline, apply shadow stock on top of cached data
                  try {
                    if (Util && Util.shadowStock && Util.shadowStock.applyToList) {
                      Util.shadowStock.applyToList(this.sale.warehouse_id, this.products);
                    }
                  } catch (e2) {}
                }
              }
            }
          } catch (e) {}
          this.productsReady = true; // avoid blocking UI forever on error
          NProgress.done();
        })
        .finally(() => {
          this.productsLoading = false;
        });
    },

    // ==================== INCREMENTAL STOCK SYNC ====================
    // Patch in-memory product lists (and the offline snapshot) with stock
    // updates returned by the backend (either from a sale response or from
    // the delta-sync endpoint). Avoids re-downloading the full catalog after
    // every sale while still keeping stock coherent across multiple cashiers.
    applyStockUpdate(updates, serverTime) {
      const list = Array.isArray(updates) ? updates : [];
      let changed = 0;

      if (list.length) {
        const keyOf = (p) => {
          const v = p && p.product_variant_id != null ? p.product_variant_id : 'null';
          return (p && p.id != null ? p.id : '?') + ':' + v;
        };
        const indexBy = (arr) => {
          const m = new Map();
          if (Array.isArray(arr)) {
            for (let i = 0; i < arr.length; i++) {
              m.set(keyOf(arr[i]), i);
            }
          }
          return m;
        };

        const productsIdx = indexBy(this.products);
        const productsPosIdx = indexBy(this.products_pos);

        for (let i = 0; i < list.length; i++) {
          const u = list[i] || {};
          const key = (u.id != null ? u.id : '?') + ':' + (u.product_variant_id != null ? u.product_variant_id : 'null');
          const pi = productsIdx.get(key);
          if (pi != null && this.products[pi]) {
            this.$set(this.products[pi], 'qte', u.qte);
            this.$set(this.products[pi], 'qte_sale', u.qte_sale);
            changed++;
          }
          const ppi = productsPosIdx.get(key);
          if (ppi != null && this.products_pos[ppi]) {
            this.$set(this.products_pos[ppi], 'qte', u.qte);
            this.$set(this.products_pos[ppi], 'qte_sale', u.qte_sale);
          }
        }
      }

      if (serverTime) {
        this.lastProductsSyncAt = serverTime;
      }

      // Only rewrite the offline snapshot when something actually changed or
      // the baseline timestamp moved — the snapshot can be several MB on
      // larger catalogs so we avoid needless localStorage churn.
      if (changed > 0) {
        this.persistStockSnapshot();
      }
    },

    persistStockSnapshot() {
      try {
        if (Util && Util.offlinePos && Util.offlinePos.cacheWarehouseSnapshot && this.sale && this.sale.warehouse_id) {
          // The full scan list, never the category-filtered grid.
          Util.offlinePos.cacheWarehouseSnapshot(this.sale.warehouse_id, {
            products: this.products_pos,
            products_pos: this.products_pos,
            product_totalRows: this.products_pos.length,
            lastLoadedPage: 1,
            category_id: '',
            brand_id: '',
            lastSyncAt: this.lastProductsSyncAt
          });
        }
      } catch (e) {}
    },

    async syncProductsDelta() {
      // Lightweight polling: ask the backend for only the product_warehouse
      // rows that changed since our last sync, then patch them in-place.
      if (!this.isOnline) return;
      if (!this.sale || !this.sale.warehouse_id) return;
      if (!this.lastProductsSyncAt) return;
      if (this._deltaSyncing) return;
      this._deltaSyncing = true;
      try {
        const resp = await axios.get('pos/get_products_pos_changes', {
          params: {
            warehouse_id: this.sale.warehouse_id,
            since: this.lastProductsSyncAt
          }
        });
        const data = (resp && resp.data) || {};
        const updates = Array.isArray(data.products) ? data.products : [];
        const serverTime = data.server_time || null;
        this.applyStockUpdate(updates, serverTime);
      } catch (e) {
        // Transient network/server errors: keep current state and try again
        // on the next tick. Do not flip offline; handleOffline() owns that.
      } finally {
        this._deltaSyncing = false;
      }
    },

    // ==================== WAREHOUSE & CLIENT SELECTION ====================
    onCustomerDisplayScreenChange(value) {
      const screenId = value || '1';
      this.customer_display_screen_id = String(screenId);
      try {
        localStorage.setItem('pos_customer_display_screen_id', this.customer_display_screen_id);
      } catch (e) {}
      this._cd_queue_broadcast && this._cd_queue_broadcast();
    },
    Selected_Warehouse(value) {
      this.search_input = '';
      this.product_filter = [];

      // If warehouse is cleared, reset product lists and avoid calling API/cache.
      if (!value) {
        this.products = [];
        this.products_pos = [];
        this.product_totalRows = 0;
        this.paginated_Products = [];
        this.product_currentPage = 1;
        this.productsLoading = false;
        return;
      }

      // With unified API, a single call loads both grid and scan lists; it
      // must be unfiltered so the scan list holds the whole warehouse.
      this.category_id = '';
      this.brand_id = '';
      this.getProducts();
      // Price levels: a branch may have its own level.
      this.refreshClientTier();

      // Refresh batch availability on existing batch-tracked cart lines (warehouse-specific).
      if (Array.isArray(this.details)) {
        for (const d of this.details) {
          if (d && d.is_batch_tracked) {
            this.$set(d, "batches", []);
            this.fetch_batches_for_detail(d);
          }
        }
      }
    },


    buildSubmitDetails() {
      // Strip helper UI fields and map batches to clean payload before sending to backend.
      return (this.details || []).map(d => {
        const out = { ...d };
        delete out.available_batches;
        delete out.batches_loading;
        if (d.is_batch_tracked && Array.isArray(d.batches)) {
          out.batches = d.batches
            .filter(b => b && b.product_batch_id && Number(b.qty) > 0)
            .map(b => ({
              product_batch_id: Number(b.product_batch_id),
              qty: Number(b.qty) || 0,
              unit_price: Number(d.Unit_price) || 0,
            }));
        } else {
          delete out.batches;
        }
        return out;
      });
    },

    onOnlineReloadNow() {
      this.onlineReloadModalVisible = false;
      this.onlineReloadAfterSale = false;
      if (typeof window !== 'undefined' && window.location && typeof window.location.reload === 'function') {
        try { window.location.reload(); } catch (e) {}
      }
    },

    onOnlineReloadAfterSale() {
      this.onlineReloadAfterSale = true;
      this.onlineReloadModalVisible = false;
    },

    onOnlineReloadDismiss() {
      this.onlineReloadModalVisible = false;
      this.onlineReloadAfterSale = false;
    },

    // ==================== DETAIL EDIT METHODS (from old_pos) ====================
    get_units(value) {
      const UNITS_CACHE_KEY = 'pos_units_by_product';

      const loadUnitsCache = () => {
        try {
          const raw = typeof window !== 'undefined' ? window.localStorage.getItem(UNITS_CACHE_KEY) : null;
          return raw ? JSON.parse(raw) : {};
        } catch (e) {
          return {};
        }
      };

      const saveUnitsCache = (map) => {
        try {
          if (typeof window !== 'undefined') {
            window.localStorage.setItem(UNITS_CACHE_KEY, JSON.stringify(map || {}));
          }
        } catch (e) {}
      };

      const reallyOffline = this.offlineSyncEnabled && ((!this.isOnline) || (typeof window !== 'undefined' && window.navigator && window.navigator.onLine === false));
      const pid = String(value);

      if (reallyOffline) {
        // 1) Try in-memory cache first
        if (this.unitsByProductId && this.unitsByProductId[pid]) {
          const units = this.unitsByProductId[pid];
          this.units = units;
          if (!this.detail.sale_unit_id && Array.isArray(units) && units[0] && units[0].id) {
            this.detail.sale_unit_id = units[0].id;
          }
          return Promise.resolve(units);
        }

        // 2) Try persisted localStorage cache
        const stored = loadUnitsCache();
        if (stored && stored[pid]) {
          const units = stored[pid];
          this.unitsByProductId = Object.assign({}, this.unitsByProductId || {}, { [pid]: units });
          this.units = units;
          if (!this.detail.sale_unit_id && Array.isArray(units) && units[0] && units[0].id) {
            this.detail.sale_unit_id = units[0].id;
          }
          return Promise.resolve(units);
        }

        // 3) Fallback: synthesize a minimal units array from the existing detail row
        try {
          const row = (this.details || []).find(d => d.product_id === value);
          if (row) {
            const syntheticId = row.sale_unit_id || row.product_id || 0;
            const name = row.unitSale || row.unitSaleName || '';
            const units = [
              {
                id: syntheticId,
                name: name || (this.$t ? this.$t('UnitSale') : 'Unit'),
                ShortName: name || '',
                operator: '*',
                operator_value: 1,
              }
            ];
            this.units = units;
            this.unitsByProductId = Object.assign({}, this.unitsByProductId || {}, { [pid]: units });
            if (!this.detail.sale_unit_id) {
              this.detail.sale_unit_id = syntheticId;
            }
            return Promise.resolve(units);
          }
        } catch (e) {}

        // 4) Last resort: keep whatever units we already have (may be empty),
        // but do not reject so the caller's .finally() still runs.
        return Promise.resolve(this.units || []);
      }

      // Online mode: fetch from API and cache by product_id for future offline use
      return axios
        .get("get_units?id=" + value)
        .then(({ data }) => {
          const units = Array.isArray(data) ? data : [];
          this.units = units;
          const map = Object.assign({}, this.unitsByProductId || {}, { [pid]: units });
          this.unitsByProductId = map;
          const stored = loadUnitsCache();
          stored[pid] = units;
          saveUnitsCache(stored);
          return units;
        });
    },
    Modal_Updat_Detail(detail) {
      this.detailLoading = true;
      this.detail = {};
      this.detail.name = detail.name;
      this.$bvModal.show("form_Update_Detail");
      this.get_units(detail.product_id)
        .catch(() => {})
        .finally(() => {
          this.detail.detail_id = detail.detail_id;
          this.detail.sale_unit_id = detail.sale_unit_id;
          this.detail.product_type = detail.product_type;
          this.detail.Unit_price = detail.Unit_price;
          this.detail.price_type = detail.price_type || 'retail';
          const baseRetail = (detail.retail_unit_price !== undefined && detail.retail_unit_price !== null)
            ? detail.retail_unit_price
            : detail.Unit_price;
          let baseWholesale = (detail.wholesale_unit_price !== undefined && detail.wholesale_unit_price !== null)
            ? detail.wholesale_unit_price
            : detail.Unit_price_wholesale;
          if (baseWholesale === undefined || baseWholesale === null || baseWholesale === 0) {
            baseWholesale = baseRetail;
          }
          this.detail.retail_unit_price = baseRetail;
          this.detail.wholesale_unit_price = baseWholesale;
          this.detail.min_price = detail.min_price !== undefined ? detail.min_price : 0;
          this.detail.fix_price = detail.fix_price;
          this.detail.fix_stock = detail.fix_stock;
          this.detail.current = detail.current;
          // Normalize tax_method so v-select shows the correct label in both
          // online and offline modes (1 => Exclusive, 2 => Inclusive).
          const rawTaxMethod = detail.tax_method;
          this.detail.tax_method = (rawTaxMethod === 2 || rawTaxMethod === '2') ? 2 : 1;
          this.detail.discount_Method = detail.discount_Method;
          this.detail.discount = detail.discount;
          this.detail.quantity = detail.quantity;
          this.detail.tax_percent = detail.tax_percent;
          this.detail.is_imei = detail.is_imei;
          this.detail.imei_number = detail.imei_number;
          this.detail.note = detail.note || '';
          this.detailLoading = false;
        });
    },
    submit_Update_Detail() {
      this.$refs.Update_Detail && this.$refs.Update_Detail.validate().then(success => {
        if (!success) {
          return;
        } else {
          this.Update_Detail();
        }
      }).catch(() => {
        // Fallback: proceed without form validation if ref is absent in new design
        this.Update_Detail();
      });
    },
    Update_Detail() {
      for (var i = 0; i < this.details.length; i++) {
        if (this.details[i].detail_id === this.detail.detail_id) {
          // Min price validation (unit and net)
          const rawMinCandidate = (this.details[i].min_price !== undefined && this.details[i].min_price !== null)
            ? this.details[i].min_price
            : (this.detail.min_price || 0);
          const minPriceRow = parseFloat(String(rawMinCandidate).toString().replace(/,/g, '')) || 0;
          const unitPriceNum = parseFloat(String(this.detail.Unit_price).toString().replace(/,/g, '')) || 0;
          if (minPriceRow > 0 && unitPriceNum < minPriceRow) {
            this.makeToast('warning', this.$t('Price_below_min_not_allowed'), this.$t('Warning'));
            return;
          }
          // compute proposed net to check against min price
          let proposedDiscountNet = (this.detail.discount_Method == "2")
            ? this.detail.discount
            : parseFloat((unitPriceNum * this.detail.discount) / 100);
          let proposedNet, proposedTax;
          if (this.detail.tax_method == "1") {
            proposedNet = parseFloat(unitPriceNum - proposedDiscountNet);
            proposedTax = parseFloat((this.detail.tax_percent * (unitPriceNum - proposedDiscountNet)) / 100);
          } else {
            proposedTax = parseFloat((unitPriceNum - proposedDiscountNet) * (this.detail.tax_percent / 100));
            proposedNet = parseFloat(unitPriceNum - proposedTax - proposedDiscountNet);
          }
          if (minPriceRow > 0 && proposedNet < minPriceRow) {
            this.makeToast('warning', this.$t('Price_below_min_not_allowed'), this.$t('Warning'));
            return;
          }

          if (this.details[i].product_type !== 'is_service') {
            for (var k = 0; k < this.units.length; k++) {
              if (this.units[k].id == this.detail.sale_unit_id) {
                if (this.units[k].operator == "/") {
                  this.details[i].current =
                    this.detail.fix_stock * this.units[k].operator_value;
                  this.details[i].unitSale = this.units[k].ShortName;
                } else {
                  this.details[i].current =
                    this.detail.fix_stock / this.units[k].operator_value;
                  this.details[i].unitSale = this.units[k].ShortName;
                }
              }
            }
          const _mult = Number(this.details[i].pack_multiplier) || 1;
          if (!this.isOversellingAllowed && this.details[i].current < this.details[i].quantity * _mult) {
            this.details[i].quantity = _mult > 1 ? Math.floor(this.details[i].current / _mult) : this.details[i].current;
          }
          }
        this.details[i].Unit_price = unitPriceNum;
        this.details[i].price_type = this.detail.price_type;
          this.details[i].tax_percent = this.detail.tax_percent;
          this.details[i].tax_method = this.detail.tax_method;
          this.details[i].discount_Method = this.detail.discount_Method;
          this.details[i].discount = this.detail.discount;
          this.details[i].sale_unit_id = this.detail.sale_unit_id;
          this.details[i].imei_number = this.detail.imei_number;
          this.details[i].note = (this.detail.note || '').slice(0, 255);
          this.details[i].product_type = this.detail.product_type;

          // reuse computed values
          this.details[i].DiscountNet = proposedDiscountNet;
          this.details[i].taxe = proposedTax;
          this.details[i].Net_price = proposedNet;
          this.details[i].Total_price = parseFloat(proposedNet + proposedTax);
          this.$forceUpdate();
        }
      }
      this.CalculTotal();
      this.$bvModal.hide("form_Update_Detail");
      this.focusCatalogSearch();
    },

    async onClientSelected(selectedClientId) {
      // A newer selection wins: answers for a customer the cashier already
      // switched away from must not re-price the cart or set their limit.
      const seq = this._clientSelectSeq = (this._clientSelectSeq || 0) + 1;
      this.client_name = '';
      this.selectedClientPoints = 0;
      this.points_to_convert = 0;
      this.discount_from_points = 0;
      this.used_points = 0;
      this.clientIsEligible = false;
      this.pointsConverted = false;
      this.sale.discount = 0;
      this.selectedClientCreditLimit = 0;
      this.selectedClientNetBalance = 0;

      if (!selectedClientId) {
        this.selectedClientId = "";
        this.refreshClientTier();
        this.CalculTotal();
        return;
      }

      const client = this.clients.find(c => String(c.id) === String(selectedClientId));
      if (client) {
        this.client_name = client.name;
        this.selectedClientId = client.id;

        // Points, credit limit and price tier in parallel (were one after the other).
        const [pointsRes, briefRes, tierRes] = await Promise.allSettled([
          axios.get(`/get_points_client/${client.id}`),
          axios.get(`/clients/${client.id}/brief`),
          axios.get(`customer-tiers/client/${client.id}`, { params: { warehouse_id: this.sale.warehouse_id || undefined } }),
        ]);
        if (seq !== this._clientSelectSeq) return;

        const points = pointsRes.status === 'fulfilled' ? (pointsRes.value.data || {}) : {};
        if (points.is_royalty_eligible) {
          this.selectedClientPoints = points.points;
          this.clientIsEligible = true;
        } else {
          this.selectedClientPoints = 0;
          this.clientIsEligible = false;
        }

        const brief = briefRes.status === 'fulfilled' ? (briefRes.value.data || {}) : {};
        this.selectedClientCreditLimit = parseFloat(brief.credit_limit || 0);
        this.selectedClientNetBalance = parseFloat(brief.netBalance || 0);

        // Phase 4 – W2-A: customer price tier → tier prices on the cart.
        this.setClientTier(tierRes.status === 'fulfilled' ? ((tierRes.value.data && tierRes.value.data.tier) || null) : null);

      } else {
        this.selectedClientId = "";
        this.selectedClientCreditLimit = 0;
        this.selectedClientNetBalance = 0;
        this.refreshClientTier();
      }

      this.CalculTotal();
    },

    // Credit limit and balance of a customer chosen without onClientSelected
    // (an opened held sale). Without it the payment check used the previous
    // customer's limit.
    async refreshClientBrief(clientId) {
      const seq = this._clientSelectSeq = (this._clientSelectSeq || 0) + 1;
      this.selectedClientCreditLimit = 0;
      this.selectedClientNetBalance = 0;
      if (!clientId) return;
      try {
        const { data } = await axios.get(`/clients/${clientId}/brief`);
        if (seq !== this._clientSelectSeq) return;
        this.selectedClientCreditLimit = parseFloat((data && data.credit_limit) || 0);
        this.selectedClientNetBalance = parseFloat((data && data.netBalance) || 0);
      } catch (e) {}
    },

    convertPointsToDiscount() {
      if (this.pointsConverted) {
        const current = Number(this.sale.discount || 0);
        const toRemove = Number(this.discount_from_points || 0);
        // For fixed discounts, revert the combined fixed discount amount
        if (String(this.sale.discount_Method || '2') !== '1') {
          this.sale.discount = Math.max(0, parseFloat((current - toRemove).toFixed(this.priceDecimals)));
        }
        this.discount_from_points = 0;
        this.used_points = 0;
        this.points_to_convert = 0;
        this.pointsConverted = false;
      } else {
        const maxPoints = Number(this.selectedClientPoints) || 0;
        let pts = Number(this.points_to_convert);
        if (!Number.isFinite(pts) || pts <= 0) {
          this.makeToast('warning', this.$t ? this.$t('Please_enter_points_to_convert') : 'Please enter points to convert', this.$t ? this.$t('Warning') : 'Warning');
          return;
        }
        if (pts > maxPoints) pts = maxPoints;
        const discount = parseFloat((pts * this.point_to_amount_rate).toFixed(this.priceDecimals));
        this.discount_from_points = discount;
        // Don't merge points into sale.discount - keep them separate so input shows only manual discount
        // Points discount is stored in discount_from_points and applied separately in calculations
        this.used_points = pts;
        this.pointsConverted = true;
      }

      this.CalculTotal();
    },

    async openPosRewards() {
      if (!this.selectedClientId) {
        this.makeToast('warning', this.$t('Select_Customer'), this.$t('Warning'));
        return;
      }
      this.posRewardsLoading = true;
      this.$bvModal.show('PosRewardsModal');
      try {
        const r = await axios.get('loyalty/pos/rewards', { params: { client_id: this.selectedClientId } });
        this.posRewards = r.data.rewards || [];
        if (typeof r.data.points !== 'undefined') this.selectedClientPoints = r.data.points;
      } catch (e) {
        this.makeToast('danger', this.$t('Failed'), this.$t('Warning'));
      } finally {
        this.posRewardsLoading = false;
      }
    },

    async redeemPosReward(reward) {
      this.posRedeeming = true;
      try {
        const r = await axios.post('loyalty/pos/redeem', { reward_id: reward.id, client_id: this.selectedClientId });
        if (typeof r.data.points !== 'undefined') this.selectedClientPoints = r.data.points;
        let msg = this.$t('Reward_Redeemed');
        if (r.data.code) msg += ' — ' + r.data.code;
        this.makeToast('success', msg, this.$t('Success'));
        this.$bvModal.hide('PosRewardsModal');
      } catch (e) {
        const err = (e && e.error) || (e && e.response && e.response.data && e.response.data.error) || this.$t('Failed');
        this.makeToast('danger', err, this.$t('Warning'));
      } finally {
        this.posRedeeming = false;
      }
    },

    onPointsToConvertInput() {
      let max = Number(this.selectedClientPoints) || 0;
      let val = Number(this.points_to_convert);
      if (!Number.isFinite(val)) val = 0;
      if (val < 0) val = 0;
      // enforce integer points
      val = Math.floor(val);
      if (val > max) {
        val = max;
        this.makeToast('warning', this.$t ? this.$t('Entered_points_exceed_available') : 'Entered points exceed available', this.$t ? this.$t('Warning') : 'Warning');
      }
      this.points_to_convert = val;
    },


    // ==================== CUSTOMER METHODS (from old_pos) ====================
    getValidationState({ dirty, validated, valid = null }) {
      return dirty || validated ? valid : null;
    },

    // ==================== SALES SNAPSHOT (from old_pos) ====================
    get_today_sales() {
      NProgress.start();
      NProgress.set(0.1);
      axios
        .get("get_today_sales")
        .then(response => {
          this.today_sales = response.data;
          setTimeout(() => {
            this.$bvModal.show("modal_today_sales");
            NProgress.done();
          }, 1000);
        })
        .catch(() => {});
    },

    // Print a compact receipt-style summary of today's sales.
    print_today_sales() {
      const ts = this.today_sales || {};
      const fmt = (v) => this.formatPriceWithCurrentCurrency(Number(v) || 0, 2);
      const esc = (s) =>
        String(s == null ? "" : s)
          .replace(/&/g, "&amp;")
          .replace(/</g, "&lt;")
          .replace(/>/g, "&gt;");

      const due = Math.max(
        0,
        (Number(ts.total_sales_amount) || 0) - (Number(ts.total_amount_paid) || 0)
      );

      let methodRows = "";
      (ts.payment_methods || []).forEach((m) => {
        if (!(Number(m.total) || 0)) return;
        methodRows += `<tr><td>${esc(m.name)}</td><td class="r">${fmt(m.total)}</td></tr>`;
      });
      if (!methodRows) {
        methodRows = `<tr><td colspan="2" class="muted c">${esc(
          this.$t("No_Payment_Methods") || "No payments recorded yet today"
        )}</td></tr>`;
      }

      const html = `<!doctype html><html><head><meta charset="utf-8">
        <title>${esc(this.$t("Today_Sales"))}</title>
        <style>
          * { box-sizing: border-box; }
          body { font-family: 'Segoe UI', Arial, sans-serif; color: #111; margin: 0; padding: 12px; }
          .wrap { width: 280px; margin: 0 auto; }
          h1 { font-size: 16px; text-align: center; margin: 0 0 2px; }
          .sub { text-align: center; font-size: 12px; color: #555; margin-bottom: 10px; }
          .meta { font-size: 12px; margin-bottom: 8px; }
          .meta div { display: flex; justify-content: space-between; }
          table { width: 100%; border-collapse: collapse; font-size: 12px; }
          td { padding: 3px 0; }
          .r { text-align: right; }
          .c { text-align: center; }
          .muted { color: #777; }
          .sec { margin-top: 10px; border-top: 1px dashed #999; padding-top: 6px; }
          .sec-title { font-size: 11px; text-transform: uppercase; letter-spacing: .5px; color: #555; margin-bottom: 4px; }
          .total { border-top: 1px solid #000; margin-top: 8px; padding-top: 6px; font-weight: 700; font-size: 14px; }
          .total div { display: flex; justify-content: space-between; }
        </style></head><body>
        <div class="wrap">
          <h1>${esc(this.$t("Today_Sales"))}</h1>
          <div class="sub">${esc(ts.today || "")}</div>
          <div class="meta">
            <div><span>${esc(this.$t("Cashier") || "Cashier")}</span><span>${esc(ts.cashier || "")}</span></div>
          </div>
          <div class="sec">
            <div class="sec-title">${esc(this.$t("Payment_Methods") || "Payment Methods")}</div>
            <table>${methodRows}</table>
          </div>
          <div class="total">
            <div><span>${esc(this.$t("Total_Amount_Paid"))}</span><span>${fmt(ts.total_amount_paid)}</span></div>
            <div><span>${esc(this.$t("Due") || "Due")}</span><span>${fmt(due)}</span></div>
            <div><span>${esc(this.$t("Total_Sales"))}</span><span>${fmt(ts.total_sales_amount)}</span></div>
          </div>
        </div>
        <script>
          window.onload = function(){ window.focus(); window.print(); };
          window.onafterprint = function(){ window.close(); };
        <\/script>
      </body></html>`;

      const win = window.open("", "_blank", "width=380,height=600");
      if (!win) return;
      win.document.open();
      win.document.write(html);
      win.document.close();
    },

    // ==================== CATEGORIES DRAWER ====================
    selectCategory(id) {
      this.category_id = (id != null) ? id : '';
      this.catDrawerOpen = false;
      this.catDrawerSearch = '';
      this.getProducts();
    },
    selectBrand(id) {
      this.brand_id = (id != null) ? id : '';
      this.brandDrawerOpen = false;
      this.brandDrawerSearch = '';
      this.getProducts();
    },
    selectWarehouse(id) {
      this.sale.warehouse_id = (id != null) ? id : null;
      this.whDrawerOpen = false;
      this.whDrawerSearch = '';
      this.Selected_Warehouse(this.sale.warehouse_id);
    },
    selectCustomer(id) {
      this.selectedClientId = (id != null) ? id : '';
      this.custDrawerOpen = false;
      this.custDrawerSearch = '';
      this.onClientSelected(this.selectedClientId);
    },
    catInitial(name) {
      const s = (name || '?').trim();
      return s ? s.charAt(0).toUpperCase() : '?';
    },
    // Deterministic color per category id so the avatar is stable across renders
    catColor(id) {
      const palette = [
        // Muted, brand-friendly tones (green / gold family first).
        'linear-gradient(135deg,#214d35,#2f6b4a)',
        'linear-gradient(135deg,#ae8d53,#c4a674)',
        'linear-gradient(135deg,#3f6f8a,#5a8ba6)',
        'linear-gradient(135deg,#8a5a44,#a87660)',
        'linear-gradient(135deg,#5b6b3a,#7a8c52)',
        'linear-gradient(135deg,#6b5b7b,#87779a)',
        'linear-gradient(135deg,#2f7a72,#4a968e)',
        'linear-gradient(135deg,#9a4a4a,#b66666)',
      ];
      const n = Number(id) || 0;
      return palette[Math.abs(n) % palette.length];
    },

    // ==================== POS SETTINGS MODAL ====================
    open_pos_settings_modal() {
      this.ps_loading = true;
      this.$bvModal.show("modal_pos_settings");
      // Refresh from server so the modal always shows authoritative state
      // (and so we have the row id needed for the PUT request).
      axios.get("get_pos_Settings_api")
        .then(response => {
          if (response && response.data && response.data.pos_settings) {
            this.pos_settings = {
              ...this.pos_settings,
              ...response.data.pos_settings,
            };
            // Normalize integer 0/1 → boolean for toggles
            const boolKeys = [
              'quick_add_customer','barcode_scanning_sound','show_product_images',
              'show_stock_quantity','enable_hold_sales','enable_customer_points',
              'show_categories','show_brands','allow_overselling','cash_drawer_auto_open',
            ];
            boolKeys.forEach(k => {
              if (typeof this.pos_settings[k] === 'number') {
                this.pos_settings[k] = this.pos_settings[k] === 1;
              }
            });
          }
        })
        .catch(() => {
          this.makeToast('danger', this.$t('Failed_to_load_settings') || 'Failed to load settings', this.$t('Failed'));
        })
        .finally(() => {
          // Pull invoice_format from global settings as well
          axios.get("get_Settings_data")
            .then(r => {
              const settings = (r && r.data && r.data.settings) || {};
              const raw = settings.invoice_format;
              this.invoice_format = (typeof raw === 'string' && ['thermal','a4'].includes(raw)) ? raw : 'thermal';
            })
            .catch(() => {})
            .finally(() => { this.ps_loading = false; });
        });
    },

    Submit_Pos_Settings_Modal() {
      this.$refs.Submit_Pos_Settings_Modal.validate().then(success => {
        if (!success) {
          this.makeToast('danger', this.$t('Please_fill_the_form_correctly'), this.$t('Failed'));
          return;
        }
        this.Update_Pos_Settings_Modal();
      });
    },

    Update_Pos_Settings_Modal() {
      if (!this.pos_settings || !this.pos_settings.id) {
        this.makeToast('danger', this.$t('Failed_to_load_settings') || 'Failed to load settings', this.$t('Failed'));
        return;
      }
      this.ps_saving = true;
      NProgress.start();
      NProgress.set(0.1);
      axios.put("pos_settings/" + this.pos_settings.id, {
          note_customer: this.pos_settings.note_customer,
          show_logo: this.pos_settings.show_logo,
          logo_size: this.pos_settings.logo_size,
          show_store_name: this.pos_settings.show_store_name,
          show_reference: this.pos_settings.show_reference,
          show_date: this.pos_settings.show_date,
          show_seller: this.pos_settings.show_seller,
          show_note: this.pos_settings.show_note,
          show_barcode: this.pos_settings.show_barcode,
          show_discount: this.pos_settings.show_discount,
          show_tax: this.pos_settings.show_tax,
          show_shipping: this.pos_settings.show_shipping,
          show_phone: this.pos_settings.show_phone,
          show_email: this.pos_settings.show_email,
          show_address: this.pos_settings.show_address,
          show_customer: this.pos_settings.show_customer,
          show_Warehouse: this.pos_settings.show_Warehouse,
          is_printable: this.pos_settings.is_printable,
          receipt_paper_size: this.pos_settings.receipt_paper_size,
          show_paid: this.pos_settings.show_paid,
          show_due: this.pos_settings.show_due,
          show_payments: this.pos_settings.show_payments,
          show_zatca_qr: this.pos_settings.show_zatca_qr,
          products_per_page: this.pos_settings.products_per_page,
          receipt_layout: this.pos_settings.receipt_layout,
          quick_add_customer: this.pos_settings.quick_add_customer,
          barcode_scanning_sound: this.pos_settings.barcode_scanning_sound,
          show_product_images: this.pos_settings.show_product_images,
          show_stock_quantity: this.pos_settings.show_stock_quantity,
          enable_hold_sales: this.pos_settings.enable_hold_sales,
          enable_customer_points: this.pos_settings.enable_customer_points,
          show_categories: this.pos_settings.show_categories,
          show_brands: this.pos_settings.show_brands,
          allow_overselling: this.pos_settings.allow_overselling ? 1 : 0,
          cash_drawer_auto_open: this.pos_settings.cash_drawer_auto_open ? 1 : 0,
          cash_drawer_printer_name: this.pos_settings.cash_drawer_printer_name || null,
          invoice_format: this.invoice_format,
        })
        .then(() => {
          this.makeToast('success', this.$t('Successfully_Updated'), this.$t('Success'));
          try { Fire.$emit('Event_Pos_Settings'); } catch (e) {}
          this.$bvModal.hide('modal_pos_settings');
        })
        .catch(() => {
          this.makeToast('danger', this.$t('InvalidData'), this.$t('Failed'));
        })
        .finally(() => {
          this.ps_saving = false;
          NProgress.done();
        });
    },

    // ==================== SEARCH HELPERS (from old_pos) ====================
    getResultValue(result) {
      return result.code + " " + "(" + result.name + ")";
    },
    SearchProduct(result) {
      if (this.load_product) {
        this.load_product = false;
        this.product = {};
        if (result.product_type == 'is_service') {
          this.product.quantity = 1;
          this.product.code = result.code;
        } else {
          this.product.code = result.code;
          this.product.current = result.qte_sale;
          this.product.fix_stock = result.qte;
          if (result.qte_sale < 1) {
            this.product.quantity = result.qte_sale;
          } else {
            this.product.quantity = 1;
          }
        }
        this.product.product_variant_id = result.product_variant_id;
        this.Get_Product_Details(result.id, result.product_variant_id, result);
        this.search_input = '';
        if (this.$refs && this.$refs.product_autocomplete) {
          this.$refs.product_autocomplete.value = "";
        }
        this.product_filter = [];
        this.focusCatalogSearch();
      } else {
        this.makeToast(
          "warning",
          this.$t("Please_wait_until_the_product_is_loaded"),
          this.$t("Warning")
        );
      }
    },

    onModernPaymentSuccess(evt) {
      // For ONLINE sales through ModernPaymentModal, the sale response carries
      // authoritative stock for the items just sold. Patch it into the grid
      // immediately so the cashier sees correct quantities without waiting
      // for the next delta-sync tick.
      try {
        if (evt && !evt.offline) {
          this.applyStockUpdate(evt.updated_stock, evt.server_time);
        }
      } catch (e) {}
      // Lets F9 reprint this sale's receipt (the legacy flow sets it too).
      if (evt && !evt.offline && evt.id) {
        this.last_sale_id = evt.id;
      }

      // If this was an offline-queued sale, build a local invoice and print it
      try {
        if (evt && evt.offline && evt.payload) {
          const payload = evt.payload;
          const now = new Date();
          const saleDate = now.toISOString().slice(0, 19).replace('T', ' ');
          // Generate an internal offline reference if needed, but do not print it on the receipt
          const offlineRef = evt.offlineId ? `OFF-${evt.offlineId}` : `OFF-${now.getTime()}`;

          // Resolve client & warehouse names from cached lists
          let clientName = this.client_name || '';
          try {
            const cId = payload.client_id || this.selectedClientId;
            const c = (this.clients || []).find(x => String(x.id) === String(cId));
            if (c && c.name) clientName = c.name;
          } catch (e2) {}

          let warehouseName = '';
          try {
            const wId = payload.warehouse_id || this.sale.warehouse_id;
            const w = (this.warehouses || []).find(x => String(x.id) === String(wId));
            if (w && w.name) warehouseName = w.name;
          } catch (e2) {}

          // Resolve seller name from current user (prefer name, then username, then email)
          let sellerName = '';
          try {
            if (this.currentUser) {
              sellerName =
                this.currentUser.name ||
                this.currentUser.username ||
                this.currentUser.email ||
                '';
            }
          } catch (e2) {}

          const sale = {
            // Do not set Ref so offline receipts have no "Ref: ..." line
            client_name: clientName,
            warehouse_name: warehouseName,
            discount: payload.discount || 0,
            taxe: payload.TaxNet || 0,
            tax_rate: payload.tax_rate || 0,
            shipping: payload.shipping || 0,
            GrandTotal: payload.GrandTotal || 0,
            paid_amount: (Array.isArray(payload.payments)
              ? payload.payments.reduce((s, p) => s + Number(p.amount || 0), 0)
              : 0),
            date: saleDate,
            seller_name: sellerName
          };

          // Map details into invoice shape
          const details = Array.isArray(payload.details) ? payload.details.map(d => ({
            name: d.name,
            quantity: d.quantity,
            unit_sale: d.unitSale || d.unit_sale || '',
            total: d.subtotal != null ? d.subtotal : (d.total != null ? d.total : (d.Net_price || 0) * (d.quantity || 0)),
            is_imei: d.is_imei,
            imei_number: d.imei_number,
            note: d.note || null,
            pack_name: d.pack_name || null,
            pack_multiplier: d.pack_multiplier != null ? d.pack_multiplier : 1
          })) : [];

          // Map payments into invoice shape
          const payments = Array.isArray(payload.payments) ? payload.payments.map(p => {
            const method = (this.payment_methods || []).find(m => String(m.id) === String(p.payment_method_id));
            return {
              payment_method: method ? { name: method.name } : null,
              montant: Number(p.amount || 0),
              change: 0
            };
          }) : [];

          // Fallback settings & POS print options (reuse latest online invoice/pos settings when available)
          const symbol = this.currentUser && this.currentUser.currency ? this.currentUser.currency : '';

          // Prefer full setting object from last loaded invoice (online), else fall back to currentUser logo
          const baseSetting = (this.invoice_pos && this.invoice_pos.setting &&
            (this.invoice_pos.setting.logo ||
             this.invoice_pos.setting.CompanyAdress ||
             this.invoice_pos.setting.email ||
             this.invoice_pos.setting.CompanyPhone))
            ? this.invoice_pos.setting
            : null;

          const setting = baseSetting || {
            logo: (this.currentUser && this.currentUser.logo) || '',
            CompanyAdress: '',
            email: '',
            CompanyPhone: '',
          };

          // Prefer live pos_settings (including note_customer/show_note) when available
          const ps = this.pos_settings && Object.keys(this.pos_settings).length
            ? this.pos_settings
            : {
                show_address: false,
                show_email: false,
                show_phone: false,
                show_customer: true,
                show_Warehouse: true,
                show_discount: true,
                show_tax: true,
                show_shipping: true,
                logo_size: 60,
                // In absence of explicit POS settings, still show a generic note
                show_note: true,
                note_customer: this.$t ? this.$t('Thank_you_for_your_business') : 'Thank you for your business'
              };

          this.printInvoiceFromData({
            sale,
            details,
            payments,
            setting,
            pos_settings: ps,
            symbol
          });
        }
      } catch (e) {}

      // Cash drawer auto-open: on cash payment, send ESC/POS kick via QZ Tray
      try {
        const payload = evt && evt.payload ? evt.payload : null;
        const payments = payload && Array.isArray(payload.payments) ? payload.payments : [];
        const ps = this.pos_settings || {};
        if (ps.cash_drawer_auto_open && payments.length > 0 && this.payment_methods && this.payment_methods.length) {
          const hasCash = payments.some(p => {
            const method = this.payment_methods.find(m => String(m.id) === String(p.payment_method_id));
            if (!method) return false;
            // Same rule as ModernPaymentModal: the is_cash flag, else the name (cash / نقد / كاش).
            return method.is_cash === undefined || method.is_cash === null
              ? /cash|نقد|كاش/i.test(String(method.name || ''))
              : !!Number(method.is_cash);
          });
          if (hasCash) {
            const printerName = (ps.cash_drawer_printer_name && String(ps.cash_drawer_printer_name).trim()) || '';
            openCashDrawer(printerName).catch(() => {});
          }
        }
      } catch (e) {}

      // After successful payment via modal, refresh drafts if needed and reset
      if (this.draft_sale_id) {
        try { Fire.$emit('event_delete_draft_sale'); } catch(e) {}
        this.draft_sale_id = '';
      }
      try { this.Reset_Pos(); } catch(e) {}
      try { this.refreshOfflineSalesCount(); } catch(e) {}
    },
    // Ensure all non-service items have sufficient stock before proceeding to payment
    verifyAllItemsInStock() {
      // Overselling Control: when ON, payment is allowed regardless of stock.
      if (this.isOversellingAllowed) {
        return { ok: true, productName: null };
      }
      for (let i = 0; i < this.details.length; i++) {
        const d = this.details[i];
        if (d && d.product_type !== 'is_service') {
          const available = Number(d.current || 0);
          const qty = Number(d.quantity || 0);
          if (isNaN(available) || isNaN(qty) || qty > available) {
            return { ok: false, productName: d.name || d.code || 'item' };
          }
        }
      }
      return { ok: true, productName: null };
    },
    // Open the POS product-return modal (look up an existing sale, return its lines).
    openReturnModal() {
      this.$refs.posReturnModal.open();
    },
    // ===== Phase 4 – W2-A: discount limits per role =====
    async loadDiscountLimits() {
      const KEY = 'pos_discount_limits_v1';
      try {
        const { data } = await axios.get('discount-approvals/context');
        this.discountLimits = data || null;
        try { localStorage.setItem(KEY, JSON.stringify(this.discountLimits)); } catch (e) {}
      } catch (e) {
        try { this.discountLimits = JSON.parse(localStorage.getItem(KEY) || 'null'); } catch (err) { this.discountLimits = null; }
      }
    },
    /**
     * The cart's discount against the cashier's role limit (same rule as the
     * server, which stays the judge): line % = cut below the price used
     * (or the cheapest catalogue price) + the line discount (minus the product's own); invoice %
     * = the order discount over the lines total. Points/promotions excluded.
     */
    discountGuard() {
      const info = this.discountLimits;
      const limits = info && info.limits;
      if (!limits || info.can_approve || (limits.line == null && limits.invoice == null)) return null;
      let linePct = 0;
      let total = 0;
      for (const d of this.details || []) {
        total += Number(d.subtotal) || 0;
        const price = Number(d.Unit_price) || 0;
        const candidates = [Number(d.retail_unit_price), Number(d.wholesale_unit_price)].filter(v => v > 0);
        const pack = this.getSelectedPack ? this.getSelectedPack(d) : null;
        if (pack && !pack.is_default && Number(pack.price) > 0) candidates.push(Number(pack.price));
        const tierPrice = this.tierUnitPrice(d);
        if (tierPrice !== null && tierPrice > 0) candidates.push(tierPrice);
        // Sold at a legitimate price -> that is the base; a manual price below all of them -> the cheapest.
        const matched = candidates.find(v => Math.abs(v - price) <= 0.01);
        const base = matched !== undefined ? matched : (candidates.length ? Math.min(...candidates) : price);
        if (base <= 0) continue;
        let discountNet = Number(d.DiscountNet) || 0;
        const own = Number(d.catalogue_discount) || 0;
        if (own > 0 && Math.abs((Number(d.discount) || 0) - own) <= 0.001
          && String(d.discount_Method || '2') === String(d.catalogue_discount_method || '2')) {
          discountNet = 0;
        }
        linePct = Math.max(linePct, (Math.max(0, base - price) + discountNet) / base * 100);
      }
      const value = Number(this.sale.discount) || 0;
      const invoicePct = value <= 0 ? 0
        : (String(this.sale.discount_Method || '2') === '1' ? value : (total > 0 ? value / total * 100 : 100));
      const round = n => Math.round(n * 100) / 100;
      const over = (limits.line != null && linePct > Number(limits.line) + 0.01)
        || (limits.invoice != null && invoicePct > Number(limits.invoice) + 0.01);
      return { over, linePct: round(linePct), invoicePct: round(Math.min(invoicePct, 100)) };
    },
    // ===== Phase 4 – W2-A: customer price tiers =====
    /**
     * Re-read the level for the current customer at the current branch: the
     * customer's own level, else the branch's (also for the walk-in customer).
     */
    async refreshClientTier() {
      const seq = this._tierSeq = (this._tierSeq || 0) + 1;
      let tier = null;
      try {
        const r = await axios.get(`customer-tiers/client/${Number(this.selectedClientId) || 0}`, { params: { warehouse_id: this.sale.warehouse_id || undefined } });
        tier = (r.data && r.data.tier) || null;
      } catch (e) { tier = null; }
      if (seq !== this._tierSeq) return;
      this.setClientTier(tier);
    },
    setClientTier(tier) {
      this._tierSeq = (this._tierSeq || 0) + 1; // an older refresh must not override this
      const changed = JSON.stringify(this.clientTier) !== JSON.stringify(tier);
      this.clientTier = tier;
      for (const d of this.details || []) this.applyTierToLine(d);
      // The branch's level is the usual price there: no notice for it.
      if (changed && tier && tier.source !== 'branch') {
        this.makeToast('info', this.$t('Tier_prices_applied', { name: tier.name }), this.$t('Customer_tier'));
      }
      this.CalculTotal();
    },
    /**
     * Same rule as the server: the item's own price for the level when set,
     * else base (retail / wholesale) − level %; never below the minimum price.
     */
    tierUnitPrice(d) {
      const tier = this.clientTier;
      if (!tier) return null;
      const own = d.tier_prices ? d.tier_prices[tier.id] : undefined;
      if (own !== undefined && own !== null && own !== '') {
        const ownMin = Number(d.min_price) || 0;
        const ownPrice = Math.round(Number(own) * 100) / 100;
        return ownMin > 0 && ownPrice < ownMin ? Math.round(ownMin * 100) / 100 : ownPrice;
      }
      const retail = Number(d.retail_unit_price) || 0;
      const wholesale = Number(d.wholesale_unit_price) || 0;
      const base = tier.price_type === 'wholesale' && wholesale > 0 ? wholesale : retail;
      if (base <= 0) return null;
      let price = Math.round(base * (1 - Math.min(100, Math.max(0, Number(tier.discount_pct) || 0)) / 100) * 100) / 100;
      const min = Number(d.min_price) || 0;
      if (min > 0 && price < min) price = Math.round(min * 100) / 100;
      return price;
    },
    applyTierToLine(d) {
      if (!d || d.tier_skip) return; // draft lines keep their saved price
      const pack = this.getSelectedPack ? this.getSelectedPack(d) : null;
      if (pack && !pack.is_default) return; // pack prices are bundle prices
      const price = this.tierUnitPrice(d);
      if (price !== null) {
        d.Unit_price = price;
        d.tier_applied = true;
        d.tier_price_type = d.price_type || 'retail';
      } else if (d.tier_applied) {
        // Tier removed: back to the line's normal price.
        d.tier_applied = false;
        const wholesale = d.price_type === 'wholesale' && d.wholesale_unit_price != null && d.wholesale_unit_price !== '';
        d.Unit_price = Number(wholesale ? d.wholesale_unit_price : d.retail_unit_price) || d.Unit_price;
      }
    },
    // ===== Phase 4 – W2-A: exchange (استبدال) =====
    openExchangeModal() {
      if (!this.sale || !this.sale.warehouse_id) {
        this.makeToast('warning', this.$t('SelectWarehouse'), this.$t('Warning'));
        return;
      }
      this.$refs.posExchangeModal.open();
    },
    // Returned pieces chosen: the cart now collects the new items for that customer.
    onExchangeStart(exchange) {
      this.exchange = exchange;
      if (exchange.client_id && String(this.selectedClientId) !== String(exchange.client_id)) {
        if ((this.clients || []).some(c => String(c.id) === String(exchange.client_id))) {
          this.selectCustomer(exchange.client_id);
        } else {
          this.selectedClientId = exchange.client_id;
          this.client_name = exchange.client_name || '';
        }
      }
    },
    cancelExchange() {
      this.exchange = null;
    },
    // Fields the exchange endpoint needs on top of a normal POS sale payload.
    exchangeRequestFields() {
      if (!this.exchange) return null;
      return {
        request_uuid: this.exchange.request_uuid,
        original_sale_id: this.exchange.original_sale_id,
        reason: this.exchange.reason,
        returned: this.exchange.returned,
        expected_difference: this.exchangeDifference,
      };
    },
    openExchangeSettle() {
      const diff = this.exchangeDifference;
      if (diff > 0.005) {
        this.$refs.modernPaymentModal.openModal({ amountDue: diff, reference: this.exchange.sale_ref, notes: '' });
        return;
      }
      const payload = {
        ...this.exchangeRequestFields(),
        warehouse_id: this.sale.warehouse_id,
        client_id: this.selectedClientId,
        details: this.buildSubmitDetails(),
        GrandTotal: this.GrandTotal,
        discount: this.sale.discount ? this.sale.discount : 0,
        discount_Method: String(this.sale.discount_Method || '2'),
        tax_rate: this.sale.tax_rate ? this.sale.tax_rate : 0,
        shipping: this.sale.shipping ? this.sale.shipping : 0,
        notes: this.sale.notes || '',
        discount_from_points: this.discount_from_points || 0,
        used_points: this.used_points || 0,
        promotion_code: (this.promotionCode || '').trim() || null,
      };
      this.$refs.posExchangeModal.openSettle({
        returnTotal: Number(this.exchange.return_total) || 0,
        saleTotal: Number(this.GrandTotal) || 0,
        difference: diff,
        payload,
      });
    },
    // Even exchange or money back to the customer: saved; print and reset like a paid sale.
    async onExchangeDone({ response, payload }) {
      this.makeToast('success', this.$t('Exchange_success'), this.$t('Success'));
      try { await this.Invoice_POS(response.id); } catch (e) {}
      this.onModernPaymentSuccess({ id: response.id, payload });
    },
    // After a return is created: refresh stock so the products grid reflects restocked qty.
    onReturnSuccess() {
      if (typeof this.getProducts === "function") {
        this.getProducts();
      }
    },
    openModernPaymentModal() {
      // Guard: client and warehouse must be selected
      if (!this.selectedClientId) {
        const msg = this.$t ? this.$t('Select_Customer') : 'Please select a customer before paying.';
        this.makeToast && this.makeToast('warning', msg, this.$t ? this.$t('Warning') : 'Warning');
        return;
      }
      if (!this.sale || !this.sale.warehouse_id) {
        const msg = this.$t ? this.$t('SelectWarehouse') : 'Please select a warehouse before paying.';
        this.makeToast && this.makeToast('warning', msg, this.$t ? this.$t('Warning') : 'Warning');
        return;
      }
      // Guard: batch validation — every batch-tracked line must have a complete, valid batch allocation.
      const gate = this.payNowBatchGate;
      if (gate && gate.blocked) {
        this.makeToast('danger', gate.reason, this.$t ? this.$t('Failed') : 'Failed');
        return;
      }
      // Guard: stock validation before opening payment modal
      const stockCheck = this.verifyAllItemsInStock();
      if (!stockCheck.ok) {
        const msg = this.$t ? `${this.$t('InsufficientStock')} ${stockCheck.productName}` : `Insufficient stock for ${stockCheck.productName}`;
        this.makeToast('danger', msg, this.$t ? this.$t('Failed') : 'Failed');
        return;
      }
      // Guard: total payable must not be negative (zero allowed)
      if (Number(this.GrandTotal) < 0) {
        const msg = this.$t ? `${this.$t('pos.Total_Payable')} cannot be negative` : 'Total Payable cannot be negative';
        this.makeToast('warning', msg, this.$t ? this.$t('Warning') : 'Warning');
        return;
      }
      // Phase 4 – W2-A: an exchange settles only the difference.
      if (this.exchange) {
        return this.openExchangeSettle();
      }
      // Open modern payment modal with current sale data
      this.$refs.modernPaymentModal.openModal({
        amountDue: this.GrandTotal,
        reference: this.sale.Ref || "POS-" + new Date().getTime(),
        notes: this.selectedClientId ? `Payment for Customer #${this.selectedClientId}` : 'POS Payment'
      });
    },

    // F9 entry point: reprint the most recent completed sale. Routes through
    // Invoice_POS() which fetches the sale, renders the hidden #invoice-POS
    // and prints directly (no modal); forcePrint bypasses the is_printable
    // auto-print gate since this is an explicit user action.
    notifyPrintBlocked() {
      const ar = this.$i18n && this.$i18n.locale === 'ar';
      try {
        this.makeToast && this.makeToast(
          'warning',
          ar ? 'المتصفح منع نافذة الطباعة. اضغط F9 لطباعة الفاتورة، أو اسمح بالنوافذ المنبثقة لهذا الموقع.'
             : 'The browser blocked the print window. Press F9 to print the invoice, or allow pop-ups for this site.',
          ar ? 'الطباعة' : 'Print'
        );
      } catch (e) {}
    },

    // ===== Phase 7: new POS panels =====
    // Ant drawers/modals render inside the POS root so they inherit --pos-* tokens.
    posContainer() {
      return this.$el;
    },
    releasePanelFocus() {
      try {
        const a = document.activeElement;
        if (a && a.closest && a.closest('.ant-modal-wrap, .ant-drawer') && a.blur) a.blur();
      } catch (e) {}
      this.focusCatalogSearch();
    },
    openVariantMatrix(product) {
      // Leave the search box so Esc / a scan reach the grid, not the cart.
      try { if (document.activeElement && document.activeElement.blur) document.activeElement.blur(); } catch (e) {}
      this.matrixProductId = product.id;
      this.matrixOpen = true;
    },
    // Rows go through the same path as a card click (Get_Product_Details →
    // add_product: merge, tier, min price). Serial on purpose: this.product is
    // shared state.
    async onMatrixAdd(rows) {
      for (const row of rows || []) {
        this.product = { quantity: row.qty, current: row.qte_sale, fix_stock: row.qte };
        await this.Get_Product_Details(row.id, row.product_variant_id, row);
      }
      this.CalculTotal();
    },
    onRecentReprint(id) {
      this.Invoice_POS(id, { forcePrint: true });
    },
    onRecentReturn(sale) {
      this.$refs.posReturnModal.open();
      this.$refs.posReturnModal.selectSale(sale);
    },
    onRecentExchange(sale) {
      if (!this.sale || !this.sale.warehouse_id) return this.openExchangeModal();
      this.$refs.posExchangeModal.open();
      this.$refs.posExchangeModal.selectSale(sale);
    },
    print_last_receipt() {
      if (!this.last_sale_id) {
        try {
          this.makeToast && this.makeToast(
            'warning',
            this.$t ? (this.$t('No_Recent_Receipt') || 'No recent receipt to print') : 'No recent receipt to print',
            this.$t ? this.$t('Warning') : 'Warning'
          );
        } catch (e) {}
        return;
      }
      try { this.Invoice_POS(this.last_sale_id, { forcePrint: true }); } catch (e) {}
    },

    // ESC entry point (replaces the old direct Reset_Pos call). Opens a
    // confirmation modal so cashiers can choose to clear the cart or
    // hold it as a draft, instead of accidentally wiping work.
    confirmClearCart() {
      if (!this.details || !this.details.length) return;
      try {
        if (this.$bvModal && typeof this.$bvModal.show === 'function') {
          this.$bvModal.show('pos-confirm-clear-cart');
        }
      } catch (e) {}
    },
  },
  created() {
    // Clear cached POS data on page reload when online to avoid stale/outdated data
    // Fresh data will be fetched and cache rebuilt via GetElementsPos()
    // Only clear when online - when offline, preserve cache as it's needed for offline functionality
    try {
      // Check if we're online before clearing cache
      const isOnline = typeof window !== 'undefined' && window.navigator && window.navigator.onLine !== false;
      if (isOnline && Util && Util.offlinePos && Util.offlinePos.clearCache) {
        Util.offlinePos.clearCache();
      }
    } catch (e) {
      // Ignore errors during cache clearing
    }
    
    // Preload the offline-sync toggle from the cached company setting so the
    // POS knows upfront whether to skip the offline UI. Without this, a brief
    // window between initOfflineStatus() and GetElementsPos() resolving would
    // show an "offline" indicator when navigator.onLine reports false on a
    // machine with no internet but a reachable local server (Laragon/XAMPP).
    try {
      const raw = typeof localStorage !== 'undefined' ? localStorage.getItem('pos_receipt_company_setting') : null;
      if (raw) {
        const cached = JSON.parse(raw);
        if (cached && typeof cached.offline_sync_enabled !== 'undefined') {
          this.offlineSyncEnabled = cached.offline_sync_enabled === true
            || cached.offline_sync_enabled === 1
            || cached.offline_sync_enabled === '1';
        }
      }
    } catch (e) {}

    this.initOfflineStatus();
    // When browser signal flips POS to online, immediately confirm backend
    // reachability and run the same reconnect flow as the browser "online"
    // event. This avoids relying solely on the online event for modal/sync
    // gating logic.
    try {
      this.$watch('isOnline', (val, oldVal) => {
        // Only react to offline -> online transitions.
        if (val === true && oldVal === false) {
          // Avoid double work while handleOnline() itself is already probing.
          if (this._posOnlineProbeInProgress) return;
          try { this.handleOnline(); } catch (e) {}
        }
      });
    } catch (e) {}

    // If backend reachability flips from false -> true, show the reconnect modal
    // when there is an active cart, even if the browser `online` event was missed.
    try {
      this.$watch('backendReachable', (val, oldVal) => {
        if (val === true && oldVal !== true) {
          const hadActiveCart = this.details && this.details.length > 0;
          if (hadActiveCart && this.isOnline && !this.onlineReloadModalVisible) {
            try {
              this.$nextTick(() => {
                this.onlineReloadModalVisible = true;
                this.onlineReloadAfterSale = false;
              });
            } catch (e) {
              this.onlineReloadModalVisible = true;
              this.onlineReloadAfterSale = false;
            }
          }
        }
      });
    } catch (e) {}
    // Ensure offline sales badge is accurate immediately after POS refresh,
    // even before any user interaction.
    try {
      this.refreshOfflineSalesCount();
    } catch (e) {}

    this.GetElementsPos(); // This will fetch fresh data and rebuild the cache when online
    this.addPaymentLine();
    this.$watch('warehouses', () => this.refreshCurrentRegister());
    this.$watch(() => this.sale.warehouse_id, () => this.refreshCurrentRegister());
    // Reset POS after successful payment from ModernPaymentModal.
    // Vue 3: component-instance $on is gone — the template's
    // @payment-success handler chains Reset_Pos instead (see
    // onModernPaymentSuccess, end of method).
    this._onPayNow = () => {
      setTimeout(() => {
        // Guard: prevent opening legacy payment modal if total is negative
        if (Number(this.GrandTotal) < 0) {
          const msg = this.$t ? `${this.$t('pos.Total_Payable')} cannot be negative` : 'Total Payable cannot be negative';
          this.makeToast('warning', msg, this.$t ? this.$t('Warning') : 'Warning');
          // Complete the animation of the progress bar.
          NProgress.done();
          return;
        }
        this.paymentLines = [{
          amount:          parseFloat(this.GrandTotal.toFixed(this.priceDecimals)),
          payment_method_id:       2,
        }];
        this.globalPaymentNote = '';
        this.selectedAccount= null; 
        this.$bvModal.show("Add_Payment");
        // Complete the animation of theprogress bar.
        NProgress.done();
      }, 500);
    };
    Fire.$on("pay_now", this._onPayNow);

    this._onDraftDeleted = () => {
      // Calculate if current page would be empty after deletion
      const itemsOnCurrentPage = this.draft_sales.length;
      let pageToLoad = this.draft_sales_page;
      
      // If we're deleting the last item on a page that's not page 1, go to previous page
      if (itemsOnCurrentPage === 1 && this.draft_sales_page > 1) {
        pageToLoad = this.draft_sales_page - 1;
        this.draft_sales_page = pageToLoad;
      }
      
      this.get_Draft_Sales(pageToLoad);
      // Complete the animation of theprogress bar.
      setTimeout(() => NProgress.done(), 500);
    };
    Fire.$on("event_delete_draft_sale", this._onDraftDeleted);

    // Listen for global auto-sync result so we can display the same
    // feedback as when the user clicks the offline sync button.
    try {
      if (typeof window !== 'undefined' && window.Fire && window.Fire.$on) {
        window.Fire.$on('offline-sync:auto-result', this.handleAutoOfflineSyncResult);
      }
    } catch (e) {}

    // ---------- Incremental stock delta sync ----------
    // Periodically ask the backend for just the product_warehouse rows that
    // changed since our last sync. Keeps stock coherent when other cashiers
    // sell the same items without re-fetching the whole catalog.
    try {
      if (typeof window !== 'undefined') {
        this._productsDeltaTimer = setInterval(() => {
          try { this.syncProductsDelta(); } catch (e) {}
        }, 30000);
        this._onProductsDeltaVisibility = () => {
          try {
            if (typeof document !== 'undefined' && document.visibilityState === 'visible') {
              this.syncProductsDelta();
            }
          } catch (e) {}
        };
        if (typeof document !== 'undefined' && document.addEventListener) {
          document.addEventListener('visibilitychange', this._onProductsDeltaVisibility);
        }
      }
    } catch (e) {}

  },
  beforeUnmount() {
    try {
      if (typeof document !== 'undefined' && document.documentElement) {
        document.documentElement.classList.remove('pos-active');
      }
    } catch (e) {}
    // Fire is a module-level bus: without $off each POS visit left its handlers behind.
    try { Fire.$off("pay_now", this._onPayNow); } catch (e) {}
    try { Fire.$off("event_delete_draft_sale", this._onDraftDeleted); } catch (e) {}
    try {
      if (this._scanRedirectHandler) window.removeEventListener('keydown', this._scanRedirectHandler);
    } catch (e) {}
    try {
      if (typeof window !== 'undefined') {
        window.removeEventListener('online', this.handleOnline);
        window.removeEventListener('offline', this.handleOffline);
      }
    } catch (e) {}
    try {
      if (this._posOnlineSignalPollTimer) {
        clearInterval(this._posOnlineSignalPollTimer);
        this._posOnlineSignalPollTimer = null;
      }
    } catch (e) {}
    // Clean up global auto-sync listener
    try {
      if (typeof window !== 'undefined' && window.Fire && window.Fire.$off) {
        window.Fire.$off('offline-sync:auto-result', this.handleAutoOfflineSyncResult);
      }
    } catch (e) {}
    // Stop the incremental stock delta sync timer / visibility listener.
    try {
      if (this._productsDeltaTimer) {
        clearInterval(this._productsDeltaTimer);
        this._productsDeltaTimer = null;
      }
    } catch (e) {}
    try {
      if (this._onProductsDeltaVisibility && typeof document !== 'undefined' && document.removeEventListener) {
        document.removeEventListener('visibilitychange', this._onProductsDeltaVisibility);
        this._onProductsDeltaVisibility = null;
      }
    } catch (e) {}
  }
};
</script>

<style scoped lang="scss" src="./PosPage.scoped.scss"></style>

<!-- Non-scoped block: targets html/body/#app which Vue's scoped CSS cannot reach.
     Util.toggleFullScreen() requests fullscreen on document.documentElement (the
     <html> element), so the :fullscreen pseudo-class lands there. Without these
     rules the browser's default :fullscreen { background: black } shows through
     and the document chain (html → body → #app → .pos-codecanyon) doesn't
     guarantee 100% height, leaving the layout misaligned in fullscreen. -->
<style src="./PosPage.global.css"></style>
