<template>
  <div class="page">
    <PageHeader :title="$t('SystemSettings')" :breadcrumb="[$t('Settings'), $t('SystemSettings')]" />

    <!-- Skeleton mirrors the real two-column layout while settings load. -->
    <a-row v-if="isLoading" :gutter="16">
      <a-col :xs="24" :lg="6" style="margin-bottom: 16px">
        <a-card size="small">
          <a-skeleton active :title="false" :paragraph="{ rows: 10, width: '90%' }" />
        </a-card>
      </a-col>
      <a-col :xs="24" :lg="18">
        <a-skeleton active :paragraph="{ rows: 1 }" style="margin-bottom: 12px" />
        <a-card>
          <a-skeleton active :paragraph="{ rows: 8 }" />
        </a-card>
      </a-col>
    </a-row>

    <a-row v-else :gutter="16">
      <!-- ============================ Navigation ============================ -->
      <a-col :xs="24" :lg="6" style="margin-bottom: 16px">
        <a-card size="small" :body-style="{ padding: '8px 0' }">
          <a-menu
            v-model:selectedKeys="selectedKeys"
            mode="inline"
            class="settings-nav"
            style="border-inline-end: none"
            @click="onMenuClick"
          >
            <a-menu-item-group :title="$t('CompanyName')">
              <a-menu-item key="general"><ShopOutlined /> {{ $t('General') }}</a-menu-item>
              <a-menu-item key="localization"><GlobalOutlined /> {{ $t('Localization') }}</a-menu-item>
              <a-menu-item v-if="showSection.zatca" key="zatca"><AuditOutlined /> {{ $t('SysSettings_ZATCA') }}</a-menu-item>
            </a-menu-item-group>
            <a-menu-item-group :title="$t('Sales')">
              <a-menu-item key="defaults"><ControlOutlined /> {{ $t('Defaults') }}</a-menu-item>
              <a-menu-item key="features"><ThunderboltOutlined /> {{ $t('Features') }}</a-menu-item>
              <a-menu-item key="prefixes"><NumberOutlined /> {{ $t('Prefixes') }}</a-menu-item>
              <a-menu-item key="invoice_pdf"><FilePdfOutlined /> {{ $t('SysSettings_Invoice_PDF') }}</a-menu-item>
              <a-menu-item v-if="showSection.pharmacy" key="pharmacy"><MedicineBoxOutlined /> {{ $t('SysSettings_Pharmacy') }}</a-menu-item>
            </a-menu-item-group>
            <a-menu-item-group :title="$t('System')">
              <a-menu-item key="dashboard"><AppstoreOutlined /> {{ $t('Dashboard') }}</a-menu-item>
              <a-menu-item key="modules"><AppstoreAddOutlined /> {{ $t('SysSettings_Modules') }}</a-menu-item>
              <a-menu-item key="sidebar"><MenuOutlined /> {{ $t('SysSettings_Sidebar_Menu') }}</a-menu-item>
              <a-menu-item key="datatable"><TableOutlined /> {{ $t('SysSettings_DataTable') }}</a-menu-item>
              <a-menu-item key="export"><ExportOutlined /> {{ $t('Export') }}</a-menu-item>
              <a-menu-item key="security"><SafetyOutlined /> {{ $t('Security') }}</a-menu-item>
              <a-menu-item key="backup"><CloudUploadOutlined /> {{ $t('Backup') }}</a-menu-item>
              <a-menu-item key="system"><ToolOutlined /> {{ $t('Maintenance') }}</a-menu-item>
              <a-menu-item v-if="showSection.demo" key="demo"><ExperimentOutlined /> {{ $t('SysSettings_Demo_Data') }}</a-menu-item>
              <a-menu-item key="calendar"><CalendarOutlined /> {{ $t('Calendar') }}</a-menu-item>
            </a-menu-item-group>
            <a-menu-item-group :title="$t('SysSettings_POS')">
              <a-menu-item key="pos_settings"><ControlOutlined /> {{ $t('Pos_Settings') }}</a-menu-item>
              <a-menu-item key="pos_receipt"><FileTextOutlined /> {{ $t('POS_Receipt') }}</a-menu-item>
              <a-menu-item key="network_printing"><PrinterOutlined /> {{ $t('Direct_Network_Printing') }}</a-menu-item>
            </a-menu-item-group>
            <a-menu-item-group :title="$t('SysSettings_Integrations')">
              <a-menu-item key="appearance"><SkinOutlined /> {{ $t('SysSettings_Appearance') }}</a-menu-item>
              <a-menu-item key="mail"><MailOutlined /> {{ $t('mail_settings') }}</a-menu-item>
              <a-menu-item key="sms"><MessageOutlined /> {{ $t('sms_settings') }}</a-menu-item>
              <a-menu-item key="payment"><CreditCardOutlined /> {{ $t('Payment_Gateway') }}</a-menu-item>
              <a-menu-item key="custom_fields"><FormOutlined /> {{ $t('CustomFields') }}</a-menu-item>
              <a-menu-item key="backups"><DatabaseOutlined /> {{ $t('SysSettings_Backup_Archives') }}</a-menu-item>
              <a-menu-item key="devices"><LaptopOutlined /> {{ $t('Login_Device_Management') }}</a-menu-item>
            </a-menu-item-group>
          </a-menu>
        </a-card>
      </a-col>

      <!-- ============================== Content ============================== -->
      <a-col :xs="24" :lg="18">
        <div class="section-head">
          <h3 style="margin: 0 0 2px">{{ currentSection.title }}</h3>
          <div style="color: #8c8c8c; font-size: 13px">{{ currentSection.desc }}</div>
        </div>

        <!-- Embedded settings pages (same components as their standalone
             routes; their own page headers are hidden via CSS below). The
             transition fades sections in/out on tab change. -->
        <transition name="ss-fade" mode="out-in">
        <div v-if="embeddedPages[activeTab]" :key="activeTab" class="embedded">
          <component :is="embeddedPages[activeTab]" />
        </div>

        <a-card v-else :key="'card-' + activeTab">
          <!-- ============================== General ============================== -->
          <template v-if="activeTab === 'general'">
            <a-form layout="vertical" style="max-width: 680px">
              <a-row :gutter="16">
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('CompanyName')">
                    <a-input v-model:value="setting.CompanyName" />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('Phone')">
                    <a-input v-model:value="setting.CompanyPhone" />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('Email')">
                    <a-input v-model:value="setting.email" type="email" />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('Adress')">
                    <a-input v-model:value="setting.CompanyAdress" />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('footer')" :help="$t('SysSettings_Footer_Help')">
                    <a-input v-model:value="setting.footer" :placeholder="`© ${new Date().getFullYear()} M.H · Implemented by M.H`" />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('developed_by')">
                    <a-input v-model:value="setting.developed_by" />
                  </a-form-item>
                </a-col>
                <a-col :span="24">
                  <a-form-item :label="$t('ChangeLogo')">
                    <a-upload
                      :file-list="logoFileList"
                      :before-upload="onLogoPicked"
                      :max-count="1"
                      list-type="picture"
                      accept="image/*"
                      @remove="() => { logoFileList = []; logoFile = null; }"
                    >
                      <a-button><UploadOutlined /> {{ $t('ChangeLogo') }}</a-button>
                    </a-upload>
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('SysSettings_Logo_Width')">
                    <a-slider v-model:value="setting.sidebar_logo_width" :min="16" :max="200" />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('SysSettings_Logo_Height')">
                    <a-slider v-model:value="setting.sidebar_logo_height" :min="16" :max="120" />
                  </a-form-item>
                </a-col>
              </a-row>
            </a-form>
            <a-divider style="margin: 8px 0 0" />
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('SysSettings_Show_Logo') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Show_Logo_Help') }}</div>
              </div>
              <a-switch :checked="asBool(setting.sidebar_show_logo)" @change="v => (setting.sidebar_show_logo = !!v)" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('SysSettings_Show_Name') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Show_Name_Help') }}</div>
              </div>
              <a-switch :checked="!asBool(setting.hide_site_name)" @change="v => (setting.hide_site_name = !v)" />
            </div>
          </template>

          <!-- ============================ Localization ============================ -->
          <template v-else-if="activeTab === 'localization'">
            <a-form layout="vertical" style="max-width: 680px">
              <a-row :gutter="16">
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('DefaultLanguage')">
                    <a-select
                      v-model:value="setting.default_language" show-search option-filter-prop="label"
                      :options="languages.map(l => ({ label: l.name, value: l.locale }))"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('DefaultCurrency')">
                    <a-input value="EGP (ج.م)" readonly />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('Time_Zone')">
                    <a-select
                      v-model:value="setting.timezone" show-search option-filter-prop="label"
                      :options="zonesArray.map(z => ({ label: z.label, value: z.zone }))"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('Date_Format')">
                    <a-select
                      v-model:value="setting.date_format"
                      :options="[
                        { label: 'DD/MM/YYYY', value: 'DD/MM/YYYY' },
                        { label: 'MM/DD/YYYY', value: 'MM/DD/YYYY' },
                        { label: 'YYYY-MM-DD', value: 'YYYY-MM-DD' },
                         { label: 'Shamsi / Jalali (شمسی)', value: 'SHAMSI' },
                      ]"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('Price_Format')">
                    <a-select
                      v-model:value="setting.price_format" allow-clear
                      :options="[
                        { label: '1,234.56 (thousand , decimal .)', value: 'comma_dot' },
                        { label: '1.234,56 (thousand . decimal ,)', value: 'dot_comma' },
                        { label: '1 234,56 (thousand space, decimal ,)', value: 'space_comma' },
                      ]"
                    />
                  </a-form-item>
                </a-col>
              </a-row>
            </a-form>
            <a-divider style="margin: 8px 0 0" />
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Show_Languages') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Show_Languages_Help') }}</div>
              </div>
              <a-switch :checked="asBool(setting.show_language)" @change="v => (setting.show_language = v ? 1 : 0)" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('DarkMode') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Dark_Mode_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.dark_mode" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('SysSettings_RTL') }}</div>
                <div class="setting-help">{{ $t('SysSettings_RTL_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.rtl" />
            </div>
          </template>

          <!-- ============================== Features ============================== -->
          <template v-else-if="activeTab === 'features'">
            <!-- Business type: which specialist product fields show. Visibility only. -->
            <div class="setting-row business-type">
              <div>
                <div class="setting-label">{{ $t('Business_Type') }}</div>
                <div class="setting-help">{{ $t('Business_Type_Help') }}</div>
              </div>
              <div class="business-type-options">
                <a-checkbox v-model:checked="addons.clothing">{{ $t('Business_Type_Clothing') }}</a-checkbox>
                <a-checkbox v-model:checked="setting.pharmacy_mode">{{ $t('Business_Type_Pharmacy') }}</a-checkbox>
                <a-checkbox v-model:checked="addons.electronics">{{ $t('Business_Type_Electronics') }}</a-checkbox>
                <a-checkbox v-if="auth.adminPathEnabled('/products/vehicle-fitment')" v-model:checked="setting.vehicle_fitment_enabled">
                  {{ $t('Business_Type_Auto_Parts') }}
                </a-checkbox>
              </div>
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Enable_3_Decimal_Pricing') }}</div>
                <div class="setting-help">{{ $t('Enable_3_Decimal_Pricing_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.enable_3_decimal_pricing" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('EnableKitchenDisplay') }}</div>
                <div class="setting-help">{{ $t('EnableKitchenDisplay_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.enable_kitchen_display" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Show_Product_GTIN') }}</div>
                <div class="setting-help">{{ $t('Show_Product_GTIN_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.show_product_gtin" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Resize_Product_Images') }}</div>
                <div class="setting-help">{{ $t('Resize_Product_Images_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.product_image_resize" />
            </div>
            <div v-if="setting.product_image_resize" class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Product_Image_Max_Size') }}</div>
                <div class="setting-help">{{ $t('Product_Image_Max_Size_Help') }}</div>
              </div>
              <a-input-number
                v-model:value="setting.product_image_max_size"
                :min="50" :max="5000" :step="100" addon-after="px" style="width: 160px"
              />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Track_Serial_IMEI') }}</div>
                <div class="setting-help">{{ $t('Track_Serial_IMEI_Hint') }}</div>
              </div>
              <a-switch v-model:checked="setting.show_serial_tracking" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Enable_Multi_Pack_Selling') }}</div>
                <div class="setting-help">{{ $t('Enable_Multi_Pack_Selling_Hint') }}</div>
              </div>
              <a-switch v-model:checked="setting.enable_multi_pack_selling" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Auto_Journal_Entries') }}</div>
                <div class="setting-help">{{ $t('Auto_Journal_Entries_Hint') }}</div>
              </div>
              <a-switch v-model:checked="setting.auto_journal_enabled" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('SysSettings_Allow_Overselling') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Allow_Overselling_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.allow_overselling" />
            </div>
          </template>

          <!-- ============================== Defaults ============================== -->
          <template v-else-if="activeTab === 'defaults'">
            <a-form layout="vertical" style="max-width: 680px">
              <a-row :gutter="16">
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('DefaultCustomer')">
                    <a-select
                      v-model:value="setting.client_id" show-search option-filter-prop="label"
                      :options="clients.map(c => ({ label: c.name, value: c.id }))"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('DefaultWarehouse')">
                    <a-select
                      v-model:value="setting.warehouse_id" show-search option-filter-prop="label"
                      :options="warehouses.map(w => ({ label: w.name, value: w.id }))"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('Default_Account')">
                    <a-select
                      v-model:value="setting.default_account_id" allow-clear show-search option-filter-prop="label"
                      :options="accounts.map(a => ({ label: a.account_name, value: a.id }))"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('Default_Payment_Method')">
                    <a-select
                      v-model:value="setting.default_payment_method_id" allow-clear show-search option-filter-prop="label"
                      :options="paymentMethods.map(p => ({ label: p.name, value: p.id }))"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="8">
                  <a-form-item :label="$t('Default_Tax')">
                    <a-input-number v-model:value="setting.default_tax" :min="0" :max="100" style="width: 100%" addon-after="%" />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="8">
                  <a-form-item :label="$t('SysSettings_Point_Rate')">
                    <a-input-number v-model:value="setting.point_to_amount_rate" :min="0" :step="0.01" style="width: 100%" />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="8">
                  <a-form-item :label="$t('Default_SMS_Gateway')">
                    <a-select
                      v-model:value="setting.sms_gateway" allow-clear
                      :options="(smsGateways || []).map(g => ({ label: g.title || g.name || g, value: g.id ?? g.name ?? g }))"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="8">
                  <a-form-item :label="$t('How_many_items_do_you_want_to_display_in_POS')">
                    <a-input-number v-model:value="pos_settings.products_per_page" :min="1" style="width: 100%" />
                  </a-form-item>
                </a-col>
              </a-row>
            </a-form>
            <a-divider style="margin: 8px 0 0" />
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Create_Quotation_with_Stock') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Quotation_Stock_Help') }}</div>
              </div>
              <a-switch :checked="asBool(setting.quotation_with_stock)" @change="v => (setting.quotation_with_stock = v ? 1 : 0)" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Show_Items_Tax') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Items_Tax_Help') }}</div>
              </div>
              <a-switch :checked="asBool(pos_settings.show_items_tax)" @change="v => (pos_settings.show_items_tax = v ? 1 : 0)" />
            </div>
          </template>

          <!-- ============================== Dashboard ============================== -->
          <template v-else-if="activeTab === 'dashboard'">
            <a-form layout="vertical" style="max-width: 680px">
              <a-row :gutter="16">
                <a-col :xs="24" :md="8">
                  <a-form-item :label="$t('Default_Dashboard_Date_Range')">
                    <a-select
                      v-model:value="setting.default_dashboard_date_range"
                      :options="[
                        { label: $t('Today'), value: 'today' },
                        { label: $t('This_Week'), value: 'week' },
                        { label: $t('This_Month'), value: 'month' },
                      ]"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="8">
                  <a-form-item :label="$t('Dashboard_Font_Size')">
                    <a-select
                      v-model:value="setting.dashboard_font_size"
                      :options="[
                        { label: $t('Default'), value: '' },
                        { label: '12px (Small)', value: '12' },
                        { label: '14px (Medium)', value: '14' },
                        { label: '16px (Large)', value: '16' },
                        { label: '18px (Extra large)', value: '18' },
                      ]"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="8">
                  <a-form-item :label="$t('Dashboard_Font_Family')">
                    <a-select v-model:value="setting.dashboard_font_family" :options="fontFamilyOptions" />
                  </a-form-item>
                </a-col>
              </a-row>

              <a-form-item :label="$t('Default_Dashboard_Widget_Order')">
                <a-list size="small" bordered :data-source="sectionOrderList" style="max-width: 520px">
                  <template #renderItem="{ item, index }">
                    <a-list-item>
                      <span>{{ index + 1 }}. {{ $t(item.labelKey) }}</span>
                      <a-space>
                        <a-button size="small" :disabled="index === 0" @click="moveSection(index, -1)"><UpOutlined /></a-button>
                        <a-button size="small" :disabled="index === sectionOrderList.length - 1" @click="moveSection(index, 1)"><DownOutlined /></a-button>
                      </a-space>
                    </a-list-item>
                  </template>
                </a-list>
                <a-button size="small" style="margin-top: 8px" @click="resetSectionOrder">{{ $t('Reset_to_Default') }}</a-button>
              </a-form-item>
            </a-form>
          </template>

          <!-- ============================== DataTable ============================== -->
          <template v-else-if="activeTab === 'datatable'">
            <a-alert
              type="info" show-icon style="margin-bottom: 16px; max-width: 680px"
              :message="$t('SysSettings_DT_Saved_Device')"
              :description="$t('SysSettings_DT_Saved_Device_Help')"
            />
            <a-form layout="vertical" style="max-width: 680px">
              <a-row :gutter="16">
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('SysSettings_Font_Family')">
                    <a-select
                      :value="dtStore.fontFamily"
                      :options="[
                        { label: 'Default (Ant Design)', value: 'default' },
                        { label: 'Monospace', value: 'mono' },
                        { label: 'System UI', value: 'system' },
                        { label: 'Serif', value: 'serif' },
                      ]"
                      @change="v => dtStore.set({ fontFamily: v })"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="12" :md="6">
                  <a-form-item :label="$t('SysSettings_Font_Size')">
                    <a-input-number
                      :value="dtStore.fontSize" :min="11" :max="18" style="width: 100%"
                      @change="v => dtStore.set({ fontSize: Number(v) || 13 })"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="12" :md="6">
                  <a-form-item :label="$t('SysSettings_Row_Density')">
                    <a-select
                      :value="dtStore.density"
                      :options="[
                        { label: 'Compact', value: 'small' },
                        { label: 'Medium', value: 'middle' },
                        { label: 'Large', value: 'large' },
                      ]"
                      @change="v => dtStore.set({ density: v })"
                    />
                  </a-form-item>
                </a-col>
              </a-row>

              <a-row :gutter="[16, 8]">
                <a-col :xs="12" :md="8">
                  <a-form-item :label="$t('SysSettings_Cell_Borders')">
                    <a-switch :checked="dtStore.bordered" @change="v => dtStore.set({ bordered: v })" />
                  </a-form-item>
                </a-col>
                <a-col :xs="12" :md="8">
                  <a-form-item :label="$t('SysSettings_Striped_Rows')">
                    <a-switch :checked="dtStore.striped" @change="v => dtStore.set({ striped: v })" />
                  </a-form-item>
                </a-col>
                <a-col :xs="12" :md="8">
                  <a-form-item :label="$t('SysSettings_Sortable_Columns')">
                    <a-switch :checked="dtStore.autoSort" @change="v => dtStore.set({ autoSort: v })" />
                  </a-form-item>
                </a-col>
              </a-row>

              <a-divider orientation="left" style="margin: 8px 0 16px">{{ $t('SysSettings_Table_Header') }}</a-divider>
              <a-row :gutter="[16, 8]">
                <a-col :xs="12" :md="6">
                  <a-form-item :label="$t('SysSettings_Font_Weight')">
                    <a-select
                      :value="dtStore.headerWeight"
                      :options="[
                        { label: 'Normal', value: '400' },
                        { label: 'Medium', value: '500' },
                        { label: 'Semibold', value: '600' },
                        { label: 'Bold', value: '700' },
                      ]"
                      @change="v => dtStore.set({ headerWeight: v })"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="12" :md="6">
                  <a-form-item :label="$t('SysSettings_Font_Size')">
                    <a-input-number
                      :value="dtStore.headerFontSize" :min="11" :max="18" style="width: 100%"
                      @change="v => dtStore.set({ headerFontSize: Number(v) || 14 })"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="12" :md="6">
                  <a-form-item :label="$t('SysSettings_Uppercase')">
                    <a-switch :checked="dtStore.headerUppercase" @change="v => dtStore.set({ headerUppercase: v })" />
                  </a-form-item>
                </a-col>
              </a-row>
              <a-row :gutter="[16, 8]">
                <a-col :xs="12" :md="6">
                  <a-form-item :label="$t('SysSettings_Background_Color')">
                    <a-space>
                      <input
                        type="color" class="dt-color-input"
                        :value="dtStore.headerBg || '#fafafa'"
                        @input="e => dtStore.set({ headerBg: e.target.value })"
                      />
                      <a-button v-if="dtStore.headerBg" size="small" @click="dtStore.set({ headerBg: '' })">
                        {{ $t('Reset') }}
                      </a-button>
                    </a-space>
                  </a-form-item>
                </a-col>
                <a-col :xs="12" :md="6">
                  <a-form-item :label="$t('SysSettings_Text_Color')">
                    <a-space>
                      <input
                        type="color" class="dt-color-input"
                        :value="dtStore.headerColor || '#000000'"
                        @input="e => dtStore.set({ headerColor: e.target.value })"
                      />
                      <a-button v-if="dtStore.headerColor" size="small" @click="dtStore.set({ headerColor: '' })">
                        {{ $t('Reset') }}
                      </a-button>
                    </a-space>
                  </a-form-item>
                </a-col>
              </a-row>

              <a-divider orientation="left" style="margin: 8px 0 16px">{{ $t('SysSettings_Toolbar_Components') }}</a-divider>
              <a-row :gutter="[16, 8]">
                <a-col :xs="12" :md="8">
                  <a-form-item :label="$t('Search')">
                    <a-switch :checked="dtStore.showSearch" @change="v => dtStore.set({ showSearch: v })" />
                  </a-form-item>
                </a-col>
                <a-col :xs="12" :md="8">
                  <a-form-item :label="$t('SysSettings_Column_Visibility')">
                    <a-switch :checked="dtStore.showColumns" @change="v => dtStore.set({ showColumns: v })" />
                  </a-form-item>
                </a-col>
                <a-col :xs="12" :md="8">
                  <a-form-item :label="$t('Refresh')">
                    <a-switch :checked="dtStore.showRefresh" @change="v => dtStore.set({ showRefresh: v })" />
                  </a-form-item>
                </a-col>
              </a-row>

              <a-button size="small" @click="dtStore.reset()">{{ $t('Reset_to_Default') }}</a-button>

              <!-- Live preview -->
              <a-divider orientation="left" style="margin: 20px 0 12px">{{ $t('Preview') }}</a-divider>
              <a-table
                :columns="dtPreviewColumns"
                :data-source="dtPreviewRows"
                :pagination="false"
                :size="dtStore.density"
                :bordered="dtStore.bordered"
                :row-class-name="(_r, i) => (dtStore.striped && i % 2 === 1 ? 'dt-preview-striped' : '')"
                row-key="ref"
                :style="{
                  '--dtp-font': dtStore.fontStack || 'inherit',
                  '--dtp-size': dtStore.fontSize + 'px',
                  '--dtp-th-weight': dtStore.headerWeight || '600',
                  '--dtp-th-size': (dtStore.headerFontSize || 14) + 'px',
                  '--dtp-th-transform': dtStore.headerUppercase ? 'uppercase' : 'none',
                  ...(dtStore.headerBg ? { '--dtp-th-bg': dtStore.headerBg } : {}),
                  ...(dtStore.headerColor ? { '--dtp-th-color': dtStore.headerColor } : {}),
                }"
                class="dt-preview"
                :class="{ 'dtp-th-bg': !!dtStore.headerBg, 'dtp-th-color': !!dtStore.headerColor }"
              />
            </a-form>
          </template>

          <!-- ============================== Export ============================== -->
          <template v-else-if="activeTab === 'export'">
            <div class="setting-row" style="border-top: none; padding-top: 0">
              <div>
                <div class="setting-label">{{ $t('SysSettings_Export_Full') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Export_Full_Help') }}</div>
              </div>
              <a-switch :checked="exportForm.scope !== 'page'" @change="v => (exportForm.scope = v ? 'all' : 'page')" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('SysSettings_Totals_Row') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Totals_Row_Help') }}</div>
              </div>
              <a-switch v-model:checked="exportForm.totals" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('SysSettings_PDF_Orientation') }}</div>
                <div class="setting-help">{{ $t('SysSettings_PDF_Orientation_Help') }}</div>
              </div>
              <a-radio-group v-model:value="exportForm.pdf_orientation" size="small">
                <a-radio-button value="landscape">{{ $t('Landscape') }}</a-radio-button>
                <a-radio-button value="portrait">{{ $t('Portrait') }}</a-radio-button>
              </a-radio-group>
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('SysSettings_Filename_Date') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Filename_Date_Help') }}</div>
              </div>
              <a-switch v-model:checked="exportForm.filename_date" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('SysSettings_PDF_Meta') }}</div>
                <div class="setting-help">{{ $t('SysSettings_PDF_Meta_Help') }}</div>
              </div>
              <a-switch v-model:checked="exportForm.pdf_meta" />
            </div>
          </template>

          <!-- ============================== Prefixes ============================== -->
          <template v-else-if="activeTab === 'prefixes'">
            <a-form layout="vertical" style="max-width: 680px">
              <a-row :gutter="16">
                <a-col v-for="p in prefixFields" :key="p.field" :xs="12" :md="8">
                  <a-form-item :label="$t(p.label)">
                    <a-input v-model:value="setting[p.field]" :placeholder="p.example" />
                  </a-form-item>
                </a-col>
              </a-row>
            </a-form>
          </template>

          <!-- The Invoice Format tab was dissolved: the format select moved to
               POS Settings, the footer to Invoice PDF. The on-screen logo size
               fields (invoice_logo_width/height) have no UI anymore but stay
               in the save payload so the stored values are preserved. -->

          <!-- ============================== ZATCA ============================== -->
          <template v-else-if="activeTab === 'zatca'">
            <div class="setting-row" style="border-top: none; padding-top: 0">
              <div>
                <div class="setting-label">{{ $t('Enable_ZATCA_QR_on_Sales_Receipts') }}</div>
                <div class="setting-help">{{ $t('SysSettings_ZATCA_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.zatca_enabled" />
            </div>
            <a-form layout="vertical" style="max-width: 680px; margin-top: 12px">
              <a-row :gutter="16">
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('VAT_Number')">
                    <a-input v-model:value="setting.vat_number" />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('CompanyNameArabic')">
                    <a-input v-model:value="setting.company_name_ar" dir="rtl" />
                  </a-form-item>
                </a-col>
              </a-row>
            </a-form>
          </template>

          <!-- ============================== Pharmacy ============================== -->
          <template v-else-if="activeTab === 'pharmacy'">
            <div class="setting-row" style="border-top: none; padding-top: 0">
              <div>
                <div class="setting-label">{{ $t('Pharmacy_Mode') }}</div>
                <div class="setting-help">{{ $t('Track_Batches_Expiry_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.pharmacy_mode" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Expiry_Warning_Days') }}</div>
                <div class="setting-help">{{ $t('Expiry_Warning_Days_Help') }}</div>
              </div>
              <a-input-number v-model:value="setting.expiry_warning_days" :min="0" style="width: 120px" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Block_Expired_Sale') }}</div>
                <div class="setting-help">{{ $t('Block_Expired_Sale_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.block_expired_sale" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Print_Expiry_On_Receipt') }}</div>
                <div class="setting-help">{{ $t('Print_Expiry_On_Receipt_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.print_expiry_on_receipt" />
            </div>
          </template>

          <!-- ============================== Backup ============================== -->
          <template v-else-if="activeTab === 'backup'">
            <div class="setting-row" style="border-top: none; padding-top: 0">
              <div>
                <div class="setting-label">{{ $t('SysSettings_Cloud_Backup') }}</div>
                <div class="setting-help">
                  {{ $t('SysSettings_Cloud_Backup_Help') }}
                  <router-link to="/settings/backup">{{ $t('SysSettings_Manage_Backups') }}</router-link>
                </div>
              </div>
              <a-switch v-model:checked="setting.backup_cloud_enabled" />
            </div>
            <a-form v-if="setting.backup_cloud_enabled" layout="vertical" style="max-width: 680px; margin-top: 12px">
              <a-row :gutter="16">
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('SysSettings_Provider')">
                    <a-select
                      v-model:value="setting.backup_cloud_provider" allow-clear
                      :options="[
                        { label: 'S3-compatible', value: 's3' },
                        { label: 'Google Drive', value: 'gdrive' },
                        { label: 'Dropbox', value: 'dropbox' },
                      ]"
                    />
                  </a-form-item>
                </a-col>
                <a-col :xs="24" :md="12">
                  <a-form-item :label="$t('SysSettings_Path')">
                    <a-input v-model:value="setting.backup_cloud_path" />
                  </a-form-item>
                </a-col>
              </a-row>
              <a-row :gutter="16" v-if="setting.backup_cloud_provider === 's3'">
                <a-col :xs="24" :md="8"><a-form-item label="Bucket"><a-input v-model:value="setting.backup_s3_bucket" /></a-form-item></a-col>
                <a-col :xs="24" :md="8"><a-form-item label="Region"><a-input v-model:value="setting.backup_s3_region" /></a-form-item></a-col>
                <a-col :xs="24" :md="8"><a-form-item label="Endpoint"><a-input v-model:value="setting.backup_s3_endpoint" /></a-form-item></a-col>
                <a-col :xs="24" :md="8"><a-form-item label="Access key"><a-input v-model:value="setting.backup_s3_access_key" /></a-form-item></a-col>
                <a-col :xs="24" :md="8"><a-form-item label="Secret key"><a-input-password v-model:value="setting.backup_s3_secret_key" /></a-form-item></a-col>
                <a-col :xs="24" :md="8"><a-form-item label=" "><span><a-switch v-model:checked="setting.backup_s3_path_style" size="small" /> Path-style URLs</span></a-form-item></a-col>
              </a-row>
              <a-row :gutter="16" v-if="setting.backup_cloud_provider === 'gdrive'">
                <a-col :xs="24" :md="12"><a-form-item label="Folder ID"><a-input v-model:value="setting.backup_gdrive_folder_id" /></a-form-item></a-col>
                <a-col :xs="24" :md="12"><a-form-item label="Client ID"><a-input v-model:value="setting.backup_gdrive_client_id" /></a-form-item></a-col>
                <a-col :xs="24" :md="12"><a-form-item label="Client secret"><a-input-password v-model:value="setting.backup_gdrive_client_secret" /></a-form-item></a-col>
                <a-col :xs="24" :md="12"><a-form-item label="Access token"><a-input-password v-model:value="setting.backup_gdrive_access_token" /></a-form-item></a-col>
                <a-col :xs="24" :md="12"><a-form-item label="Refresh token"><a-input-password v-model:value="setting.backup_gdrive_refresh_token" /></a-form-item></a-col>
              </a-row>
              <a-row :gutter="16" v-if="setting.backup_cloud_provider === 'dropbox'">
                <a-col :xs="24" :md="12"><a-form-item :label="$t('SysSettings_Path')"><a-input v-model:value="setting.backup_dropbox_path" /></a-form-item></a-col>
                <a-col :xs="24" :md="12"><a-form-item label="Access token"><a-input-password v-model:value="setting.backup_dropbox_access_token" /></a-form-item></a-col>
              </a-row>
            </a-form>
          </template>

          <!-- ============================== Security ============================== -->
          <template v-else-if="activeTab === 'security'">
            <div class="setting-row" style="border-top: none; padding-top: 0">
              <div>
                <div class="setting-label">{{ $t('SysSettings_Auto_Logout') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Auto_Logout_Help') }}</div>
              </div>
              <a-space>
                <a-radio-group v-model:value="sessionTimeoutPreset" size="small">
                  <a-radio-button value="off">{{ $t('SysSettings_Off') }}</a-radio-button>
                  <a-radio-button value="15">15m</a-radio-button>
                  <a-radio-button value="30">30m</a-radio-button>
                  <a-radio-button value="60">60m</a-radio-button>
                  <a-radio-button value="custom">{{ $t('Custom') }}</a-radio-button>
                </a-radio-group>
                <a-input-number
                  v-if="sessionTimeoutPreset === 'custom'"
                  v-model:value="sessionTimeoutCustom" :min="1" size="small" style="width: 90px"
                  @change="v => (setting.session_timeout_minutes = v)"
                />
              </a-space>
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Login_Device_Management') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Login_Devices_Help') }}</div>
              </div>
              <a-button size="small" @click="onMenuClick({ key: 'devices' })">{{ $t('View') }}</a-button>
            </div>
          </template>

          <!-- ============================== Maintenance ============================== -->
          <template v-else-if="activeTab === 'system'">
            <div class="setting-row" style="border-top: none; padding-top: 0">
              <div>
                <div class="setting-label">{{ $t('SysSettings_Debug_Mode') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Debug_Mode_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.debug_mode" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('SysSettings_Offline_Sync') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Offline_Sync_Help') }}</div>
              </div>
              <a-switch v-model:checked="setting.offline_sync_enabled" />
            </div>
            <div class="setting-row">
              <div>
                <div class="setting-label">{{ $t('Clear_Cache') }}</div>
                <div class="setting-help">{{ $t('SysSettings_Clear_Cache_Help') }}</div>
              </div>
              <a-button :loading="clearingCache" @click="clearCache"><ClearOutlined /> {{ $t('Clear_Cache') }}</a-button>
            </div>
          </template>

          <!-- ============================== Calendar ============================== -->
          <template v-else-if="activeTab === 'calendar'">
            <a-skeleton v-if="calendarLoading" active :paragraph="{ rows: 5 }" />
            <template v-else>
            <a-alert
              :type="calendarForm.google_calendar_connected ? 'success' : 'info'" show-icon
              :message="calendarForm.google_calendar_connected ? $t('SysSettings_GCal_Connected') : $t('SysSettings_GCal_Not_Connected')"
              style="margin-bottom: 16px; max-width: 680px"
            >
              <template #description>
                <a v-if="!calendarForm.google_calendar_connected && calendarForm.google_calendar_connect_url" :href="calendarForm.google_calendar_connect_url">{{ $t('Connect') }}</a>
                <a v-else-if="calendarForm.google_calendar_connected && calendarForm.google_calendar_disconnect_url" :href="calendarForm.google_calendar_disconnect_url">{{ $t('Disconnect') }}</a>
              </template>
            </a-alert>
            <a-form layout="vertical" style="max-width: 680px">
              <a-row :gutter="16">
                <a-col :xs="24" :md="12"><a-form-item label="Client ID"><a-input v-model:value="calendarForm.google_calendar_client_id" /></a-form-item></a-col>
                <a-col :xs="24" :md="12"><a-form-item label="Client secret"><a-input-password v-model:value="calendarForm.google_calendar_client_secret" /></a-form-item></a-col>
                <a-col :xs="24" :md="12"><a-form-item label="Redirect URI"><a-input v-model:value="calendarForm.google_calendar_redirect_uri" /></a-form-item></a-col>
                <a-col :xs="24" :md="12"><a-form-item label="Calendar ID"><a-input v-model:value="calendarForm.google_calendar_calendar_id" /></a-form-item></a-col>
              </a-row>
            </a-form>
            </template>
          </template>

          <!-- Save bar -->
          <a-divider style="margin: 20px 0 16px" />
          <a-button
            v-if="activeTab === 'calendar'"
            type="primary" :loading="calendarSaving" @click="saveCalendar"
          >
            {{ $t('submit') }}
          </a-button>
          <a-button v-else type="primary" :loading="saving" @click="save">
            {{ $t('submit') }}
          </a-button>
        </a-card>
        </transition>
      </a-col>
    </a-row>
  </div>
</template>

<script setup>
/**
 * System settings hub. The legacy page fused ~23 tabs; domains that already
 * have dedicated migrated pages (appearance, PWA, mail, SMS, payment
 * gateway, POS settings/receipt, custom fields, backup archive list, login
 * devices) are LINKED, not duplicated. This page owns the core settings
 * record:
 * - GET get_Settings_data_api?include_secrets=1 → {settings, currencies,
 *   clients, warehouses, accounts, payment_methods, sms_gateway, zones_array,
 *   languages}
 * - POST settings/{id} (FormData + _method=put) — sends the FULL legacy field
 *   list every save, so unrendered fields still round-trip losslessly
 * - sidecar PUT pos_settings/{id} {products_per_page, show_items_tax}
 * - GET clear_cache; GET/PATCH settings/calendar (Google Calendar)
 * Post-save side effects kept: date_format → localStorage app_date_format,
 * price format + decimals caches, ui-store dark/rtl sync, locale switch.
 */
import { ref, computed, onMounted, h } from 'vue';
import { message, Skeleton } from 'ant-design-vue';
import { useI18n } from 'vue-i18n';
import { defineAsyncComponent } from 'vue';
import {
  UploadOutlined, UpOutlined, DownOutlined, ClearOutlined,
  ShopOutlined, GlobalOutlined, AuditOutlined, ControlOutlined, ExportOutlined,
  ThunderboltOutlined, NumberOutlined, FileTextOutlined, FilePdfOutlined, MedicineBoxOutlined,
  AppstoreOutlined, AppstoreAddOutlined, SafetyOutlined, CloudUploadOutlined, ToolOutlined,
  CalendarOutlined, SkinOutlined, MailOutlined, MessageOutlined,
  CreditCardOutlined, FormOutlined, DatabaseOutlined, LaptopOutlined,
  MenuOutlined, ExperimentOutlined, TableOutlined, PrinterOutlined,
} from '@ant-design/icons-vue';
import PageHeader from '../../components/PageHeader.vue';
import { useUiStore } from '../../stores/ui';
import { useAuthStore } from '../../stores/auth';
import { useDatatableStore } from '../../stores/datatable';
import http from '../../lib/http';
import { uploadForm } from '../../lib/upload';
import { apiError } from '../../lib/apiError';

const { t, locale } = useI18n();
const ui = useUiStore();
const auth = useAuthStore();

/* --------------------------- DataTable preferences (device-local) */
const dtStore = useDatatableStore();
const dtPreviewColumns = [
  { title: 'Reference', dataIndex: 'ref', key: 'ref' },
  { title: 'Name', dataIndex: 'name', key: 'name' },
  { title: 'Amount', dataIndex: 'amount', key: 'amount', align: 'right' },
];
const dtPreviewRows = [
  { ref: 'SL-2941', name: 'Sarah Miller', amount: '1,284.00' },
  { ref: 'SL-2940', name: 'Omar Khalil', amount: '96.20' },
  { ref: 'SL-2939', name: 'Lina Berrada', amount: '452.75' },
];

const isLoading = ref(true);
const saving = ref(false);
const activeTab = ref('general');

// Sections a deployment can hide through a path flag in settings.module_flags
// (same mechanism as '/products/vehicle-fitment'): ZATCA (Saudi e-invoicing),
// Pharmacy (batch/expiry) and Demo Data. A section whose feature is switched
// ON at load time stays visible so it can still be configured / turned off.
const loadedFeatures = ref({ zatca: false, pharmacy: false });
const showSection = computed(() => ({
  zatca: auth.adminPathEnabled('/settings/zatca') || loadedFeatures.value.zatca,
  pharmacy: auth.adminPathEnabled('/settings/pharmacy') || loadedFeatures.value.pharmacy,
  demo: auth.adminPathEnabled('/settings/demo-data'),
}));
const selectedKeys = ref(['general']);

// Domains with dedicated migrated pages, embedded here as sections so the
// whole settings surface lives on ONE page like legacy. Loaded lazily —
// a section's chunk only downloads when it is opened.
// While a section's chunk downloads, show a skeleton instead of a blank hole.
const SectionLoading = {
  name: 'SectionLoading',
  render: () => h('div', { class: 'section-loading' }, [
    h(Skeleton, { active: true, paragraph: { rows: 6 } }),
  ]),
};
const lazySection = loader => defineAsyncComponent({ loader, loadingComponent: SectionLoading, delay: 120 });

const embeddedPages = {
  appearance: lazySection(() => import('./AppearanceSettings.vue')),
  pos_settings: lazySection(() => import('./PosSettings.vue')),
  pos_receipt: lazySection(() => import('./PosReceipt.vue')),
  network_printing: lazySection(() => import('./DirectNetworkPrinting.vue')),
  mail: lazySection(() => import('./MailSettings.vue')),
  sms: lazySection(() => import('./SmsSettings.vue')),
  payment: lazySection(() => import('./PaymentGateway.vue')),
  custom_fields: lazySection(() => import('./CustomFields.vue')),
  backups: lazySection(() => import('./Backup.vue')),
  devices: lazySection(() => import('./LoginDevices.vue')),
  sidebar: lazySection(() => import('./SidebarMenuManager.vue')),
  modules: lazySection(() => import('./ModuleToggles.vue')),
  invoice_pdf: lazySection(() => import('./InvoicePdfSettings.vue')),
  demo: lazySection(() => import('./DemoDataGenerator.vue')),
};

function onMenuClick({ key }) {
  activeTab.value = String(key);
  selectedKeys.value = [String(key)];
  // Tab-scoped data loads on first open only (then cached in memory).
  if (key === 'calendar' && !calendarLoaded.value && !calendarLoading.value) loadCalendar();
}

const currentSection = computed(() => ({
  general: { title: t('General'), desc: t('SysSettings_general_Desc') },
  localization: { title: t('Localization'), desc: t('SysSettings_localization_Desc') },
  zatca: { title: t('SysSettings_ZATCA'), desc: t('SysSettings_zatca_Desc') },
  defaults: { title: t('Defaults'), desc: t('SysSettings_defaults_Desc') },
  features: { title: t('Features'), desc: t('SysSettings_features_Desc') },
  prefixes: { title: t('Prefixes'), desc: t('SysSettings_prefixes_Desc') },
  invoice_pdf: { title: t('SysSettings_Invoice_PDF'), desc: t('SysSettings_invoice_pdf_Desc') },
  pharmacy: { title: t('SysSettings_Pharmacy'), desc: t('SysSettings_pharmacy_Desc') },
  dashboard: { title: t('Dashboard'), desc: t('SysSettings_dashboard_Desc') },
  modules: { title: t('SysSettings_Modules'), desc: t('SysSettings_modules_Desc') },
  sidebar: { title: t('SysSettings_Sidebar_Menu'), desc: t('SysSettings_sidebar_Desc') },
  datatable: { title: t('SysSettings_DataTable'), desc: t('SysSettings_datatable_Desc') },
  export: { title: t('Export'), desc: t('SysSettings_export_Desc') },
  demo: { title: t('SysSettings_Demo_Data'), desc: t('SysSettings_demo_Desc') },
  security: { title: t('Security'), desc: t('SysSettings_security_Desc') },
  backup: { title: t('Backup'), desc: t('SysSettings_backup_Desc') },
  system: { title: t('Maintenance'), desc: t('SysSettings_system_Desc') },
  calendar: { title: t('Calendar'), desc: t('SysSettings_calendar_Desc') },
  appearance: { title: t('SysSettings_Appearance'), desc: t('SysSettings_appearance_Desc') },
  pos_settings: { title: t('Pos_Settings'), desc: t('SysSettings_pos_settings_Desc') },
  pos_receipt: { title: t('POS_Receipt'), desc: t('SysSettings_pos_receipt_Desc') },
  network_printing: { title: t('Direct_Network_Printing'), desc: t('SysSettings_network_printing_Desc') },
  mail: { title: t('mail_settings'), desc: t('SysSettings_mail_Desc') },
  sms: { title: t('sms_settings'), desc: t('SysSettings_sms_Desc') },
  payment: { title: t('Payment_Gateway'), desc: t('SysSettings_payment_Desc') },
  custom_fields: { title: t('CustomFields'), desc: t('SysSettings_custom_fields_Desc') },
  backups: { title: t('SysSettings_Backup_Archives'), desc: t('SysSettings_backups_Desc') },
  devices: { title: t('Login_Device_Management'), desc: t('SysSettings_devices_Desc') },
}[activeTab.value] || { title: '', desc: '' }));

const setting = ref({});
// Business-type add-ons kept in settings.product_addons (missing = shown).
const addons = ref({ clothing: true, electronics: true });
const pos_settings = ref({});
const clients = ref([]);
const warehouses = ref([]);
const accounts = ref([]);
const paymentMethods = ref([]);
const smsGateways = ref([]);
const zonesArray = ref([]);
const languages = ref([]);

const logoFile = ref(null);
const logoFileList = ref([]);

function asBool(v) {
  return v === 1 || v === '1' || v === true;
}

const fontFamilyOptions = [
  { label: 'System default', value: '' },
  { label: 'Inherit', value: 'inherit' },
  { label: 'Arial', value: 'Arial, sans-serif' },
  { label: 'Georgia', value: 'Georgia, serif' },
  { label: 'Times New Roman', value: '"Times New Roman", Times, serif' },
  { label: 'Verdana', value: 'Verdana, Geneva, sans-serif' },
  { label: 'Tahoma', value: 'Tahoma, Geneva, sans-serif' },
  { label: 'Segoe UI', value: '"Segoe UI", Tahoma, sans-serif' },
  { label: 'System UI', value: 'system-ui, -apple-system, sans-serif' },
];

/* -------------------------------------------------------------- export */
// Mirrors the defaults in lib/exporters.js exportPrefs(); stored as JSON in
// settings.export_settings and served to every user via get_user_auth.
const EXPORT_DEFAULTS = { scope: 'all', totals: true, pdf_orientation: 'landscape', filename_date: false, pdf_meta: false };
const exportForm = ref({ ...EXPORT_DEFAULTS });

function syncExportForm() {
  let stored = setting.value.export_settings;
  try {
    if (typeof stored === 'string') stored = JSON.parse(stored);
  } catch (e) { stored = null; }
  exportForm.value = { ...EXPORT_DEFAULTS, ...(stored && typeof stored === 'object' ? stored : {}) };
}

/* ------------------------------------------------------------- prefixes */
const prefixFields = [
  { field: 'sale_prefix', label: 'Sales', example: 'SL' },
  { field: 'purchase_prefix', label: 'Purchases', example: 'PR' },
  { field: 'quotation_prefix', label: 'Quotations', example: 'QT' },
  { field: 'adjustment_prefix', label: 'Adjustment', example: 'AD' },
  { field: 'transfer_prefix', label: 'Transfer', example: 'TR' },
  { field: 'sale_return_prefix', label: 'SalesReturn', example: 'RS' },
  { field: 'purchase_return_prefix', label: 'PurchasesReturn', example: 'RP' },
];

/* ----------------------------------------------------- dashboard sections */
const DEFAULT_SECTIONS = [
  { id: 'header', labelKey: 'Dashboard_Header' },
  { id: 'stat_cards_1', labelKey: 'Dashboard_Stat_Cards_1' },
  { id: 'stat_cards_2', labelKey: 'Dashboard_Stat_Cards_2' },
  { id: 'chart_sales_purchases', labelKey: 'Dashboard_Chart_Sales_Purchases' },
  { id: 'chart_top_selling', labelKey: 'Dashboard_Chart_Top_Selling' },
  { id: 'sales_by_payment_stock_value', labelKey: 'Dashboard_Sales_By_Payment_Stock' },
  { id: 'chart_payment_sent_received', labelKey: 'Dashboard_Chart_Payment_Sent_Received' },
  { id: 'chart_top_customers', labelKey: 'Dashboard_Chart_Top_Customers' },
  { id: 'table_stock_alert', labelKey: 'StockAlert' },
  { id: 'table_top_selling_products', labelKey: 'Top_Selling_Products' },
  { id: 'table_recent_sales', labelKey: 'Recent_Sales' },
];
const sectionOrderList = ref([]);

function syncSectionOrder() {
  let order = [];
  try {
    const raw = setting.value.dashboard_section_order;
    if (raw && typeof raw === 'string') order = JSON.parse(raw);
    else if (Array.isArray(raw)) order = raw;
  } catch (e) { /* fall back to defaults */ }
  const byId = {};
  DEFAULT_SECTIONS.forEach(s => { byId[s.id] = s; });
  const ordered = [];
  order.forEach(id => {
    if (byId[id]) { ordered.push(byId[id]); delete byId[id]; }
  });
  DEFAULT_SECTIONS.forEach(s => { if (byId[s.id]) ordered.push(s); });
  sectionOrderList.value = ordered;
}
function commitSectionOrder() {
  setting.value.dashboard_section_order = JSON.stringify(sectionOrderList.value.map(x => x.id));
}
function moveSection(index, dir) {
  const arr = sectionOrderList.value;
  const target = index + dir;
  if (target < 0 || target >= arr.length) return;
  [arr[index], arr[target]] = [arr[target], arr[index]];
  commitSectionOrder();
}
function resetSectionOrder() {
  sectionOrderList.value = [...DEFAULT_SECTIONS];
  commitSectionOrder();
}

/* -------------------------------------------------------- session timeout */
const sessionTimeoutCustom = ref(null);
const sessionTimeoutPreset = computed({
  get() {
    const v = setting.value.session_timeout_minutes;
    if (v == null || v === '' || Number(v) <= 0) return 'off';
    if ([15, 30, 60].includes(Number(v))) return String(Number(v));
    return 'custom';
  },
  set(val) {
    if (val === 'off') {
      setting.value.session_timeout_minutes = null;
    } else if (val === 'custom') {
      if (!sessionTimeoutCustom.value) {
        const current = Number(setting.value.session_timeout_minutes);
        sessionTimeoutCustom.value = (!Number.isNaN(current) && current > 0) ? current : 15;
      }
      setting.value.session_timeout_minutes = sessionTimeoutCustom.value;
    } else {
      setting.value.session_timeout_minutes = Number(val);
    }
  },
});

/* ------------------------------------------------------------------ logo */
function onLogoPicked(file) {
  logoFile.value = file;
  logoFileList.value = [file];
  return false;
}

/* ------------------------------------------------------------------ save */
async function save() {
  saving.value = true;
  const s = setting.value;
  const fd = new FormData();
  fd.append('client', s.client_id);
  fd.append('warehouse', s.warehouse_id);
  fd.append('default_account', s.default_account_id || '');
  fd.append('default_payment_method', s.default_payment_method_id || '');
  fd.append('email', s.email);
  fd.append('logo', logoFile.value || s.logo);
  fd.append('CompanyName', s.CompanyName);
  fd.append('CompanyPhone', s.CompanyPhone);
  fd.append('CompanyAdress', s.CompanyAdress);
  fd.append('company_name_ar', s.company_name_ar || '');
  fd.append('vat_number', s.vat_number || '');
  fd.append('zatca_enabled', s.zatca_enabled ? 1 : 0);
  fd.append('footer', s.footer);
  fd.append('developed_by', s.developed_by);
  fd.append('default_language', s.default_language);
  fd.append('sms_gateway', s.sms_gateway);
  fd.append('is_invoice_footer', s.is_invoice_footer);
  fd.append('invoice_footer', s.invoice_footer);
  fd.append('invoice_format', s.invoice_format || 'thermal');
  fd.append('invoice_logo_width', s.invoice_logo_width || 180);
  fd.append('invoice_logo_height', s.invoice_logo_height || 60);
  fd.append('sidebar_logo_width', s.sidebar_logo_width || 32);
  fd.append('sidebar_logo_height', s.sidebar_logo_height || 32);
  fd.append('sidebar_show_logo', asBool(s.sidebar_show_logo) ? 1 : 0);
  fd.append('hide_site_name', asBool(s.hide_site_name) ? 1 : 0);
  fd.append('quotation_with_stock', s.quotation_with_stock);
  fd.append('show_language', s.show_language);
  fd.append('timezone', s.timezone);
  fd.append('date_format', s.date_format || 'YYYY-MM-DD');
  fd.append('price_format', s.price_format || '');
  fd.append('point_to_amount_rate', s.point_to_amount_rate);
  fd.append('default_tax', s.default_tax || 0);
  fd.append('default_dashboard_date_range', s.default_dashboard_date_range || 'week');
  fd.append('dashboard_section_order', typeof s.dashboard_section_order === 'string' ? s.dashboard_section_order : JSON.stringify(s.dashboard_section_order || []));
  fd.append('dashboard_font_size', s.dashboard_font_size || '');
  fd.append('dashboard_font_family', s.dashboard_font_family || '');
  fd.append('dark_mode', s.dark_mode ? 1 : 0);
  fd.append('rtl', s.rtl ? 1 : 0);
  fd.append('debug_mode', s.debug_mode ? 1 : 0);
  fd.append('offline_sync_enabled', s.offline_sync_enabled ? 1 : 0);
  fd.append('enable_3_decimal_pricing', s.enable_3_decimal_pricing ? 1 : 0);
  fd.append('enable_kitchen_display', s.enable_kitchen_display ? 1 : 0);
  fd.append('show_product_gtin', s.show_product_gtin ? 1 : 0);
  fd.append('product_image_resize', s.product_image_resize ? 1 : 0);
  fd.append('product_image_max_size', s.product_image_max_size || 800);
  fd.append('show_serial_tracking', s.show_serial_tracking ? 1 : 0);
  fd.append('enable_multi_pack_selling', s.enable_multi_pack_selling ? 1 : 0);
  fd.append('allow_overselling', s.allow_overselling ? 1 : 0);
  fd.append('vehicle_fitment_enabled', s.vehicle_fitment_enabled ? 1 : 0);
  fd.append('product_addons', JSON.stringify({ clothing: addons.value.clothing !== false, electronics: addons.value.electronics !== false }));
  fd.append('auto_journal_enabled', s.auto_journal_enabled ? 1 : 0);
  fd.append('sale_prefix', s.sale_prefix || '');
  fd.append('purchase_prefix', s.purchase_prefix || '');
  fd.append('quotation_prefix', s.quotation_prefix || '');
  fd.append('adjustment_prefix', s.adjustment_prefix || '');
  fd.append('transfer_prefix', s.transfer_prefix || '');
  fd.append('sale_return_prefix', s.sale_return_prefix || '');
  fd.append('purchase_return_prefix', s.purchase_return_prefix || '');
  fd.append('session_timeout_minutes', (s.session_timeout_minutes == null) ? '' : s.session_timeout_minutes);
  fd.append('backup_cloud_enabled', s.backup_cloud_enabled ? 1 : 0);
  fd.append('backup_cloud_provider', s.backup_cloud_provider || '');
  fd.append('backup_cloud_path', s.backup_cloud_path || '');
  fd.append('backup_s3_bucket', s.backup_s3_bucket || '');
  fd.append('backup_s3_region', s.backup_s3_region || '');
  fd.append('backup_s3_access_key', s.backup_s3_access_key || '');
  fd.append('backup_s3_secret_key', s.backup_s3_secret_key || '');
  fd.append('backup_s3_endpoint', s.backup_s3_endpoint || '');
  fd.append('backup_s3_path_style', s.backup_s3_path_style ? 1 : 0);
  fd.append('backup_gdrive_folder_id', s.backup_gdrive_folder_id || '');
  fd.append('backup_gdrive_access_token', s.backup_gdrive_access_token || '');
  fd.append('backup_gdrive_refresh_token', s.backup_gdrive_refresh_token || '');
  fd.append('backup_gdrive_client_id', s.backup_gdrive_client_id || '');
  fd.append('backup_gdrive_client_secret', s.backup_gdrive_client_secret || '');
  fd.append('backup_dropbox_path', s.backup_dropbox_path || '');
  fd.append('backup_dropbox_access_token', s.backup_dropbox_access_token || '');
  fd.append('pharmacy_mode', s.pharmacy_mode ? 1 : 0);
  fd.append('expiry_warning_days', (s.expiry_warning_days != null && s.expiry_warning_days !== '') ? s.expiry_warning_days : 90);
  fd.append('block_expired_sale', s.block_expired_sale ? 1 : 0);
  fd.append('print_expiry_on_receipt', s.print_expiry_on_receipt ? 1 : 0);
  fd.append('export_settings', JSON.stringify(exportForm.value));
  fd.append('_method', 'put');

  try {
    // Defaults-tab fields living on pos_settings save alongside (legacy sidecar).
    if (pos_settings.value.id) {
      http.put(`pos_settings/${pos_settings.value.id}`, {
        products_per_page: pos_settings.value.products_per_page,
        show_items_tax: asBool(pos_settings.value.show_items_tax) ? 1 : 0,
      }).catch(() => {});
    }
    const resp = await uploadForm(`settings/${s.id}`, fd);
    if (resp.status >= 400) {
      const msg = resp.data?.message || resp.data?.error || t('InvalidData');
      throw new Error(msg);
    }
    message.success(t('Successfully_Updated'));
    // Refresh the auth payload so the sidebar brand (logo size/visibility,
    // company name) reflects the new settings without a full page reload.
    auth.reload?.().catch?.(() => {});
    // Legacy post-save side effects.
    try {
      if (s.date_format) localStorage.setItem('app_date_format', s.date_format);
      localStorage.setItem('app_price_decimals', s.enable_3_decimal_pricing ? '3' : '2');
      if (s.price_format) localStorage.setItem('app_price_format', s.price_format);
    } catch (e) { /* storage unavailable */ }
    if (typeof s.dark_mode === 'boolean' || s.dark_mode != null) {
      if (!!ui.dark !== !!s.dark_mode) ui.toggleDark?.();
    }
    // RTL applies live through the ConfigProvider (same path as the customizer).
    if (s.rtl != null) {
      const wantDir = s.rtl ? 'rtl' : 'ltr';
      if (ui.direction !== wantDir) ui.setRtl(!!s.rtl);
    }
    // Language switches reactively — loadLocale() fetches the bundle, flips the
    // locale and direction in place. (Legacy reloaded the page here, a Vue 2
    // workaround; no reload needed anymore.)
    if (s.default_language && s.default_language !== locale.value) {
      ui.setLocale(s.default_language)?.catch?.(() => {});
    }
  } catch (e) {
    message.error(e?.message || t('InvalidData'));
  } finally {
    saving.value = false;
  }
}

/* ----------------------------------------------------------------- system */
const clearingCache = ref(false);
async function clearCache() {
  clearingCache.value = true;
  try {
    await http.get('clear_cache');
    message.success(t('Success'));
  } catch (e) {
    message.error(t('Failed'));
  } finally {
    clearingCache.value = false;
  }
}

/* --------------------------------------------------------------- calendar */
const calendarForm = ref({
  google_calendar_client_id: '',
  google_calendar_client_secret: '',
  google_calendar_redirect_uri: '',
  google_calendar_calendar_id: '',
  google_calendar_connected: false,
  google_calendar_connect_url: '',
  google_calendar_disconnect_url: '',
});
const calendarSaving = ref(false);
const calendarLoaded = ref(false);
const calendarLoading = ref(false);

async function loadCalendar() {
  calendarLoading.value = true;
  try {
    const d = await http.get('settings/calendar');
    if (d) calendarForm.value = { ...calendarForm.value, ...d };
    calendarLoaded.value = true;
  } catch (e) { /* module may be off */ } finally {
    calendarLoading.value = false;
  }
}
async function saveCalendar() {
  calendarSaving.value = true;
  try {
    await http.patch('settings/calendar', {
      google_calendar_client_id: calendarForm.value.google_calendar_client_id || null,
      google_calendar_client_secret: calendarForm.value.google_calendar_client_secret || null,
      google_calendar_redirect_uri: calendarForm.value.google_calendar_redirect_uri || null,
      google_calendar_calendar_id: calendarForm.value.google_calendar_calendar_id || null,
    });
    message.success(t('Successfully_Updated'));
    loadCalendar();
  } catch (e) {
    message.error(apiError(e));
  } finally {
    calendarSaving.value = false;
  }
}

/* ------------------------------------------------------------------- load */
// Progressive load: the page renders as soon as the MAIN settings call lands.
// The POS sidecar fetches in PARALLEL and merges silently (its two fields only
// matter on the Defaults tab), and the calendar tab loads lazily on first
// open — three sequential blocking awaits used to gate the whole page.
onMounted(() => {
  const main = http.get('get_Settings_data_api', { include_secrets: 1 })
    .then(data => {
      setting.value = { ...(data.settings || {}) };
      addons.value = { clothing: data.settings?.product_addons?.clothing !== false, electronics: data.settings?.product_addons?.electronics !== false };
      loadedFeatures.value = { zatca: !!setting.value.zatca_enabled, pharmacy: !!setting.value.pharmacy_mode };
      clients.value = data.clients || [];
      warehouses.value = data.warehouses || [];
      accounts.value = data.accounts || [];
      paymentMethods.value = data.payment_methods || [];
      smsGateways.value = data.sms_gateway || [];
      zonesArray.value = data.zones_array || [];
      languages.value = data.languages || [];
      syncSectionOrder();
      syncExportForm();
      const stm = Number(setting.value.session_timeout_minutes);
      if (!Number.isNaN(stm) && stm > 0 && ![15, 30, 60].includes(stm)) sessionTimeoutCustom.value = stm;
    })
    .catch((e) => message.error(apiError(e)));

  http.get('get_pos_Settings')
    .then(pos => { pos_settings.value = pos?.pos_settings || {}; })
    .catch(() => { /* sidecar optional */ });

  main.finally(() => { isLoading.value = false; });
});
</script>

<style scoped>
.section-head {
  margin-bottom: 16px;
}
.setting-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 24px;
  padding: 14px 0;
  border-top: 1px solid rgba(128, 128, 128, 0.12);
}
.setting-row:first-of-type {
  border-top: none;
}
.setting-label {
  font-weight: 500;
}
.business-type { align-items: flex-start; }
.business-type-options { display: flex; flex-wrap: wrap; gap: 8px 16px; justify-content: flex-end; max-width: 420px; }
.setting-help {
  font-size: 12px;
  color: #8c8c8c;
  max-width: 520px;
}
/* Embedded settings pages keep their content but drop their own page chrome
   (this hub already provides the header and section title). !important is
   required: several pages set max-width as an INLINE style (e.g. Backup
   1000px), which would otherwise center them inside the column and leave
   large empty gutters. */
.embedded :deep(.page-header) {
  display: none;
}
.embedded :deep(.page) {
  max-width: none !important;
  margin: 0 !important;
}

/* DataTable preferences live preview — mirrors DataTable.vue's cell styling. */
.dt-preview :deep(.ant-table-tbody > tr > td) {
  font-family: var(--dtp-font, inherit);
  font-size: var(--dtp-size, 13px);
}
.dt-preview :deep(.dt-preview-striped > td) {
  background: rgba(128, 128, 128, 0.045);
}
.dt-preview :deep(.ant-table-thead > tr > th) {
  font-weight: var(--dtp-th-weight, 600);
  font-size: var(--dtp-th-size, 14px);
  text-transform: var(--dtp-th-transform, none);
}
.dtp-th-bg :deep(.ant-table-thead > tr > th) {
  background: var(--dtp-th-bg);
}
.dtp-th-color :deep(.ant-table-thead > tr > th) {
  color: var(--dtp-th-color);
}
.dt-color-input {
  width: 48px;
  height: 32px;
  padding: 2px;
  border: 1px solid #d9d9d9;
  border-radius: 6px;
  background: #fff;
  cursor: pointer;
}

/* Smooth cross-fade when switching sections. */
.ss-fade-enter-active,
.ss-fade-leave-active {
  transition: opacity 0.16s ease, transform 0.16s ease;
}
.ss-fade-enter-from,
.ss-fade-leave-to {
  opacity: 0;
  transform: translateY(4px);
}
@media (prefers-reduced-motion: reduce) {
  .ss-fade-enter-active,
  .ss-fade-leave-active {
    transition: none;
  }
}

/* Skeleton shown while a section's lazy chunk downloads (rendered by a child
   component, so it needs :deep to receive these scoped styles). */
.embedded :deep(.section-loading) {
  background: #fff;
  border: 1px solid #ececee;
  border-radius: 10px;
  padding: 20px;
}

/* Settings navigation: scrolls on its own so every section stays reachable
   without scrolling the whole page. */
.settings-nav {
  max-height: calc(100vh - 220px);
  overflow-y: auto;
  overflow-x: hidden;
}
.settings-nav::-webkit-scrollbar {
  width: 6px;
}
.settings-nav::-webkit-scrollbar-thumb {
  background: rgba(128, 128, 128, 0.35);
  border-radius: 3px;
}
.settings-nav::-webkit-scrollbar-track {
  background: transparent;
}
</style>
